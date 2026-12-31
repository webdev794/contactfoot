<?php

namespace App\Http\Controllers;

use App\Exceptions\OfferNotPublishable;
use App\Models\AdminDecision;
use App\Models\Application;
use App\Models\Club;
use App\Models\ClubDocument;
use App\Models\CoachProfile;
use App\Models\Conversation;
use App\Models\Offer;
use App\Models\User;
use App\Services\Codes;
use App\Services\MatchScore;
use App\Services\OfferBoard;
use App\Services\ProfilePhoto;
use App\Services\TypedText;
use App\Services\Video\VideoStorage;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * My space › My posted offers (/my-offers; the prototype's "Recruiter tools › My posted offers" with its
 * "Post an offer" form, network_forclubs.png). Club and academy accounts (and their staff) write offers for
 * the clubs they belong to, publish them (verified club, free-trial declaration and deadline: Offer rules),
 * edit, close, reopen and delete drafts, and handle the applications of each offer (status with history,
 * bell to the applicant, "Message" through messages.application).
 * Publishing, closing and deleting go only through the Offer model methods (publishByClub, closeByClub,
 * deleteDraftByClub). Unverified clubs save drafts and see why they can't publish.
 * Guests see a sign-in prompt, other roles a message. Errors are translation keys (club_offers.errors.*;
 * scripts/i18n/specs/47-club-offers.json).
 * Later: admin "external offers" (pasted link, "Found on the web, not verified") get their own admin form;
 * nothing here assumes every offer was written on this page.
 */
class ClubOffersController extends Controller
{
    public const MAX_DESCRIPTION = 2000;

    public const MAX_SHORT = 120;

    public const MIN_AGE = 14;

    public const MAX_AGE = 65;

    public function __construct(private VideoStorage $videos) {}

    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        $mode = match (true) {
            ! $user => 'guest',
            $user->isClub() => 'club',
            default => 'other',
        };

        $offers = $mode === 'club' ? $this->clubOffers($user) : new Collection;
        $selected = $offers->firstWhere('id', (int) $request->query('offer')) ?? $offers->first();

        return Inertia::render('club-offers/index', [
            'stats' => OfferBoard::heroStats(),
            'mode' => $mode,
            'role' => $user?->role,
            'clubs' => $mode === 'club' ? $user->clubs()->orderBy('name')->get()
                ->map(fn (Club $c) => [
                    'id' => $c->id, 'name' => $c->name, 'country' => $c->country, 'city' => $c->city,
                    'level' => $c->level, 'league' => $c->league, 'is_womens' => (bool) $c->is_womens,
                    'verified' => $c->isVerified(), 'verification' => $c->verification_status,
                    // Administration: the reason the Contactfoot team gave when it refused to verify the club.
                    'refused_reason' => $c->verification_status === 'rejected' ? $this->refusalReason($c) : null,
                    // The club's proof documents with the team's decision on each (2026-12-29); a suspended member opens none.
                    'documents' => $this->documents($c, $user),
                    // Sending a new proof document (decisions.md 2026-12-31): while the club is not verified, by active staff.
                    'can_send' => ! $c->isVerified() && ClubDocument::canBeSentBy($user, $c),
                ])->values() : [],
            'offers' => $offers->map(fn (Offer $o) => $this->offerData($o))->values(),
            'selectedId' => $selected?->id,
            'applicants' => $mode === 'club' && $selected ? $this->applicants($selected, $user) : null,
            'startNew' => $request->boolean('new'),
            'options' => [
                'types' => Codes::list('offer_types'),
                'levels' => Codes::list('offer_levels'),
                'positions' => ['player' => Codes::positionsFor('player'), 'coach' => Codes::positionsFor('coach')],
                'countries' => array_map(fn ($c) => ['code' => $c['code'], 'continent' => $c['continent']], Codes::entries('countries')),
                'continents' => Codes::list('continents'),
                'statuses' => Application::CLUB_STATUSES,
                'minAge' => self::MIN_AGE,
                'maxAge' => self::MAX_AGE,
                'maxDescription' => self::MAX_DESCRIPTION,
                'maxShort' => self::MAX_SHORT,
                'today' => today()->toDateString(),
                'maxDeadline' => today()->addYear()->toDateString(),
                // Verification documents (decisions.md 2026-12-31): the types a club sends, the file's size limit, the most per club.
                'documentTypes' => Codes::list('club_document_types'),
                'maxDocumentKb' => ClubDocument::MAX_KB,
                'maxDocuments' => ClubDocument::MAX,
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->clubUser($request);
        $publish = $request->boolean('publish');
        $data = $this->validated($request, $user, null, $publish);

        $offer = new Offer($data);
        $offer->created_by = $user->id;

        return $this->refusable(function () use ($offer, $user, $publish) {
            DB::transaction(function () use ($offer, $user, $publish) {
                $offer->save(); // draft
                if ($publish) {
                    $offer->publishByClub($user);
                }
            });
        }, fn () => $offer->id);
    }

    public function update(Request $request, Offer $offer): RedirectResponse
    {
        $user = $this->clubUser($request);
        $this->member($user, $offer);
        if (! $this->editable($offer)) {
            return back()->withErrors(['offer' => 'club_offers.errors.'.($offer->status === 'removed' ? 'removed' : 'under_review')]);
        }
        $publish = $request->boolean('publish') && $offer->status !== 'published';
        $data = $this->validated($request, $user, $offer, $publish || $offer->status === 'published');
        unset($data['club_id']); // an offer stays with its club (its applications go there)

        return $this->refusable(function () use ($offer, $data, $user, $publish) {
            DB::transaction(function () use ($offer, $data, $user, $publish) {
                $offer->fill($data)->save();
                if ($publish) {
                    $offer->publishByClub($user);
                }
            });
        }, fn () => $offer->id);
    }

    public function publish(Request $request, Offer $offer): RedirectResponse
    {
        $user = $this->clubUser($request);
        $this->member($user, $offer);
        // B237: a draft saved before with a description of only invisible characters goes online with none.
        if ($this->publishBlock($offer) === 'description_required') {
            return back()->withErrors(['offer' => 'club_offers.errors.description_required']);
        }

        return $this->refusable(fn () => $offer->publishByClub($user), fn () => $offer->id);
    }

    public function close(Request $request, Offer $offer): RedirectResponse
    {
        $user = $this->clubUser($request);
        $this->member($user, $offer);

        return $this->refusable(fn () => $offer->closeByClub($user), fn () => $offer->id);
    }

    public function destroy(Request $request, Offer $offer): RedirectResponse
    {
        $user = $this->clubUser($request);
        $this->member($user, $offer);

        return $this->refusable(fn () => $offer->deleteDraftByClub($user), fn () => null);
    }

    /** Club decision on an application: seen, trial offered, contract, declined (Application::decideByClub). */
    public function decide(Request $request, Application $application): RedirectResponse
    {
        $user = $this->clubUser($request);
        $offer = $application->offer;
        abort_unless($offer && $user->isMemberOf($offer->club_id), 404);
        Gate::authorize('updateStatus', $application);
        if (! $offer->club?->isVerified()) {
            return back()->withErrors(['application' => 'club_offers.errors.club_not_verified']);
        }
        $data = $request->validate(
            ['status' => ['required', 'string', Rule::in(Application::CLUB_STATUSES)]],
            ['required' => 'club_offers.errors.invalid', 'string' => 'club_offers.errors.invalid', 'in' => 'club_offers.errors.invalid'],
        );
        $application->decideByClub($user, $data['status']);

        return to_route('club_offers', ['offer' => $offer->id]);
    }

    // ---- Validation ----------------------------------------------------------

    /** Drafts need only role, type and country; publishing (or editing a published offer) needs the rest. */
    private function validated(Request $request, User $user, ?Offer $offer, bool $publishing): array
    {
        $role = $request->input('role') === 'coach' ? 'coach' : 'player';
        $types = $role === 'coach' ? ['coaching_job'] : array_values(array_diff(Codes::list('offer_types'), ['coaching_job']));

        $data = $request->validate([
            'club_id' => $offer ? ['nullable'] : ['required', 'integer', Rule::in($user->clubs()->pluck('clubs.id')->all())],
            'role' => ['required', 'string', Rule::in(['player', 'coach'])],
            'type' => ['required', 'string', Rule::in($types)],
            'position' => ['nullable', 'string', Rule::in(Codes::positionsFor($role))],
            'country' => ['required', 'string', Codes::rule('countries')],
            'city' => ['nullable', 'string', 'max:'.self::MAX_SHORT],
            'level' => ['nullable', 'string', Codes::rule('offer_levels')],
            'league' => ['nullable', 'string', 'max:'.self::MAX_SHORT],
            'age_min' => ['nullable', 'integer', 'between:'.self::MIN_AGE.','.self::MAX_AGE],
            'age_max' => ['nullable', 'integer', 'between:'.self::MIN_AGE.','.self::MAX_AGE, 'gte:age_min'],
            'requirement' => ['nullable', 'string', 'max:'.self::MAX_SHORT],
            'description' => [Rule::requiredIf($publishing), 'nullable', 'string', 'max:'.self::MAX_DESCRIPTION],
            'deadline' => [Rule::requiredIf($publishing), 'nullable', 'date_format:Y-m-d', 'after_or_equal:today', 'before_or_equal:'.today()->addYear()->toDateString()],
            'free_trial_declared' => $publishing ? ['accepted'] : ['boolean'],
            'is_womens' => ['boolean'],
        ], [
            'required' => 'club_offers.errors.required',
            'description.required' => 'club_offers.errors.description_required',
            'deadline.required' => 'club_offers.errors.deadline_missing',
            'type.in' => 'club_offers.errors.type_role',
            'position.in' => 'club_offers.errors.type_role',
            'club_id.in' => 'club_offers.errors.invalid',
            'max' => 'club_offers.errors.too_long',
            'age_max.gte' => 'club_offers.errors.age_range',
            'between' => 'club_offers.errors.age_range',
            'after_or_equal' => 'club_offers.errors.deadline',
            'before_or_equal' => 'club_offers.errors.deadline',
            'date_format' => 'club_offers.errors.deadline',
            'accepted' => 'club_offers.errors.free_trial',
            'string' => 'club_offers.errors.invalid',
            'integer' => 'club_offers.errors.invalid',
            'boolean' => 'club_offers.errors.invalid',
            'in' => 'club_offers.errors.invalid',
        ]);

        // Once someone applied, the offer stays for the same role (their applications were for it).
        if ($offer && $offer->role !== $data['role'] && $offer->applications()->exists()) {
            throw ValidationException::withMessages(['role' => 'club_offers.errors.role_locked']);
        }

        // B155 (as B154): the one-line texts are saved as the checkers read them (TypedText::clean: no invisible or
        // direction-control characters, one line) and the description without direction controls (line breaks kept), so
        // a sentence typed backwards after a right-to-left override can't read forwards on the page.
        // B237: a description with nothing visible (variation selectors, tag characters…) is no description either.
        $line = fn ($v) => is_string($v) && ($v = TypedText::clean($v)) !== '' ? $v : null;
        $free = fn ($v) => is_string($v) && TypedText::clean($v) !== '' && ($v = trim(TypedText::withoutDirectionControls($v))) !== '' ? $v : null;
        $description = $free($data['description'] ?? null);
        if ($publishing && $description === null) {
            throw ValidationException::withMessages(['description' => 'club_offers.errors.description_required']);
        }
        $texts = [
            'city' => $line($data['city'] ?? null),
            'league' => $line($data['league'] ?? null),
            'requirement' => $line($data['requirement'] ?? null),
            'description' => $description,
        ];
        // Offer checker follow-ups (2026-12-29): an offer going or staying online is refused, with the reason under the
        // field, when the rule-based checker reads a request for money, a "guaranteed" contract or visa, or an outside
        // contact (the trial days' rule, Offer::textBlockReason; the model checks again on save). Drafts are kept as typed:
        // My posted offers shows why they can't be published yet. The form's own warning before publishing is unchanged.
        if ($publishing) {
            $refused = array_filter(array_map(fn ($text) => Offer::textBlockReason([$text]), $texts));
            if ($refused) {
                throw ValidationException::withMessages(array_map(fn ($reason) => 'club_offers.errors.'.$reason, $refused));
            }
        }

        return [
            'club_id' => $data['club_id'] ?? null,
            'role' => $data['role'],
            'type' => $data['type'],
            'position' => $data['position'] ?? null,
            'country' => $data['country'],
            'city' => $texts['city'],
            'level' => $data['level'] ?? null,
            'league' => $texts['league'],
            'age_min' => $data['age_min'] ?? null,
            'age_max' => $data['age_max'] ?? null,
            'requirement' => $texts['requirement'],
            'description' => $texts['description'],
            'deadline' => $data['deadline'] ?? null,
            'free_trial_declared' => (bool) ($data['free_trial_declared'] ?? false),
            'is_womens' => (bool) ($data['is_womens'] ?? false),
        ];
    }

    // ---- Data ----------------------------------------------------------------

    /** Every offer of the user's clubs, whatever its status: open first, then drafts, then the rest; newest first. @return Collection<int, Offer> */
    private function clubOffers(User $user): Collection
    {
        return Offer::with('club')
            ->withCount([
                'applications',
                'applications as new_count' => fn ($q) => $q->where('status', 'sent'),
            ])
            ->whereIn('club_id', OfferBoard::memberClubIds($user))
            ->orderByRaw("case status when 'published' then 0 when 'draft' then 1 when 'closed' then 2 else 3 end")
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->get();
    }

    /**
     * draft | open | expired (deadline passed) | club_not_verified (published, but the club is not verified)
     * | closed | hidden_club (hidden while the club lost its verification) | under_review | removed.
     */
    private function state(Offer $o): string
    {
        $verified = (bool) $o->club?->isVerified();

        return match (true) {
            $o->status === 'draft' => 'draft',
            $o->status === 'published' && ! $verified => 'club_not_verified',
            $o->status === 'published' => $o->isOpen() ? 'open' : 'expired',
            $o->status === 'closed' => 'closed',
            $o->status === 'hidden' => $o->isHiddenForClubVerification() ? 'hidden_club' : 'under_review',
            default => 'removed',
        };
    }

    /**
     * Why "Publish"/"Reopen" would be refused (Offer::clubPublishBlockReason), also for a description of only invisible
     * characters (B237: saved before they counted as no description).
     */
    private function publishBlock(Offer $o): ?string
    {
        return $o->clubPublishBlockReason() ?? (TypedText::clean($o->description) === '' ? 'description_required' : null);
    }

    private function editable(Offer $o): bool
    {
        return in_array($o->status, ['draft', 'published', 'closed'], true)
            || ($o->status === 'hidden' && $o->isHiddenForClubVerification());
    }

    private function offerData(Offer $o): array
    {
        $state = $this->state($o);
        $canPublish = in_array($state, ['draft', 'closed', 'hidden_club'], true);

        return [
            'id' => $o->id,
            'club_id' => $o->club_id,
            'club' => $o->club?->name,
            'club_verified' => (bool) $o->club?->isVerified(),
            'role' => $o->role,
            'type' => $o->type,
            'position' => $o->position,
            'country' => $o->country,
            'city' => $o->city,
            'level' => $o->level,
            'league' => $o->league,
            'age_min' => $o->age_min,
            'age_max' => $o->age_max,
            'requirement' => $o->requirement,
            'description' => $o->description,
            'deadline' => $o->deadline?->toDateString(),
            'free_trial_declared' => (bool) $o->free_trial_declared,
            'is_womens' => (bool) $o->is_womens,
            'status' => $o->status,
            'state' => $state,
            'published_at' => $o->published_at?->toDateString(),
            'applications' => (int) $o->applications_count,
            'new_applications' => (int) $o->new_count,
            'can_edit' => $this->editable($o),
            'can_publish' => $canPublish,
            // Why "Publish"/"Reopen" would be refused now (e.g. club_not_verified, deadline_passed), or null.
            'publish_block' => $canPublish ? $this->publishBlock($o) : null,
            'can_close' => $o->status === 'published',
            'can_delete' => $o->status === 'draft' && (int) $o->applications_count === 0,
        ];
    }

    /** Applications to one offer, for its club's members (only while the club is verified, like virtual trials). */
    private function applicants(Offer $offer, User $user): array
    {
        if (! Gate::forUser($user)->allows('viewApplications', $offer) || ! $offer->club?->isVerified()) {
            return ['allowed' => false, 'rows' => [], 'messaging_blocked' => false];
        }
        $applications = $offer->applications()->with(['user.playerProfile', 'user.coachProfile', 'media'])
            ->orderByRaw("case status when 'sent' then 0 else 1 end")->orderByDesc('created_at')->orderByDesc('id')
            ->get();
        // The conversation about each application that the viewer can already open (one per application: Conversation::openWithClub).
        $conversations = Conversation::where('club_id', $offer->club_id)
            ->where('context_type', (new Application)->getMorphClass())
            ->whereIn('context_id', $applications->modelKeys())
            ->whereHas('participants', fn ($q) => $q->where('user_id', $user->id)->current())
            ->pluck('id', 'context_id');
        // Profile photos as the viewer may see them (ProfilePhoto::urlFor's rules, one batch for the list).
        $photos = ProfilePhoto::urlsFor($applications->pluck('user_id')->filter(), $user, ProfilePhoto::SMALL);

        $rows = $applications
            ->map(function (Application $a) use ($offer, $user, $conversations, $photos) {
                $u = $a->user;
                $profile = $u?->isCoach() ? $u->coachProfile : $u?->playerProfile;
                $media = $a->media;
                $visible = $media && Gate::forUser($user)->allows('view', $media);
                $a->setRelation('offer', $offer);
                $block = MessagesController::applicationBlockReason($a, $user);

                return [
                    'id' => $a->id,
                    'status' => $a->status,
                    'sent_at' => $a->created_at?->toDateString(),
                    'changed_at' => $a->status_changed_at?->toDateString(),
                    'message' => $a->message,
                    'applicant' => [
                        // A coach: the name the cards show (CoachProfile::displayName, re-opened B148).
                        'name' => $profile instanceof CoachProfile ? $profile->setRelation('user', $u)->displayName() : ($profile?->name ?: $u?->name),
                        'role' => $u?->role,
                        // The viewer's short-lived link to the profile photo, or null (no photo, or not for this viewer).
                        'photo' => $photos[$a->user_id] ?? null,
                        'age' => $u?->age(),
                        'minor' => (bool) $u?->isMinor(),
                        // Tag "Under 18: parent copied" only while a parent or guardian link counts (2026-12-29);
                        // otherwise the row's "No message possible" reason explains it.
                        'guardian_copied' => (bool) $u?->isMinor() && $u->hasLinkedGuardian(),
                        'position' => $u?->isCoach() ? $u->coachProfile?->speciality : $u?->playerProfile?->position,
                        'country' => $profile?->residence_country ?? $profile?->origin_country,
                    ],
                    'match' => $u && $u->role === $offer->role ? MatchScore::forUserAndOffer($u, $offer) : null,
                    'video' => $visible ? ['title' => $media->title, ...$this->videos->playback($media, $user)] : null,
                    'video_hidden' => $a->media_id !== null && ! $visible,
                    // "Message" (messages.application): the conversation already open to the viewer (reused, never a
                    // second one) and why the Messages rules refuse it now (messages.errors.*; under 18: a parent or
                    // guardian whose link counts is needed and gets a copy, B50). Never an email or phone.
                    'messaging' => [
                        'conversation' => $conversations[$a->id] ?? null,
                        'block' => $block,
                    ],
                ];
            })->values()->all();

        // B117: hidden after an "asks for money" report: no messages to the applicants through this offer.
        return ['allowed' => true, 'rows' => $rows, 'messaging_blocked' => $offer->isHeldForMoneyReport()];
    }

    // ---- Helpers -------------------------------------------------------------

    private function clubUser(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isClub(), 403);
        abort_if($user->isSuspended(), 403);

        return $user;
    }

    /** Offers of other clubs answer 404, so drafts' ids are not revealed. */
    private function member(User $user, Offer $offer): void
    {
        abort_unless($user->isMemberOf($offer->club_id), 404);
    }

    /** Runs an action; a refused rule becomes a form error under "offer". Success goes back to the page (?offer=<id>). */
    private function refusable(callable $action, callable $selected): RedirectResponse
    {
        try {
            $action();
        } catch (OfferNotPublishable $e) {
            return back()->withErrors(['offer' => 'club_offers.errors.'.$e->reason]);
        }
        $id = $selected();

        return to_route('club_offers', $id ? ['offer' => $id] : []);
    }

    /** The reason of the latest Administration decision about the club when that decision is a refusal, else null. */
    /**
     * The club's verification documents as its staff see them: type, name, day sent, whether the file is on the server,
     * the team's decision and, for a refused one, the reason (never who decided). Opened through ClubDocumentsController.
     *
     * @return list<array<string, mixed>>
     */
    private function documents(Club $club, User $user): array
    {
        return $club->documents()->orderBy('id')->get()->map(fn (ClubDocument $d) => [
            'id' => $d->id, 'type' => $d->type, 'name' => TypedText::clean($d->original_name),
            'uploaded_on' => $d->created_at?->toDateString(), 'missing' => $d->storedFile() === null,
            'can_open' => $d->canBeOpenedBy($user),
            'decision' => $d->decision, 'reason' => $d->decision === 'rejected' ? $d->decision_note : null,
            'decided_on' => $d->decided_at?->toDateString(),
        ])->values()->all();
    }

    private function refusalReason(Club $club): ?string
    {
        $last = AdminDecision::where('kind', AdminDecision::CLUB)->where('club_id', $club->id)->latest('id')->first();

        return $last?->decision === AdminDecision::REFUSED ? $last->reason : null;
    }
}
