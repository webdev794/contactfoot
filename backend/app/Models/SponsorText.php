<?php

namespace App\Models;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Administration part 2b (B84, decisions.md 2026-12-24): one version of a sponsor's public texts, the brand name and
 * "What players get". A new or changed text becomes a pending version (SponsorProfile::syncTexts, on every save of the
 * profile): players see only the latest approved version (a profile never approved is not on the page); the sponsor sees
 * what they typed, with "waiting for review". The Contactfoot team approves or refuses it on Administration › Sponsor
 * texts (App\Services\AdminSponsorTexts) through approve() / refuse() / reopen() (Undo), each written to audit_log.
 * A version never changes its texts; a pending one replaced by a newer text, or by the approved text typed again, is
 * withdrawn. Who decided stays with the team ($hidden): the sponsor's "copy my data" has the texts and their state.
 */
class SponsorText extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REFUSED = 'refused';

    /** Replaced before the team decided (a newer text, or the approved one typed again). */
    public const WITHDRAWN = 'withdrawn';

    protected $fillable = ['sponsor_profile_id', 'name', 'offer', 'status'];

    protected $hidden = ['decided_by'];

    protected $attributes = ['status' => self::PENDING];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(SponsorProfile::class, 'sponsor_profile_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** The same name and text as given (as saved: cleaned by the Sponsors form). */
    public function hasTexts(?string $name, ?string $offer): bool
    {
        return $this->name === (string) $name && $this->offer === (string) $offer;
    }

    /** The team approves the pending version: players see it from now on. $meta: the admin_decisions row (decision_id). */
    public function approve(User $admin, array $meta = []): void
    {
        $this->decide($admin, self::APPROVED, $meta);
    }

    /** The team refuses the pending version: players keep the last approved one (or nothing); the sponsor gets the reason. */
    public function refuse(User $admin, array $meta = []): void
    {
        $this->decide($admin, self::REFUSED, $meta);
    }

    /** Undo of the team's decision: the version waits for a decision again (an approval undone: players see the one before). */
    public function reopen(User $admin, array $meta = []): void
    {
        self::requireAdmin($admin);
        $this->forceFill(['status' => self::PENDING, 'decided_at' => null, 'decided_by' => null])->save();
        AuditLog::record($admin, 'sponsor_text.undone', $this, $meta);
    }

    private function decide(User $admin, string $status, array $meta): void
    {
        self::requireAdmin($admin);
        $this->forceFill(['status' => $status, 'decided_at' => now(), 'decided_by' => $admin->id])->save();
        AuditLog::record($admin, 'sponsor_text.'.$status, $this, $meta);
    }

    /** Moderation: an admin account that is not suspended (B151). */
    private static function requireAdmin(User $user): void
    {
        if (! $user->isActiveAdmin()) {
            throw new AuthorizationException('Only admins review sponsor texts.');
        }
    }
}
