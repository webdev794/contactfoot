<?php

namespace App\Models;

use App\Models\Concerns\ValidatesCodes;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

/** The coach passport: licence is declared by the coach and checked by an admin (licence_checked_at). */
class CoachProfile extends Model
{
    /** @use HasFactory<\Database\Factories\CoachProfileFactory> */
    use HasFactory, ValidatesCodes;

    protected $fillable = [
        'user_id', 'name', 'declared_licence', 'speciality', 'languages', 'availability', 'date_of_birth',
        'origin_country', 'residence_country', 'bio', 'current_club', 'plan',
    ];

    protected $appends = ['age', 'licence_checked'];

    protected array $codeFields = [
        'speciality' => 'positions',
        'languages' => 'languages',
        'origin_country' => 'countries',
        'residence_country' => 'countries',
        'plan' => 'plans',
    ];

    protected function casts(): array
    {
        return [
            'languages' => 'array',
            'date_of_birth' => 'date',
            'licence_checked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (CoachProfile $profile) {
            if ($profile->speciality !== null && ! in_array($profile->speciality, \App\Services\Codes::positionsFor('coach'), true)) {
                throw ValidationException::withMessages(['speciality' => 'A coach speciality must be a coach position.']);
            }
        });

        // Minors' media is never public (same lock as PlayerProfile).
        static::saved(function (CoachProfile $profile) {
            if ($profile->age !== null && $profile->age < User::ADULT_AGE) {
                Media::where('user_id', $profile->user_id)->where('visibility', 'public')
                    ->update(['visibility' => 'verified_clubs']);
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

    protected function age(): Attribute
    {
        return Attribute::get(fn () => $this->date_of_birth?->age);
    }

    protected function licenceChecked(): Attribute
    {
        return Attribute::get(fn () => $this->licence_checked_at !== null);
    }

    public function markLicenceChecked(User $admin): void
    {
        if (! $admin->isAdmin()) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Only admins check licences.');
        }
        $this->forceFill(['licence_checked_at' => now(), 'licence_checked_by' => $admin->id])->save();
        AuditLog::record($admin, 'coach.licence_checked', $this);
    }
}
