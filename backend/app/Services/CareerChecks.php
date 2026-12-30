<?php

namespace App\Services;

use App\Http\Controllers\CareerController;
use App\Models\CareerConfirmation;
use App\Models\CareerEntry;
use App\Models\Club;
use App\Models\Guardian;
use App\Models\PlayerProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Administration part 3c (decisions.md 2026-12-28): "Career confirmations" of a club (on its My career page) and where a
 * player's check request stands (My career).
 *
 * - A club sees an entry when the player asked for a check ("Request a check") on a club season or development year
 *   whose club name is the club's name (ContractStatus::clubKey, as Free agents; a name two verified clubs share: none
 *   of them), and the player is an active player whose age clubs may know: a date of birth, 18 or older, or an under-18
 *   whose parent or guardian link counts (Guardian::counting, as the talent search). Never email, phone or the date of
 *   birth (age only). Waiting first, then the newest decisions; MAX_ROWS rows, with the number waiting and in all.
 * - A decision applies to the version of the entry the page showed (CareerEntry::factsVersion); anything else gets the
 *   same answer, career.errors.check_changed (also an entry that doesn't exist or isn't the club's to decide).
 */
final class CareerChecks
{
    public const MAX_ROWS = 100;

    public const DECISIONS = ['confirm', 'reject'];

    /** Players whose requests clubs may see (see the class comment). */
    public static function visibleProfiles(): Builder
    {
        return PlayerProfile::query()
            ->whereNotNull('date_of_birth')
            ->where(fn (Builder $q) => $q
                ->whereDate('date_of_birth', '<=', today()->subYears(User::ADULT_AGE)->toDateString())
                ->orWhereIn('user_id', Guardian::counting()->select('minor_user_id')))
            ->whereHas('user', fn (Builder $q) => $q->where('role', 'player')->where('status', 'active'));
    }

    /**
     * Entries the club may decide on, with their profile and the club's decision.
     *
     * @param  array<string, Club|null>  $clubs  ContractStatus::verifiedClubsByKey()
     * @return Collection<int, CareerEntry>
     */
    private static function entriesFor(Club $club, array $clubs, ?int $entryId = null): Collection
    {
        return CareerEntry::query()
            ->whereIn('type', ContractStatus::CLUB_ENTRY_TYPES)
            ->whereNotNull('verification_requested_at')
            ->whereIn('player_profile_id', self::visibleProfiles()->select('id'))
            ->when($entryId !== null, fn (Builder $q) => $q->whereKey($entryId))
            ->with(['playerProfile.user', 'confirmation'])
            ->get()
            ->filter(function (CareerEntry $e) use ($club, $clubs) {
                $key = ContractStatus::clubKey($e->club_name);

                return $key !== '' && ($clubs[$key] ?? null)?->id === $club->id;
            })
            ->values();
    }

    /** waiting | confirmed | rejected: the club's decision on the entry as it is now. */
    private static function state(CareerEntry $e, Club $club): string
    {
        $c = $e->confirmation;

        return $c !== null && $c->club_id === $club->id && $c->isAbout($e) ? $c->status : 'waiting';
    }

    /** @return array{rows: list<array<string, mixed>>, waiting: int, total: int} */
    public static function forClub(Club $club): array
    {
        $entries = self::entriesFor($club, ContractStatus::verifiedClubsByKey());
        $states = $entries->mapWithKeys(fn (CareerEntry $e) => [$e->id => self::state($e, $club)]);
        $when = fn (CareerEntry $e) => $states[$e->id] === 'waiting'
            ? $e->verification_requested_at?->getTimestamp() ?? 0
            : $e->confirmation?->decided_at?->getTimestamp() ?? 0;
        $rows = $entries
            // Waiting first (oldest request first: it has waited longest), then the newest decisions.
            ->sort(fn (CareerEntry $a, CareerEntry $b) => [$states[$a->id] === 'waiting' ? 0 : 1, $states[$a->id] === 'waiting' ? $when($a) : -$when($a), $a->id]
                <=> [$states[$b->id] === 'waiting' ? 0 : 1, $states[$b->id] === 'waiting' ? $when($b) : -$when($b), $b->id])
            ->take(self::MAX_ROWS)
            ->map(fn (CareerEntry $e) => self::row($e, $states[$e->id]))
            ->values()->all();

        return [
            'rows' => $rows,
            'waiting' => $states->filter(fn (string $s) => $s === 'waiting')->count(),
            'total' => $entries->count(),
        ];
    }

    /** What the club's staff see: the player's name, position and age (never the date of birth, email or phone). */
    private static function row(CareerEntry $e, string $state): array
    {
        $p = $e->playerProfile;

        return [
            'id' => $e->id,
            'version' => $e->factsVersion(),
            'player' => $p->displayName(),
            'position' => $p->position,
            'age' => $p->age,
            'minor' => $p->age !== null && $p->age < User::ADULT_AGE,
            'year' => $e->year,
            'end_year' => CareerController::endYear($e),
            'type' => $e->type,
            'club_name' => TypedText::clean($e->club_name),
            'details' => TypedText::clean($e->title) ?: null,
            'matches' => $e->matches,
            'goals' => $e->goals,
            'assists' => $e->assists,
            'state' => $state,
            'requested_on' => $e->verification_requested_at?->toIso8601String(),
            'decided_on' => $state === 'waiting' ? null : $e->confirmation?->decided_at?->toIso8601String(),
        ];
    }

    /**
     * A member of the verified club confirms or rejects the entry version the page showed. career.errors.check_changed
     * for anything else (same answer for any id).
     */
    public static function decide(User $staff, int $entryId, string $decision, string $version): void
    {
        $club = Club::recruitingFor($staff);
        abort_if($club === null, 403);
        DB::transaction(function () use ($staff, $club, $entryId, $decision, $version) {
            CareerEntry::whereKey($entryId)->lockForUpdate()->first();
            $entry = self::entriesFor($club, ContractStatus::verifiedClubsByKey(), $entryId)->first();
            if ($entry === null || ! hash_equals($entry->factsVersion(), $version)) {
                throw ValidationException::withMessages(['decision' => 'career.errors.check_changed']);
            }
            CareerConfirmation::decide($club, $entry,
                $decision === 'confirm' ? CareerConfirmation::CONFIRMED : CareerConfirmation::REJECTED, $staff);
        });
    }

    /**
     * Where each of the player's entries stands (My career): the club's decision on the entry as it is now, the team's
     * check, or why no club answers a request. Keyed by entry id.
     *
     * @param  Collection<int, CareerEntry>  $entries
     * @return array<int, array<string, mixed>>
     */
    public static function forPlayer(PlayerProfile $profile, Collection $entries): array
    {
        $entries->loadMissing('confirmation.club:id,name,verification_status');
        $clubs = $entries->contains(fn (CareerEntry $e) => $e->verification_requested_at !== null || $e->confirmation !== null)
            ? ContractStatus::verifiedClubsByKey() : [];
        $visible = $profile->exists && self::visibleProfiles()->whereKey($profile->id)->exists();
        $out = [];
        foreach ($entries as $e) {
            $c = $e->confirmation;
            $key = ContractStatus::clubKey($e->club_name);
            $named = $key !== '' && $e->namesAClub() ? ($clubs[$key] ?? null) : null;
            $state = match (true) {
                $c !== null && $c->counts($e, $clubs) => 'club_confirmed',
                $c !== null && $c->status === CareerConfirmation::REJECTED && $c->isAbout($e) && $c->isEntryClub($e, $clubs) => 'club_rejected',
                $e->verification_requested_at === null => null,
                ! $e->namesAClub() => 'team_only',
                $key !== '' && array_key_exists($key, $clubs) && $clubs[$key] === null => 'ambiguous',
                $named === null => 'no_club',
                $profile->date_of_birth === null => 'no_birth_date',
                ! $visible => $profile->isMinor() ? 'minor' : 'hidden',
                default => 'waiting',
            };
            $out[$e->id] = [
                'state' => $state,
                'club' => in_array($state, ['club_confirmed', 'club_rejected'], true) ? TypedText::clean($c->club?->name)
                    : ($state === 'waiting' || $state === 'minor' ? TypedText::clean($named?->name) : null),
                'decided_on' => in_array($state, ['club_confirmed', 'club_rejected'], true) ? $c->decided_at?->toIso8601String() : null,
                'team_checked_on' => $e->team_checked_at?->toIso8601String(),
                // Trial days: attendance (decisions.md 2026-12-30): the club that checked it at its trial day, and the event day.
                'trial_day' => ($trial = $e->verification_level === 'trial_day' ? $e->countingTrialDayCheck() : null) ? [
                    'club' => TypedText::clean($trial->registration?->trialDay?->club?->name),
                    'date' => $trial->registration?->trialDay?->event_date?->toDateString(),
                ] : null,
            ];
        }

        return $out;
    }
}
