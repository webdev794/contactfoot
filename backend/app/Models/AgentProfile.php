<?php

namespace App\Models;

use App\Models\Concerns\ValidatesCodes;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Network › Licensed agents: an agent account's directory profile. Everything is declared by the agent; Contactfoot
 * does not check licences yet, so the directory says "licence declared, not checked" unless an admin marked the
 * licence as checked (licence_checked_at, Administration page later). Changing the licence clears the check.
 */
class AgentProfile extends Model
{
    use ValidatesCodes;

    public const MAX_WORK_COUNTRIES = 3;

    protected $fillable = [
        'user_id', 'country', 'work_countries', 'languages', 'other_languages', 'licence_number', 'licence_body',
        'specialities', 'represents_minors', 'listed',
    ];

    protected array $codeFields = [
        'country' => 'countries',
        'work_countries' => 'countries',
        'languages' => 'languages',
    ];

    protected function casts(): array
    {
        return [
            'work_countries' => 'array',
            'languages' => 'array',
            'represents_minors' => 'boolean',
            'listed' => 'boolean',
            'licence_checked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (AgentProfile $profile) {
            // An admin checked one licence: a changed licence must be checked again.
            if ($profile->exists && $profile->isDirty(['licence_number', 'licence_body']) && $profile->licence_checked_at !== null) {
                $profile->licence_checked_at = null;
                $profile->licence_checked_by = null;
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Profiles shown in the public directory: listed, by an agent account that is not suspended. */
    public function scopeInDirectory(Builder $query): Builder
    {
        return $query->where('listed', true)
            ->whereHas('user', fn (Builder $u) => $u->where('role', 'agent')->where('status', '!=', 'suspended'));
    }

    public function markLicenceChecked(User $admin): void
    {
        if (! $admin->isAdmin()) {
            throw new AuthorizationException('Only admins check licences.');
        }
        $this->forceFill(['licence_checked_at' => now(), 'licence_checked_by' => $admin->id])->save();
        AuditLog::record($admin, 'agent.licence_checked', $this);
    }
}
