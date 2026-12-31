<?php

namespace App\Models\Concerns;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;

/**
 * "Report this profile" (decisions.md 2026-12-31): Administration › Reports hides a reported coach, agent, photographer,
 * sponsor or player profile from the directories with a reason the member reads (bell and their own pages), and shows it
 * again. A report never hides a profile by itself (a rival could misuse it). While hidden the profile is left out of the
 * model's directory scope (Network pages, the clubs' talent search, Women's football…) and of the public player card and
 * Coach CV links; the account, its messages and the passport stay (suspending stays on Administration › Accounts).
 *
 * Columns team_hidden_at and team_hidden_reason: when and why, never who decided (admin_decisions keeps that for the
 * team) and never who reported. Audit rows profile.hidden, profile.shown and profile.hidden_again (Undo), without the
 * reason, as every admin action. Saved through the model (its hooks run: the talent search's contract bell…).
 */
trait HiddenByTeam
{
    public function initializeHiddenByTeam(): void
    {
        $this->mergeCasts(['team_hidden_at' => 'datetime']);
    }

    public function isHiddenByTeam(): bool
    {
        return $this->team_hidden_at !== null;
    }

    /**
     * What the member reads on their own pages while the team hides the profile, or null.
     *
     * @return array{reason: string|null, since: string|null}|null
     */
    public function teamHidden(): ?array
    {
        return $this->isHiddenByTeam()
            ? ['reason' => $this->team_hidden_reason, 'since' => $this->team_hidden_at?->toIso8601String()]
            : null;
    }

    public function hideByTeam(User $admin, string $reason): void
    {
        self::requireTeam($admin);
        $this->forceFill(['team_hidden_at' => now(), 'team_hidden_reason' => $reason])->save();
        AuditLog::record($admin, 'profile.hidden', $this);
    }

    public function showByTeam(User $admin): void
    {
        self::requireTeam($admin);
        $this->forceFill(['team_hidden_at' => null, 'team_hidden_reason' => null])->save();
        AuditLog::record($admin, 'profile.shown', $this);
    }

    /** Undo of "Show again": hidden again since the earlier time, with the earlier reason. */
    public function hideAgainByTeam(User $admin, ?string $since, ?string $reason): void
    {
        self::requireTeam($admin);
        $this->forceFill(['team_hidden_at' => $since !== null ? Carbon::parse($since) : now(), 'team_hidden_reason' => $reason])->save();
        AuditLog::record($admin, 'profile.hidden_again', $this);
    }

    private static function requireTeam(User $admin): void
    {
        // A suspended admin account decides nothing (as the Administration page refuses it).
        if (! $admin->isActiveAdmin()) {
            throw new AuthorizationException('Only admins hide or show profiles.');
        }
    }
}
