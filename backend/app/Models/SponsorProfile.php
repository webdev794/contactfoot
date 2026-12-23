<?php

namespace App\Models;

use App\Models\Concerns\AdminChecked;
use App\Models\Concerns\ValidatesCodes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Network › Sponsors: a sponsor account's programme for players (brand, type, country, what players get). Everything
 * is declared by the sponsor; the page says "Profile declared, not checked" until the Contactfoot team checks it on the
 * Administration page: "Profile checked by Contactfoot" (checked_at) or "not confirmed" (not_confirmed_at), see
 * AdminChecked. Changing the name, type, country or text ("What players get") clears the check.
 * No email/phone is ever shown: players apply on the page and the sponsor answers in Messages (safety rules there).
 * pack / pack_requested_at: the sponsor asked for a sponsor pack (no payment system yet; Plans page later).
 */
class SponsorProfile extends Model
{
    use AdminChecked, ValidatesCodes;

    // AdminChecked: the team checks the brand and the account (its name) and reads the programme the page shows: type,
    // country and text (AdminChecks::version). A change of any of them clears the check (B149): a text the team never
    // read never sits under "Profile checked by Contactfoot" (the rule-based checker misses some money requests, B84,
    // B89; holding new texts until the team reads them is Administration part 2).
    public const CHECKED_AT = 'checked_at';

    public const CHECKED_BY = 'checked_by';

    public const NOT_CONFIRMED_AT = 'not_confirmed_at';

    public const CHECKED_FIELDS = ['name', 'kind', 'country', 'offer'];

    public const AUDIT_PREFIX = 'sponsor.';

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
            'not_confirmed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // An admin checked one profile: a new name, type, country or text must be checked again ("not confirmed" goes too).
        static::saving(fn (SponsorProfile $profile) => $profile->clearCheckWhenChanged());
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

    /** "Profile checked by Contactfoot" (audit sponsor.checked); the Administration page goes through AdminChecks. */
    public function markChecked(User $admin): void
    {
        $this->markCheckedBy($admin);
    }
}
