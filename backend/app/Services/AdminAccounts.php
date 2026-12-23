<?php

namespace App\Services;

use App\Models\AdminDecision;
use App\Models\Club;
use App\Models\User;
use App\Notifications\AdminDecisionNotice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Administration › Accounts (part 1, decisions.md 2026-12-23): the Contactfoot team finds members by name or email and
 * suspends or reactivates an account, always with a reason. Only users.status changes (User::suspendBy / reactivateBy,
 * audit user.suspended / user.reactivated): the rules the site already has for suspended accounts apply. Never an admin
 * account (admins are managed by the site owner) and never the admin's own; nothing is ever deleted from here. Each
 * decision is stored in admin_decisions (who, when, reason) and the member gets a bell with the reason (the form says
 * it is shown to them).
 */
final class AdminAccounts
{
    /** Search text length (characters). */
    public const MIN_QUERY = 2;

    public const MAX_QUERY = 100;

    /** Accounts sent at most per search (the page says when there are more). */
    public const MAX_RESULTS = 50;

    /**
     * Accounts whose name or email contains $q (case aside in every script, wildcards as text: TextSearch, B152), or
     * every suspended account when $suspendedOnly; by name.
     *
     * @return array{accounts: list<array<string, mixed>>, more: bool}
     */
    public static function search(string $q, bool $suspendedOnly, User $admin): array
    {
        $query = User::query()->orderBy('name')->orderBy('id');
        if ($suspendedOnly) {
            $query->where('status', 'suspended');
        }
        if ($q !== '') {
            $ids = TextSearch::keys(clone $query, ['name', 'email'], $q, self::MAX_RESULTS + 1);
            $query->whereKey($ids);
        }
        $users = $query->with('clubs:id,name')->limit(self::MAX_RESULTS + 1)->get();
        $shown = $users->take(self::MAX_RESULTS);
        $last = self::lastDecisions($shown->pluck('id')->all());

        return [
            'accounts' => $shown->map(fn (User $u) => self::card($u, $last->get($u->id), $admin))->values()->all(),
            'more' => $users->count() > self::MAX_RESULTS,
        ];
    }

    /** Suspended accounts now (the tab's counter). */
    public static function suspendedCount(): int
    {
        return User::where('status', 'suspended')->count();
    }

    /**
     * Suspend (from active) or reactivate (from suspended) the account the page showed ($shownStatus), with a reason.
     * Refused for an admin account (admin.errors.admin_account), the admin's own (admin.errors.own_account), or when
     * the status changed meanwhile (admin.errors.changed).
     */
    public static function decide(User $admin, User $account, string $action, string $reason, string $shownStatus): void
    {
        DB::transaction(function () use ($admin, $account, $action, $reason, $shownStatus) {
            // Locked until the decision is saved (MySQL; SQLite transactions already take the write lock at BEGIN, B106):
            // a second admin deciding at the same moment reads the new status and gets "changed" (B153).
            $account = User::lockForUpdate()->find($account->id);
            if ($account === null) {
                throw ValidationException::withMessages(['reason' => 'admin.errors.changed']);
            }
            if ($account->is($admin)) {
                throw ValidationException::withMessages(['reason' => 'admin.errors.own_account']);
            }
            if ($account->isAdmin()) {
                throw ValidationException::withMessages(['reason' => 'admin.errors.admin_account']);
            }
            $from = $action === 'suspend' ? 'active' : 'suspended';
            if ($account->status !== $from || $shownStatus !== $from) {
                throw ValidationException::withMessages(['reason' => 'admin.errors.changed']);
            }

            if ($action === 'suspend') {
                $account->suspendBy($admin);
                AdminDecision::record($admin, AdminDecision::ACCOUNT, AdminDecision::SUSPENDED, null, $account, $reason);
                $account->notify(new AdminDecisionNotice('account_suspended', ['reason' => $reason]));
            } else {
                $account->reactivateBy($admin);
                AdminDecision::record($admin, AdminDecision::ACCOUNT, AdminDecision::REACTIVATED, null, $account, $reason);
                $account->notify(new AdminDecisionNotice('account_reactivated', ['reason' => $reason]));
            }
        });
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, AdminDecision>
     */
    private static function lastDecisions(array $ids): Collection
    {
        return AdminDecision::where('kind', AdminDecision::ACCOUNT)->whereIn('user_id', $ids)->with('decider:id,name')
            ->orderByDesc('id')->get()->unique('user_id')->keyBy('user_id');
    }

    /**
     * What the admin sees of an account (admin only: the email is shown to find the right person). Never a password, a
     * phone number or a date of birth.
     *
     * @return array<string, mixed>
     */
    private static function card(User $u, ?AdminDecision $last, User $admin): array
    {
        return [
            'id' => $u->id,
            'name' => TypedText::clean($u->name),
            'email' => $u->email,
            'role' => $u->role,
            'status' => $u->status,
            'joined_on' => $u->created_at?->toDateString(),
            'clubs' => $u->clubs->map(fn (Club $c) => TypedText::clean($c->name))->values()->all(),
            // Why the buttons are not offered: admin accounts are managed by the site owner; never one's own.
            'locked' => match (true) {
                $u->is($admin) => 'own_account',
                $u->isAdmin() => 'admin_account',
                default => null,
            },
            'last' => $last ? [
                'decision' => $last->decision,
                'on' => $last->created_at?->toDateString(),
                'by' => TypedText::clean($last->decider?->name) ?: null,
                'reason' => $last->reason,
            ] : null,
        ];
    }
}
