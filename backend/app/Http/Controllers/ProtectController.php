<?php

namespace App\Http\Controllers;

use App\Models\CommunityPost;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Guardian;
use App\Models\Offer;
use App\Models\Report;
use App\Models\Scholarship;
use App\Models\TrialDay;
use App\Models\User;
use App\Services\OfferBoard;
use App\Services\TextSearch;
use App\Services\TypedText;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * My space › Contactfoot Protect (myspace_contactfootproject.png): four safety rules, "Report a problem" (free-text
 * report into the admin report queue: Report model, subject = who it is about), "Check an agent's licence"
 * (looks for agent accounts on Contactfoot; Contactfoot does not check agents' licences yet, so it never says
 * "verified": always check FIFA's directory), "My reports" (the user's own reports with their status), the
 * rule-based message/offer checker (in the browser, packages/shared/src/offerChecker.ts, not AI) and where to get
 * help. Public page: guests read it and use the checkers; reporting needs an account.
 */
class ProtectController extends Controller
{
    /** Report types offered on the form (prototype RTYPES), from packages/shared/src/codes/report_types.json. */
    public const REPORT_TYPES = ['asks_for_money', 'fake_club', 'fake_profile', 'inappropriate_content', 'minor_safety', 'other'];

    public const MAX_SUBJECT = 200;

    public const MAX_DESCRIPTION = 1000;

    /** Shortest name looked up in the agent check, and most names returned. */
    public const AGENT_QUERY_MIN = 3;

    public const AGENT_RESULTS = 5;

    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        // "Report" on Network › Licensed agents / Coaches: protect?report=<name>&type=<type> fills the report form (a
        // hand-made ?report[]= is ignored, B64; an unknown type falls back to the page's default for a name).
        $report = $request->query('report');
        $prefill = is_string($report) ? mb_substr(trim($report), 0, self::MAX_SUBJECT) : '';
        $type = $request->query('type');
        $prefillType = is_string($type) && in_array($type, self::REPORT_TYPES, true) ? $type : null;

        return Inertia::render('protect/index', [
            'stats' => OfferBoard::heroStats(),
            'prefill' => $prefill === '' ? null : $prefill,
            'prefillType' => $prefill === '' ? null : $prefillType,
            'signedIn' => $user !== null,
            'reportTypes' => self::REPORT_TYPES,
            'myReports' => $user ? $this->myReports($user) : [],
            'options' => [
                'maxSubject' => self::MAX_SUBJECT,
                'maxDescription' => self::MAX_DESCRIPTION,
                'agentQueryMin' => self::AGENT_QUERY_MIN,
            ],
        ]);
    }

    /** "Report a problem": one report into the admin queue. Same person, type and subject still open: not sent twice. */
    public function report(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_if($user->isSuspended(), 403);

        $data = $request->validate([
            'type' => ['required', 'string', Rule::in(self::REPORT_TYPES)],
            'subject' => ['required', 'string', 'max:'.self::MAX_SUBJECT],
            'description' => ['required', 'string', 'max:'.self::MAX_DESCRIPTION],
            'anonymous' => ['sometimes', 'boolean'],
        ], [
            'type.*' => 'protect.errors.type',
            'subject.*' => 'protect.errors.subject',
            'description.*' => 'protect.errors.description',
            'anonymous.*' => 'protect.errors.type',
        ]);
        // B243: one line, saved without direction controls or invisible characters; nothing visible left is no subject.
        $subject = TypedText::clean($data['subject']);
        if ($subject === '') {
            throw ValidationException::withMessages(['subject' => 'protect.errors.subject']);
        }
        // Saved cleaned by the Report model (part 2b); a description with nothing visible left is no description.
        $description = Report::cleanDescription($data['description']);
        if ($description === null) {
            throw ValidationException::withMessages(['description' => 'protect.errors.description']);
        }

        $already = Report::where('reporter_id', $user->id)->whereNull('reportable_type')
            ->where('type', $data['type'])->where('subject', $subject)
            ->whereIn('status', ['open', 'reviewing'])->exists();
        if (! $already) {
            Report::create([
                'reporter_id' => $user->id,
                'is_anonymous' => (bool) ($data['anonymous'] ?? false),
                'type' => $data['type'],
                'subject' => $subject,
                'description' => $description,
            ]);
        }

        return to_route('protect');
    }

    /**
     * "Check an agent's licence": agent accounts on Contactfoot whose name contains the text (not suspended), each
     * with the same licence badge as Network › Licensed agents (B70): licence_checked only when an admin marked the
     * licence (AgentProfile::markLicenceChecked), licence_declared when the agent has a profile with a licence. Never
     * "verified": the page also links to FIFA's directory.
     */
    public function agents(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('name', ''));
        if (mb_strlen($q) < self::AGENT_QUERY_MIN || mb_strlen($q) > 100) {
            return response()->json(['error' => 'protect.errors.agent_name'], 422);
        }
        // Case aside in every script ("Иван", "Élodie" typed as written, B152); wildcards typed as text.
        $base = User::where('role', 'agent')->where('status', '!=', 'suspended')->orderBy('name')->orderBy('id');
        $ids = TextSearch::keys(clone $base, ['name'], $q, self::AGENT_RESULTS);

        $agents = $base->whereKey($ids)
            ->with('agentProfile:id,user_id,licence_checked_at,licence_not_confirmed_at')
            ->get(['id', 'name'])
            ->map(fn (User $u) => [
                'name' => $u->name,
                'licence_checked' => $u->agentProfile?->licence_checked_at !== null,
                // The Contactfoot team could not confirm the licence (Administration page).
                'licence_not_confirmed' => $u->agentProfile?->licence_not_confirmed_at !== null,
                'licence_declared' => $u->agentProfile !== null,
            ]);

        return response()->json(['agents' => $agents->values()]);
    }

    /**
     * The user's own reports, newest first: what it is about, its type and status (open/reviewing/resolved/dismissed;
     * the page shows received, in progress or closed). Never another person's reports.
     *
     * What each report is about (decisions.md 2026-12-29): its kind and the names the reporter saw when reporting it, never
     * more: Protect's own subject; an offer (club, position); a trial day (title, club, date); a scholarship (university,
     * the posting club or none for Contactfoot's own rows); a conversation (the other side as the reporter's inbox names it);
     * a Community post (its author; none when erased); a parent or guardian link (the other person). Never the team's note,
     * who handled it or what the team did to the item; an item that no longer exists is "gone".
     *
     * @return list<array<string, mixed>>
     */
    private function myReports(User $user): array
    {
        return $user->reportsMade()
            ->with(['reportable' => fn (MorphTo $m) => $m->morphWith([
                Offer::class => ['club'],
                TrialDay::class => ['club'],
                Scholarship::class => ['club'],
                Conversation::class => ['club', 'participants.user'],
                CommunityPost::class => ['user'],
                Guardian::class => ['guardian', 'minor'],
            ])])
            ->latest('id')->limit(20)->get()
            ->map(function (Report $r) use ($user) {
                $target = $r->reportable;
                $about = match (true) {
                    $r->subject !== null => ['kind' => 'text', 'text' => self::name($r->subject)],
                    $target instanceof Offer => ['kind' => 'offer', 'text' => self::name($target->club?->name), 'position' => $target->position],
                    $target instanceof TrialDay => [
                        'kind' => 'trial_day', 'text' => self::name($target->title), 'club' => self::name($target->club?->name),
                        'date' => $target->event_date?->toDateString(),
                    ],
                    $target instanceof Scholarship => ['kind' => 'scholarship', 'text' => self::name($target->institution), 'club' => self::name($target->club?->name)],
                    $target instanceof Conversation => ['kind' => 'conversation', 'text' => self::conversationName($target, $user)],
                    $target instanceof CommunityPost => ['kind' => 'community_post', 'text' => self::name($target->user?->name)],
                    $target instanceof Guardian => [
                        'kind' => 'guardian_link',
                        'text' => self::name(($target->minor_user_id === $user->id ? $target->guardian : $target->minor)?->name),
                    ],
                    // A link that ended since (deleted with Guardian::end): its kind, no name.
                    $r->reportable_type === (new Guardian)->getMorphClass() => ['kind' => 'guardian_link', 'text' => null],
                    $r->reportable_type !== null => ['kind' => 'gone', 'text' => null],
                    default => ['kind' => 'other', 'text' => null],
                };

                return [
                    'id' => $r->id,
                    'type' => $r->type,
                    'status' => $r->status,
                    'about' => $about,
                    'created_at' => $r->created_at?->toIso8601String(),
                ];
            })->values()->all();
    }

    /** A typed name on one line without invisible or direction characters; null when nothing visible is left. */
    private static function name(?string $name): ?string
    {
        $clean = TypedText::clean($name);

        return $clean === '' ? null : $clean;
    }

    /**
     * The other side of a reported conversation as the reporter's inbox names it (MessagesController::header): the club
     * for the person and their parent or guardian, else the other person. Null when that account was erased.
     */
    private static function conversationName(Conversation $c, User $me): ?string
    {
        $mine = $c->participants->firstWhere('user_id', $me->id);
        if ($c->club && $mine?->role !== ConversationParticipant::CLUB) {
            return self::name($c->club->name);
        }
        $other = $c->participants->first(fn (ConversationParticipant $p) => $p->role === ConversationParticipant::PERSON && $p->user_id !== $me->id);

        return self::name($other?->user?->name);
    }
}
