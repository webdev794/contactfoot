<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\OfferNotPublishable;
use App\Http\Controllers\ClubOffersController;
use App\Http\Controllers\Controller;
use App\Models\AdminDecision;
use App\Models\Offer;
use App\Models\User;
use App\Services\AdminConsole;
use App\Services\Codes;
use App\Services\TypedText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Administration › Web offers (/admin/web-offers; active admins only, routes/web.php): "Found on the web" offers (client
 * request 2026-12-17, decisions.md 2026-12-31). LinkedIn forbids automatic collection, so the team pastes the link of a job
 * announcement seen on another site (https, any site, at most 500 characters; the server never opens it) and fills in the
 * offer from it: who posted it (free text, never a Contactfoot club) and the fields a club fills on My posted offers, with
 * the team's check that the announcement asks no money. Filling the form from the link is an AI feature for later (Q15:
 * the form says so). The rule-based checker reads the texts as on clubs' offers. Saved as a draft or published at once,
 * edited, published again, taken off the board or removed with a reason (for the team only), only through the Offer model
 * methods (audit_log; reasons in admin_decisions). Each change sends the version of the offer the page showed: a change made
 * meanwhile is never overwritten (admin.errors.changed). Errors are translation keys (admin.web_offers.errors.*,
 * club_offers.errors.* for the fields clubs fill too, admin.errors.*).
 */
class WebOffersController extends Controller
{
    /** Offers listed at most (newest first; the page says when there are more). */
    public const MAX_LIST = 100;

    /** Filters of the list (Offer statuses a web offer can have). */
    public const STATUSES = ['draft', 'published', 'closed', 'hidden', 'removed'];

    public function show(Request $request): Response
    {
        $status = in_array($request->query('status'), self::STATUSES, true) ? $request->query('status') : null;
        $query = Offer::where('source', Offer::SOURCE_WEB)->when($status, fn ($q) => $q->where('status', $status));
        $offers = (clone $query)->with('creator:id,name')->withCount(['reports as open_reports' => fn ($q) => $q->unhandled()])
            ->orderByDesc('id')->limit(self::MAX_LIST)->get();
        $decisions = AdminDecision::where('kind', AdminDecision::WEB_OFFER)->where('subject_type', (new Offer)->getMorphClass())
            ->whereIn('subject_id', $offers->modelKeys())->orderBy('id')->get()->keyBy('subject_id');

        return Inertia::render('admin/web-offers', [
            ...AdminConsole::frame(),
            'offers' => $offers->map(fn (Offer $o) => self::item($o, $decisions))->values()->all(),
            'total' => $query->count(),
            'filters' => ['status' => $status],
            'options' => [
                'statuses' => self::STATUSES,
                'types' => Codes::list('offer_types'),
                'levels' => Codes::list('offer_levels'),
                'positions' => ['player' => Codes::positionsFor('player'), 'coach' => Codes::positionsFor('coach')],
                'countries' => array_map(fn ($c) => ['code' => $c['code'], 'continent' => $c['continent']], Codes::entries('countries')),
                'continents' => Codes::list('continents'),
                'minAge' => Offer::WEB_MIN_AGE,
                'maxAge' => ClubOffersController::MAX_AGE,
                'maxDescription' => ClubOffersController::MAX_DESCRIPTION,
                'maxShort' => ClubOffersController::MAX_SHORT,
                'maxOrganisation' => Offer::MAX_ORGANISATION,
                'maxUrl' => Offer::MAX_SOURCE_URL,
                'today' => today()->toDateString(),
                'maxDeadline' => today()->addYear()->toDateString(),
                'maxList' => self::MAX_LIST,
                'maxReason' => AdminDecision::MAX_REASON,
                'minReason' => AdminDecision::MIN_REASON,
            ],
        ]);
    }

    /** Writes a web offer: a draft, or published at once (publish = true: the publishing rules and the checker first). */
    public function store(Request $request): RedirectResponse
    {
        $publish = $request->boolean('publish');
        $fields = $this->validated($request, $publish);
        self::refusable(fn () => DB::transaction(function () use ($request, $fields, $publish) {
            $offer = Offer::createWebOffer($request->user(), $fields);
            if ($publish) {
                $offer->publishWebOffer($request->user());
            }
        }));

        return back();
    }

    /** Saves the fields of the offer the form showed (a published one stays online only if the rules still hold). */
    public function update(Request $request, Offer $offer): RedirectResponse
    {
        $current = self::web($offer);
        $fields = $this->validated($request, $current->status === 'published');
        self::refusable(fn () => DB::transaction(fn () => self::current($current, $request)->editWebOffer($request->user(), $fields)));

        return back();
    }

    /** Puts a draft or an offer taken off the board on the board (the publishing rules and the checker again). */
    public function publish(Request $request, Offer $offer): RedirectResponse
    {
        $current = self::web($offer);
        self::refusable(fn () => DB::transaction(fn () => self::current($current, $request)->publishWebOffer($request->user())));

        return back();
    }

    /** Takes a published offer off the board, with a reason for the team (it can be published again). */
    public function unpublish(Request $request, Offer $offer): RedirectResponse
    {
        $current = self::web($offer);
        $reason = self::reason($request);
        self::refusable(fn () => DB::transaction(fn () => self::current($current, $request)->unpublishWebOffer($request->user(), $reason)));

        return back();
    }

    /** Removes an offer for good, with a reason for the team. */
    public function remove(Request $request, Offer $offer): RedirectResponse
    {
        $current = self::web($offer);
        $reason = self::reason($request);
        self::refusable(fn () => DB::transaction(fn () => self::current($current, $request)->removeWebOffer($request->user(), $reason)));

        return back();
    }

    // ---- Input ---------------------------------------------------------------

    /**
     * The form's fields, checked as on My posted offers (ClubOffersController: drafts need only the link, the organisation,
     * who it is for, the type and the country; publishing needs a description, a deadline and the team's check), plus the
     * link (https) and the organisation; typed texts cleaned (TypedText) and, when the offer goes or stays online, read by
     * the checker (Offer::textBlockReason, organisation included).
     *
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $publishing): array
    {
        $role = $request->input('role') === 'coach' ? 'coach' : 'player';
        $types = $role === 'coach' ? ['coaching_job'] : array_values(array_diff(Codes::list('offer_types'), ['coaching_job']));
        $min = Offer::WEB_MIN_AGE;
        $max = ClubOffersController::MAX_AGE;
        $data = $request->validate([
            'source_url' => ['required', 'string', 'max:2000'],
            'organisation' => ['required', 'string', 'max:1000'],
            'role' => ['required', 'string', Rule::in(['player', 'coach'])],
            'type' => ['required', 'string', Rule::in($types)],
            'position' => ['nullable', 'string', Rule::in(Codes::positionsFor($role))],
            'country' => ['required', 'string', Codes::rule('countries')],
            'city' => ['nullable', 'string', 'max:'.ClubOffersController::MAX_SHORT],
            'level' => ['nullable', 'string', Codes::rule('offer_levels')],
            'league' => ['nullable', 'string', 'max:'.ClubOffersController::MAX_SHORT],
            'age_min' => ['nullable', 'integer', "between:$min,$max"],
            'age_max' => ['nullable', 'integer', "between:$min,$max", 'gte:age_min'],
            'requirement' => ['nullable', 'string', 'max:'.ClubOffersController::MAX_SHORT],
            'description' => [Rule::requiredIf($publishing), 'nullable', 'string', 'max:'.ClubOffersController::MAX_DESCRIPTION],
            'deadline' => [Rule::requiredIf($publishing), 'nullable', 'date_format:Y-m-d', 'after_or_equal:today', 'before_or_equal:'.today()->addYear()->toDateString()],
            'free_trial_declared' => $publishing ? ['accepted'] : ['boolean'],
            'is_womens' => ['boolean'],
        ], [
            'required' => 'club_offers.errors.required',
            'source_url.*' => 'admin.web_offers.errors.link',
            'organisation.*' => 'admin.web_offers.errors.organisation',
            'description.required' => 'club_offers.errors.description_required',
            'deadline.required' => 'club_offers.errors.deadline_missing',
            'type.in' => 'club_offers.errors.type_role',
            'position.in' => 'club_offers.errors.type_role',
            'max' => 'club_offers.errors.too_long',
            'age_max.gte' => 'admin.web_offers.errors.age_range',
            'between' => 'admin.web_offers.errors.age_range',
            'after_or_equal' => 'club_offers.errors.deadline',
            'before_or_equal' => 'club_offers.errors.deadline',
            'date_format' => 'club_offers.errors.deadline',
            'accepted' => 'admin.web_offers.errors.free_trial',
            'string' => 'club_offers.errors.invalid',
            'integer' => 'club_offers.errors.invalid',
            'boolean' => 'club_offers.errors.invalid',
            'in' => 'club_offers.errors.invalid',
        ]);

        // The link as pasted, without invisible characters or spaces around it; its scheme in lower case. https only.
        $url = preg_replace('/^https:/i', 'https:', TypedText::clean($data['source_url']));
        if (! Offer::isValidSourceUrl($url)) {
            throw ValidationException::withMessages(['source_url' => 'admin.web_offers.errors.link']);
        }
        $organisation = TypedText::clean($data['organisation']);
        if ($organisation === '' || mb_strlen($organisation) > Offer::MAX_ORGANISATION) {
            throw ValidationException::withMessages(['organisation' => 'admin.web_offers.errors.organisation']);
        }
        // As on My posted offers (B155, B237): one-line texts cleaned, the description without direction controls.
        $line = fn ($v) => is_string($v) && ($v = TypedText::clean($v)) !== '' ? $v : null;
        $free = fn ($v) => is_string($v) && TypedText::clean($v) !== '' && ($v = trim(TypedText::withoutDirectionControls($v))) !== '' ? $v : null;
        $description = $free($data['description'] ?? null);
        if ($publishing && $description === null) {
            throw ValidationException::withMessages(['description' => 'club_offers.errors.description_required']);
        }
        $texts = [
            'organisation' => $organisation,
            'city' => $line($data['city'] ?? null),
            'league' => $line($data['league'] ?? null),
            'requirement' => $line($data['requirement'] ?? null),
            'description' => $description,
        ];
        // The offer checker (decisions.md 2026-12-31: as on clubs' offers): an offer going or staying online is refused when
        // a text asks for money, promises a "guaranteed" contract or visa, or gives an outside contact; the reason under the
        // field. A draft is kept as typed (the list shows why it can't be published yet).
        if ($publishing) {
            $refused = array_filter(array_map(fn ($text) => Offer::textBlockReason([$text]), $texts));
            if ($refused) {
                throw ValidationException::withMessages(array_map(fn ($reason) => 'admin.web_offers.errors.'.$reason, $refused));
            }
        }

        return [
            'source_url' => $url,
            ...$texts,
            'role' => $data['role'],
            'type' => $data['type'],
            'position' => $data['position'] ?? null,
            'country' => $data['country'],
            'level' => $data['level'] ?? null,
            'age_min' => $data['age_min'] ?? null,
            'age_max' => $data['age_max'] ?? null,
            'deadline' => $data['deadline'] ?? null,
            'free_trial_declared' => (bool) ($data['free_trial_declared'] ?? false),
            'is_womens' => (bool) ($data['is_womens'] ?? false),
        ];
    }

    /** The team's reason for taking an offer off the board or removing it (cleaned; 3 to 300 characters). */
    private static function reason(Request $request): string
    {
        $reason = TypedText::clean(is_string($request->input('reason')) ? mb_substr($request->input('reason'), 0, 2000) : null);
        if (mb_strlen($reason) < AdminDecision::MIN_REASON || mb_strlen($reason) > AdminDecision::MAX_REASON) {
            throw ValidationException::withMessages(['reason' => 'admin.errors.reason']);
        }

        return $reason;
    }

    // ---- Helpers -------------------------------------------------------------

    /** Only web offers are handled here: a club's offer answers 404 (its id is not confirmed). */
    private static function web(Offer $offer): Offer
    {
        abort_unless($offer->isWebOffer(), 404);

        return $offer;
    }

    /** The offer read again, locked, if the page showed it as it is now (else admin.errors.changed). */
    private static function current(Offer $offer, Request $request): Offer
    {
        $current = Offer::lockForUpdate()->find($offer->id);
        if ($current === null || ! $current->isWebOffer() || self::version($current) !== (string) $request->input('version')) {
            throw ValidationException::withMessages(['offer' => 'admin.errors.changed']);
        }

        return $current;
    }

    /** Runs a model action; a refused rule becomes the form's error (OfferNotPublishable reasons). */
    private static function refusable(callable $action): void
    {
        try {
            $action();
        } catch (OfferNotPublishable $e) {
            $field = match ($e->reason) {
                'deadline_missing', 'deadline_passed' => 'deadline',
                'free_trial_not_declared' => 'free_trial_declared',
                'description_required' => 'description',
                default => 'offer',
            };
            throw ValidationException::withMessages([$field => match ($e->reason) {
                'deadline_missing' => 'club_offers.errors.deadline_missing',
                'deadline_passed' => 'club_offers.errors.deadline_passed',
                'free_trial_not_declared' => 'admin.web_offers.errors.free_trial',
                'asks_for_money', 'guarantee', 'outside_contact' => 'admin.web_offers.errors.'.$e->reason,
                'source_invalid' => 'admin.web_offers.errors.link',
                'description_required' => 'club_offers.errors.description_required',
                default => 'admin.errors.changed',
            }]);
        }
    }

    /** Short hash of the offer as the page shows it (fields, status, dates). */
    private static function version(Offer $o): string
    {
        return substr(sha1((string) json_encode([
            $o->only(['organisation', 'source_url', 'role', 'type', 'position', 'country', 'city', 'level', 'league', 'age_min', 'age_max',
                'requirement', 'description', 'free_trial_declared', 'is_womens', 'status']),
            $o->deadline?->toDateString(),
            $o->updated_at?->getTimestamp(),
        ])), 0, 16);
    }

    /**
     * What the list (and the form) shows of a web offer: its fields as saved, its state on the board (draft, open, expired:
     * published but past its deadline, closed: taken off the board, hidden: after a report (Reports tab), removed), the
     * team's last decision with its reason, the open reports, and the board link while guests see it.
     *
     * @param  Collection<int, AdminDecision>  $decisions  the latest decision per offer
     * @return array<string, mixed>
     */
    private static function item(Offer $o, Collection $decisions): array
    {
        $decision = $decisions->get($o->id);

        return [
            'id' => $o->id,
            'version' => self::version($o),
            'status' => $o->status,
            'state' => match ($o->status) {
                'published' => $o->isOpen() ? 'open' : 'expired',
                default => $o->status,
            },
            'organisation' => (string) $o->organisation,
            'source_url' => (string) $o->source_url,
            'host' => $o->sourceHost(),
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
            'is_example' => (bool) $o->is_example,
            'published_at' => $o->published_at?->toIso8601String(),
            'updated_at' => $o->updated_at?->toIso8601String(),
            'author' => $o->creator instanceof User ? (TypedText::clean($o->creator->name) ?: null) : null,
            // Why it can't go on the board now (Publish refused), for a draft or an offer taken off the board.
            'publish_block' => in_array($o->status, ['draft', 'closed'], true)
                ? $o->webPublishBlockReason()
                : null,
            'decision' => $decision ? [
                'decision' => $decision->decision,
                'reason' => $decision->reason,
                'at' => $decision->created_at?->toIso8601String(),
            ] : null,
            'open_reports' => (int) $o->open_reports,
            'link' => $o->isPubliclyVisible(null) ? route('opportunities', ['offer' => $o->id]) : null,
        ];
    }
}
