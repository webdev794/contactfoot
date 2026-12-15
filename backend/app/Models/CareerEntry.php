<?php

namespace App\Models;

use App\Models\Concerns\ValidatesCodes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A season (club), academy year, call-up or award. title = the player's "Details" line; season = "2025/26"
 * or "2019/2022" when it spans years. verification_level: declared | trial_day | club_confirmed.
 */
class CareerEntry extends Model
{
    /** @use HasFactory<\Database\Factories\CareerEntryFactory> */
    use HasFactory, ValidatesCodes;

    protected $fillable = [
        'player_profile_id', 'year', 'season', 'type', 'club_name', 'title', 'matches', 'goals', 'assists',
    ];

    protected array $codeFields = [
        'type' => 'career_entry_types',
        'verification_level' => 'verification_levels',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'matches' => 'integer',
            'goals' => 'integer',
            'assists' => 'integer',
            'verification_requested_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        $refresh = fn (CareerEntry $entry) => $entry->playerProfile?->refreshCompleteness();
        static::saved($refresh);
        static::deleted($refresh);
    }

    public function playerProfile(): BelongsTo
    {
        return $this->belongsTo(PlayerProfile::class);
    }

    public function requestVerification(): void
    {
        $this->forceFill(['verification_requested_at' => now()])->save();
    }

    /** Set by the club (club_confirmed) or after a trial day (trial_day); not fillable by the player. */
    public function setVerificationLevel(string $level): void
    {
        $this->forceFill(['verification_level' => $level])->save();
    }
}
