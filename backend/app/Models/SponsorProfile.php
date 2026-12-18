<?php

namespace App\Models;

use App\Models\Concerns\ValidatesCodes;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Network › Sponsors: a sponsor account's programme for players (brand, type, country, what players get). Everything
 * is declared by the sponsor; Contactfoot does not check sponsors yet, so the page says "Profile declared, not checked"
 * unless an admin marked it checked (checked_at, Administration page later). Changing the name clears the check.
 * No email/phone is ever shown: players apply on the page and the sponsor answers in Messages (safety rules there).
 * pack / pack_requested_at: the sponsor asked for a sponsor pack (no payment system yet; Plans page later).
 */
class SponsorProfile extends Model
{
    use ValidatesCodes;

    protected $fillable = ['user_id', 'name', 'kind', 'country', 'offer', 'listed'];

    protected array $codeFields = [
        'kind' => 'sponsor_kinds',
        'country' => 'countries',
        'pack' => 'sponsor_packs',
    ];

    protected function casts(): array
    {
        return [
            'listed' => 'boolean',
            'pack_requested_at' => 'datetime',
            'checked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (SponsorProfile $profile) {
            // An admin checked one profile: a new name must be checked again.
            if ($profile->exists && $profile->isDirty('name') && $profile->checked_at !== null) {
                $profile->checked_at = null;
                $profile->checked_by = null;
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function applications(): HasMany
    {
        return $this->hasMany(SponsorApplication::class);
    }

    /** Profiles shown on the page: listed, by a sponsor account that is not suspended. */
    public function scopeInDirectory(Builder $query): Builder
    {
        return $query->where('listed', true)
            ->whereHas('user', fn (Builder $u) => $u->where('role', 'sponsor')->where('status', '!=', 'suspended'));
    }

    public function isInDirectory(): bool
    {
        return self::inDirectory()->whereKey($this->id)->exists();
    }

    public function markChecked(User $admin): void
    {
        if (! $admin->isAdmin()) {
            throw new AuthorizationException('Only admins check sponsor profiles.');
        }
        $this->forceFill(['checked_at' => now(), 'checked_by' => $admin->id])->save();
        AuditLog::record($admin, 'sponsor.checked', $this);
    }
}
