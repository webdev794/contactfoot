<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\Club;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\PhotoBooking;
use App\Models\Report;
use App\Models\Scholarship;
use App\Models\TrialDayRegistration;
use App\Models\TrialInvitation;
use App\Models\User;
use App\Models\VirtualTrialSubmission;
use App\Services\Codes;
use App\Services\MessageFiles;
use App\Services\OfferBoard;
use App\Services\TypedText;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * My space › Messages (myspace_messages.png, coaches_message.png): the protected inbox. Conversations are
 * opened from an application, a virtual trial submission, or a "Contact" button (Network › Coaches, later
 * other directories): POST messages/contact/{user}. Safety rules live in App\Models\Conversation. Needs an
 * account (decisions Q13): guests see the page with a sign-in prompt. Errors are translation keys
 * (messages.errors.*; scripts/i18n/specs/46-messages.json).
 */
class MessagesController extends Controller
{
    private const MAX_CONVERSATIONS = 100;

    private const MAX_MESSAGES = 200;

    /** @var array<int, string|null> conversation id => date of the latest trial invitation sent in it */
    private array $invitationDates = [];

    /** @var array<int, array{service: string, date: string|null}> conversation id => latest photographer booking request in it */
    private array $bookings = [];

    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        $props = ['stats' => OfferBoard::heroStats(), 'mode' => $user ? 'member' : 'guest', 'conversations' => [], 'thread' => null];
        if (! $user) {
            return Inertia::render('messages/index', $props);
        }

        $rows = ConversationParticipant::where('user_id', $user->id)->current()
            ->with(['conversation' => fn ($q) => $q->with([
                'club',
                'participants.user',
                'context' => fn (MorphTo $m) => $m->morphWith([Application::class => ['offer'], VirtualTrialSubmission::class => ['trial'], TrialDayRegistration::class => ['trialDay']]),
            ])])
            ->get()
            ->filter(fn (ConversationParticipant $p) => $p->conversation !== null)
            ->sortByDesc(fn (ConversationParticipant $p) => ($p->conversation->last_message_at ?? $p->conversation->created_at)?->getTimestamp())
            ->take(self::MAX_CONVERSATIONS)
            ->values();

        $ids = $rows->pluck('conversation_id');
        $unread = $this->unreadByConversation($user, $ids);
        $last = Message::whereIn('id', Message::whereIn('conversation_id', $ids)->groupBy('conversation_id')->selectRaw('max(id)'))
            ->with('attachment:id,message_id,kind')->get()->keyBy('conversation_id');
        $wardIds = $user->countingWards()->pluck('users.id')->all();
        // Network › For clubs: the latest trial invitation sent in each conversation (one conversation per club and player).
        $this->invitationDates = TrialInvitation::whereIn('conversation_id', $ids)->orderBy('id')->get(['conversation_id', 'trial_date'])
            ->mapWithKeys(fn (TrialInvitation $i) => [$i->conversation_id => $i->trial_date?->toDateString()])->all();
        // Network › Photographers: the latest booking request sent in each conversation (same rule: sent last).
        $this->bookings = PhotoBooking::whereIn('conversation_id', $ids)->orderBy('id')->get(['conversation_id', 'service', 'match_date'])
            ->mapWithKeys(fn (PhotoBooking $b) => [$b->conversation_id => ['service' => $b->service, 'date' => $b->match_date?->toDateString()]])->all();

        $selected = $rows->firstWhere('conversation_id', (int) $request->query('c')) ?? $rows->first();
        if ($selected) {
            // Read on screen: its messages and bell notifications are read, and new ones don't ring (B51).
            $selected->conversation->markReadFor($user, true);
            $unread[$selected->conversation_id] = 0;
        }

        $props['conversations'] = $rows->map(fn (ConversationParticipant $p) => [
            ...$this->header($p->conversation, $p, $wardIds),
            'unread' => (int) ($unread[$p->conversation_id] ?? 0),
            'last' => isset($last[$p->conversation_id]) ? Str::limit((string) $last[$p->conversation_id]->body, 80) : null,
            // The latest message carried a photo or a PDF (decisions.md 2026-12-31): the list says so when it has no text.
            'last_file' => ($last[$p->conversation_id] ?? null)?->attachment?->kind,
            'last_at' => ($p->conversation->last_message_at ?? $p->conversation->created_at)?->toIso8601String(),
        ])->values();
        $props['thread'] = $selected ? $this->thread($selected->conversation, $selected, $user, $wardIds) : null;
        $props['options'] = ['maxLength' => Message::MAX_LENGTH, 'reportTypes' => Codes::list('report_types')];

        return Inertia::render('messages/index', $props);
    }

    /** Polled by the bell (every ~30 s and when the tab comes back): unread conversations and notifications. */
    public function unread(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'messages' => Conversation::unreadCountFor($user),
            'notifications' => $user->unreadNotifications()->count(),
        ]);
    }

    /** "Contact" button (Network › Coaches and other directories): opens or reuses the conversation with $user. */
    public function contact(Request $request, User $user): RedirectResponse
    {
        $me = $request->user();
        $body = $this->validatedBody($request, false);
        $myClub = $me->isClub() ? $me->clubs()->where('verification_status', 'verified')->first() ?? $me->clubs()->first() : null;
        $theirClub = $user->isClub() ? $user->clubs()->first() : null;

        if ($myClub) {
            // Club staff write for their club.
            if ($reason = Conversation::clubBlockReason($myClub, $user, $me)) {
                return $this->refuse($reason);
            }
            $conversation = Conversation::openWithClub($myClub, $user, $me);
        } elseif ($theirClub) {
            // Writing to a club account reaches the whole club.
            if ($reason = Conversation::clubBlockReason($theirClub, $me, $me)) {
                return $this->refuse($reason);
            }
            $conversation = Conversation::openWithClub($theirClub, $me, $me);
        } else {
            if ($reason = Conversation::directBlockReason($me, $user)) {
                return $this->refuse($reason);
            }
            $conversation = Conversation::openDirect($me, $user);
        }

        return $this->opened($conversation, $me, $body);
    }

    /** From an application: the applicant writes to the club, or a member of the club to the applicant. */
    public function application(Request $request, Application $application): RedirectResponse
    {
        $me = $request->user();
        $club = $application->offer?->club;
        // Neither the applicant nor the club: 404, so application ids are not revealed.
        abort_unless($club && ($application->user_id === $me->id || $me->isMemberOf($club)), 404);
        $body = $this->validatedBody($request, false);
        $person = $application->user;
        if ($reason = self::applicationBlockReason($application, $me)) {
            return $this->refuse($reason);
        }

        return $this->opened(Conversation::openWithClub($club, $person, $me, $application), $me, $body);
    }

    /**
     * Why $me may not open (or start) the conversation about $application now, null when allowed (contextBlockReason).
     * Also used by My posted offers to explain, per applicant, why "Message" is not offered.
     */
    public static function applicationBlockReason(Application $application, User $me): ?string
    {
        return self::contextBlockReason($application->offer?->club, $application->user, $me, $application);
    }

    /**
     * Why $me may not open (or start) the conversation between $club and $person about $context (an application, a
     * sent virtual trial or a trial day registration), null when allowed: the Messages rules (Conversation::clubBlockReason:
     * suspended, unavailable, B50 minors), then for the club side a verified club (the pages show applicants, sent
     * trials and registrations only while verified, 2026-12-29) and B117 (offer / trial day held for a money report).
     * The player side keeps only the Messages rules.
     */
    public static function contextBlockReason(?Club $club, ?User $person, User $me, Model $context): ?string
    {
        if (! $club || ! $person) {
            return 'unavailable';
        }
        if ($reason = Conversation::clubBlockReason($club, $person, $me)) {
            return $reason;
        }
        if ($me->is($person)) {
            return null;
        }

        return ! $club->isVerified() ? 'club_not_verified' : (Conversation::contextHeldForMoney($context) ? 'under_review' : null);
    }

    /** From a sent virtual trial: the player writes to the club, or a member of the club to the player. */
    public function trial(Request $request, VirtualTrialSubmission $submission): RedirectResponse
    {
        $me = $request->user();
        $club = $submission->trial?->club;
        abort_unless($club && $submission->status !== 'draft' && ($submission->user_id === $me->id || $me->isMemberOf($club)), 404);
        $body = $this->validatedBody($request, false);
        $person = $submission->user;
        if ($reason = self::contextBlockReason($club, $person, $me, $submission)) {
            return $this->refuse($reason);
        }

        return $this->opened(Conversation::openWithClub($club, $person, $me, $submission), $me, $body);
    }

    /** Football › Trial days: the club and a registered player (contextBlockReason). */
    public function trialDay(Request $request, TrialDayRegistration $registration): RedirectResponse
    {
        $me = $request->user();
        $club = $registration->trialDay?->club;
        // Neither the player nor the club (or a registration withdrawn before the club could see it): 404.
        abort_unless($club && ($registration->user_id === $me->id || ($me->isMemberOf($club) && $registration->status === 'registered')), 404);
        $body = $this->validatedBody($request, false);
        $person = $registration->user;
        if ($reason = self::contextBlockReason($club, $person, $me, $registration)) {
            return $this->refuse($reason);
        }

        return $this->opened(Conversation::openWithClub($club, $person, $me, $registration), $me, $body);
    }

    /**
     * My space › Scholarships "Message the club" (decisions.md 2026-12-29): a player or coach opens (or reopens) THE
     * conversation with the club that posted the scholarship, about it (one per person and scholarship). The club answers
     * from Messages; it never starts one from here. Scholarships Contactfoot lists itself have no club: 404.
     */
    public function scholarship(Request $request, Scholarship $scholarship): RedirectResponse
    {
        $me = $request->user();
        $club = $scholarship->club;
        abort_unless($club !== null, 404);
        $body = $this->validatedBody($request, false);
        if ($reason = self::scholarshipBlockReason($scholarship, $me)) {
            return $this->refuse($reason);
        }

        return $this->opened(Conversation::openWithClub($club, $me, $me, $scholarship), $me, $body);
    }

    /**
     * Why $me may not open the conversation about $scholarship with its club now, null when allowed: a suspended account;
     * the club's own members (they answer from Messages) and roles other than players and coaches; a hidden scholarship
     * (under_review: Contactfoot checks a report) or one no longer listed (removed by the team, closed by the club,
     * deadline passed, club no longer verified: scholarship_unavailable); then the Messages rules for the person writing
     * to a club (Conversation::clubBlockReason: B50 minors need a date of birth and a parent or guardian link that
     * counts, who gets the read-only copy).
     */
    public static function scholarshipBlockReason(Scholarship $scholarship, User $me): ?string
    {
        $club = $scholarship->club;
        if (! $club) {
            return 'unavailable';
        }
        if ($me->isSuspended()) {
            return 'suspended';
        }
        if ($me->isMemberOf($club)) {
            return 'unavailable';
        }
        if (! $me->isPlayer() && ! $me->isCoach()) {
            return 'scholarship_players_only';
        }
        if ($scholarship->status === 'hidden') {
            return 'under_review';
        }
        if (! $scholarship->isOpen()) {
            return 'scholarship_unavailable';
        }

        return Conversation::clubBlockReason($club, $me, $me);
    }

    public function send(Request $request, Conversation $conversation): RedirectResponse
    {
        $me = $request->user();
        $this->participant($conversation, $me);
        $body = $this->validatedBody($request, true);
        if ($reason = $conversation->sendBlockReason($me)) {
            return $this->refuse($reason);
        }
        $conversation->send($me, $body);

        return to_route('messages', ['c' => $conversation->id]);
    }

    /** Any participant (guardians included) can block: nobody writes until they unblock. */
    public function block(Request $request, Conversation $conversation): RedirectResponse
    {
        $this->participant($conversation, $request->user())->forceFill(['blocked_at' => now()])->save();

        return to_route('messages', ['c' => $conversation->id]);
    }

    public function unblock(Request $request, Conversation $conversation): RedirectResponse
    {
        $this->participant($conversation, $request->user())->forceFill(['blocked_at' => null])->save();

        return to_route('messages', ['c' => $conversation->id]);
    }

    /** Report a conversation to the moderators (Report model, admin queue). One open report per reason is enough (Report::openOnce). */
    public function report(Request $request, Conversation $conversation): RedirectResponse
    {
        $me = $request->user();
        $this->participant($conversation, $me);
        $data = $request->validate([
            'type' => ['required', Codes::rule('report_types')],
            'description' => ['nullable', 'string', 'max:1000'],
        ], ['type.*' => 'messages.errors.report_type', 'description.*' => 'messages.errors.report_details']);

        Report::openOnce([
            'reporter_id' => $me->id,
            'reportable_type' => $conversation->getMorphClass(),
            'reportable_id' => $conversation->id,
            'type' => $data['type'],
        ], ['description' => $data['description'] ?? null]);

        return to_route('messages', ['c' => $conversation->id]);
    }

    // ---- Helpers ---------------------------------------------------------

    private function participant(Conversation $conversation, User $user): ConversationParticipant
    {
        $me = $conversation->participants()->where('user_id', $user->id)->current()->first();
        // Not part of it: 404, so conversation ids are not revealed.
        abort_unless($me !== null, 404);

        return $me;
    }

    private function validatedBody(Request $request, bool $required): ?string
    {
        $data = $request->validate(
            ['body' => [$required ? 'required' : 'nullable', 'string', 'max:'.Message::MAX_LENGTH]],
            ['body.required' => 'messages.errors.body_required', 'body.*' => 'messages.errors.body_invalid'],
        );
        // B154: no direction controls (the warnings read the text without them, so the page shows the same order).
        $body = trim(preg_replace("/[ \t]+/u", ' ', str_replace("\r\n", "\n", TypedText::withoutDirectionControls($data['body'] ?? null))));
        if ($required && $body === '') {
            throw ValidationException::withMessages(['body' => 'messages.errors.body_required']);
        }

        return $body === '' ? null : $body;
    }

    /** After opening: writes the optional first message, then shows the conversation. */
    private function opened(Conversation $conversation, User $me, ?string $body): RedirectResponse
    {
        if ($body !== null) {
            $conversation->load('participants.user', 'club');
            if ($reason = $conversation->sendBlockReason($me)) {
                return $this->refuse($reason);
            }
            $conversation->send($me, $body);
        }

        return to_route('messages', ['c' => $conversation->id]);
    }

    private function refuse(string $reason): RedirectResponse
    {
        return back()->withErrors(['message' => 'messages.errors.'.$reason]);
    }

    /** @return array<int, int> conversation id => unread messages from others */
    private function unreadByConversation(User $user, Collection $ids): array
    {
        if ($ids->isEmpty()) {
            return [];
        }

        return DB::table('messages')
            ->join('conversation_participants as cp', fn ($j) => $j->on('cp.conversation_id', '=', 'messages.conversation_id')->where('cp.user_id', $user->id))
            ->whereIn('messages.conversation_id', $ids)
            ->whereRaw('messages.id > coalesce(cp.last_read_message_id, 0)')
            ->where(fn ($w) => $w->whereNull('messages.user_id')->orWhere('messages.user_id', '!=', $user->id))
            ->groupBy('messages.conversation_id')
            ->selectRaw('messages.conversation_id as id, count(*) as n')
            ->pluck('n', 'id')->map(fn ($n) => (int) $n)->all();
    }

    /**
     * Who the viewer talks to: the club (for the person side and guardians), the person (for club staff), or the
     * other person. Guardians also get the ward's name. title null = the other side erased their account.
     *
     * @param  list<int>  $wardIds
     * @return array<string, mixed>
     */
    private function header(Conversation $c, ConversationParticipant $me, array $wardIds): array
    {
        $persons = $c->participants->where('role', ConversationParticipant::PERSON)->filter(fn ($p) => $p->user);
        $ward = $me->role === ConversationParticipant::GUARDIAN ? $persons->first(fn ($p) => in_array($p->user_id, $wardIds, true))?->user : null;
        $studio = null;

        if ($c->club && $me->role !== ConversationParticipant::CLUB) {
            $title = $c->club->name;
            $kind = $c->club->isAcademy() ? 'academy' : 'club';
            $country = $c->club->country;
        } else {
            $other = $persons->first(fn ($p) => $p->user_id !== $me->user_id && $p->user_id !== $ward?->id)?->user;
            $title = $other?->name;
            $kind = $other?->role;
            $country = $other ? ($other->playerProfile?->residence_country ?? $other->coachProfile?->residence_country ?? $other->photographerProfile?->country) : null;
            // B77: a photographer is found in the directory by their studio name. Shown next to the account name when
            // the profile is public (listed) or this conversation holds a booking request (the booker saw the name).
            $profile = $other?->isPhotographer() ? $other->photographerProfile : null;
            if ($profile && ($profile->listed || isset($this->bookings[$c->id])) && $profile->name !== $title) {
                $studio = $profile->name;
            }
        }

        $context = null;
        if ($c->context instanceof Application) {
            $context = ['type' => 'application', 'position' => $c->context->offer?->position, 'role' => $c->context->offer?->role];
        } elseif ($c->context instanceof VirtualTrialSubmission) {
            $context = ['type' => 'trial', 'title' => $c->context->trial?->title];
        } elseif ($c->context instanceof TrialDayRegistration) {
            $context = ['type' => 'trial_day', 'title' => $c->context->trialDay?->title, 'date' => $c->context->trialDay?->event_date?->toDateString()];
        } elseif ($c->context instanceof Scholarship) {
            // "Message the club" on /scholarships (decisions.md 2026-12-29): the university, as the list showed it.
            $context = ['type' => 'scholarship', 'title' => TypedText::clean($c->context->institution)];
        } elseif ($c->context instanceof TrialInvitation || ($c->context_type === null && array_key_exists($c->id, $this->invitationDates))) {
            // Network › For clubs "Invite to trial": the latest invitation's trial date, shown in the reader's language.
            $context = ['type' => 'invitation', 'date' => $this->invitationDates[$c->id] ?? $c->context?->trial_date?->toDateString()];
        } elseif ($c->context_type === null && isset($this->bookings[$c->id])) {
            // Network › Photographers "Book": the latest booking request's service and match date.
            $context = ['type' => 'booking', ...$this->bookings[$c->id]];
        }

        return [
            'id' => $c->id,
            'title' => $title,
            // Network › Photographers: the studio name of a photographer (B77), null otherwise.
            'studio' => $studio,
            'initials' => $title ? $this->initials($title) : '?',
            'kind' => $kind,
            'country' => $country,
            'context' => $context,
            'ward' => $ward?->name,
            'blocked' => $c->participants->contains(fn ($p) => $p->blocked_at !== null),
        ];
    }

    /**
     * @param  list<int>  $wardIds
     * @return array<string, mixed>
     */
    private function thread(Conversation $c, ConversationParticipant $me, User $user, array $wardIds): array
    {
        $byUser = $c->participants->keyBy('user_id');
        $isGuardian = $me->role === ConversationParticipant::GUARDIAN;
        $messages = $c->messages()->with('user', 'attachment')->orderByDesc('id')->limit(self::MAX_MESSAGES)->get()->reverse()->values();
        // Messages that carried a trial invitation (Network › For clubs) show its date.
        $invitations = TrialInvitation::where('conversation_id', $c->id)->whereIn('message_id', $messages->pluck('id'))
            ->get(['message_id', 'trial_date'])->mapWithKeys(fn (TrialInvitation $i) => [$i->message_id => $i->trial_date?->toDateString()]);
        // Messages that carried a photographer booking request show its service, match date and venue.
        $bookings = PhotoBooking::where('conversation_id', $c->id)->whereIn('message_id', $messages->pluck('id'))
            ->get(['message_id', 'service', 'match_date', 'venue'])
            ->mapWithKeys(fn (PhotoBooking $b) => [$b->message_id => ['service' => $b->service, 'date' => $b->match_date?->toDateString(), 'venue' => $b->venue]]);
        // Messages come from several people when the viewer is a guardian, the other side is a club with staff, or a
        // parent or guardian replied for the child (decisions.md 2026-12-30: marked for every reader).
        $showAuthors = $isGuardian || $c->participants->where('role', ConversationParticipant::CLUB)->count() > 1
            || $messages->contains('by_guardian', true);
        // The child of a guardian's message: the conversation's person (one per conversation with a club).
        $child = $c->participants->first(fn ($p) => $p->role === ConversationParticipant::PERSON)?->user;
        $block = $c->sendBlockReason($user);

        return [
            ...$this->header($c, $me, $wardIds),
            'role' => $me->role,
            'blocked_by_me' => $me->blocked_at !== null,
            // Why the viewer can't write now (messages.errors.*), null when they can.
            'block' => $block,
            // The attach button (decisions.md 2026-12-31 "Messages: attachments"): types and limits; no PDF with a player
            // under 18. Null while the viewer can't write.
            'attach' => $block === null ? MessageFiles::options($c, $user) : null,
            'show_authors' => $showAuthors,
            'messages' => $messages->map(function (Message $m) use ($user, $byUser, $isGuardian, $wardIds, $c, $me, $invitations, $bookings, $child) {
                $role = $m->user_id ? $byUser->get($m->user_id)?->role : null;
                $author = match (true) {
                    $m->user === null => null,
                    $role === ConversationParticipant::CLUB && $me->role !== ConversationParticipant::CLUB && $c->club => $c->club->name,
                    default => $m->user->name,
                };

                return [
                    'id' => $m->id,
                    // A guardian sees their child's messages on the "own" side.
                    'mine' => $m->user_id === $user->id || ($isGuardian && in_array($m->user_id, $wardIds, true)),
                    'author' => $author,
                    // Written by a parent or guardian for the child: the child's name ('' once the child erased the account).
                    'guardian_of' => $m->by_guardian ? ($child?->name ?? '') : null,
                    'body' => $m->body,
                    // Its photo or PDF (MessageFiles::shown: links through the checked route, never the stored place).
                    'file' => $m->attachment ? MessageFiles::shown($m->attachment, $user) : null,
                    'invitation_date' => $invitations[$m->id] ?? null,
                    'booking' => $bookings[$m->id] ?? null,
                    'at' => $m->created_at?->toIso8601String(),
                ];
            })->values(),
        ];
    }

    private function initials(string $name): string
    {
        $words = array_values(array_filter(preg_split('/[\s\-]+/u', $name) ?: [], fn ($w) => $w !== ''));

        return Str::upper(mb_substr($words[0] ?? $name, 0, 1).mb_substr($words[1] ?? '', 0, 1));
    }
}
