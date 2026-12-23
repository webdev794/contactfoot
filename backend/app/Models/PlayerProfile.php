<?php

namespace App\Models;

use App\Models\Concerns\ValidatesCodes;
use App\Services\Codes;
use App\Services\TypedText;
use Database\Factories\PlayerProfileFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

/** The player passport. Age is computed from date_of_birth (never stored). */
class PlayerProfile extends Model
{
    /** @use HasFactory<PlayerProfileFactory> */
    use HasFactory, ValidatesCodes;

    /** Points per filled item; total 100. See completenessItems(). */
    public const COMPLETENESS_WEIGHTS = [
        'name' => 5, 'position' => 10, 'strong_foot' => 5, 'date_of_birth' => 10, 'height_cm' => 5,
        'origin_country' => 5, 'residence_country' => 5, 'current_club' => 5, 'bio' => 10,
        'career_entry' => 10, 'video' => 20, 'photo' => 10,
    ];

    protected $fillable = [
        'user_id', 'name', 'position', 'strong_foot', 'date_of_birth', 'height_cm', 'origin_country',
        'second_nationality', 'residence_country', 'bio', 'video_url', 'current_club', 'plan', 'sex', 'in_talent_search',
    ];

    protected $appends = ['age'];

    protected array $codeFields = [
        'position' => 'positions',
        'strong_foot' => 'strong_foot',
        'origin_country' => 'countries',
        'second_nationality' => 'countries',
        'residence_country' => 'countries',
        'plan' => 'plans',
        'sex' => 'player_sexes',
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'height_cm' => 'integer',
            'completeness' => 'integer',
            'in_talent_search' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (PlayerProfile $profile) {
            if ($profile->position !== null && ! in_array($profile->position, Codes::positionsFor('player'), true)) {
                throw ValidationException::withMessages(['position' => 'A player position is required, not a coach speciality.']);
            }
            $profile->completeness = $profile->calculateCompleteness();
        });

        // Minors' media is never public: if a saved date of birth makes the user a minor, lock it down.
        static::saved(function (PlayerProfile $profile) {
            if ($profile->isMinor()) {
                Media::where('user_id', $profile->user_id)->where('visibility', 'public')
                    ->update(['visibility' => 'verified_clubs']);
            }
            // B97: guardian requests are never shown to an under-18.
            if ($profile->wasChanged('date_of_birth') || ($profile->wasRecentlyCreated && $profile->date_of_birth !== null)) {
                GuardianInvitation::forgetBellsIfMinor($profile->user_id);
            }
            // B137: the contract status is shown to verified clubs (Compare players, Free agents) only for an adult who
            // chose it (ValueSetting::shareableFor, ContractStatus). A passport saved under 18 or without a date of birth
            // (e.g. an adult date corrected to the real, under-18 one) withdraws the choice, so it never switches itself
            // back on at 18.
            if ($profile->date_of_birth === null || $profile->isMinor()) {
                ValueSetting::where('user_id', $profile->user_id)->where('contract_visible_to_clubs', true)
                    ->update(['contract_visible_to_clubs' => false]);
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function careerEntries(): HasMany
    {
        return $this->hasMany(CareerEntry::class)->orderByDesc('year');
    }

    protected function age(): Attribute
    {
        return Attribute::get(fn () => $this->date_of_birth?->age);
    }

    public function isMinor(): bool
    {
        return $this->age !== null && $this->age < User::ADULT_AGE;
    }

    /**
     * The name shown to other members (Compare players, Free agents): the passport name, else the account name, without
     * invisible or direction-control characters (B138: a typed override or pop-directional-isolate can't turn the rest
     * of a picker option or a card line around).
     */
    public function displayName(): string
    {
        return TypedText::clean($this->name) ?: TypedText::clean($this->user?->name);
    }

    /**
     * Network › For clubs talent search (verified clubs only): players who chose to be found (in_talent_search),
     * with a date of birth (without one they could be under 18: never listed), on an active player account.
     * Q18 (2026-12-17): adults are in by default; under-18s only once a guardian has given consent (the same
     * consented-guardian link Messages needs before a club may write to them, B50).
     */
    public function scopeInTalentSearch(Builder $query): Builder
    {
        return $query->where('in_talent_search', true)
            ->whereNotNull('date_of_birth')
            ->where(fn (Builder $q) => $q
                // 18 or older today (same as isMinor(): age from the date of birth).
                ->whereDate('date_of_birth', '<=', today()->subYears(User::ADULT_AGE)->toDateString())
                ->orWhereIn('user_id', Guardian::counting()->select('minor_user_id')))
            ->whereHas('user', fn (Builder $q) => $q->where('role', 'player')->where('status', 'active'));
    }

    /** @return array<string, bool> item => filled */
    public function completenessItems(): array
    {
        $media = $this->user_id ? Media::where('user_id', $this->user_id) : null;

        return [
            'name' => filled($this->name),
            'position' => filled($this->position),
            'strong_foot' => filled($this->strong_foot),
            'date_of_birth' => filled($this->date_of_birth),
            'height_cm' => filled($this->height_cm),
            'origin_country' => filled($this->origin_country),
            'residence_country' => filled($this->residence_country),
            'current_club' => filled($this->current_club),
            'bio' => filled($this->bio),
            'career_entry' => $this->exists && $this->careerEntries()->exists(),
            'video' => $media ? (clone $media)->where('kind', 'video')->exists() : false,
            'photo' => $media ? (clone $media)->where('kind', 'photo')->exists() : false,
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

    /** Recalculate and store; called when career entries or media change. */
    public function refreshCompleteness(): void
    {
        $value = $this->calculateCompleteness();
        if ($value !== $this->completeness) {
            $this->completeness = $value;
            $this->saveQuietly();
        }
    }
}
