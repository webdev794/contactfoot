<?php

namespace App\Models;

use App\Models\Concerns\ValidatesCodes;
use App\Notifications\CommunityPostHidden;
use App\Services\ScamSignals;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Network › Community: a post (plain text, one category) by a signed-in adult member, or by club staff for their
 * verified club. Safety rules (the product's promise that a young player can't be scammed or contacted unsafely):
 * - Under-18s and players without a date of birth don't post (Conversation::isProtected, B50); they read, like and
 *   report. A consented guardian counts as an adult without one (Q19). There is no contact button on posts, so no
 *   conversation ever starts from Community.
 * - Rule-based warning signs (ScamSignals = offerChecker.ts, not AI) are stored when posting; medium/high risk or
 *   contact details set flagged_at for the moderators, and readers see the warning under the post.
 * - A report for money or for a minor at risk, or reports from REPORTS_TO_HIDE different people, hide the post
 *   pending review (like offers reported for asking money).
 * status changes ONLY through the methods below (they write audit_log); never mass-update community_posts.status with
 * the query builder. Public lists use scopeVisible() (re-checked at read time).
 */
class CommunityPost extends Model
{
    use ValidatesCodes;

    public const MAX_LENGTH = 1000;

    /** Different people reporting the same post (any reason) hide it pending review. */
    public const REPORTS_TO_HIDE = 3;

    /** Report reasons that hide the post at once, pending review. */
    public const HIDING_REPORT_TYPES = ['asks_for_money', 'minor_safety'];

    protected $fillable = ['category', 'body'];

    protected array $codeFields = [
        'category' => 'community_categories',
        'status' => 'community_post_statuses',
    ];

    protected $attributes = ['status' => 'published'];

    protected function casts(): array
    {
        return [
            'flags' => 'array',
            'flagged_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    /** The author; null once they erased their account (reported or flagged posts are kept, B79). */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    public function likes(): HasMany
    {
        return $this->hasMany(CommunityPostLike::class);
    }

    public function reports(): MorphMany
    {
        return $this->morphMany(Report::class, 'reportable');
    }

    // ---- Who may post -----------------------------------------------------

    /** The verified club that club staff post for (null for everyone else). */
    public static function clubOf(User $user): ?Club
    {
        return $user->isClub() ? $user->clubs()->where('verification_status', 'verified')->orderBy('clubs.id')->first() : null;
    }

    /**
     * Why $user may not post, null when allowed. Codes (community.errors.*): suspended; minor (under 18);
     * no_birth_date (a player without a date of birth could be under 18; not a consented guardian, Q19);
     * club_unverified (club staff without a verified club: no one posts in the name of a club that isn't checked).
     */
    public static function postBlockReason(User $user): ?string
    {
        return match (true) {
            $user->isSuspended() => 'suspended',
            $user->isMinor() => 'minor',
            Conversation::isProtected($user) => 'no_birth_date',
            $user->isClub() && self::clubOf($user) === null => 'club_unverified',
            default => null,
        };
    }

    // ---- Posting and the author's own actions ----------------------------

    /** Publishes a post (the caller validated category and length). Flags warning signs for the moderators. */
    public static function publish(User $author, string $category, string $body): self
    {
        if ($reason = self::postBlockReason($author)) {
            throw new AuthorizationException("Not allowed to post: $reason.");
        }
        $check = ScamSignals::check($body);
        $post = new self(['category' => $category, 'body' => $body]);
        $post->user_id = $author->id;
        $post->club_id = self::clubOf($author)?->id;
        $post->flags = $check['flags'] ?: null;
        $post->flagged_at = self::needsReview($check) ? now() : null;
        $post->save();
        if ($post->flagged_at) {
            AuditLog::record(null, 'community_post.flagged', $post, ['flags' => $check['flags'], 'outside_contact' => $check['outsideContact'], 'by' => 'system']);
        }

        return $post;
    }

    /** Medium/high risk (money, "guaranteed" visa/contract...) or contact details: a moderator should look. */
    public static function needsReview(array $check): bool
    {
        return $check['score'] >= 20 || $check['outsideContact'];
    }

    /** The author deletes their post. Kept for the moderators (a scam post can't be wiped after a report). */
    public function deleteByAuthor(User $user): void
    {
        if ($this->user_id !== $user->id) {
            throw new AuthorizationException('Only the author deletes a post.');
        }
        if ($this->status === 'deleted' || $this->status === 'removed') {
            return;
        }
        $this->forceFill(['status' => 'deleted'])->save();
    }

    // ---- Likes (one per member and post) ---------------------------------

    public function like(User $user): void
    {
        CommunityPostLike::firstOrCreate(['community_post_id' => $this->id, 'user_id' => $user->id]);
    }

    public function unlike(User $user): void
    {
        $this->likes()->where('user_id', $user->id)->delete();
    }

    // ---- Moderation (Administration › Reports: App\Services\AdminReports) --------

    /** Called when a report about this post is stored (Report::booted). */
    public function reported(Report $report): void
    {
        if ($this->status !== 'published') {
            return;
        }
        if (in_array($report->type, self::HIDING_REPORT_TYPES, true)) {
            $this->hideBySystem('reported_'.$report->type);

            return;
        }
        // Only reports sent since a moderator last approved it: the older ones were checked (B78).
        $reporters = $this->reports()->whereNotNull('reporter_id')
            ->when($this->reviewed_at, fn ($q) => $q->where('created_at', '>', $this->reviewed_at))
            ->distinct()->count('reporter_id');
        if ($reporters >= self::REPORTS_TO_HIDE) {
            $this->hideBySystem('reported_by_several');
        }
    }

    /** Automatic hide pending review (reports); audit row has no actor; the author gets a bell notification. */
    public function hideBySystem(string $reason): void
    {
        $this->forceFill(['status' => 'hidden', 'hidden_reason' => $reason])->save();
        AuditLog::record(null, 'community_post.hidden', $this, ['reason' => $reason, 'by' => 'system']);
        $this->user?->notify(new CommunityPostHidden($this));
    }

    /** A moderator hides the post pending review. */
    public function hide(User $admin, ?string $reason = null): void
    {
        self::requireAdmin($admin);
        $this->forceFill(['status' => 'hidden', 'hidden_reason' => $reason ?? 'moderator'])->save();
        AuditLog::record($admin, 'community_post.hidden', $this, array_filter(['reason' => $reason]));
        $this->user?->notify(new CommunityPostHidden($this));
    }

    /**
     * A moderator checked the post (hidden or flagged) and keeps it: published again, flag cleared (flagged_at null;
     * flags keeps the warning signs found). Reports sent before reviewed_at no longer count towards hiding
     * it again (B78).
     */
    public function approve(User $admin): void
    {
        self::requireAdmin($admin);
        $this->forceFill([
            'status' => 'published', 'hidden_reason' => null, 'flagged_at' => null, 'reviewed_at' => now(), 'reviewed_by' => $admin->id,
        ])->save();
        AuditLog::record($admin, 'community_post.approved', $this);
    }

    /** A moderator removes the post for good (kept in the database for the audit). */
    public function remove(User $admin, ?string $reason = null): void
    {
        self::requireAdmin($admin);
        $this->forceFill(['status' => 'removed', 'hidden_reason' => $reason ?? 'moderator', 'reviewed_at' => now(), 'reviewed_by' => $admin->id])->save();
        AuditLog::record($admin, 'community_post.removed', $this, array_filter(['reason' => $reason]));
    }

    /**
     * Undo of a team decision (Administration › Reports, B240): the post goes back to how it was before the decision,
     * $before as AdminReports stored it then (status published or hidden, hidden_reason, flagged_at, reviewed_at,
     * reviewed_by): a post shown with the checker's flag is "To check" again, reports sent since the earlier review count
     * again (B78). Hidden again (it was not hidden just before): the author gets the usual "hidden" bell; a post shown
     * before stays shown and its author gets no bell from here (the caller tells them when a removed post is shown again).
     *
     * @param  array{status?: string, hidden_reason?: string|null, flagged_at?: string|null, reviewed_at?: string|null, reviewed_by?: int|null}  $before
     */
    public function restoreBy(User $admin, array $before): void
    {
        self::requireAdmin($admin);
        $status = ($before['status'] ?? null) === 'published' ? 'published' : 'hidden';
        $from = $this->status;
        $reviewer = isset($before['reviewed_by']) && User::whereKey($before['reviewed_by'])->exists() ? (int) $before['reviewed_by'] : null;
        $this->forceFill([
            'status' => $status,
            'hidden_reason' => $status === 'hidden' ? ($before['hidden_reason'] ?? 'moderator') : null,
            'flagged_at' => $before['flagged_at'] ?? null,
            'reviewed_at' => $before['reviewed_at'] ?? null,
            'reviewed_by' => $reviewer,
        ])->save();
        AuditLog::record($admin, $status === 'hidden' ? 'community_post.hidden' : 'community_post.restored', $this, ['from' => $from, 'undo' => true]);
        if ($status === 'hidden' && $from !== 'hidden') {
            $this->user?->notify(new CommunityPostHidden($this));
        }
    }

    /** Moderation (Administration › Reports): an admin account that is not suspended (B151). */
    private static function requireAdmin(User $user): void
    {
        if (! $user->isActiveAdmin()) {
            throw new AuthorizationException('Only admins moderate Community posts.');
        }
    }

    // ---- Who sees it -----------------------------------------------------

    /**
     * Use for EVERY list shown to others: published, author not suspended, club posts only while the club is
     * verified (as offers, Q11). Posts by an author who is now under 18 or has no date of birth are left out by
     * isVisible() / the controller (age is computed from the profile). Posts kept after their author erased the
     * account (user_id null, B79) are for the moderators only: whereHas('user') leaves them out.
     */
    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('status', 'published')
            ->whereHas('user', fn (Builder $u) => $u->where('status', '!=', 'suspended'))
            ->where(fn (Builder $q) => $q->whereNull('club_id')->orWhereHas('club', fn (Builder $c) => $c->where('verification_status', 'verified')));
    }

    public function isVisible(): bool
    {
        if (! self::visible()->whereKey($this->id)->exists()) {
            return false;
        }

        return $this->club_id !== null || ! Conversation::isProtected($this->user);
    }
}
