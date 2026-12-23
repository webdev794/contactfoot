<?php

namespace App\Models;

use App\Models\Concerns\AdminChecked;
use App\Models\Concerns\ValidatesCodes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Network › Licensed agents: an agent account's directory profile. Everything is declared by the agent; the directory
 * says "licence declared, not checked" until the Contactfoot team checks the licence on the Administration page:
 * "Licence checked by Contactfoot" (licence_checked_at) or "not confirmed" (licence_not_confirmed_at), see AdminChecked.
 * Changing the licence clears the check.
 */
class AgentProfile extends Model
{
    use AdminChecked, ValidatesCodes;

    // AdminChecked: the licence (number and issuer) is what the team checks.
    public const CHECKED_AT = 'licence_checked_at';

    public const CHECKED_BY = 'licence_checked_by';

    public const NOT_CONFIRMED_AT = 'licence_not_confirmed_at';

    public const CHECKED_FIELDS = ['licence_number', 'licence_body'];

    public const AUDIT_PREFIX = 'agent.licence_';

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
            'licence_not_confirmed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // An admin checked one licence: a changed licence must be checked again ("not confirmed" goes too).
        static::saving(fn (AgentProfile $profile) => $profile->clearCheckWhenChanged());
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

    /** "Licence checked by Contactfoot" (audit agent.licence_checked); the Administration page goes through AdminChecks. */
    public function markLicenceChecked(User $admin): void
    {
        $this->markCheckedBy($admin);
    }
}
