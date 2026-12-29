<?php

namespace App\Services;

use App\Http\Controllers\PassportController;
use App\Models\AdminDecision;
use App\Models\Club;
use App\Models\User;
use App\Notifications\AdminDecisionNotice;
use Carbon\Carbon;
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
 *
 * B33 follow-up (decisions.md 2026-12-29): the team also corrects a player's or coach's date of birth with a reason
 * (correctDateOfBirth, User::correctDateOfBirthBy): admin_decisions kind date_of_birth with the two dates, a bell.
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
        $users = $query->with('clubs:id,name', 'playerProfile:id,user_id,date_of_birth', 'coachProfile:id,user_id,date_of_birth')->limit(self::MAX_RESULTS + 1)->get();
        $shown = $users->take(self::MAX_RESULTS);
        $last = self::lastDecisions($shown->pluck('id')->all());
        $lastDob = self::lastDecisions($shown->pluck('id')->all(), AdminDecision::DATE_OF_BIRTH);

        return [
            'accounts' => $shown->map(fn (User $u) => self::card($u, $last->get($u->id), $lastDob->get($u->id), $admin))->values()->all(),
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
     * B33 follow-up (decisions.md 2026-12-29): correct the date of birth of the member's passport ($shown: the date the
     * page showed) to $date (Y-m-d), with a reason shown to the member in a bell. Refused (translation keys): an admin
     * account or one's own (as suspend), no passport date of birth (admin.errors.dob_none), the date changed meanwhile
     * (admin.errors.changed), the same date (admin.errors.dob_same), a date in the future (admin.errors.dob_future), one
     * that makes the member younger than the site's minimum age (admin.errors.dob_too_young) or older than its maximum
     * (admin.errors.dob_too_old). The passport model applies the under-18 rules (User::correctDateOfBirthBy).
     */
    public static function correctDateOfBirth(User $admin, User $account, string $date, string $shown, string $reason): void
    {
        DB::transaction(function () use ($admin, $account, $date, $shown, $reason) {
            $account = User::lockForUpdate()->find($account->id);
            if ($account === null) {
                throw ValidationException::withMessages(['date_of_birth' => 'admin.errors.changed']);
            }
            if ($account->is($admin)) {
                throw ValidationException::withMessages(['date_of_birth' => 'admin.errors.own_account']);
            }
            if ($account->isAdmin()) {
                throw ValidationException::withMessages(['date_of_birth' => 'admin.errors.admin_account']);
            }
            $profile = $account->passportWithDateOfBirth();
            if ($profile === null) {
                throw ValidationException::withMessages(['date_of_birth' => 'admin.errors.dob_none']);
            }
            $from = $profile->date_of_birth->toDateString();
            if ($from !== $shown) {
                throw ValidationException::withMessages(['date_of_birth' => 'admin.errors.changed']);
            }
            $new = Carbon::createFromFormat('!Y-m-d', $date);
            $error = match (true) {
                $new->toDateString() === $from => 'admin.errors.dob_same',
                $new->isAfter(today()) => 'admin.errors.dob_future',
                $new->toDateString() > today()->subYears(PassportController::MIN_AGE)->toDateString() => 'admin.errors.dob_too_young',
                ! User::dateOfBirthAllowed($new) => 'admin.errors.dob_too_old',
                default => null,
            };
            if ($error !== null) {
                throw ValidationException::withMessages(['date_of_birth' => $error]);
            }

            $decision = AdminDecision::record($admin, AdminDecision::DATE_OF_BIRTH, AdminDecision::CORRECTED, null, $account, $reason,
                null, ['from' => $from, 'to' => $new->toDateString()]);
            $account->correctDateOfBirthBy($admin, $new, $decision);
            // Under 18 now: the bell also says the under-18 rules apply (a parent or guardian link to add).
            $account->notify(new AdminDecisionNotice($account->isMinor() ? 'dob_corrected_minor' : 'dob_corrected',
                ['date' => $new->toDateString(), 'reason' => $reason], 'passport'));
        });
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, AdminDecision>
     */
    private static function lastDecisions(array $ids, string $kind = AdminDecision::ACCOUNT): Collection
    {
        return AdminDecision::where('kind', $kind)->whereIn('user_id', $ids)->with('decider:id,name')
            ->orderByDesc('id')->get()->unique('user_id')->keyBy('user_id');
    }

    /**
     * The date of birth the team may correct (players' and coaches' passports that have one; B33 follow-up): the date
     * (admin only, to compare with the member's proof), the age and whether it is under 18; null for other accounts.
     *
     * @return array{date: string, age: int, minor: bool}|null
     */
    private static function dob(User $u): ?array
    {
        $profile = match (true) {
            $u->isPlayer() => $u->playerProfile,
            $u->isCoach() => $u->coachProfile,
            default => null,
        };
        if ($profile === null || $profile->date_of_birth === null) {
            return null;
        }

        return ['date' => $profile->date_of_birth->toDateString(), 'age' => (int) $profile->age, 'minor' => $profile->isMinor()];
    }

    /**
     * What the admin sees of an account (admin only: the email is shown to find the right person). Never a password or a
     * phone number; the passport's date of birth only for players and coaches, to correct it (B33 follow-up, 2026-12-29).
     *
     * @return array<string, mixed>
     */
    private static function card(User $u, ?AdminDecision $last, ?AdminDecision $lastDob, User $admin): array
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
            // B33 follow-up: the passport's date of birth (players and coaches) and the team's latest correction of it.
            'dob' => self::dob($u),
            'dob_last' => $lastDob ? [
                'on' => $lastDob->created_at?->toDateString(),
                'by' => TypedText::clean($lastDob->decider?->name) ?: null,
                'reason' => $lastDob->reason,
                'from' => $lastDob->details['from'] ?? null,
                'to' => $lastDob->details['to'] ?? null,
            ] : null,
        ];
    }
}
