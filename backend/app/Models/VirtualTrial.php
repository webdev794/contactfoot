<?php

namespace App\Models;

use App\Exceptions\TrialActionRefused;
use App\Models\Concerns\ValidatesCodes;
use App\Services\Codes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

/**
 * A virtual trial (myspace_virtualtrials.png): a club or academy asks for 2 to 6 filmed drills
 * (codes in packages/shared/src/codes/drills.json) and players answer with their own videos.
 * status: published | closed.
 *
 * Same safety rules as offers: only a verified club publishes, the club declares the trial free, and a
 * deadline is required (checked on every Eloquent save). Every list shown to players must use
 * scopePubliclyVisible(), which re-checks them at read time (a club that loses its verification
 * disappears at once). NEVER mass-update virtual_trials.status.
 */
class VirtualTrial extends Model
{
    use ValidatesCodes;

    public const MIN_DRILLS = 2;

    public const MAX_DRILLS = 6;

    protected $fillable = ['club_id', 'created_by', 'title', 'position', 'country', 'age_min', 'age_max', 'drills', 'deadline', 'free_trial_declared'];

    protected array $codeFields = [
        'position' => 'positions',
        'country' => 'countries',
        'drills' => 'drills',
        'status' => 'virtual_trial_statuses',
    ];

    protected $attributes = ['status' => 'published', 'free_trial_declared' => false];

    protected function casts(): array
    {
        return [
            'drills' => 'array',
            'deadline' => 'date',
            'published_at' => 'datetime',
            'free_trial_declared' => 'boolean',
            'age_min' => 'integer',
            'age_max' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (VirtualTrial $trial) {
            $drills = (array) $trial->drills;
            if (count($drills) < self::MIN_DRILLS || count($drills) > self::MAX_DRILLS || count(array_unique($drills)) !== count($drills)) {
                throw ValidationException::withMessages(['drills' => 'A virtual trial has 2 to 6 different drills.']);
            }
            if ($trial->position !== null && ! in_array($trial->position, Codes::positionsFor('player'), true)) {
                throw ValidationException::withMessages(['position' => 'A virtual trial is for a player position.']);
            }
            if ($trial->age_min !== null && $trial->age_max !== null && $trial->age_min > $trial->age_max) {
                throw ValidationException::withMessages(['age_max' => 'age_max must be at least age_min.']);
            }
            if ($trial->status === 'published' && $trial->isDirty(['status', 'free_trial_declared', 'deadline', 'club_id'])) {
                if ($reason = $trial->publishBlockReason()) {
                    throw new TrialActionRefused($reason);
                }
                $trial->published_at ??= now();
            }
        });
    }

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(VirtualTrialSubmission::class);
    }

    /** Same rules and codes as Offer::publishBlockReason(). */
    public function publishBlockReason(): ?string
    {
        $club = Club::find($this->club_id);
        if (! $club?->isVerified()) {
            return 'club_not_verified';
        }
        if (! $this->free_trial_declared) {
            return 'free_trial_not_declared';
        }
        if ($this->deadline === null) {
            return 'deadline_missing';
        }
        if ($this->deadline->lt(today())) {
            return 'deadline_passed';
        }

        return null;
    }

    /** The club stops taking videos (videos already sent stay for review). */
    public function close(): void
    {
        $this->forceFill(['status' => 'closed'])->save();
    }

    /** Open to players: published, free, verified club, deadline today or later (re-checked). */
    public function isOpen(): bool
    {
        return $this->status === 'published'
            && $this->free_trial_declared
            && $this->deadline !== null && $this->deadline->gte(today())
            && Club::whereKey($this->club_id)->where('verification_status', 'verified')->exists();
    }

    /** Use for EVERY list shown to players or guests. */
    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->where('status', 'published')
            ->where('free_trial_declared', true)
            ->whereDate('deadline', '>=', today())
            ->whereHas('club', fn (Builder $q) => $q->where('verification_status', 'verified'));
    }
}
