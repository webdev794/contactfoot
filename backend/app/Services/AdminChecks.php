<?php

namespace App\Services;

use App\Models\AdminDecision;
use App\Models\AgentProfile;
use App\Models\Club;
use App\Models\ClubDocument;
use App\Models\CoachProfile;
use App\Models\PhotographerProfile;
use App\Models\SponsorProfile;
use App\Models\User;
use App\Notifications\AdminDecisionNotice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Administration › Verifications (part 1, decisions.md 2026-12-23). What the Contactfoot team checks and decides:
 * - clubs and academies waiting for verification (verification_status pending): Verify or Refuse with a reason, through
 *   Club::verify / reject (audit club.verified / club.rejected); Undo takes the decision back (Club::unverify: waiting
 *   again, published offers hidden as when a club loses its verification, Q11);
 * - licences of agents and coaches: "Licence checked by Contactfoot" or "not confirmed" with a reason;
 * - photographer and sponsor profiles: "Profile checked by Contactfoot" or "not confirmed" with a reason
 *   (AdminChecked on the profile models: audit <prefix>checked / not_confirmed / check_undone).
 * Every decision is also stored in admin_decisions (who, when, reason) and the member or the club's staff get a bell
 * (AdminDecisionNotice, with the reason). The page sends back the state and the version (a short hash of what it showed:
 * the licence, the name...) with each decision: if either changed meanwhile (another admin, the member edited the
 * licence), nothing is saved and the page says so (admin.errors.changed), so a decision never applies to something the
 * admin did not see.
 */
final class AdminChecks
{
    /** The page's subjects (route segment) => the kind stored in admin_decisions. */
    public const KINDS = [
        'club' => AdminDecision::CLUB,
        'agent' => AdminDecision::AGENT_LICENCE,
        'coach' => AdminDecision::COACH_LICENCE,
        'photographer' => AdminDecision::PHOTOGRAPHER_PROFILE,
        'sponsor' => AdminDecision::SPONSOR_PROFILE,
    ];

    /** A club is verified or refused; undo: waiting again. */
    public const CLUB_DECISIONS = ['verify', 'refuse', 'undo'];

    /** A licence or profile is checked or not confirmed; undo: "declared, not checked" again. */
    public const CHECK_DECISIONS = ['check', 'not_confirmed', 'undo'];

    /** Waiting items sent per section at most (oldest first; the page says when there are more). */
    public const MAX_WAITING = 100;

    /** Decided items sent per section (newest decisions first), each with Undo. */
    public const MAX_DECIDED = 30;

    /** Profile model and the account type that owns it, per subject. */
    private const PROFILES = [
        'agent' => [AgentProfile::class, 'agent'],
        'coach' => [CoachProfile::class, 'coach'],
        'photographer' => [PhotographerProfile::class, 'photographer'],
        'sponsor' => [SponsorProfile::class, 'sponsor'],
    ];

    /** Where the member sees the decision (the bell's link, NotificationController). */
    private const PAGES = ['club' => 'club_offers', 'agent' => 'agents', 'coach' => 'passport', 'photographer' => 'photographers', 'sponsor' => 'sponsors'];

    /**
     * The club, or the profile with its account; null for an unknown id or a profile of another account type. $lock:
     * the row stays locked until the transaction ends (decide()).
     */
    public static function find(string $kind, int $id, bool $lock = false): ?Model
    {
        if ($kind === 'club') {
            return Club::query()->when($lock, fn (Builder $q) => $q->lockForUpdate())->find($id);
        }
        [$model, $role] = self::PROFILES[$kind];
        $profile = $model::with('user')->when($lock, fn (Builder $q) => $q->lockForUpdate())->find($id);

        return $profile?->user?->role === $role ? $profile : null;
    }

    /** waiting | verified | refused (clubs) · waiting | checked | not_confirmed (licences and profiles). */
    public static function state(string $kind, Model $subject): string
    {
        if ($subject instanceof Club) {
            return match ($subject->verification_status) {
                'verified' => 'verified',
                'rejected' => 'refused',
                default => 'waiting',
            };
        }

        return match ($subject->checkState()) {
            'checked' => 'checked',
            'not_confirmed' => 'not_confirmed',
            default => 'waiting',
        };
    }

    /** Short hash of what the page shows the admin about the subject (a decision only applies to what was seen). */
    public static function version(string $kind, Model $subject): string
    {
        $seen = match ($kind) {
            'club' => [$subject->name, $subject->country, $subject->city, $subject->federation, $subject->level, $subject->league, $subject->website],
            'agent' => [$subject->user?->name, $subject->licence_number, $subject->licence_body, $subject->country],
            'coach' => [$subject->name, $subject->user?->name, $subject->declared_licence],
            'photographer' => [$subject->name, $subject->city, $subject->country],
            'sponsor' => [$subject->name, $subject->kind, $subject->country, $subject->offer],
        };

        return substr(sha1((string) json_encode($seen)), 0, 16);
    }

    /** Something to decide on: a licence declared (agents, coaches) or a profile, by an account that is not suspended. */
    public static function decidable(string $kind, Model $subject): bool
    {
        return match ($kind) {
            'club' => true,
            'agent' => filled($subject->licence_number) && ! $subject->user->isSuspended(),
            'coach' => filled($subject->declared_licence) && ! $subject->user->isSuspended(),
            default => filled($subject->name) && ! $subject->user->isSuspended(),
        };
    }

    /**
     * The admin's decision on the subject the page showed ($shownState, $shownVersion). Refusing and "not confirmed"
     * need a reason (checked by the controller). Throws admin.errors.changed when the subject is no longer as shown.
     */
    public static function decide(User $admin, string $kind, Model $subject, string $decision, ?string $reason, string $shownState, string $shownVersion): void
    {
        DB::transaction(function () use ($admin, $kind, $subject, $decision, $reason, $shownState, $shownVersion) {
            // Read again, locked until the decision is saved (MySQL; SQLite transactions already take the write lock at
            // BEGIN, B106): a second admin deciding at the same moment reads the new state and gets "changed" (B153).
            $subject = self::find($kind, (int) $subject->getKey(), true);
            $state = $subject ? self::state($kind, $subject) : null;
            $allowed = match ($decision) {
                'undo' => $state !== null && $state !== 'waiting',
                default => $state === 'waiting' && self::decidable($kind, $subject),
            };
            if (! $allowed || $state !== $shownState || self::version($kind, $subject) !== $shownVersion) {
                throw ValidationException::withMessages(['decision' => 'admin.errors.changed']);
            }

            if ($subject instanceof Club) {
                match ($decision) {
                    'verify' => $subject->verify($admin),
                    'refuse' => $subject->reject($admin),
                    'undo' => $subject->unverify($admin),
                };
                $stored = ['verify' => AdminDecision::VERIFIED, 'refuse' => AdminDecision::REFUSED, 'undo' => AdminDecision::UNDONE][$decision];
                AdminDecision::record($admin, AdminDecision::CLUB, $stored, $subject, null, $decision === 'refuse' ? $reason : null);
                // Undo: a verification taken back also hides the club's published offers (Q11), a refusal only waits again.
                $bell = match ($decision) {
                    'verify' => 'club_verified',
                    'refuse' => 'club_refused',
                    'undo' => $state === 'verified' ? 'club_unverified' : 'club_pending',
                };
                $params = array_filter(['club' => TypedText::clean($subject->name), 'reason' => $decision === 'refuse' ? $reason : null]);
                $subject->members()->get()->each->notify(new AdminDecisionNotice($bell, $params, self::PAGES['club']));

                return;
            }

            match ($decision) {
                'check' => $subject->markCheckedBy($admin),
                'not_confirmed' => $subject->markNotConfirmedBy($admin),
                'undo' => $subject->clearCheckBy($admin),
            };
            $stored = ['check' => AdminDecision::CHECKED, 'not_confirmed' => AdminDecision::NOT_CONFIRMED, 'undo' => AdminDecision::UNDONE][$decision];
            AdminDecision::record($admin, self::KINDS[$kind], $stored, null, $subject->user, $decision === 'not_confirmed' ? $reason : null);
            $prefix = in_array($kind, ['agent', 'coach'], true) ? 'licence_' : 'profile_';
            $bell = $prefix.['check' => 'checked', 'not_confirmed' => 'not_confirmed', 'undo' => 'reset'][$decision];
            $subject->user->notify(new AdminDecisionNotice($bell, array_filter(['reason' => $decision === 'not_confirmed' ? $reason : null]), self::PAGES[$kind]));
        });
    }

    // ---- The page's lists ------------------------------------------------------------------------------------------

    /** Items waiting for a decision, oldest first. */
    public static function waitingQuery(string $kind): Builder
    {
        if ($kind === 'club') {
            return Club::where('verification_status', 'pending')->orderBy('created_at')->orderBy('id');
        }
        [$model, $role] = self::PROFILES[$kind];
        /** @var Builder $query */
        $query = $model::query()
            ->whereNull($model::CHECKED_AT)->whereNull($model::NOT_CONFIRMED_AT)
            ->whereHas('user', fn (Builder $u) => $u->where('role', $role)->where('status', '!=', 'suspended'));
        $field = match ($kind) {
            'agent' => 'licence_number',
            'coach' => 'declared_licence',
            default => 'name',
        };

        return $query->whereNotNull($field)->where($field, '!=', '')->orderBy('updated_at')->orderBy('id');
    }

    /** Items with a decision, newest decision first. */
    public static function decidedQuery(string $kind): Builder
    {
        if ($kind === 'club') {
            // verified_at is the decision's time; a refused club has none (its last save is the refusal, or a later edit).
            return Club::whereIn('verification_status', ['verified', 'rejected'])
                ->orderByRaw('coalesce(verified_at, updated_at) desc')->orderByDesc('id');
        }
        [$model] = self::PROFILES[$kind];
        $checked = $model::CHECKED_AT;
        $not = $model::NOT_CONFIRMED_AT;

        return $model::query()->where(fn (Builder $q) => $q->whereNotNull($checked)->orWhereNotNull($not))
            ->orderByRaw("coalesce($checked, $not) desc")->orderByDesc('id');
    }

    /** Everything waiting (the console's "verifications waiting" counter). */
    public static function waitingTotal(): int
    {
        return array_sum(array_map(fn (string $kind) => self::waitingQuery($kind)->count(), array_keys(self::KINDS)));
    }

    /**
     * One section of the Verifications tab: waiting items (first MAX_WAITING, with the total) and the latest decided ones.
     *
     * @return array{waiting: list<array<string, mixed>>, waitingTotal: int, decided: list<array<string, mixed>>}
     */
    public static function section(string $kind): array
    {
        $with = $kind === 'club' ? ['members', 'documents.reviewer:id,name'] : ['user'];
        $waiting = self::waitingQuery($kind)->with($with)->limit(self::MAX_WAITING)->get();
        $decided = self::decidedQuery($kind)->with($with)->limit(self::MAX_DECIDED)->get();
        $last = self::lastDecisions($kind, $waiting->concat($decided));

        return [
            'waiting' => $waiting->map(fn (Model $s) => self::item($kind, $s, $last))->values()->all(),
            'waitingTotal' => self::waitingQuery($kind)->count(),
            'decided' => $decided->map(fn (Model $s) => self::item($kind, $s, $last))->values()->all(),
        ];
    }

    /**
     * The latest admin_decisions row of each item (club id, or the profile owner's user id), with the admin.
     *
     * @param  Collection<int, Model>  $subjects
     * @return Collection<int, AdminDecision>
     */
    private static function lastDecisions(string $kind, Collection $subjects): Collection
    {
        $column = $kind === 'club' ? 'club_id' : 'user_id';
        $ids = $subjects->map(fn (Model $s) => $kind === 'club' ? $s->getKey() : $s->user_id)->unique()->values()->all();

        return AdminDecision::where('kind', self::KINDS[$kind])->whereIn($column, $ids)->with('decider:id,name')
            ->orderByDesc('id')->get()->unique($column)->keyBy($column);
    }

    /**
     * What the admin sees of one item: the facts to check (admin only: emails included), its state, the version to send
     * back, and the decision behind the state (who, when, reason) or, for a waiting item, the last decision taken back.
     *
     * @param  Collection<int, AdminDecision>  $last
     * @return array<string, mixed>
     */
    private static function item(string $kind, Model $s, Collection $last): array
    {
        $state = self::state($kind, $s);
        $decision = $last->get($kind === 'club' ? $s->getKey() : $s->user_id);

        return [
            'kind' => $kind,
            'id' => $s->getKey(),
            'state' => $state,
            'version' => self::version($kind, $s),
            'since' => ($kind === 'club' ? $s->created_at : $s->updated_at)?->toDateString(),
            ...self::facts($kind, $s),
            'decision' => self::decisionInfo($kind, $s, $state, $decision),
        ];
    }

    /** @return array<string, mixed> */
    private static function facts(string $kind, Model $s): array
    {
        $account = fn () => $s->user ? ['account' => TypedText::clean($s->user->name), 'email' => $s->user->email] : ['account' => null, 'email' => null];

        return match ($kind) {
            'club' => [
                'name' => TypedText::clean($s->name),
                'country' => $s->country,
                'city' => TypedText::clean($s->city),
                'federation' => TypedText::clean($s->federation),
                'level' => $s->level,
                'league' => TypedText::clean($s->league),
                'website' => $s->website,
                'is_womens' => (bool) $s->is_womens,
                'members' => $s->members->map(fn (User $u) => [
                    'name' => TypedText::clean($u->name), 'email' => $u->email, 'role' => $u->pivot->member_role,
                ])->values()->all(),
                // Each document opens from the page (ClubDocumentsController, by id) and is decided one by one (2026-12-29).
                'documents' => $s->documents->sortBy('id')->map(fn (ClubDocument $d) => [
                    'id' => $d->id, 'type' => $d->type, 'name' => TypedText::clean($d->original_name), 'uploaded_on' => $d->created_at?->toDateString(),
                    'missing' => $d->storedFile() === null,
                    'decision' => $d->decision, 'reason' => $d->decision === 'rejected' ? $d->decision_note : null,
                    'decided_on' => $d->decided_at?->toDateString(), 'decided_by' => $d->reviewer ? TypedText::clean($d->reviewer->name) : null,
                ])->values()->all(),
            ],
            'agent' => [
                'name' => TypedText::clean($s->user?->name),
                ...$account(),
                'country' => $s->country,
                'licence' => TypedText::clean($s->licence_number),
                'licence_body' => TypedText::clean($s->licence_body),
                'listed' => (bool) $s->listed,
            ],
            'coach' => [
                'name' => $s->displayName(),
                ...$account(),
                'country' => $s->residence_country ?? $s->origin_country,
                'licence' => TypedText::clean($s->declared_licence),
                'current_club' => TypedText::clean($s->current_club),
                'listed' => (bool) $s->listed,
            ],
            'photographer' => [
                'name' => TypedText::clean($s->name),
                ...$account(),
                'country' => $s->country,
                'city' => TypedText::clean($s->city),
                'services' => $s->services ?? [],
                'listed' => (bool) $s->listed,
            ],
            'sponsor' => [
                'name' => TypedText::clean($s->name),
                ...$account(),
                'country' => $s->country,
                'sponsor_kind' => $s->kind,
                'offer' => TypedText::clean($s->offer),
                'listed' => (bool) $s->listed,
            ],
        };
    }

    /**
     * Who decided and when, and the reason, for a decided item (from admin_decisions when its latest row is that
     * decision; else from the subject's own columns, e.g. demo clubs verified by the seeder). For a waiting item: the
     * last decision taken back, if any (undone: the decision was taken back; else the licence / name changed since).
     *
     * @return array{decision: string, on: string|null, by: string|null, reason: string|null}|null
     */
    private static function decisionInfo(string $kind, Model $s, string $state, ?AdminDecision $last): ?array
    {
        $matches = [
            'verified' => AdminDecision::VERIFIED, 'refused' => AdminDecision::REFUSED,
            'checked' => AdminDecision::CHECKED, 'not_confirmed' => AdminDecision::NOT_CONFIRMED,
        ];
        if ($state === 'waiting' && $s instanceof Club && $last?->decision === AdminDecision::REFUSED) {
            // Refused, then its staff sent a new proof document (Club::waitAgain, decisions.md 2026-12-31): the refusal
            // with its reason, so the team sees what was missing.
            return [
                'decision' => 'resent',
                'on' => $last->created_at?->toDateString(),
                'by' => TypedText::clean($last->decider?->name) ?: null,
                'reason' => $last->reason,
            ];
        }
        if ($state === 'waiting') {
            return $last ? [
                'decision' => $last->decision === AdminDecision::UNDONE ? 'undone' : 'changed',
                'on' => $last->created_at?->toDateString(),
                'by' => $last->decision === AdminDecision::UNDONE ? TypedText::clean($last->decider?->name) ?: null : null,
                'reason' => null,
            ] : null;
        }
        if ($last && $last->decision === $matches[$state]) {
            return [
                'decision' => $state,
                'on' => $last->created_at?->toDateString(),
                'by' => TypedText::clean($last->decider?->name) ?: null,
                'reason' => $last->reason,
            ];
        }
        // Decided outside the page (demo data, older model calls): the subject's own columns.
        [$on, $by] = match (true) {
            $s instanceof Club => [$s->verified_at ?? $s->updated_at, $s->verified_by],
            $state === 'checked' => [$s->{$s::CHECKED_AT}, $s->{$s::CHECKED_BY}],
            default => [$s->{$s::NOT_CONFIRMED_AT}, null],
        };

        return [
            'decision' => $state,
            'on' => $on?->toDateString(),
            'by' => $by ? (TypedText::clean(User::whereKey($by)->value('name')) ?: null) : null,
            'reason' => null,
        ];
    }
}
