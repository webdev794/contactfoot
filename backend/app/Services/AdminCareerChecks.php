<?php

namespace App\Services;

use App\Http\Controllers\CareerController;
use App\Models\AdminDecision;
use App\Models\AuditLog;
use App\Models\CareerEntry;
use App\Models\PlayerProfile;
use App\Models\TrialDayCareerCheck;
use App\Models\User;
use App\Notifications\AdminDecisionNotice;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Administration › Career checks (part 3c, decisions.md 2026-12-28): the team finds a player (name or email, or the
 * players with a check request no club has answered), sees their My career entries with each entry's level, the club's
 * decision and the team's check, and marks an entry "Checked at a trial day" or back to "Declared", with a reason the
 * player reads in a bell (CareerEntry::markCheckedAtTrialDay / clearTrialDayCheck: one entry at a time, audit_log;
 * admin_decisions kind career_check, user = the player, subject = the entry). A decision applies only to the entry as the
 * page showed it (version), else admin.errors.changed. The email is shown to find the right person (admin only); never
 * a phone number or the date of birth.
 * Trial days: attendance (decisions.md 2026-12-30): an entry checked by the club that organised a trial day the player
 * attended shows that check (club, event, day, staff member); "Back to Declared" removes the team's check and undoes the
 * club's check (TrialDayCareerCheck::undone_at: the club can't check that version again at that event).
 */
final class AdminCareerChecks
{
    public const DECISIONS = ['trial_day', 'declared'];

    public const MIN_QUERY = 2;

    public const MAX_QUERY = 100;

    /** Players shown per search. */
    public const MAX_RESULTS = 20;

    /** Players with a check request that is still "Declared" (not answered by a club or the team). */
    private static function requested(): Builder
    {
        return PlayerProfile::whereHas('careerEntries', fn (Builder $q) => $q->whereNotNull('verification_requested_at')->where('verification_level', 'declared'));
    }

    public static function requestedCount(): int
    {
        return self::requested()->count();
    }

    /** @return array{players: list<array<string, mixed>>, more: bool} */
    public static function search(string $q, bool $requestedOnly): array
    {
        $query = PlayerProfile::query()->whereHas('user', fn (Builder $u) => $u->where('role', 'player'))
            ->when($requestedOnly, fn (Builder $b) => $b->whereIn('id', self::requested()->select('id')))
            ->orderBy('id');
        if ($q !== '') {
            $users = User::query()->where('role', 'player')->orderBy('name')->orderBy('id');
            $byAccount = TextSearch::keys($users, ['name', 'email'], $q, self::MAX_RESULTS + 1);
            $byPassport = TextSearch::keys(PlayerProfile::query()->orderBy('id'), ['name'], $q, self::MAX_RESULTS + 1);
            $query->where(fn (Builder $w) => $w->whereIn('user_id', $byAccount)->orWhereIn('id', $byPassport));
        }
        $profiles = $query->with('user')->limit(self::MAX_RESULTS + 1)->get();
        $shown = $profiles->take(self::MAX_RESULTS);
        $clubs = ContractStatus::verifiedClubsByKey();

        return [
            'players' => $shown->sortBy(fn (PlayerProfile $p) => [mb_strtolower($p->displayName()), $p->id])
                ->map(fn (PlayerProfile $p) => self::card($p, $clubs))->values()->all(),
            'more' => $profiles->count() > self::MAX_RESULTS,
        ];
    }

    /** @param array<string, mixed> $clubs */
    private static function card(PlayerProfile $p, array $clubs): array
    {
        $last = AdminDecision::where('kind', AdminDecision::CAREER_CHECK)->where('user_id', $p->user_id)
            ->with('decider:id,name')->orderByDesc('id')->get()->unique('subject_id')->keyBy('subject_id');

        return [
            'id' => $p->user_id,
            'name' => $p->displayName(),
            'email' => $p->user?->email,
            'status' => $p->user?->status,
            'minor' => $p->isMinor(),
            'entries' => $p->careerEntries()->orderByDesc('year')->orderByDesc('id')->with('confirmation.club:id,name,verification_status')->get()
                ->map(function (CareerEntry $e) use ($clubs, $last) {
                    $c = $e->confirmation;
                    $d = $last->get($e->id);
                    $trial = self::clubTrialCheck($e);

                    return [
                        'id' => $e->id,
                        'version' => self::version($e),
                        'year' => $e->year,
                        'end_year' => CareerController::endYear($e),
                        'type' => $e->type,
                        'club_name' => TypedText::clean($e->club_name),
                        'details' => TypedText::clean($e->title) ?: null,
                        'matches' => $e->matches,
                        'goals' => $e->goals,
                        'assists' => $e->assists,
                        'level' => $e->verification_level ?? 'declared',
                        'requested_on' => $e->verification_requested_at?->toIso8601String(),
                        'team_checked_on' => $e->team_checked_at?->toIso8601String(),
                        // Trial days: attendance: the organising club's check at its event (not undone), and whether it counts.
                        'trial_check' => $trial ? [
                            'club' => TypedText::clean($trial->registration?->trialDay?->club?->name),
                            'event' => TypedText::clean($trial->registration?->trialDay?->title),
                            'event_date' => $trial->registration?->trialDay?->event_date?->toDateString(),
                            'on' => $trial->checked_at?->toIso8601String(),
                            'by' => TypedText::clean($trial->checker?->name) ?: null,
                            'counts' => $trial->counts($e),
                        ] : null,
                        // The club's decision on this version: the team sees a rejection too, and whether a confirmation counts.
                        'club' => $c !== null && $c->isAbout($e) ? [
                            'name' => TypedText::clean($c->club?->name),
                            'status' => $c->status,
                            'on' => $c->decided_at?->toIso8601String(),
                            'counts' => $c->counts($e, $clubs),
                        ] : null,
                        'last' => $d ? [
                            'decision' => $d->decision,
                            'on' => $d->created_at?->toIso8601String(),
                            'by' => TypedText::clean($d->decider?->name) ?: null,
                            'reason' => $d->reason,
                        ] : null,
                    ];
                })->values()->all(),
        ];
    }

    /** The latest club check at a trial day the team has not undone (counting or not), or null. */
    private static function clubTrialCheck(CareerEntry $e): ?TrialDayCareerCheck
    {
        return $e->trialDayChecks()->whereNull('undone_at')->with(['registration.trialDay.club', 'checker:id,name'])
            ->orderByDesc('checked_at')->orderByDesc('id')->first();
    }

    /** Short hash of what the row shows (the entry, the team's check, the club's trial day checks): a decision applies only to that. */
    private static function version(CareerEntry $e): string
    {
        $trial = $e->trialDayChecks()->whereNull('undone_at')->orderBy('id')->pluck('id')->implode(',');

        return substr(sha1($e->factsVersion().'|'.($e->team_checked_at?->getTimestamp() ?? '-').'|'.$trial), 0, 16);
    }

    /** "Checked at a trial day" (from no team check) or back to "Declared" (from a team check), with a reason. */
    public static function decide(User $admin, int $entryId, string $decision, string $reason, string $shownVersion): void
    {
        if (! $admin->isActiveAdmin()) {
            throw new AuthorizationException('Only an active admin decides.');
        }
        DB::transaction(function () use ($admin, $entryId, $decision, $reason, $shownVersion) {
            $entry = CareerEntry::whereKey($entryId)->lockForUpdate()->with('playerProfile.user')->first();
            $player = $entry?->playerProfile?->user;
            $check = $decision === 'trial_day';
            $clubChecks = $entry?->trialDayChecks()->whereNull('undone_at')->get() ?? collect();
            $allowed = $check ? $entry?->team_checked_at === null : ($entry?->team_checked_at !== null || $clubChecks->isNotEmpty());
            if ($entry === null || $player === null || ! hash_equals(self::version($entry), $shownVersion) || ! $allowed) {
                throw ValidationException::withMessages(['decision' => 'admin.errors.changed']);
            }
            AdminDecision::record($admin, AdminDecision::CAREER_CHECK, $check ? AdminDecision::CHECKED : AdminDecision::DECLARED, null, $player, $reason, $entry);
            if ($check) {
                $entry->markCheckedAtTrialDay($admin);
            } else {
                // Trial days: attendance: the organising clubs' checks are undone too (they stay, so they can't come back).
                foreach ($clubChecks as $clubCheck) {
                    $clubCheck->forceFill(['undone_at' => now(), 'undone_by' => $admin->id])->save();
                    AuditLog::record($admin, 'career.trial_day_club_check_undone', $entry, ['check_id' => $clubCheck->id, 'registration_id' => $clubCheck->trial_day_registration_id]);
                }
                $entry->team_checked_at !== null ? $entry->clearTrialDayCheck($admin) : $entry->refreshVerificationLevel();
            }

            $player->notify(new AdminDecisionNotice($check ? 'career_checked' : 'career_declared', [
                'club' => TypedText::clean($entry->club_name),
                'year' => (string) $entry->year,
                'reason' => $reason,
            ], 'career'));
        });
    }
}
