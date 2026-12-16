<?php

namespace App\Models;

use App\Models\Concerns\ValidatesCodes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

/**
 * An open sports scholarship (My space › Scholarships, myspace_scholarship.png): a university or college in
 * the USA or Canada, its level (NCAA D1/D2, NAIA, NJCAA, U Sports), full or partial funding and a deadline.
 * Listed by Contactfoot (club_id null; today only the prototype's demo rows, is_demo) or, later, posted by a
 * club/academy, shown only while that club is verified. Lists shown to anyone must use scopePubliclyVisible().
 */
class Scholarship extends Model
{
    use ValidatesCodes;

    protected $fillable = ['club_id', 'institution', 'country', 'level', 'funding', 'deadline', 'age_min', 'age_max', 'is_demo'];

    protected array $codeFields = [
        'country' => 'countries',
        'level' => 'scholarship_levels',
        'funding' => 'scholarship_funding',
    ];

    protected function casts(): array
    {
        return [
            'deadline' => 'date',
            'age_min' => 'integer',
            'age_max' => 'integer',
            'is_demo' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Scholarship $s) {
            if ($s->age_min !== null && $s->age_max !== null && $s->age_min > $s->age_max) {
                throw ValidationException::withMessages(['age_max' => 'age_max must be at least age_min.']);
            }
        });
    }

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    /** Deadline today or later and, when a club posted it, the club is verified (re-checked at read time). */
    public function isOpen(): bool
    {
        return $this->deadline !== null && $this->deadline->gte(today())
            && ($this->club_id === null || Club::whereKey($this->club_id)->where('verification_status', 'verified')->exists());
    }

    /** Use for EVERY list shown to players or guests. */
    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->whereDate('deadline', '>=', today())
            ->where(fn (Builder $q) => $q->whereNull('club_id')
                ->orWhereHas('club', fn (Builder $c) => $c->where('verification_status', 'verified')));
    }
}
