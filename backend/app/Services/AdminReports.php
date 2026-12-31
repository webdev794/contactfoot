<?php

namespace App\Services;

use App\Exceptions\OfferNotPublishable;
use App\Exceptions\ScholarshipRefused;
use App\Exceptions\TrialActionRefused;
use App\Exceptions\TrialDayRefused;
use App\Models\AdminDecision;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Club;
use App\Models\CommunityPost;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Guardian;
use App\Models\Message;
use App\Models\Offer;
use App\Models\Report;
use App\Models\Scholarship;
use App\Models\TrialDay;
use App\Models\TrialDayRegistration;
use App\Models\TrialInvitation;
use App\Models\User;
use App\Models\VirtualTrial;
use App\Models\VirtualTrialSubmission;
use App\Notifications\AdminDecisionNotice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Administration › Reports (part 2a, decisions.md 2026-12-24): one queue of what members reported, newest first. A
 * "case" is everything open about one thing: the open reports (Received or In progress) about an offer, a trial day, a
 * Community post, a conversation or a guardian link, or one report on its own (Contactfoot Protect's free-text reports,
 * which name someone without a target, and reports about anything else). Community posts hidden or flagged by the
 * checker without an open report wait in the queue too.
 *
 * The page shows a safe excerpt of what was reported (never more private data than the decision needs: no email, phone
 * or date of birth), who reported (never for an anonymous report), when, and the current state. Decisions (a reason is
 * typed for all but "In progress"): offers and trial days are put back (publishing rules checked again) or removed;
 * Community posts are shown again or removed; for conversations an account is warned or suspended (as on Accounts), or
 * nothing is done; any case can be marked handled or dismissed. Each decision goes through the model methods (audit_log),
 * closes the case's open reports (Report::resolve: resolved or dismissed, which the reporter sees on Protect as "Closed")
 * and is stored in admin_decisions (who, when, reason; club_id / user_id only when the reason is shown to that club's
 * staff or member in a bell). The page sends back the case's version (a hash of its open reports and the item's state):
 * if anything changed meanwhile, nothing is saved (admin.errors.changed). Undo takes back the latest decision on a case
 * while no new report came in: the reports open again and an item put back, removed or shown again goes back to how it
 * was before the decision (B240: a closed offer stays closed, a cancelled trial day cancelled, a post that was shown stays
 * shown). Guardian links on hold are decided on their own tab (AdminGuardians).
 *
 * Scholarships (decisions.md 2026-12-29) are decided as offers and trial days: put back (the listing rules again), removed,
 * handled or dismissed; the posting club's staff get the bells (none for the scholarships Contactfoot lists itself).
 * Virtual trials (decisions.md 2026-12-31) too, on their own filter: the club's trial is put back (the publishing rules
 * again), removed, handled or dismissed; the club's staff get the bells; trials players already sent stay with the club.
 *
 * Profiles ("Report this profile", decisions.md 2026-12-31, ProfileReports) on their own filter: a coach, agent,
 * photographer, sponsor or player profile. Cases with an "asks for money" or "a minor at risk" report come first. The
 * team hides the profile from the directories with a reason the member reads in a bell (HiddenByTeam), shows it again
 * (also from the list of profiles hidden by the team, hiddenProfiles()), or marks the reports handled or dismissed;
 * Undo as for the other kinds. Suspending the account stays on Administration › Accounts (the case links to it).
 */
final class AdminReports
{
    /** Kinds of case grouped by what was reported (route segment => model). */
    public const KINDS = [
        'offer' => Offer::class,
        'trial_day' => TrialDay::class,
        'post' => CommunityPost::class,
        'conversation' => Conversation::class,
        'guardian' => Guardian::class,
        'scholarship' => Scholarship::class,
        'virtual_trial' => VirtualTrial::class,
        ...ProfileReports::KINDS,
    ];

    /** Every case kind (route segment): the grouped ones and 'report' (one report on its own). */
    public const CASE_KINDS = [
        'report', 'offer', 'trial_day', 'virtual_trial', 'scholarship', ...self::PROFILE_KINDS, 'post', 'conversation', 'guardian',
    ];

    /** Reported profiles (ProfileReports::KINDS). */
    public const PROFILE_KINDS = ['coach_profile', 'agent_profile', 'photographer_profile', 'sponsor_profile', 'player_profile'];

    /** The page's filters => the case kinds they show (all: every case). */
    public const FILTERS = [
        'all' => self::CASE_KINDS,
        'protect' => ['report'],
        'offers' => ['offer', 'trial_day'],
        'virtual_trials' => ['virtual_trial'],
        'scholarships' => ['scholarship'],
        'profiles' => self::PROFILE_KINDS,
        'community' => ['post'],
        'conversations' => ['conversation'],
        'guardian' => ['guardian'],
    ];

    public const DECISIONS = ['in_progress', 'handled', 'dismissed', 'no_action', 'put_back', 'remove', 'restore', 'warn', 'suspend', 'hide'];

    /** Cases sent at most (the page says when there are more). */
    public const MAX_CASES = 100;

    /** Reports shown per case (newest first; the page gives the total). */
    public const MAX_REPORTS = 20;

    /** Messages of a reported conversation shown (the last ones sent before the latest report). */
    public const MAX_MESSAGES = 10;

    /** Latest decisions listed under the queue, each with Undo while possible. */
    public const MAX_DECIDED = 30;

    /** Characters of a reported text shown (offer description, post, message). */
    private const EXCERPT = 300;

    /** What each decision stores in admin_decisions (and names its audit row report_case.<stored>). */
    private const STORED = [
        'in_progress' => AdminDecision::IN_PROGRESS,
        'handled' => AdminDecision::HANDLED,
        'dismissed' => AdminDecision::DISMISSED,
        'no_action' => AdminDecision::NO_ACTION,
        'put_back' => AdminDecision::PUT_BACK,
        'remove' => AdminDecision::REMOVED,
        'restore' => AdminDecision::RESTORED,
        'warn' => AdminDecision::WARNED,
        'suspend' => AdminDecision::SUSPENDED,
        'hide' => AdminDecision::HIDDEN,
    ];

    /** The status each decision gives the case's open reports (in progress: only those still "Received"). */
    private const REPORT_STATUS = [
        'in_progress' => 'reviewing',
        'handled' => 'resolved',
        'dismissed' => 'dismissed',
        'no_action' => 'dismissed',
        'put_back' => 'dismissed',
        'remove' => 'resolved',
        'restore' => 'dismissed',
        'warn' => 'resolved',
        'suspend' => 'resolved',
        'hide' => 'resolved',
    ];

    /** Decisions Undo takes back. A warning (the bell is sent) and a suspension (reactivate on Accounts) are not. */
    private const UNDOABLE = [
        AdminDecision::HANDLED, AdminDecision::DISMISSED, AdminDecision::NO_ACTION,
        AdminDecision::PUT_BACK, AdminDecision::REMOVED, AdminDecision::RESTORED, AdminDecision::HIDDEN,
    ];

    // ---- The queue -------------------------------------------------------------------------------------------------

    /**
     * The cases of one filter, newest first (the first MAX_CASES), with the number of cases per filter.
     *
     * @return array{cases: list<array<string, mixed>>, counts: array<string, int>, more: bool}
     */
    public static function queue(string $filter): array
    {
        $index = self::index();
        $kinds = self::FILTERS[$filter] ?? self::CASE_KINDS;
        $shown = $index->filter(fn (array $c) => in_array($c['kind'], $kinds, true))->values();

        $cases = $shown->take(self::MAX_CASES)
            ->map(fn (array $c) => self::find($c['kind'], $c['id']))->filter()
            ->map(fn (array $case) => self::payload($case))->values()->all();

        return ['cases' => $cases, 'counts' => self::counts($index), 'more' => $shown->count() > self::MAX_CASES];
    }

    /** Cases waiting now (the tab's badge). */
    public static function caseCount(): int
    {
        return self::index()->count();
    }

    /** @return array<string, int> cases per filter */
    private static function counts(Collection $index): array
    {
        return collect(self::FILTERS)->map(fn (array $kinds) => $index->whereIn('kind', $kinds)->count())->all();
    }

    /**
     * Every case (kind, id, time of its latest report or check), newest first: open reports grouped by what they are
     * about, reports on their own, and Community posts hidden or flagged without an open report. Profiles with an open
     * "asks for money" or "a minor at risk" report come first (urgent; decisions.md 2026-12-31).
     *
     * @return Collection<int, array{kind: string, id: int, at: int, urgent: bool}>
     */
    private static function index(): Collection
    {
        $morphs = self::morphs();
        $kindOf = array_flip($morphs);

        $grouped = Report::unhandled()->whereIn('reportable_type', array_values($morphs))
            ->selectRaw('reportable_type, reportable_id, max(created_at) as latest_at, max(case when type in (?, ?) then 1 else 0 end) as urgent', ProfileReports::URGENT_TYPES)
            ->groupBy('reportable_type', 'reportable_id')->toBase()->get()
            ->map(fn (object $row) => [
                'kind' => $kindOf[$row->reportable_type],
                'id' => (int) $row->reportable_id,
                'at' => Carbon::parse($row->latest_at)->getTimestamp(),
                'urgent' => (int) $row->urgent === 1 && in_array($kindOf[$row->reportable_type], self::PROFILE_KINDS, true),
            ]);

        $single = Report::unhandled()
            ->where(fn (Builder $q) => $q->whereNull('reportable_type')->orWhereNotIn('reportable_type', array_values($morphs)))
            ->toBase()->get(['id', 'created_at'])
            ->map(fn (object $row) => ['kind' => 'report', 'id' => (int) $row->id, 'at' => Carbon::parse($row->created_at)->getTimestamp(), 'urgent' => false]);

        $posts = self::postsToCheck()->toBase()->get(['id', 'flagged_at', 'updated_at'])
            ->map(fn (object $row) => ['kind' => 'post', 'id' => (int) $row->id, 'at' => Carbon::parse($row->flagged_at ?? $row->updated_at)->getTimestamp(), 'urgent' => false]);

        return $grouped->concat($single)->concat($posts)
            ->sort(fn (array $a, array $b) => [$b['urgent'], $b['at'], $b['kind'], $b['id']] <=> [$a['urgent'], $a['at'], $a['kind'], $a['id']])
            ->values();
    }

    /**
     * Profiles the team hid without an open report about them (their case was closed by the hide), newest hide first: the
     * Profiles filter lists them below the queue, each with "Show again". Not counted in the tab's badges.
     *
     * @return array{cases: list<array<string, mixed>>, more: bool}
     */
    public static function hiddenProfiles(): array
    {
        $morphs = self::morphs();
        $rows = collect();
        foreach (self::PROFILE_KINDS as $kind) {
            $open = Report::unhandled()->where('reportable_type', $morphs[$kind])->select('reportable_id');
            self::KINDS[$kind]::query()->whereNotNull('team_hidden_at')->whereNotIn('id', $open)->toBase()->get(['id', 'team_hidden_at'])
                ->each(fn (object $row) => $rows->push(['kind' => $kind, 'id' => (int) $row->id, 'at' => Carbon::parse($row->team_hidden_at)->getTimestamp()]));
        }
        $rows = $rows->sort(fn (array $a, array $b) => [$b['at'], $b['kind'], $b['id']] <=> [$a['at'], $a['kind'], $a['id']])->values();

        return [
            'cases' => $rows->take(self::MAX_CASES)->map(fn (array $c) => self::find($c['kind'], $c['id']))->filter()
                ->map(fn (array $case) => self::payload($case))->values()->all(),
            'more' => $rows->count() > self::MAX_CASES,
        ];
    }

    /**
     * Community posts waiting for a check without an open report: hidden (by the reports rule or a moderator), or
     * published with the checker's flag. Posts kept after their author erased the account are shown to nobody: left out.
     */
    private static function postsToCheck(): Builder
    {
        return CommunityPost::query()->whereNotNull('user_id')
            ->where(fn (Builder $q) => $q->where('status', 'hidden')->orWhere(fn (Builder $w) => $w->where('status', 'published')->whereNotNull('flagged_at')))
            ->whereDoesntHave('reports', fn (Builder $r) => $r->whereIn('status', Report::OPEN_STATUSES));
    }

    /** @return array<string, string> case kind => morph class stored in reports.reportable_type */
    private static function morphs(): array
    {
        return array_map(fn (string $class) => (new $class)->getMorphClass(), self::KINDS);
    }

    /** The case kind of a morph class (admin_decisions.subject_type), or null. */
    private static function kindOf(?string $morph): ?string
    {
        if ($morph === (new Report)->getMorphClass()) {
            return 'report';
        }

        return array_search($morph, self::morphs(), true) ?: null;
    }

    /**
     * A case as it is now: what was reported (null for a 'report' case, or once it no longer exists) and its open
     * reports, newest first. Null when nothing is left to decide. $lock: the item (or the report) stays locked until the
     * transaction ends (decide).
     *
     * @return array{kind: string, id: int, target: Model|null, reports: Collection<int, Report>}|null
     */
    private static function find(string $kind, int $id, bool $lock = false): ?array
    {
        if ($kind === 'report') {
            $report = Report::query()->when($lock, fn (Builder $q) => $q->lockForUpdate())->with('reporter')->find($id);
            // Reports about an offer, a post... are decided with the other reports about it.
            if ($report === null || ! in_array($report->status, Report::OPEN_STATUSES, true) || in_array($report->reportable_type, self::morphs(), true)) {
                return null;
            }

            return ['kind' => $kind, 'id' => $id, 'target' => null, 'reports' => collect([$report])];
        }
        $class = self::KINDS[$kind];
        $target = $class::query()->when($lock, fn (Builder $q) => $q->lockForUpdate())->find($id);
        $reports = Report::unhandled()->where('reportable_type', self::morphs()[$kind])->where('reportable_id', $id)
            ->with('reporter')->orderByDesc('created_at')->orderByDesc('id')->get();
        // Without an open report: a post waiting for a check, or a profile the team hid (to show it again).
        if ($reports->isEmpty() && ! ($target instanceof CommunityPost && self::postsToCheck()->whereKey($id)->exists())
            && ! (ProfileReports::isProfile($target) && $target->isHiddenByTeam())) {
            return null;
        }

        return ['kind' => $kind, 'id' => $id, 'target' => $target, 'reports' => $reports];
    }

    /**
     * new (a report not taken in hand yet) | in_progress | to_check (a post hidden or flagged, without a report) | hidden (a
     * profile the team hid, without an open report).
     */
    private static function state(array $case): string
    {
        return match (true) {
            $case['reports']->isEmpty() => ProfileReports::isProfile($case['target']) ? 'hidden' : 'to_check',
            $case['reports']->contains(fn (Report $r) => $r->status === 'open') => 'new',
            default => 'in_progress',
        };
    }

    /** Short hash of what the page shows about the case (its open reports, the item's state). */
    private static function version(array $case): string
    {
        $t = $case['target'];
        $seen = [
            $case['reports']->map(fn (Report $r) => $r->id.':'.$r->status)->sort()->values()->all(),
            match (true) {
                $t instanceof Offer, $t instanceof TrialDay, $t instanceof VirtualTrial => [$t->status, $t->updated_at?->getTimestamp()],
                $t instanceof CommunityPost => [$t->status, $t->updated_at?->getTimestamp(), $t->flagged_at?->getTimestamp()],
                $t instanceof Scholarship => [$t->status, $t->updated_at?->getTimestamp(), $t->closed_at?->getTimestamp()],
                $t instanceof Guardian => [$t->on_hold_at?->getTimestamp()],
                ProfileReports::isProfile($t) => [$t->team_hidden_at?->getTimestamp(), $t->team_hidden_reason],
                default => [$t !== null],
            },
        ];

        return substr(sha1((string) json_encode($seen)), 0, 16);
    }

    /**
     * The decisions possible on the case now. Hidden offers, trial days and posts are put back (shown again) or removed,
     * never only "dismissed" (they would stay hidden with nobody to decide); links on hold go to the Guardian links tab.
     * A profile is hidden by the team or not: hide, handled, dismissed; hidden: show again (handled keeps it hidden).
     *
     * @return list<string>
     */
    private static function actions(array $case): array
    {
        $t = $case['target'];
        $start = $case['reports']->contains(fn (Report $r) => $r->status === 'open') ? ['in_progress'] : [];

        return [...$start, ...match (true) {
            $t instanceof Offer, $t instanceof TrialDay, $t instanceof Scholarship, $t instanceof VirtualTrial => match ($t->status) {
                'hidden' => ['put_back', 'remove'],
                'removed' => ['put_back', 'handled', 'dismissed'],
                default => ['remove', 'handled', 'dismissed'],
            },
            $t instanceof CommunityPost => in_array($t->status, ['published', 'hidden'], true) ? ['restore', 'remove'] : ['handled', 'dismissed'],
            $t instanceof Conversation => ['warn', 'suspend', 'no_action', 'handled'],
            $t instanceof Guardian && $t->isOnHold() => [],
            // A profile: hidden from the directories or not; hidden, it is shown again (or kept hidden: handled).
            ProfileReports::isProfile($t) => match (true) {
                ! $t->isHiddenByTeam() => ['hide', 'handled', 'dismissed'],
                $case['reports']->isEmpty() => ['restore'],
                default => ['restore', 'handled'],
            },
            default => ['handled', 'dismissed'],
        }];
    }

    // ---- What the page shows ---------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private static function payload(array $case): array
    {
        $reports = $case['reports'];
        $t = $case['target'];
        $last = self::decisions($case['kind'], $case['id'])->with('decider:id,name')->first();
        // A post waiting without a report: since the checker flagged it, or since it was hidden; a profile the team hid: since
        // then.
        $at = $reports->first()?->created_at ?? match (true) {
            $t instanceof CommunityPost => $t->flagged_at ?? $t->updated_at,
            ProfileReports::isProfile($t) => $t->team_hidden_at,
            default => null,
        };

        return [
            'key' => $case['kind'].'-'.$case['id'],
            'kind' => $case['kind'],
            'id' => $case['id'],
            'state' => self::state($case),
            // A profile reported for asking money or a minor at risk: at the top of the queue, with its tag.
            'urgent' => ProfileReports::isProfile($t) && $reports->contains(fn (Report $r) => in_array($r->type, ProfileReports::URGENT_TYPES, true)),
            'version' => self::version($case),
            'latest_at' => $at?->toIso8601String(),
            'about' => self::about($case),
            'reports' => $reports->take(self::MAX_REPORTS)->map(fn (Report $r) => self::reportInfo($r))->values()->all(),
            'reports_total' => $reports->count(),
            'actions' => self::actions($case),
            'accounts' => $t instanceof Conversation ? self::accounts($t, $reports) : [],
            'last' => $last ? self::decisionInfo($last) : null,
        ];
    }

    /** One report as the team sees it: the reporter only when not anonymous (null name: the account was erased). */
    public static function reportInfo(Report $r): array
    {
        $reporter = $r->visibleReporter();

        return [
            'id' => $r->id,
            'type' => $r->type,
            'status' => $r->status,
            'at' => $r->created_at?->toIso8601String(),
            'anonymous' => $r->is_anonymous,
            'by' => $r->is_anonymous ? null : ['name' => TypedText::clean($reporter?->name) ?: null, 'role' => $reporter?->role],
            'subject' => $r->subject !== null ? (TypedText::clean($r->subject) ?: null) : null,
            'details' => TypedText::clean($r->description) ?: null,
        ];
    }

    /**
     * What was reported, as little as the decision needs: no email, phone or date of birth. Texts are cut to EXCERPT
     * characters (a conversation: its last MAX_MESSAGES messages before the latest report).
     *
     * @return array<string, mixed>
     */
    private static function about(array $case): array
    {
        $t = $case['target'];
        if ($case['kind'] === 'report') {
            return ['target' => $case['reports']->first()->reportable_type === null ? 'text' : 'other'];
        }
        if ($t === null) {
            return ['gone' => true];
        }

        return match (true) {
            $t instanceof Offer => [
                // A "Found on the web" offer (decisions.md 2026-12-31): no club to tell; its organisation and the site instead.
                'club' => $t->isWebOffer() ? null : self::name($t->club?->name),
                'web' => $t->isWebOffer() ? ['organisation' => self::name($t->organisation), 'host' => $t->sourceHost()] : null,
                'what' => self::offerWhat($t),
                'country' => $t->country,
                'city' => self::name($t->city),
                'deadline' => $t->deadline?->toDateString(),
                'status' => $t->status,
                'text' => self::excerpt($t->description),
                // On the board as guests see it (a web offer too).
                'link' => $t->isPubliclyVisible(null) ? route('opportunities', ['offer' => $t->id]) : null,
            ],
            $t instanceof TrialDay => [
                'club' => self::name($t->club?->name),
                'title' => self::name($t->title),
                'country' => $t->country,
                'city' => self::name($t->city),
                'date' => $t->event_date?->toDateString(),
                'status' => $t->status,
                'text' => self::excerpt($t->description),
                'link' => $t->isPubliclyVisible() ? route('trial_days', ['event' => $t->id]) : null,
            ],
            // A virtual trial has no free text but its title: the drills asked and how many players sent it (no names).
            $t instanceof VirtualTrial => [
                'club' => self::name($t->club?->name),
                'title' => self::name($t->title),
                'country' => $t->country,
                'position' => $t->position,
                'age_min' => $t->age_min,
                'age_max' => $t->age_max,
                'drills' => array_values((array) $t->drills),
                'deadline' => $t->deadline?->toDateString(),
                'status' => $t->status,
                'sent' => $t->submissions()->where('status', '!=', 'draft')->count(),
                'link' => $t->isOpen() ? route('virtual_trials', ['trial' => $t->id]) : null,
            ],
            $t instanceof Scholarship => [
                // null: a scholarship Contactfoot lists itself (no club to tell).
                'club' => $t->club_id ? self::name($t->club?->name) : null,
                'title' => self::name($t->institution),
                'country' => $t->country,
                'level' => $t->level,
                'funding' => $t->funding,
                'deadline' => $t->deadline?->toDateString(),
                'status' => $t->status,
                'closed' => $t->closed_at !== null,
                'text' => self::excerpt($t->description),
                'how' => self::excerpt($t->how_to_apply),
                'link' => $t->isOpen() ? route('scholarships') : null,
            ],
            $t instanceof CommunityPost => [
                'author' => self::name($t->user?->name),
                'author_role' => $t->user?->role,
                'club' => $t->club_id ? self::name(Club::whereKey($t->club_id)->value('name')) : null,
                'category' => $t->category,
                'status' => $t->status,
                'flagged' => $t->flagged_at !== null,
                'text' => self::excerpt($t->body),
            ],
            $t instanceof Conversation => self::conversation($t, $case['reports']),
            $t instanceof Guardian => [
                'child' => self::name($t->minor?->name),
                'guardian' => self::name($t->guardian?->name),
                'on_hold' => $t->isOnHold(),
                'link' => route('admin.guardians'),
            ],
            ProfileReports::isProfile($t) => ProfileReports::about($t),
        };
    }

    /**
     * A reported conversation: the club side (if any), the people in it, what it is about, and its last messages sent
     * before the latest report (what the reporter saw), each cut to EXCERPT characters.
     *
     * @param  Collection<int, Report>  $reports
     * @return array<string, mixed>
     */
    private static function conversation(Conversation $c, Collection $reports): array
    {
        $sides = $c->participants()->pluck('role', 'user_id');
        $until = $reports->first()?->created_at ?? now();
        $messages = $c->messages()->where('created_at', '<=', $until)->with('user:id,name', 'attachment')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::MAX_MESSAGES)->get()->reverse();
        $people = User::whereKey($sides->filter(fn (string $role) => $role === ConversationParticipant::PERSON)->keys())
            ->orderBy('name')->pluck('name')->map(fn (?string $n) => self::name($n))->filter()->values()->all();

        return [
            'club' => $c->club_id ? self::name(Club::whereKey($c->club_id)->value('name')) : null,
            'people' => $people,
            'context' => match ($c->context_type) {
                (new Application)->getMorphClass() => 'application',
                (new VirtualTrialSubmission)->getMorphClass() => 'virtual_trial',
                (new TrialDayRegistration)->getMorphClass() => 'trial_day',
                (new TrialInvitation)->getMorphClass() => 'trial_invitation',
                (new Scholarship)->getMorphClass() => 'scholarship',
                default => null,
            },
            'messages' => $messages->map(fn (Message $m) => [
                'author' => self::name($m->user?->name),
                'side' => ($sides[$m->user_id] ?? null) === ConversationParticipant::CLUB ? 'club' : 'person',
                'at' => $m->created_at?->toIso8601String(),
                'text' => self::excerpt($m->body),
                // Its photo or PDF (decisions.md 2026-12-31 "Messages: attachments"): the report covers it; opened through
                // the same checked route as the members (a file sent before the report), each opening written to the audit log.
                'file' => $m->attachment ? MessageFiles::shownToTeam($m->attachment) : null,
            ])->values()->all(),
            'messages_total' => $c->messages()->count(),
        ];
    }

    /**
     * The accounts that wrote in a reported conversation (never an administrator): the ones a warning or a suspension
     * can be about. `reporter`: they reported it; `minor`: under 18 by their date of birth.
     *
     * @param  Collection<int, Report>  $reports
     * @return list<array<string, mixed>>
     */
    private static function accounts(Conversation $c, Collection $reports): array
    {
        $sides = $c->participants()->pluck('role', 'user_id');
        $writers = $c->messages()->whereNotNull('user_id')->distinct()->pluck('user_id');
        $reporters = $reports->pluck('reporter_id')->filter()->all();

        return User::whereKey($writers)->where('role', '!=', 'admin')->orderBy('name')->orderBy('id')->get()
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => self::name($u->name),
                'role' => $u->role,
                'status' => $u->status,
                'side' => ($sides[$u->id] ?? null) === ConversationParticipant::CLUB ? 'club' : 'person',
                'reporter' => in_array($u->id, $reporters, true),
                'minor' => $u->isMinor(),
            ])->values()->all();
    }

    /** The offer's position (or its type when it has none), as a translation key the page and the bell show. */
    private static function offerWhat(Offer $offer): ?string
    {
        return match (true) {
            filled($offer->position) => 'positions.'.$offer->position,
            filled($offer->type) => 'offer_types.'.$offer->type,
            default => null,
        };
    }

    /** The bell's params about a club's scholarship: the university's and the club's names (cleaned, one line). */
    private static function scholarshipParams(Scholarship $s, ?Club $club): array
    {
        return ['institution' => self::name($s->institution) ?? '', 'club' => self::name($club?->name) ?? ''];
    }

    private static function name(?string $text): ?string
    {
        return TypedText::clean($text) ?: null;
    }

    private static function excerpt(?string $text): ?string
    {
        $clean = TypedText::clean($text);
        if ($clean === '') {
            return null;
        }

        return mb_strlen($clean) > self::EXCERPT ? rtrim(mb_substr($clean, 0, self::EXCERPT - 1)).'…' : $clean;
    }

    /** @return array<string, mixed> */
    private static function decisionInfo(AdminDecision $d): array
    {
        return [
            'decision' => $d->decision,
            'on' => $d->created_at?->toIso8601String(),
            'by' => self::name($d->decider?->name),
            'reason' => $d->reason,
        ];
    }

    /** The case's decisions, newest first. @return Builder<AdminDecision> */
    private static function decisions(string $kind, int $id): Builder
    {
        $morph = $kind === 'report' ? (new Report)->getMorphClass() : self::morphs()[$kind];

        return AdminDecision::where('kind', AdminDecision::REPORT)->where('subject_type', $morph)->where('subject_id', $id)->orderByDesc('id');
    }

    // ---- Decisions -------------------------------------------------------------------------------------------------

    /**
     * The admin's decision on the case the page showed ($shownVersion). $reason: needed for all but in_progress (checked
     * by the controller); $accountId: the account warned or suspended (a conversation case). Refused with
     * admin.errors.changed (the case changed meanwhile), admin.errors.invalid (not possible on this case now), the
     * put-back errors (admin.reports.errors.*), or Accounts' errors for a suspension.
     */
    public static function decide(User $admin, string $kind, int $id, string $decision, ?string $reason, string $shownVersion, ?int $accountId = null): void
    {
        DB::transaction(function () use ($admin, $kind, $id, $decision, $reason, $shownVersion, $accountId) {
            // Read again, locked until the decision is saved (MySQL; SQLite takes the write lock at BEGIN, B106): a
            // second admin deciding at the same moment sees another version and gets "changed".
            $case = self::find($kind, $id, true);
            if ($case === null || self::version($case) !== $shownVersion) {
                throw ValidationException::withMessages(['decision' => 'admin.errors.changed']);
            }
            if (! in_array($decision, self::actions($case), true)) {
                throw ValidationException::withMessages(['decision' => 'admin.errors.invalid']);
            }
            $target = $case['target'];
            $from = $target?->getAttribute('status');
            $before = self::before($target);
            $money = $case['reports']->contains(fn (Report $r) => $r->type === 'asks_for_money');
            $club = null;     // the club whose staff read the reason (bell)
            $member = null;   // the member who reads the reason (bell)

            switch ($decision) {
                case 'put_back':
                    try {
                        $target->putBack($admin);
                    } catch (OfferNotPublishable|TrialDayRefused|ScholarshipRefused|TrialActionRefused $e) {
                        throw ValidationException::withMessages(['decision' => self::putBackError($e->reason)]);
                    }
                    $club = $target->club;
                    break;
                case 'remove':
                    if ($target instanceof CommunityPost) {
                        $target->remove($admin);
                        $member = $target->user;
                    } else {
                        // B119: removed for asking money, the club still can't write through it.
                        $target->remove($admin, $money ? 'asks_for_money' : 'reported');
                        $club = $target->club;
                    }
                    break;
                case 'restore':
                    if (ProfileReports::isProfile($target)) {
                        // A profile shown again in the directories: the member reads the reason.
                        $target->showByTeam($admin);
                        $member = $target->user;
                        break;
                    }
                    $target->approve($admin);
                    // Only the author of a hidden post knew about the check.
                    $member = $from === 'hidden' ? $target->user : null;
                    break;
                case 'hide':
                    // A profile hidden from the directories (never by a report alone): the member reads the reason.
                    $target->hideByTeam($admin, (string) $reason);
                    $member = $target->user;
                    break;
                case 'warn':
                case 'suspend':
                    $account = self::account($case, $accountId);
                    if ($decision === 'suspend') {
                        // As on Accounts: never an admin or one's own account; the member's bell has the reason.
                        AdminAccounts::decide($admin, $account, 'suspend', (string) $reason, 'active');
                    } else {
                        // A suspended account is not warned (the page offers Warn only to active ones; job 3 note).
                        if ($account->isSuspended()) {
                            throw ValidationException::withMessages(['decision' => 'admin.errors.changed']);
                        }
                        AuditLog::record($admin, 'user.warned', $account, ['conversation_id' => $target->getKey()]);
                        $member = $account;
                    }
                    break;
            }

            $closed = [];
            foreach ($case['reports'] as $report) {
                if ($decision === 'in_progress' && $report->status !== 'open') {
                    continue;
                }
                $report->resolve($admin, self::REPORT_STATUS[$decision], $decision === 'in_progress' ? null : $reason);
                $closed[] = $report->id;
            }

            $row = self::record($admin, $kind, $id, self::STORED[$decision], $club, $member, $reason);
            self::audit($admin, $kind, $id, 'report_case.'.self::STORED[$decision], array_filter([
                'decision_id' => $row->id, 'reports' => $closed, 'from' => $from, 'before' => $before, 'account_id' => $accountId,
            ], fn ($v) => $v !== null && $v !== []));

            self::notify($decision, $target, $club, $member, (string) $reason);
        });
    }

    /**
     * What Undo needs to bring the item back as it was before a decision, besides its status (B240): a post's review
     * columns (a post shown with the checker's flag is "To check" again); for an offer or trial day hidden or removed, the
     * reason it had (its latest hidden / removed audit row: club_not_verified keeps "hidden while the club is not verified").
     *
     * @return array<string, mixed>|null
     */
    private static function before(?Model $t): ?array
    {
        // A profile the team hid: since when and why (Undo of "Show again" hides it again as it was).
        if (ProfileReports::isProfile($t)) {
            return $t->isHiddenByTeam() ? ['hidden_at' => $t->team_hidden_at?->toIso8601String(), 'hidden_reason' => $t->team_hidden_reason] : null;
        }
        if ($t instanceof CommunityPost) {
            return [
                'status' => $t->status,
                'hidden_reason' => $t->hidden_reason,
                'flagged_at' => $t->flagged_at?->toIso8601String(),
                'reviewed_at' => $t->reviewed_at?->toIso8601String(),
                'reviewed_by' => $t->reviewed_by,
            ];
        }
        if (($t instanceof Offer || $t instanceof TrialDay || $t instanceof Scholarship || $t instanceof VirtualTrial) && in_array($t->status, ['hidden', 'removed'], true)) {
            $action = match (true) {
                $t instanceof Offer => 'offer.',
                $t instanceof TrialDay => 'trial_day.',
                $t instanceof VirtualTrial => 'virtual_trial.',
                default => 'scholarship.',
            }.$t->status;
            $reason = AuditLog::where('target_type', $t->getMorphClass())->where('target_id', $t->getKey())->where('action', $action)
                ->orderByDesc('created_at')->orderByDesc('id')->first(['meta'])?->meta['reason'] ?? null;

            return is_string($reason) ? ['reason' => $reason] : null;
        }

        return null;
    }

    /** The account a warning or suspension is about: one that wrote in the reported conversation (never an admin). */
    private static function account(array $case, ?int $accountId): User
    {
        $ids = array_column(self::accounts($case['target'], $case['reports']), 'id');
        $account = $accountId !== null && in_array($accountId, $ids, true) ? User::find($accountId) : null;
        if ($account === null) {
            throw ValidationException::withMessages(['decision' => 'admin.errors.invalid']);
        }

        return $account;
    }

    /** The bells of a decision: the club's staff (offers, trial days, virtual trials), the post's author, the member warned. */
    private static function notify(string $decision, ?Model $target, ?Club $club, ?User $member, string $reason): void
    {
        if ($club !== null && $target instanceof Offer) {
            $params = array_filter(['what' => self::offerWhat($target), 'club' => self::name($club->name), 'reason' => $reason]);
            $kind = $decision === 'put_back' ? 'offer_put_back' : 'offer_removed';
            $club->members()->get()->each->notify(new AdminDecisionNotice($kind, $params, 'club_offers'));
        }
        if ($club !== null && $target instanceof TrialDay) {
            $kind = $decision === 'put_back' ? 'trial_day_put_back' : 'trial_day_removed';
            $club->members()->get()->each->notify(new AdminDecisionNotice($kind, ['title' => self::name($target->title) ?? '', 'reason' => $reason], null, ['trial_day_id' => $target->id]));
        }
        if ($club !== null && $target instanceof VirtualTrial) {
            $kind = $decision === 'put_back' ? 'virtual_trial_put_back' : 'virtual_trial_removed';
            $club->members()->get()->each->notify(new AdminDecisionNotice($kind, ['title' => self::name($target->title) ?? '', 'reason' => $reason], null, ['trial_id' => $target->id]));
        }
        if ($club !== null && $target instanceof Scholarship) {
            // B274: a row the club closed stays closed when put back: its own text (not "back on the list").
            $kind = match (true) {
                $decision !== 'put_back' => 'scholarship_removed',
                $target->closed_at !== null => 'scholarship_put_back_closed',
                default => 'scholarship_put_back',
            };
            $club->members()->get()->each->notify(new AdminDecisionNotice($kind, [...self::scholarshipParams($target, $club), 'reason' => $reason], 'scholarships'));
        }
        if ($member !== null && $target instanceof CommunityPost) {
            $member->notify(new AdminDecisionNotice($decision === 'restore' ? 'post_restored' : 'post_removed', ['reason' => $reason], 'community'));
        }
        if ($member !== null && $target instanceof Conversation) {
            $member->notify(new AdminDecisionNotice('account_warned', ['reason' => $reason], null, ['conversation_id' => $target->getKey()]));
        }
        // A profile hidden or shown again: the member, with the reason (never who reported or decided).
        if ($member !== null && ProfileReports::isProfile($target)) {
            $kind = $decision === 'hide' ? 'profile_hidden' : 'profile_shown';
            $member->notify(new AdminDecisionNotice($kind, ['reason' => $reason], ProfileReports::bellPage($target)));
        }
    }

    /** A rule that refuses putting an offer or trial day back, as the page's error. */
    private static function putBackError(string $code): string
    {
        return match ($code) {
            'club_not_verified' => 'admin.reports.errors.club_not_verified',
            'free_trial_not_declared' => 'admin.reports.errors.not_free',
            'deadline_missing', 'deadline_passed', 'date_missing', 'date_passed' => 'admin.reports.errors.date_passed',
            'asks_for_money', 'guarantee', 'outside_contact' => 'admin.reports.errors.texts',
            'free_required' => 'admin.reports.errors.scholarship_not_free',
            'too_many_open' => 'admin.reports.errors.scholarship_limit',
            default => 'admin.errors.changed',
        };
    }

    /** admin_decisions row of the case (the item may no longer exist: its type and id are kept). */
    private static function record(User $admin, string $kind, int $id, string $decision, ?Club $club, ?User $member, ?string $reason): AdminDecision
    {
        return AdminDecision::create([
            'kind' => AdminDecision::REPORT,
            'decision' => $decision,
            'club_id' => $club?->id,
            'user_id' => $member?->id,
            'reason' => $reason !== null && $reason !== '' ? $reason : null,
            'decided_by' => $admin->id,
            'subject_type' => $kind === 'report' ? (new Report)->getMorphClass() : self::morphs()[$kind],
            'subject_id' => $id,
        ]);
    }

    /** audit_log row of the case, without the reason (as every admin action); meta: decision id, reports closed. */
    private static function audit(User $admin, string $kind, int $id, string $action, array $meta): void
    {
        AuditLog::create([
            'actor_id' => $admin->id,
            'action' => $action,
            'target_type' => $kind === 'report' ? (new Report)->getMorphClass() : self::morphs()[$kind],
            'target_id' => $id,
            'meta' => $meta ?: null,
        ]);
    }

    // ---- Latest decisions and Undo ---------------------------------------------------------------------------------

    /**
     * The latest decisions of the Reports tab (In progress left out), newest first, each with what it was about and
     * whether Undo is possible now.
     *
     * @return list<array<string, mixed>>
     */
    public static function decided(): array
    {
        return AdminDecision::where('kind', AdminDecision::REPORT)->where('decision', '!=', AdminDecision::IN_PROGRESS)
            ->with('decider:id,name')->orderByDesc('id')->limit(self::MAX_DECIDED)->get()
            ->map(function (AdminDecision $d) {
                $kind = self::kindOf($d->subject_type) ?? 'report';
                $target = $kind === 'report' ? Report::find($d->subject_id) : self::KINDS[$kind]::find($d->subject_id);

                return [
                    'id' => $d->id,
                    'kind' => $kind,
                    'label' => self::label($target),
                    ...self::decisionInfo($d),
                    'undo' => self::undoable($d, $kind, $target),
                ];
            })->values()->all();
    }

    /** A short reminder of what a decision was about (null once it no longer exists). @return array<string, mixed>|null */
    private static function label(?Model $t): ?array
    {
        return match (true) {
            $t instanceof Report => ['subject' => self::name($t->subject), 'type' => $t->type],
            $t instanceof Offer => ['club' => self::name($t->isWebOffer() ? $t->organisation : $t->club?->name), 'what' => self::offerWhat($t)],
            $t instanceof TrialDay, $t instanceof VirtualTrial => ['club' => self::name($t->club?->name), 'title' => self::name($t->title)],
            $t instanceof Scholarship => ['club' => $t->club_id ? self::name($t->club?->name) : null, 'title' => self::name($t->institution)],
            $t instanceof CommunityPost => ['author' => self::name($t->user?->name), 'text' => mb_strimwidth(TypedText::clean($t->body), 0, 80, '…')],
            $t instanceof Conversation => [
                'club' => $t->club_id ? self::name(Club::whereKey($t->club_id)->value('name')) : null,
                'people' => User::whereKey($t->participants()->where('role', ConversationParticipant::PERSON)->pluck('user_id'))
                    ->orderBy('name')->pluck('name')->map(fn (?string $n) => self::name($n))->filter()->values()->all(),
            ],
            $t instanceof Guardian => ['child' => self::name($t->minor?->name), 'guardian' => self::name($t->guardian?->name)],
            ProfileReports::isProfile($t) => ['name' => ProfileReports::publicName($t)],
            default => null,
        };
    }

    /**
     * Undo is possible on the latest decision of a case (not In progress, a warning or a suspension), while no new
     * report came in and the item is still as the decision left it (an offer put back still published...).
     */
    private static function undoable(AdminDecision $d, string $kind, ?Model $target): bool
    {
        if (! in_array($d->decision, self::UNDOABLE, true)) {
            return false;
        }
        if ((int) self::decisions($kind, (int) $d->subject_id)->value('id') !== $d->id) {
            return false;
        }
        $open = $kind === 'report'
            ? Report::whereKey($d->subject_id)->unhandled()->exists()
            : Report::unhandled()->where('reportable_type', $d->subject_type)->where('reportable_id', $d->subject_id)->exists();
        if ($open) {
            return false;
        }

        return match ($d->decision) {
            AdminDecision::PUT_BACK => ($target instanceof Offer || $target instanceof TrialDay || $target instanceof Scholarship || $target instanceof VirtualTrial) && $target->status === 'published',
            AdminDecision::REMOVED => ($target instanceof Offer || $target instanceof TrialDay || $target instanceof Scholarship || $target instanceof VirtualTrial || $target instanceof CommunityPost) && $target->status === 'removed',
            AdminDecision::RESTORED => ($target instanceof CommunityPost && $target->status === 'published')
                || (ProfileReports::isProfile($target) && ! $target->isHiddenByTeam()),
            AdminDecision::HIDDEN => ProfileReports::isProfile($target) && $target->isHiddenByTeam(),
            default => true,
        };
    }

    /**
     * Takes the decision back: the reports it closed open again (Received) and an item it put back, removed or showed
     * again goes back to how it was before the decision (B240, the decision's audit row keeps it: "from" and "before").
     * Offers and trial days: hidden or removed again with the reason they had ("asks for money" when a money report is
     * among the case's reports, B119), closed / cancelled again as the club left them, or back on the board through the
     * publishing rules (refused with the put-back errors when they no longer allow it); the club's staff get a bell. Posts:
     * hidden again (the author gets the usual "hidden" bell), or shown with their flag and review as before (no bell, but
     * a "shown again" bell after an Undo of a removal). Decisions saved before B240 without "from" / "before": hidden again.
     * Profiles (restoreProfile): shown again after an Undo of a hide, hidden again as before after an Undo of "Show again";
     * the member gets a bell. Refused with admin.errors.changed when Undo is no longer possible.
     */
    public static function undo(User $admin, int $decisionId): void
    {
        DB::transaction(function () use ($admin, $decisionId) {
            $d = AdminDecision::where('kind', AdminDecision::REPORT)->lockForUpdate()->find($decisionId);
            $kind = $d ? self::kindOf($d->subject_type) : null;
            $target = $kind !== null && $kind !== 'report' ? self::KINDS[$kind]::query()->lockForUpdate()->find($d->subject_id) : null;
            if ($d === null || $kind === null || ! self::undoable($d, $kind, $target)) {
                throw ValidationException::withMessages(['decision' => 'admin.errors.changed']);
            }
            $log = AuditLog::where('action', 'report_case.'.$d->decision)->where('meta->decision_id', $d->id)->latest('id')->first();
            $meta = is_array($log?->meta) ? $log->meta : [];
            $reports = Report::whereKey($meta['reports'] ?? [])->whereIn('status', ['resolved', 'dismissed'])->get();

            if (ProfileReports::isProfile($target) && in_array($d->decision, [AdminDecision::HIDDEN, AdminDecision::RESTORED], true)) {
                self::restoreProfile($admin, $target, $d->decision, $meta['before'] ?? null);
            } elseif (in_array($d->decision, [AdminDecision::PUT_BACK, AdminDecision::REMOVED, AdminDecision::RESTORED], true)) {
                if ($target instanceof CommunityPost) {
                    $target->restoreBy($admin, is_array($meta['before'] ?? null) ? $meta['before'] : ['status' => 'hidden']);
                    if ($d->decision === AdminDecision::REMOVED && $target->status === 'published') {
                        $target->user?->notify(new AdminDecisionNotice('post_undone', [], 'community'));
                    }
                } else {
                    self::restoreItem($admin, $target, (string) ($meta['from'] ?? 'hidden'), $meta['before']['reason'] ?? null, $reports);
                }
            }
            foreach ($reports as $report) {
                $report->reopen($admin);
            }

            $row = self::record($admin, $kind, (int) $d->subject_id, AdminDecision::UNDONE, null, null, null);
            self::audit($admin, $kind, (int) $d->subject_id, 'report_case.undone', array_filter([
                'decision_id' => $row->id, 'undone_id' => $d->id, 'reports' => $reports->pluck('id')->all(),
            ]));
        });
    }

    /**
     * An offer or trial day back to $status (its status before the decision Undo takes back), and the bell to its club's
     * staff: "checked again, hidden until the check is done" or "the decision was taken back, as it was before".
     *
     * @param  Collection<int, Report>  $reports  the reports the decision closed
     */
    private static function restoreItem(User $admin, Offer|TrialDay|Scholarship|VirtualTrial $target, string $status, mixed $reason, Collection $reports): void
    {
        // B119: hidden or removed again for asking money, the club can't write through it until the next decision.
        $money = $reports->contains(fn (Report $r) => $r->type === 'asks_for_money');
        $reason = match (true) {
            ! in_array($status, ['hidden', 'removed'], true) => null,
            $money => 'asks_for_money',
            default => is_string($reason) ? $reason : 'reported',
        };
        try {
            $target->restoreBy($admin, $status, $reason);
        } catch (OfferNotPublishable|TrialDayRefused|ScholarshipRefused|TrialActionRefused $e) {
            throw ValidationException::withMessages(['decision' => self::putBackError($e->reason)]);
        }
        $club = $target->club;
        $bell = match (true) {
            $target instanceof Offer => new AdminDecisionNotice(
                $status === 'hidden' ? 'offer_hidden_again' : 'offer_undone',
                array_filter(['what' => self::offerWhat($target), 'club' => self::name($club?->name)]),
                'club_offers',
            ),
            $target instanceof Scholarship => new AdminDecisionNotice(
                $status === 'hidden' ? 'scholarship_hidden_again' : 'scholarship_undone',
                self::scholarshipParams($target, $club),
                'scholarships',
            ),
            $target instanceof VirtualTrial => new AdminDecisionNotice(
                $status === 'hidden' ? 'virtual_trial_hidden_again' : 'virtual_trial_undone',
                ['title' => self::name($target->title) ?? ''],
                null,
                ['trial_id' => $target->id],
            ),
            default => new AdminDecisionNotice(
                $status === 'hidden' ? 'trial_day_hidden_again' : 'trial_day_undone',
                ['title' => self::name($target->title) ?? ''],
                null,
                ['trial_day_id' => $target->id],
            ),
        };
        $club?->members()->get()->each->notify($bell);
    }

    /**
     * Undo on a profile: a hide taken back shows it again; "Show again" taken back hides it again since the earlier time,
     * with the earlier reason (the decision's audit row: "before"). The member gets a bell either way.
     */
    private static function restoreProfile(User $admin, Model $profile, string $decision, mixed $before): void
    {
        if ($decision === AdminDecision::HIDDEN) {
            $profile->showByTeam($admin);
            $profile->user?->notify(new AdminDecisionNotice('profile_hide_undone', [], ProfileReports::bellPage($profile)));

            return;
        }
        $at = is_array($before) && is_string($before['hidden_at'] ?? null) ? $before['hidden_at'] : null;
        $reason = is_array($before) && is_string($before['hidden_reason'] ?? null) ? $before['hidden_reason'] : null;
        $profile->hideAgainByTeam($admin, $at, $reason);
        $profile->user?->notify(new AdminDecisionNotice('profile_hidden_again', ['reason' => $reason ?? ''], ProfileReports::bellPage($profile)));
    }
}
