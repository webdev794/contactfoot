<?php

namespace App\Models;

use App\Models\Concerns\AdminChecked;
use App\Models\Concerns\HiddenByTeam;
use App\Models\Concerns\ValidatesCodes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Network › Photographers: a photographer account's directory profile. Everything is declared by the photographer
 * (name or studio, city, services, starting rate, delivery time); Contactfoot takes no payment. The directory says
 * "Profile declared, not checked" until the Contactfoot team checks it on the Administration page: "Profile checked by
 * Contactfoot" (checked_at) or "not confirmed" (not_confirmed_at), see AdminChecked. Changing the name, city or country
 * clears the check. No email/phone is ever shown: contact and booking
 * requests go through Messages. pro_requested_at: the photographer asked for the Photographer Pro plan (no payment
 * system yet; Plans page later).
 */
class PhotographerProfile extends Model
{
    use AdminChecked, HiddenByTeam, ValidatesCodes;

    // AdminChecked: the team checks that the studio exists where it says and the account belongs to it: its name, city
    // and country (what the Administration page shows, AdminChecks::version). A change of any of them clears the check
    // (B149). Services, rates and delivery time are the photographer's own offer, not checked.
    public const CHECKED_AT = 'checked_at';

    public const CHECKED_BY = 'checked_by';

    public const NOT_CONFIRMED_AT = 'not_confirmed_at';

    public const CHECKED_FIELDS = ['name', 'city', 'country'];

    public const AUDIT_PREFIX = 'photographer.';

    /** Delivery times offered in the form, in hours. */
    public const DELIVERY_HOURS = [24, 48, 72, 96, 120];

    /** Highest starting rate accepted (any currency). */
    public const MAX_RATE = 100_000_000;

    protected $fillable = [
        'user_id', 'name', 'city', 'country', 'services', 'rate_from', 'rate_currency', 'delivery_hours', 'listed',
    ];

    protected array $codeFields = [
        'country' => 'countries',
        'services' => 'photo_services',
        'rate_currency' => 'currencies',
    ];

    protected function casts(): array
    {
        return [
            'services' => 'array',
            'rate_from' => 'integer',
            'delivery_hours' => 'integer',
            'listed' => 'boolean',
            'pro_requested_at' => 'datetime',
            'pro_reviewed_at' => 'datetime',
            'checked_at' => 'datetime',
            'not_confirmed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // An admin checked one profile: a new name, city or country must be checked again ("not confirmed" stays).
        static::saving(function (PhotographerProfile $profile) {
            $profile->clearCheckWhenChanged();
            // Administration › Requests (part 3b): a Photographer Pro request withdrawn or sent again waits for the team again.
            if ($profile->isDirty('pro_requested_at')) {
                $profile->pro_review_status = null;
                $profile->pro_reviewed_at = null;
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Profiles shown in the public directory: listed, by a photographer account that is not suspended, not hidden by the
     * team (also their portfolio and "Book").
     */
    public function scopeInDirectory(Builder $query): Builder
    {
        return $query->where('listed', true)->whereNull('team_hidden_at')
            ->whereHas('user', fn (Builder $u) => $u->where('role', 'photographer')->where('status', '!=', 'suspended'));
    }

    public function isInDirectory(): bool
    {
        return self::inDirectory()->whereKey($this->id)->exists();
    }

    /** "Profile checked by Contactfoot" (audit photographer.checked); the Administration page goes through AdminChecks. */
    public function markChecked(User $admin): void
    {
        $this->markCheckedBy($admin);
    }
}
