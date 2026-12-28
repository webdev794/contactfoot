<?php

namespace App\Models;

use App\Services\ContractStatus;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * Administration part 3c (decisions.md 2026-12-28): the decision of the verified club named on a player's club season or
 * development year in My career ("Career confirmations" on the club's My career page). One row per entry, on the exact
 * version of the entry the club saw (entry_version); any change of the entry by the player deletes it (CareerEntry).
 * A confirmation counts ("Confirmed by the club") only while the entry is unchanged, the club is verified and is the one
 * verified club with that name (ContractStatus::clubKey, as Free agents). A rejection is shown to the player only: others
 * read "Declared". Written only through decide(), which writes audit_log (career.confirmed / career.rejected).
 */
class CareerConfirmation extends Model
{
    public const CONFIRMED = 'confirmed';

    public const REJECTED = 'rejected';

    /** Nothing is mass assignable: see decide(). */
    protected $fillable = [];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(CareerEntry::class, 'career_entry_id');
    }

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    /** The decision is about the entry as it is now (the player hasn't changed it since). */
    public function isAbout(CareerEntry $entry): bool
    {
        return $this->career_entry_id === $entry->id && hash_equals($this->entry_version, $entry->factsVersion());
    }

    /**
     * The club named on the entry now: a season or development year whose club name is the name of exactly one verified
     * club, this one ($clubs: ContractStatus::verifiedClubsByKey(), passed in when refreshing many entries).
     *
     * @param  array<string, Club|null>|null  $clubs
     */
    public function isEntryClub(CareerEntry $entry, ?array $clubs = null): bool
    {
        if (! in_array($entry->type, ContractStatus::CLUB_ENTRY_TYPES, true)) {
            return false;
        }
        $key = ContractStatus::clubKey($entry->club_name);
        $clubs ??= ContractStatus::verifiedClubsByKey();

        return $key !== '' && ($clubs[$key] ?? null)?->id === $this->club_id;
    }

    /** "Confirmed by the club" counts now. */
    public function counts(CareerEntry $entry, ?array $clubs = null): bool
    {
        return $this->status === self::CONFIRMED && $this->isAbout($entry) && $this->isEntryClub($entry, $clubs);
    }

    /**
     * A member of the verified club ($by; null only for the demo seeder) confirms or rejects the entry as it is now.
     * Replaces any earlier decision about the entry; writes audit_log and refreshes the entry's level.
     */
    public static function decide(Club $club, CareerEntry $entry, string $status, ?User $by): self
    {
        if (! in_array($status, [self::CONFIRMED, self::REJECTED], true)) {
            throw new InvalidArgumentException("Unknown decision [$status].");
        }
        if ($by !== null && (! $by->isMemberOf($club) || $by->isSuspended() || ! $club->isVerified())) {
            throw new AuthorizationException('Only members of the verified club decide.');
        }

        $row = self::where('career_entry_id', $entry->id)->first() ?? new self;
        $row->forceFill([
            'career_entry_id' => $entry->id,
            'club_id' => $club->id,
            'status' => $status,
            'entry_version' => $entry->factsVersion(),
            'decided_by' => $by?->id,
            'decided_at' => now(),
        ])->save();
        AuditLog::record($by, $status === self::CONFIRMED ? 'career.confirmed' : 'career.rejected', $entry, ['club_id' => $club->id]);
        $entry->refreshVerificationLevel();

        return $row;
    }

    /**
     * Levels of the entries a club change can affect: confirmations by $club, or by a club whose name has one of $keys
     * (a club verified, unverified, renamed or deleted can make a name shared by two verified clubs, or no longer).
     *
     * @param  list<string>  $keys
     */
    public static function refreshForClub(int $clubId, array $keys): void
    {
        $keys = array_values(array_filter($keys));
        $rows = self::with('club:id,name')->get()
            ->filter(fn (self $c) => $c->club_id === $clubId || ($c->club && in_array(ContractStatus::clubKey($c->club->name), $keys, true)));
        if ($rows->isEmpty()) {
            return;
        }
        $clubs = ContractStatus::verifiedClubsByKey();
        foreach (CareerEntry::whereIn('id', $rows->pluck('career_entry_id'))->get() as $entry) {
            $entry->refreshVerificationLevel($clubs);
        }
    }
}
