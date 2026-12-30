<?php

namespace App\Models;

use App\Models\Concerns\ValidatesCodes;
use App\Services\ProfilePhoto;
use App\Services\Video\VideoStorage;
use Database\Factories\MediaFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * A video (Cloudflare Stream id in video_uid, or file_path on the private disk with the "local" video
 * driver, see App\Services\Video) or photo (file_path on the private disk).
 * visibility: public | verified_clubs. A minor's media is always forced to verified_clubs on save.
 *
 * NEVER mass-update media.visibility (Media::query()->update(), DB::table()): that skips the lock.
 * Public lists must use scopePubliclyVisible(), which re-checks the owner's age from the date of
 * birth whatever the column says. Owners whose age is unknown are treated as possible minors.
 */
class Media extends Model
{
    /** @use HasFactory<MediaFactory> */
    use HasFactory, ValidatesCodes;

    protected $table = 'media';

    protected $fillable = ['user_id', 'kind', 'video_uid', 'file_path', 'category', 'title', 'visibility', 'duration_seconds'];

    protected array $codeFields = [
        'kind' => 'media_kinds',
        'category' => 'media_categories',
        'visibility' => 'media_visibility',
    ];

    protected $attributes = ['visibility' => 'verified_clubs'];

    protected function casts(): array
    {
        return ['duration_seconds' => 'integer'];
    }

    protected static function booted(): void
    {
        static::saving(function (Media $media) {
            if ($media->visibility === 'public' && $media->user?->isMinor()) {
                $media->visibility = 'verified_clubs';
            }
        });

        $refresh = fn (Media $media) => PlayerProfile::where('user_id', $media->user_id)->first()?->refreshCompleteness();
        static::created($refresh);
        static::deleted($refresh);

        // Remove the file with the row (videos through their driver, photos from the private disk).
        static::deleted(function (Media $media) {
            if ($media->kind === 'video') {
                app(VideoStorage::class)->driverFor($media)?->delete($media);
            } elseif ($media->file_path) {
                Storage::disk('local')->delete($media->kind === 'photo'
                    ? [$media->file_path, ProfilePhoto::smallPath($media->file_path)] // with its small copy for lists
                    : $media->file_path);
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Public only when marked public AND the owner is a known adult (age from date of birth). */
    public function isPublic(): bool
    {
        $age = $this->user?->age();

        return $this->visibility === 'public' && $age !== null && $age >= User::ADULT_AGE;
    }

    /** Use for EVERY public list of media (same rule as isPublic(), in SQL). */
    public function scopePubliclyVisible(Builder $query): Builder
    {
        $adultBorn = today()->subYears(User::ADULT_AGE)->toDateString(); // born on or before = 18+

        return $query->where('visibility', 'public')
            ->where(function (Builder $q) use ($adultBorn) {
                $q->whereIn('user_id', PlayerProfile::whereDate('date_of_birth', '<=', $adultBorn)->select('user_id'))
                    ->orWhereIn('user_id', CoachProfile::whereDate('date_of_birth', '<=', $adultBorn)->select('user_id'));
            })
            // a player profile with no or a minor's date of birth wins over an adult coach profile
            ->whereNotIn('user_id', PlayerProfile::where(fn ($q) => $q->whereNull('date_of_birth')
                ->orWhereDate('date_of_birth', '>', $adultBorn))->select('user_id'));
    }
}
