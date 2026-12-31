<?php

namespace App\Models;

use App\Models\Concerns\AdminChecked;
use App\Models\Concerns\HiddenByTeam;
use App\Models\Concerns\ValidatesCodes;
use App\Services\Codes;
use App\Services\TypedText;
use Database\Factories\CoachProfileFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The coach passport: licence is declared by the coach and checked by the Contactfoot team on the Administration page
 * ("Licence checked by Contactfoot", licence_checked_at, or "not confirmed", licence_not_confirmed_at: AdminChecked).
 * Network › Coaches shows the profiles of coaches who chose to appear (listed), never under-18s.
 */
class CoachProfile extends Model
{
    /** @use HasFactory<CoachProfileFactory> */
    use AdminChecked, HasFactory, HiddenByTeam, ValidatesCodes;

    // AdminChecked: the team checks the declared licence of the coach named on the cards (displayName(): the passport's
    // name, or the account's while the passport has none). A new passport name clears the check as a new licence does,
    // and so does every new account name (User; B148: else a checked coach could take a well-known coach's name and
    // keep the badge). "Not confirmed" stays until the team decides again.
    public const CHECKED_AT = 'licence_checked_at';

    public const CHECKED_BY = 'licence_checked_by';

    public const NOT_CONFIRMED_AT = 'licence_not_confirmed_at';

    public const CHECKED_FIELDS = ['name', 'declared_licence'];

    public const AUDIT_PREFIX = 'coach.licence_';

    /** Points per filled item; total 100. Computed on the fly (no column), see completenessItems(). */
    public const COMPLETENESS_WEIGHTS = [
        'name' => 5, 'speciality' => 15, 'declared_licence' => 15, 'languages' => 10, 'availability' => 10,
        'date_of_birth' => 10, 'origin_country' => 5, 'residence_country' => 5, 'current_club' => 5, 'bio' => 10,
        'video' => 10,
    ];

    protected $fillable = [
        'user_id', 'name', 'declared_licence', 'speciality', 'languages', 'availability', 'date_of_birth',
        'origin_country', 'residence_country', 'bio', 'current_club', 'plan', 'availability_status', 'listed',
        // Football › Women's football: the coach coaches in women's football (declared, shown on /coaches and /womens-football).
        'womens_football',
    ];

    protected $appends = ['age', 'licence_checked', 'licence_not_confirmed'];

    /** The public Coach CV link is never serialised ("Copy my data" says only whether sharing is on, decisions.md 2026-12-30). */
    protected $hidden = ['cv_token'];

    /** Length of a Coach CV token (letters and digits, unguessable; as the player card). */
    public const CV_TOKEN_LENGTH = 32;

    protected array $codeFields = [
        'speciality' => 'positions',
        'languages' => 'languages',
        'origin_country' => 'countries',
        'residence_country' => 'countries',
        'plan' => 'plans',
        'availability_status' => 'coach_availability',
    ];

    protected function casts(): array
    {
        return [
            'languages' => 'array',
            'date_of_birth' => 'date',
            'licence_checked_at' => 'datetime',
            'licence_not_confirmed_at' => 'datetime',
            'cv_shared_at' => 'datetime',
            'listed' => 'boolean',
            'womens_football' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (CoachProfile $profile) {
            if ($profile->speciality !== null && ! in_array($profile->speciality, Codes::positionsFor('coach'), true)) {
                throw ValidationException::withMessages(['speciality' => 'A coach speciality must be a coach position.']);
            }
            // Under-18 coaches are never shown in the public directory.
            if ($profile->listed && $profile->isMinor()) {
                $profile->listed = false;
            }
            // Coach CV: only for coaches 18 and over by date of birth. A passport saved under 18 or without a date of
            // birth turns sharing off, so the link never comes back by itself (read-time rule too: findCv).
            if ($profile->cv_token !== null && ! $profile->canShareCv()) {
                $profile->cv_token = null;
                $profile->cv_shared_at = null;
            }
            // An admin checked one licence: a changed licence or name must be checked again ("not confirmed" stays).
            $profile->clearCheckWhenChanged();
        });

        // Minors' media is never public (same lock as PlayerProfile).
        static::saved(function (CoachProfile $profile) {
            if ($profile->isMinor()) {
                Media::where('user_id', $profile->user_id)->where('visibility', 'public')
                    ->update(['visibility' => 'verified_clubs']);
            }
            // B97: guardian requests are never shown to an under-18.
            if ($profile->wasChanged('date_of_birth') || ($profile->wasRecentlyCreated && $profile->date_of_birth !== null)) {
                GuardianInvitation::forgetBellsIfMinor($profile->user_id);
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function licenceCheckedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'licence_checked_by');
    }

    /**
     * My career for coaches (decisions.md 2026-12-24): the coach's coaching career, roles still held first, then the
     * latest years. Shown on Network › Coaches with the passport when it is listed there (never an under-18).
     */
    public function careerEntries(): HasMany
    {
        return $this->hasMany(CoachCareerEntry::class)->inCareerOrder();
    }

    /** Diplomas and licences beyond the main licence (decisions.md 2026-12-30), the latest year first. */
    public function diplomas(): HasMany
    {
        return $this->hasMany(CoachDiploma::class)->orderByDesc('year')->orderByDesc('id');
    }

    /** The public Coach CV may be shared: a known date of birth, 18 or over. */
    public function canShareCv(): bool
    {
        return $this->date_of_birth !== null && ! $this->isMinor();
    }

    /** Turns sharing on (keeps the link when it is already on). The caller checks the account (coach, not suspended). */
    public function shareCv(): void
    {
        if ($this->cv_token === null) {
            $this->newCvLink();
        }
    }

    /** A new link: the old one stops working at once. */
    public function newCvLink(): void
    {
        if (! $this->canShareCv()) {
            throw new AuthorizationException('Only coaches 18 and over share a public CV.');
        }
        do {
            $token = Str::random(self::CV_TOKEN_LENGTH);
        } while (self::where('cv_token', $token)->exists());
        $this->forceFill(['cv_token' => $token, 'cv_shared_at' => $this->cv_shared_at ?? now()])->save();
    }

    /** Sharing off: the link stops working at once. */
    public function stopSharingCv(): void
    {
        $this->forceFill(['cv_token' => null, 'cv_shared_at' => null])->save();
    }

    /**
     * The passport behind a public Coach CV link, or null (404): read-time rules whatever the columns say — sharing on, an
     * active coach account (suspended: 404 until reactivated), 18 or over by date of birth today, not hidden by the
     * Contactfoot team (the link works again once the team shows the profile again); exact token match.
     */
    public static function findCv(string $token): ?self
    {
        if (strlen($token) !== self::CV_TOKEN_LENGTH || ! ctype_alnum($token)) {
            return null;
        }
        $profile = self::where('cv_token', $token)->whereNull('team_hidden_at')
            ->whereHas('user', fn (Builder $q) => $q->where('role', 'coach')->where('status', 'active'))
            ->with('user')->first();

        return $profile !== null && hash_equals((string) $profile->cv_token, $token) && $profile->canShareCv() ? $profile : null;
    }

    protected function age(): Attribute
    {
        return Attribute::get(fn () => $this->date_of_birth?->age);
    }

    /**
     * The coach's name wherever others see it (Network › Coaches, Women's football, a club's applicants, the
     * Administration page; the coach's own Home card): the passport's name, else the account's, without invisible or
     * direction-control characters (TypedText::clean). One rule everywhere (re-opened B148): a passport named "0" is a
     * name, never "no name" (PHP's `?:` read it as empty and showed the account's name, which the check did not follow).
     */
    public function displayName(): string
    {
        $own = TypedText::clean($this->name);

        return $own !== '' ? $own : TypedText::clean($this->user?->name);
    }

    protected function licenceChecked(): Attribute
    {
        return Attribute::get(fn () => $this->licence_checked_at !== null);
    }

    /** The Contactfoot team could not confirm the licence (Administration page). */
    protected function licenceNotConfirmed(): Attribute
    {
        return Attribute::get(fn () => $this->licence_not_confirmed_at !== null);
    }

    /**
     * Profiles shown on Network › Coaches: listed, by a coach account that is not suspended, not under 18 (a coach
     * without a date of birth is shown: the under-18 rules for unknown ages apply to players), not hidden by the
     * Contactfoot team after a report (HiddenByTeam).
     */
    public function scopeInDirectory(Builder $query): Builder
    {
        return $query->where('listed', true)->whereNull('team_hidden_at')
            // whereDate: dates are stored with a time ("2008-12-17 00:00:00"), so a plain string compare left a coach
            // out on their 18th birthday (B66).
            ->where(fn (Builder $q) => $q->whereNull('date_of_birth')->orWhereDate('date_of_birth', '<=', today()->subYears(User::ADULT_AGE)->toDateString()))
            ->whereHas('user', fn (Builder $u) => $u->where('role', 'coach')->where('status', '!=', 'suspended'));
    }

    public function isMinor(): bool
    {
        return $this->age !== null && $this->age < User::ADULT_AGE;
    }

    /** @return array<string, bool> item => filled */
    public function completenessItems(): array
    {
        return [
            'name' => filled($this->name),
            'speciality' => filled($this->speciality),
            'declared_licence' => filled($this->declared_licence),
            'languages' => ! empty($this->languages),
            'availability' => filled($this->availability),
            'date_of_birth' => filled($this->date_of_birth),
            'origin_country' => filled($this->origin_country),
            'residence_country' => filled($this->residence_country),
            'current_club' => filled($this->current_club),
            'bio' => filled($this->bio),
            'video' => $this->user_id ? Media::where('user_id', $this->user_id)->where('kind', 'video')->exists() : false,
        ];
    }

    public function calculateCompleteness(): int
    {
        $score = 0;
        foreach ($this->completenessItems() as $item => $filled) {
            $score += $filled ? self::COMPLETENESS_WEIGHTS[$item] : 0;
        }

        return min(100, $score);
    }

    /** "Licence checked by Contactfoot" (audit coach.licence_checked); the Administration page goes through AdminChecks. */
    public function markLicenceChecked(User $admin): void
    {
        $this->markCheckedBy($admin);
    }
}
