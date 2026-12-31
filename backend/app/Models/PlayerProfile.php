<?php

namespace App\Models;

use App\Models\Concerns\HiddenByTeam;
use App\Models\Concerns\ValidatesCodes;
use App\Services\Codes;
use App\Services\ContractBells;
use App\Services\TypedText;
use Database\Factories\PlayerProfileFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The player passport. Age is computed from date_of_birth (never stored). */
class PlayerProfile extends Model
{
    /** @use HasFactory<PlayerProfileFactory> */
    use HasFactory, HiddenByTeam, ValidatesCodes;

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

    /** The public card link is never serialised ("Copy my data" says only whether sharing is on, decisions.md 2026-12-28). */
    protected $hidden = ['card_token'];

    /** Length of a card token (letters and digits: about 190 bits, unguessable). */
    public const CARD_TOKEN_LENGTH = 32;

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
            'card_shared_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (PlayerProfile $profile) {
            if ($profile->position !== null && ! in_array($profile->position, Codes::positionsFor('player'), true)) {
                throw ValidationException::withMessages(['position' => 'A player position is required, not a coach speciality.']);
            }
            $profile->completeness = $profile->calculateCompleteness();
            // Shareable player card: only for players 18 and over by date of birth. A passport saved under 18 (a date of
            // birth corrected) turns sharing off, so the link never comes back by itself (read-time rule too: findCard).
            if ($profile->card_token !== null && ! $profile->canShareCard()) {
                $profile->card_token = null;
                $profile->card_shared_at = null;
            }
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
            // Free agents: back in the talent search (or 18 now, or shown again by the team) with a status waiting for the
            // club: one bell to its staff.
            if ($profile->wasChanged(['in_talent_search', 'date_of_birth', 'team_hidden_at']) || $profile->wasRecentlyCreated) {
                ContractBells::waitingFor($profile->user_id);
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

    /** The public player card may be shared: a known date of birth, 18 or over (under-18s never get a public card). */
    public function canShareCard(): bool
    {
        return $this->date_of_birth !== null && ! $this->isMinor();
    }

    /** Turns sharing on (keeps the link when it is already on). The caller checks the account (player, not suspended). */
    public function shareCard(): void
    {
        if ($this->card_token === null) {
            $this->newCardLink();
        }
    }

    /** A new link: the old one stops working at once. */
    public function newCardLink(): void
    {
        if (! $this->canShareCard()) {
            throw new AuthorizationException('Only players 18 and over share a public card.');
        }
        $this->forceFill(['card_token' => self::newCardToken(), 'card_shared_at' => $this->card_shared_at ?? now()])->save();
    }

    /** Sharing off: the link stops working at once. */
    public function stopSharingCard(): void
    {
        $this->forceFill(['card_token' => null, 'card_shared_at' => null])->save();
    }

    private static function newCardToken(): string
    {
        do {
            $token = Str::random(self::CARD_TOKEN_LENGTH);
        } while (self::where('card_token', $token)->exists());

        return $token;
    }

    /**
     * The passport behind a public card link, or null (the page answers 404): read-time rules, whatever the columns say —
     * sharing on, an active player account (suspended: 404, the link works again after a reactivation), 18 or over by
     * date of birth today (a token of someone now under 18 never shows), not hidden by the Contactfoot team after a
     * report (the link works again once the team shows the profile again).
     */
    public static function findCard(string $token): ?self
    {
        if (strlen($token) !== self::CARD_TOKEN_LENGTH || ! ctype_alnum($token)) {
            return null;
        }
        $profile = self::where('card_token', $token)->whereNull('team_hidden_at')
            ->whereHas('user', fn (Builder $q) => $q->where('role', 'player')->where('status', 'active'))
            ->with('user')->first();

        // Exact match (a case-insensitive database collation must not let a look-alike token in).
        return $profile !== null && hash_equals((string) $profile->card_token, $token) && $profile->canShareCard() ? $profile : null;
    }

    /**
     * Network › For clubs talent search (verified clubs only): players who chose to be found (in_talent_search),
     * with a date of birth (without one they could be under 18: never listed), on an active player account.
     * Q18 (2026-12-17): adults are in by default; under-18s only once a guardian has given consent (the same
     * consented-guardian link Messages needs before a club may write to them, B50). Never while the Contactfoot team
     * hides the profile after a report (HiddenByTeam): For clubs, Free agents, Compare players, Women's football…
     */
    public function scopeInTalentSearch(Builder $query): Builder
    {
        return $query->where('in_talent_search', true)->whereNull('team_hidden_at')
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
