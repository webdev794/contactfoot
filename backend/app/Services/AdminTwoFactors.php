<?php

namespace App\Services;

use App\Models\AdminTwoFactor;
use App\Models\AuditLog;
use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Two-factor sign-in for admin accounts (spec version 1, weeks 11–12; decisions.md 2026-12-30). An admin sets it up on
 * Administration › Two-factor sign-in: a new key (App\Services\Totp, shown in groups of four and as an otpauth:// link,
 * no QR code) confirmed with one code; then 8 single-use recovery codes are shown once and kept as password hashes.
 * From then on signing in as that admin asks for a code or a recovery code before the session is opened
 * (TwoFactorChallengeController), and a session that was opened without one (a "remember me" cookie, a session older
 * than the set-up on another device) is sent to that step too (middleware AdminTwoFactorGate). A time step is used once.
 * Wrong codes: 5 per account in 15 minutes, each one in audit_log. Only accounts with the admin role are concerned.
 * Site switch "Require two-factor sign-in for admin accounts" (Administration › Settings, off by default, on at launch):
 * when on, an admin account without it reaches only the set-up page. A lost phone: another active admin who uses it
 * resets it (never one's own). Errors are translation keys.
 */
final class AdminTwoFactors
{
    public const REQUIRED_KEY = 'admin_two_factor_required';

    public const RECOVERY_CODES = 8;

    /** Wrong codes allowed per account before a pause, and the pause (seconds). */
    public const MAX_WRONG = 5;

    public const WRONG_DECAY = 900;

    /** Minutes a password sign-in waits for its code. */
    public const PENDING_MINUTES = 10;

    /** Session keys: the account whose code was given in this session, and a sign-in waiting for its code. */
    public const SESSION_PASSED = 'two_factor.passed';

    public const SESSION_PENDING = 'two_factor.pending';

    private const RECOVERY_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    public static function required(): bool
    {
        try {
            return SiteSetting::get(self::REQUIRED_KEY) === '1';
        } catch (Throwable) {
            return false; // table not migrated yet
        }
    }

    /** The admin's finished set-up, or null (never for an account without the admin role). */
    public static function confirmedFor(?User $user): ?AdminTwoFactor
    {
        if (! $user?->isAdmin()) {
            return null;
        }
        try {
            return AdminTwoFactor::where('user_id', $user->id)->whereNotNull('confirmed_at')->first();
        } catch (Throwable) {
            return null;
        }
    }

    /** True when this admin account must show it is allowed in only through the set-up page (the switch is on, no set-up). */
    public static function mustSetUp(?User $user): bool
    {
        return (bool) $user?->isAdmin() && self::required() && self::confirmedFor($user) === null;
    }

    public static function setRequired(User $admin, bool $on): void
    {
        abort_unless($admin->isActiveAdmin(), 403);
        if ($on && self::confirmedFor($admin) === null) {
            throw ValidationException::withMessages(['required' => 'admin.two_factor.errors.own_first']);
        }
        if (self::required() === $on) {
            return;
        }
        SiteSetting::put(self::REQUIRED_KEY, $on ? '1' : '0', $admin);
        AuditLog::record($admin, $on ? 'two_factor.required_on' : 'two_factor.required_off');
    }

    /** Starts (or starts again) the set-up: a new key, not in use until a code from it is typed. */
    public static function start(User $admin): AdminTwoFactor
    {
        abort_unless($admin->isActiveAdmin(), 403);
        if (self::confirmedFor($admin) !== null) {
            throw ValidationException::withMessages(['code' => 'admin.two_factor.errors.already_on']);
        }
        $row = AdminTwoFactor::firstOrNew(['user_id' => $admin->id]);
        $row->fill(['secret' => Totp::newSecret(), 'confirmed_at' => null, 'last_step' => null, 'recovery_codes' => null])->save();
        AuditLog::record($admin, 'two_factor.setup_started');

        return $row;
    }

    /** The set-up in progress (key not confirmed yet), or null. */
    public static function pendingFor(User $admin): ?AdminTwoFactor
    {
        return AdminTwoFactor::where('user_id', $admin->id)->whereNull('confirmed_at')->first();
    }

    /** The key of a set-up in progress, for the page (null when unreadable after an app key change: start again). */
    public static function pendingKey(User $admin): ?string
    {
        try {
            $secret = self::pendingFor($admin)?->secret;
        } catch (DecryptException) {
            return null;
        }

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    /**
     * Finishes the set-up with a code from the app. Returns the recovery codes, shown once.
     *
     * @return list<string>
     */
    public static function confirm(User $admin, string $code): array
    {
        abort_unless($admin->isActiveAdmin(), 403);
        $row = self::pendingFor($admin);
        $secret = $row ? self::pendingKey($admin) : null;
        if (! $row || $secret === null) {
            throw ValidationException::withMessages(['code' => 'admin.two_factor.errors.no_setup']);
        }
        $step = Totp::match($secret, $code);
        if ($step === null) {
            throw ValidationException::withMessages(['code' => 'two_factor.errors.code']);
        }
        [$plain, $hashes] = self::makeRecoveryCodes();
        $row->forceFill(['confirmed_at' => now(), 'last_step' => $step, 'last_used_at' => now(), 'recovery_codes' => $hashes])->save();
        AuditLog::record($admin, 'two_factor.enabled');

        return $plain;
    }

    /**
     * New recovery codes (the old ones stop working), after a code from the app.
     *
     * @return list<string>
     */
    public static function renewRecoveryCodes(User $admin, string $code): array
    {
        abort_unless($admin->isActiveAdmin(), 403);
        $row = self::confirmedFor($admin);
        if (! $row) {
            throw ValidationException::withMessages(['code' => 'admin.two_factor.errors.no_setup']);
        }
        $result = self::useCode($row, $code);
        if ($result !== 'code') {
            throw ValidationException::withMessages(['code' => $result === 'used' ? 'two_factor.errors.used' : 'two_factor.errors.code']);
        }
        [$plain, $hashes] = self::makeRecoveryCodes();
        $row->forceFill(['recovery_codes' => $hashes])->save();
        AuditLog::record($admin, 'two_factor.recovery_codes_renewed');

        return $plain;
    }

    /**
     * The second step of a sign-in: a code from the app or a recovery code. Throws a translated error key; wrong and
     * reused codes count towards the pause and are written to audit_log. Returns how it was passed ('code' / 'recovery').
     */
    public static function verifyAtSignIn(User $user, string $input): string
    {
        $row = self::confirmedFor($user);
        abort_unless($row !== null, 403);
        $limiter = 'two-factor-wrong:'.$user->id;
        if (RateLimiter::tooManyAttempts($limiter, self::MAX_WRONG)) {
            throw ValidationException::withMessages(['code' => 'two_factor.errors.too_many']);
        }
        $result = self::useCode($row, $input);
        if ($result === 'code' || $result === 'recovery') {
            RateLimiter::clear($limiter);
            $meta = ['method' => $result];
            if ($result === 'recovery') {
                $meta['recovery_codes_left'] = $row->fresh()?->recoveryCodesLeft() ?? 0;
            }
            AuditLog::record($user, 'two_factor.passed', null, $meta);

            return $result;
        }
        RateLimiter::hit($limiter, self::WRONG_DECAY);
        AuditLog::record($user, 'two_factor.failed', null, ['reason' => $result]);

        throw ValidationException::withMessages(['code' => $result === 'used' ? 'two_factor.errors.used' : 'two_factor.errors.code']);
    }

    /**
     * Checks a typed code against one set-up and uses it: 'code' (a code from the app, its time step now used),
     * 'recovery' (a recovery code, now gone), 'used' (a code from the app whose time step was already used), 'wrong'.
     */
    private static function useCode(AdminTwoFactor $row, string $input): string
    {
        $typed = (string) preg_replace('/\s+/u', '', $input);
        if (preg_match('/^\d{'.Totp::DIGITS.'}$/', $typed) === 1) {
            try {
                $secret = (string) $row->secret;
            } catch (DecryptException) {
                return 'wrong';
            }
            $step = Totp::match($secret, $typed);
            if ($step === null) {
                return 'wrong';
            }
            // One use per time step, also when two requests arrive together (the update is the check).
            $used = AdminTwoFactor::whereKey($row->id)
                ->where(fn ($q) => $q->whereNull('last_step')->orWhere('last_step', '<', $step))
                ->update(['last_step' => $step, 'last_used_at' => now()]);

            return $used === 1 ? 'code' : 'used';
        }

        $normalized = self::normalizeRecovery($typed);
        if ($normalized === null) {
            return 'wrong';
        }
        $hashes = $row->recovery_codes ?? [];
        foreach ($hashes as $i => $hash) {
            if (is_string($hash) && Hash::check($normalized, $hash)) {
                unset($hashes[$i]);
                // Single use, also when two requests arrive together: only the request that still finds the old list wins.
                $used = AdminTwoFactor::whereKey($row->id)->where('recovery_codes', $row->getRawOriginal('recovery_codes'))
                    ->update(['recovery_codes' => json_encode(array_values($hashes)), 'last_used_at' => now()]);

                return $used === 1 ? 'recovery' : 'wrong';
            }
        }

        return 'wrong';
    }

    /** "ABCDE-FGHJK", "abcde fghjk" and "abcdefghjk" are the same code; null when it can't be one. */
    private static function normalizeRecovery(string $typed): ?string
    {
        $code = strtolower((string) preg_replace('/[\s\-‐‑–—]+/u', '', $typed));

        return preg_match('/^['.self::RECOVERY_ALPHABET.']{10}$/', $code) === 1 ? $code : null;
    }

    /** @return array{0: list<string>, 1: list<string>} the codes as shown ("abcde-fghjk") and their hashes */
    private static function makeRecoveryCodes(): array
    {
        $plain = [];
        $hashes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $code = '';
            for ($j = 0; $j < 10; $j++) {
                $code .= self::RECOVERY_ALPHABET[random_int(0, strlen(self::RECOVERY_ALPHABET) - 1)];
            }
            $plain[] = substr($code, 0, 5).'-'.substr($code, 5);
            $hashes[] = Hash::make($code);
        }

        return [$plain, $hashes];
    }

    /**
     * Lost phone: another active admin who uses two-factor sign-in removes an admin's set-up (finished or in progress).
     * Never one's own (a stolen session could otherwise remove it). The admin signs in with the password only until
     * they set it up again (or, with the switch on, reaches only the set-up page).
     */
    public static function reset(User $by, User $target): void
    {
        abort_unless($by->isActiveAdmin(), 403);
        if ($by->is($target)) {
            throw ValidationException::withMessages(['reset' => 'admin.two_factor.errors.own_reset']);
        }
        if (self::confirmedFor($by) === null) {
            throw ValidationException::withMessages(['reset' => 'admin.two_factor.errors.reset_needs_own']);
        }
        $row = $target->isAdmin() ? AdminTwoFactor::where('user_id', $target->id)->first() : null;
        if (! $row) {
            throw ValidationException::withMessages(['reset' => 'admin.two_factor.errors.nothing_to_reset']);
        }
        $was = $row->isConfirmed() ? 'on' : 'setup';
        $row->delete();
        RateLimiter::clear('two-factor-wrong:'.$target->id);
        AuditLog::record($by, 'two_factor.reset', $target, ['was' => $was]);
    }

    /** The set-up page: this admin's state and the team's admin accounts with theirs. @return array<string, mixed> */
    public static function forPage(User $viewer, ?array $newCodes): array
    {
        $own = AdminTwoFactor::where('user_id', $viewer->id)->first();
        $pendingKey = $own && ! $own->isConfirmed() ? self::pendingKey($viewer) : null;
        $ownOn = (bool) $own?->isConfirmed();
        $rows = AdminTwoFactor::whereIn('user_id', User::where('role', 'admin')->select('id'))->get()->keyBy('user_id');

        return [
            'required' => self::required(),
            'own' => [
                'state' => $ownOn ? 'on' : ($pendingKey !== null ? 'setup' : 'off'),
                'since' => $ownOn ? $own->confirmed_at?->toDateString() : null,
                'recoveryLeft' => $ownOn ? $own->recoveryCodesLeft() : null,
                // Only while the set-up is in progress: never again once it is confirmed.
                'key' => $pendingKey !== null ? Totp::grouped($pendingKey) : null,
                'uri' => $pendingKey !== null ? Totp::uri($pendingKey, $viewer->email, (string) config('app.name')) : null,
            ],
            // Shown once, right after the set-up or a renewal (flashed by the controller).
            'recoveryCodes' => $newCodes,
            'admins' => User::where('role', 'admin')->orderBy('name')->orderBy('id')->get(['id', 'name', 'email', 'status'])
                ->map(fn (User $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'me' => $u->is($viewer),
                    'suspended' => $u->isSuspended(),
                    'state' => match (true) {
                        (bool) $rows->get($u->id)?->isConfirmed() => 'on',
                        $rows->has($u->id) => 'setup',
                        default => 'off',
                    },
                    'since' => $rows->get($u->id)?->confirmed_at?->toDateString(),
                ])->all(),
            'canReset' => $ownOn,
        ];
    }

    /** For the console's frame: the notice asking this admin to set it up. @return array{required: bool, missing: bool} */
    public static function frameNotice(?User $viewer): array
    {
        return ['required' => self::required(), 'missing' => $viewer !== null && self::confirmedFor($viewer) === null];
    }
}
