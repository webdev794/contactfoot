<?php

namespace App\Models;

use App\Services\ProfilePhoto;
use App\Services\TypedText;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Network › Photographers: one photo of a photographer's portfolio (decisions.md 2026-12-31 "Photographers: portfolio").
 * The upload is re-saved by the server as a new JPEG (ProfilePhoto::reencode: type from the bytes, resized, no EXIF/GPS)
 * on the private disk, with a small copy for the cards; it is served only through PhotographerPortfolioController::photo,
 * which checks canBeSeenBy() on every request.
 *
 * Same principle as the Media rules (a separate table: Media "photo" rows are the members' single profile photo, and
 * Media::publiclyVisible() needs a player's or coach's adult date of birth, which photographer accounts don't have):
 * public ONLY through scopePubliclyVisible(): the photographer confirmed the photo shows no player under 18, the team
 * has not hidden it, and the profile is shown in the directory (listed, active photographer account) and not marked
 * "not confirmed" by the team. Hidden / shown again by the team only through hideByTeam() / showByTeam() (audit_log);
 * never mass-update hidden_at.
 */
class PortfolioItem extends Model
{
    protected $table = 'photographer_portfolio_items';

    /** Photos per photographer. */
    public const MAX_PER_PHOTOGRAPHER = 12;

    public const MAX_CAPTION = 120;

    public const MAX_REASON = 300;

    public const MIN_REASON = 3;

    public const FOLDER = 'portfolio';

    protected $fillable = ['caption'];

    /** "Copy my data": never the stored path or who in the team hid it. */
    protected $hidden = ['file_path', 'hidden_by'];

    protected function casts(): array
    {
        return [
            'no_minors_confirmed_at' => 'datetime',
            'hidden_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // One line, without direction controls or invisible characters (as the other one-line texts, B154 / B243).
        static::saving(function (PortfolioItem $item) {
            $caption = TypedText::clean(TypedText::withoutDirectionControls($item->caption));
            $item->caption = $caption === '' ? null : mb_substr($caption, 0, self::MAX_CAPTION);
        });

        // The files go with the row (the photo and its small copy), also when the account is erased (User deleting hook).
        static::deleted(function (PortfolioItem $item) {
            if ($item->file_path) {
                Storage::disk('local')->delete([$item->file_path, ProfilePhoto::smallPath($item->file_path)]);
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Use for EVERY public list of portfolio photos. */
    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->whereNull('hidden_at')
            ->whereNotNull('no_minors_confirmed_at')
            ->whereIn('user_id', PhotographerProfile::inDirectory()->whereNull('not_confirmed_at')->select('user_id'));
    }

    public function isPubliclyVisible(): bool
    {
        return self::publiclyVisible()->whereKey($this->id)->exists();
    }

    /** Public photos for everyone; the photographer and the active Contactfoot team see every one of them. */
    public function canBeSeenBy(?User $viewer): bool
    {
        if ($viewer !== null && ($viewer->id === $this->user_id || $viewer->isActiveAdmin())) {
            return true;
        }

        return $this->isPubliclyVisible();
    }

    /** The Contactfoot team hides the photo from everyone but the photographer (reason shown to the photographer). */
    public function hideByTeam(User $admin, string $reason): void
    {
        $this->ensureAdmin($admin);
        $this->hidden_at = now();
        $this->hidden_by = $admin->id;
        $this->hidden_reason = mb_substr($reason, 0, self::MAX_REASON);
        $this->save();
        AuditLog::record($admin, 'portfolio.hidden', $this, ['photographer_id' => $this->user_id, 'reason' => $this->hidden_reason]);
    }

    /** The team shows a photo it hid again (still public only by the rules of scopePubliclyVisible). */
    public function showByTeam(User $admin): void
    {
        $this->ensureAdmin($admin);
        $this->hidden_at = null;
        $this->hidden_by = null;
        $this->hidden_reason = null;
        $this->save();
        AuditLog::record($admin, 'portfolio.shown', $this, ['photographer_id' => $this->user_id]);
    }

    private function ensureAdmin(User $admin): void
    {
        if (! $admin->isActiveAdmin()) {
            throw new AuthorizationException('Only the Contactfoot team hides portfolio photos.');
        }
    }
}
