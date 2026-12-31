<?php

namespace App\Models;

use App\Models\Concerns\ValidatesCodes;
use App\Services\Codes;
use App\Services\ContractStatus;
use Database\Factories\ClubFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Str;

/**
 * Club or academy (an academy is a club row with level "academy"; its members may have role club or academy).
 * Offers go live only once verification_status is "verified" (set by an admin).
 */
class Club extends Model
{
    /** @use HasFactory<ClubFactory> */
    use HasFactory, ValidatesCodes;

    protected $fillable = [
        'name', 'slug', 'country', 'city', 'federation', 'level', 'league', 'is_womens',
        'crest_primary', 'crest_secondary', 'emblem_path', 'website',
    ];

    protected $appends = ['continent'];

    protected array $codeFields = [
        'country' => 'countries',
        'level' => 'offer_levels',
        'verification_status' => 'club_verification_statuses',
    ];

    protected $attributes = ['verification_status' => 'pending'];

    protected function casts(): array
    {
        return [
            'is_womens' => 'boolean',
            'verified_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Club $club) {
            if (blank($club->slug)) {
                $base = Str::slug($club->name) ?: 'club';
                $slug = $base;
                $i = 2;
                while (static::where('slug', $slug)->exists()) {
                    $slug = $base.'-'.$i++;
                }
                $club->slug = $slug;
            }
        });

        // Administration part 3c (decisions.md 2026-12-28): career entries confirmed by a club count only while it is
        // verified and the only verified club with that name, so a change of status or name works their levels out again.
        static::saved(function (Club $club) {
            if ($club->wasChanged(['verification_status', 'name']) || ($club->wasRecentlyCreated && $club->isVerified())) {
                CareerConfirmation::refreshForClub($club->id, [ContractStatus::clubKey($club->name), ContractStatus::clubKey($club->getOriginal('name'))]);
            }
            // Trial days: attendance (decisions.md 2026-12-30): checks made at its trial days count only while it is verified.
            if ($club->wasChanged('verification_status')) {
                TrialDayCareerCheck::refreshForTrialDays(TrialDay::where('club_id', $club->id)->pluck('id')->all());
            }
        });
        static::deleting(function (Club $club) {
            $club->confirmedEntryIds = [
                ...CareerConfirmation::where('club_id', $club->id)->pluck('career_entry_id')->all(),
                ...TrialDayCareerCheck::whereIn('trial_day_registration_id', TrialDayRegistration::whereIn('trial_day_id', TrialDay::where('club_id', $club->id)->select('id'))->select('id'))
                    ->pluck('career_entry_id')->all(),
            ];
        });
        static::deleted(function (Club $club) {
            foreach (CareerEntry::whereIn('id', $club->confirmedEntryIds)->get() as $entry) {
                $entry->refreshVerificationLevel();
            }
            CareerConfirmation::refreshForClub($club->id, [ContractStatus::clubKey($club->name)]);
        });
    }

    /** Entries the club had decided on, kept while it is deleted (their confirmations go with it). */
    private array $confirmedEntryIds = [];

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'club_members')->withPivot('member_role')->withTimestamps();
    }

    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(ClubDocument::class);
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function reports(): MorphMany
    {
        return $this->morphMany(Report::class, 'reportable');
    }

    protected function continent(): Attribute
    {
        return Attribute::get(fn () => Codes::continentOf($this->country));
    }

    public function isVerified(): bool
    {
        return $this->verification_status === 'verified';
    }

    /** Admin decision. Writes the audit log. */
    public function verify(User $admin): void
    {
        $this->decide($admin, 'verified');
    }

    /** Rejecting hides the club's published offers (Q11, owner: yes). */
    public function reject(User $admin, ?string $note = null): void
    {
        $this->decide($admin, 'rejected', $note);
    }

    /** Takes verification away (back to pending); hides the club's published offers too (Q11). */
    public function unverify(User $admin, ?string $note = null): void
    {
        $this->decide($admin, 'pending', $note);
    }

    /**
     * A club the team refused is waiting again once its staff send a new proof document (ClubDocument::send,
     * decisions.md 2026-12-31): back on Administration › Verifications, where the team decides again. Not a team
     * decision: nothing in admin_decisions and no bell; audit club.pending_again by the member. Its offers stay as the
     * refusal left them (hidden; the club republishes them once verified, Q11). Only a refused club changes.
     */
    public function waitAgain(User $member): void
    {
        if ($this->verification_status !== 'rejected') {
            return;
        }
        $this->forceFill(['verification_status' => 'pending', 'verified_at' => null])->save();
        AuditLog::record($member, 'club.pending_again', $this, ['after' => 'new_document']);
    }

    /**
     * The club a member recruits for on Network › For clubs (talent search, shortlist, notes, invitations): their
     * first verified club, only for active club/academy accounts. Null: not allowed (guest, other role, suspended,
     * no club, or no verified club yet).
     */
    public static function recruitingFor(?User $user): ?self
    {
        if (! $user || ! $user->isClub() || $user->isSuspended()) {
            return null;
        }

        return $user->clubs()->where('verification_status', 'verified')->orderBy('clubs.id')->first();
    }

    public function isAcademy(): bool
    {
        return $this->level === 'academy';
    }

    /**
     * Q11 (owner: yes): when a club loses its verification, its published offers are hidden,
     * with the admin as actor (one audit row per offer). Called from decide() for every status
     * other than "verified". Re-verifying does NOT republish them: the club republishes itself.
     *
     * @return int number of offers hidden
     */
    public function hidePublishedOffers(User $admin, string $reason = 'club_not_verified'): int
    {
        $count = 0;
        foreach ($this->offers()->where('status', 'published')->get() as $offer) {
            $offer->hide($admin, $reason); // one by one through the model (audit row each)
            $count++;
        }

        return $count;
    }

    private function decide(User $admin, string $status, ?string $note = null): void
    {
        // A suspended admin account decides nothing (as the Administration page refuses it).
        if (! $admin->isActiveAdmin()) {
            throw new AuthorizationException('Only admins verify clubs.');
        }
        $this->forceFill([
            'verification_status' => $status,
            'verified_at' => $status === 'verified' ? now() : null,
            'verified_by' => $admin->id,
        ])->save();
        AuditLog::record($admin, "club.$status", $this, array_filter(['note' => $note]));

        if ($status !== 'verified') {
            $this->hidePublishedOffers($admin);
        }
    }
}
