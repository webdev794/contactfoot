<?php

namespace App\Services;

use App\Models\AdminDecision;
use App\Models\AuditLog;
use App\Models\ContractConfirmation;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Models\ValueSetting;
use App\Notifications\AdminDecisionNotice;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Administration › Contract status (part 3b, decisions.md 2026-12-24): Data › Free agents lists a player only once the
 * current club (the verified Contactfoot club named on the latest season in My career) confirmed the contract status the
 * player declared. When that club is not on Contactfoot (club_not_found) or two verified clubs share its name
 * (club_ambiguous), the Contactfoot team confirms or rejects it here instead (ContractConfirmation::decideByTeam): the
 * same players as a club's "Contract confirmations" (adults of the talent search who show a declared status), waiting
 * ones first. Confirm asks for a confirmation; Reject needs a reason shown to the player in the bell. Other clubs never see
 * a rejection; a confirmed status reads "{club} (not on Contactfoot): confirmed by the Contactfoot team on {date}".
 * Answers can be changed. A new declaration, or a new club on the latest season, waits again (ContractStatus). Undo of a
 * player's latest decision: waiting again (bell). admin_decisions (kind contract_status, user = the player) and audit_log
 * (contract.confirmed / contract.rejected with by_team, contract.team_undone). Never email, phone or date of birth (age).
 */
final class AdminContracts
{
    public const DECISIONS = ['confirm', 'reject'];

    /** Rows sent at most (waiting first, then the newest declarations). */
    public const MAX_ROWS = 100;

    /** Latest decisions listed, each with Undo while possible. */
    public const MAX_DECIDED = 30;

    private const WAITING = ['club_not_found', 'club_ambiguous'];

    /** Adults of the talent search who show a declared status and name a club on a season (as a club's confirmation list). */
    private static function profiles(?int $userId = null): Builder
    {
        return PlayerProfile::inTalentSearch()
            ->whereDate('date_of_birth', '<=', today()->subYears(User::ADULT_AGE)->toDateString())
            ->whereIn('user_id', ValueSetting::where('contract_visible_to_clubs', true)->whereNotNull('contract_months')->select('user_id'))
            ->whereHas('careerEntries', fn (Builder $q) => $q->whereIn('type', ContractStatus::CLUB_ENTRY_TYPES))
            ->when($userId !== null, fn (Builder $q) => $q->where('user_id', $userId))
            ->with('user');
    }

    /**
     * The players the team decides for: waiting (no club on Contactfoot can confirm) or already decided by the team.
     *
     * @return Collection<int, array{profile: PlayerProfile, status: array<string, mixed>}>
     */
    private static function candidates(?int $userId = null): Collection
    {
        $profiles = self::profiles($userId)->get();
        $statuses = ContractStatus::forProfiles($profiles);

        return $profiles->map(fn (PlayerProfile $p) => ['profile' => $p, 'status' => $statuses[$p->id]])
            ->filter(fn (array $c) => in_array($c['status']['state'], self::WAITING, true)
                || ($c['status']['by_team'] && in_array($c['status']['state'], ['confirmed', 'rejected'], true)))
            ->values();
    }

    public static function waitingCount(): int
    {
        return self::candidates()->filter(fn (array $c) => in_array($c['status']['state'], self::WAITING, true))->count();
    }

    /** @return array{rows: list<array<string, mixed>>, waiting: int, total: int} */
    public static function list(): array
    {
        $all = self::candidates();
        $settings = ValueSetting::whereIn('user_id', $all->map(fn (array $c) => $c['profile']->user_id))->get()->keyBy('user_id');
        $waiting = fn (array $c) => in_array($c['status']['state'], self::WAITING, true) ? 0 : 1;
        $rows = $all
            ->sort(fn (array $a, array $b) => [$waiting($a), $b['status']['declared_on'], $a['profile']->displayName(), $a['profile']->id]
                <=> [$waiting($b), $a['status']['declared_on'], $b['profile']->displayName(), $b['profile']->id])
            ->take(self::MAX_ROWS)
            ->map(fn (array $c) => self::row($c['profile'], $c['status'], $settings->get($c['profile']->user_id)))
            ->values()->all();

        return ['rows' => $rows, 'waiting' => $all->filter(fn (array $c) => $waiting($c) === 0)->count(), 'total' => $all->count()];
    }

    /** @return array<string, mixed> */
    private static function row(PlayerProfile $p, array $status, ?ValueSetting $settings): array
    {
        $last = self::decisions($p->user_id)->with('decider:id,name')->first();

        return [
            'id' => $p->user_id,
            'version' => self::version($p, $status, $settings),
            'name' => $p->displayName(),
            'position' => $p->position,
            'age' => $p->age,
            'country' => $p->origin_country,
            // The club as typed on the latest season, and why no club on Contactfoot can confirm.
            'club' => $status['club'],
            'why' => match ($status['state']) {
                'club_ambiguous' => 'ambiguous',
                'club_not_found' => 'not_found',
                default => null,
            },
            'state' => in_array($status['state'], self::WAITING, true) ? 'waiting' : $status['state'],
            'free_agent' => $status['free_agent'],
            'declared_months' => $settings?->contract_months,
            'declared_on' => $status['declared_on'],
            'decided_on' => $status['by_team'] ? $status['decided_on'] : null,
            'last' => $last ? [
                'decision' => $last->decision,
                'on' => $last->created_at?->toIso8601String(),
                'by' => TypedText::clean($last->decider?->name) ?: null,
                'reason' => $last->reason,
            ] : null,
        ];
    }

    /** Short hash of what the row shows (the declaration, the club typed, the state): a decision only applies to that. */
    private static function version(PlayerProfile $p, array $status, ?ValueSetting $settings): string
    {
        return substr(sha1(implode('|', [
            $p->user_id, $settings?->contract_months, $status['declared_on'], ContractStatus::clubKey($status['club']), $status['state'],
        ])), 0, 16);
    }

    /** The player's decisions on this tab, newest first. */
    private static function decisions(int $userId): Builder
    {
        return AdminDecision::where('kind', AdminDecision::CONTRACT)->where('user_id', $userId)->orderByDesc('id');
    }

    /**
     * Confirms or rejects the status the page showed ($shownVersion). A rejection's reason is shown to the player.
     * admin.errors.changed for anything that changed or can't be decided here (same answer for any id).
     */
    public static function decide(User $admin, int $playerId, string $decision, ?string $reason, string $shownVersion): void
    {
        if (! $admin->isActiveAdmin()) {
            throw new AuthorizationException('Only an active admin decides.');
        }
        DB::transaction(function () use ($admin, $playerId, $decision, $reason, $shownVersion) {
            $c = self::candidates($playerId)->first();
            $settings = $c ? ValueSetting::where('user_id', $playerId)->lockForUpdate()->first() : null;
            if ($c === null || $settings === null || self::version($c['profile'], $c['status'], $settings) !== $shownVersion) {
                throw ValidationException::withMessages(['decision' => 'admin.errors.changed']);
            }
            $player = $c['profile']->user;
            $club = (string) $c['status']['club'];
            $status = $decision === 'confirm' ? ContractConfirmation::CONFIRMED : ContractConfirmation::REJECTED;
            $row = AdminDecision::record($admin, AdminDecision::CONTRACT, $status === ContractConfirmation::CONFIRMED ? AdminDecision::CONFIRMED : AdminDecision::REJECTED,
                null, $player, $status === ContractConfirmation::REJECTED ? $reason : null, $player);
            ContractConfirmation::decideByTeam($admin, $player, $settings, $club, $status, $row);

            $player->notify(new AdminDecisionNotice($status === ContractConfirmation::CONFIRMED ? 'contract_confirmed' : 'contract_rejected',
                array_filter(['club' => $club, 'reason' => $status === ContractConfirmation::REJECTED ? $reason : null]), 'free_agents'));
        });
    }

    /** @return list<array<string, mixed>> */
    public static function decided(): array
    {
        return AdminDecision::where('kind', AdminDecision::CONTRACT)->with(['decider:id,name', 'user'])
            ->orderByDesc('id')->limit(self::MAX_DECIDED)->get()
            ->map(fn (AdminDecision $d) => [
                'id' => $d->id,
                'decision' => $d->decision,
                'player' => TypedText::clean($d->user?->playerProfile?->displayName() ?? $d->user?->name) ?: null,
                'on' => $d->created_at?->toIso8601String(),
                'by' => TypedText::clean($d->decider?->name) ?: null,
                'reason' => $d->reason,
                'undo' => self::undoable($d),
            ])->values()->all();
    }

    /** Undo: the player's latest decision, while the confirmation it made is still the player's (no new declaration). */
    private static function undoable(AdminDecision $d): bool
    {
        return in_array($d->decision, [AdminDecision::CONFIRMED, AdminDecision::REJECTED], true) && $d->user_id !== null
            && (int) self::decisions($d->user_id)->value('id') === $d->id
            && ContractConfirmation::where('player_user_id', $d->user_id)->where('team_decision_id', $d->id)->exists();
    }

    /** Takes a decision back: the status waits for the team again (bell). admin.errors.changed when no longer possible. */
    public static function undo(User $admin, int $decisionId): void
    {
        if (! $admin->isActiveAdmin()) {
            throw new AuthorizationException('Only an active admin decides.');
        }
        DB::transaction(function () use ($admin, $decisionId) {
            $d = AdminDecision::where('kind', AdminDecision::CONTRACT)->lockForUpdate()->find($decisionId);
            if ($d === null || ! self::undoable($d)) {
                throw ValidationException::withMessages(['decision' => 'admin.errors.changed']);
            }
            $confirmation = ContractConfirmation::where('player_user_id', $d->user_id)->where('team_decision_id', $d->id)->first();
            $club = (string) $confirmation->club_name;
            $confirmation->delete();
            $player = User::find($d->user_id);
            $row = AdminDecision::record($admin, AdminDecision::CONTRACT, AdminDecision::UNDONE, null, $player, null, $player);
            AuditLog::record($admin, 'contract.team_undone', $player, ['decision_id' => $row->id, 'undone_id' => $d->id]);
            $player?->notify(new AdminDecisionNotice('contract_reset', ['club' => TypedText::clean($club)], 'free_agents'));
        });
    }
}
