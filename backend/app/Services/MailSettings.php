<?php

namespace App\Services;

use App\Mail\MailSettingsTestMail;
use App\Models\AuditLog;
use App\Models\MailSetting;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Outgoing email (Administration › Settings, part 3a, Q21, decisions.md 2026-12-24). On shared hosting nobody edits .env,
 * so an admin enters the SMTP settings on the page: host, port, encryption (tls = STARTTLS required, ssl = SMTPS, none),
 * user name, password (stored encrypted with the app key, never sent back to a page; left empty it is kept), from address
 * and name. Saved settings are applied at runtime over config/mail.php (apply(): when the mail manager is first used and
 * before each email this site sends); without them the .env MAIL_* settings stay in use as before.
 * "Email is set up" (isSetUp) means saved settings: only then are guardian requests emailed (B99). Every change is in
 * audit_log without the password (only whether it changed). Errors are translation keys (admin.settings.errors.*); a
 * failed test email never shows the server's own message (it may hold the user name or the host's answer).
 */
final class MailSettings
{
    public const ENCRYPTIONS = ['tls', 'ssl', 'none'];

    /** Seconds an SMTP connection may take (a wrong host must not hang the page). */
    public const TIMEOUT = 15;

    public const MAX_TEXT = 255;

    public const MAX_FROM_NAME = 100;

    public static function current(): ?MailSetting
    {
        try {
            return MailSetting::query()->orderBy('id')->first();
        } catch (Throwable) {
            return null; // table not migrated yet (artisan before migrate)
        }
    }

    public static function isSetUp(): bool
    {
        return self::current() !== null;
    }

    /** The saved password, or null (none saved, or unreadable after the app key changed). */
    private static function password(MailSetting $s): ?string
    {
        try {
            $password = $s->password;
        } catch (DecryptException) {
            return null;
        }

        return is_string($password) && $password !== '' ? $password : null;
    }

    /** Puts the saved settings over config/mail.php (the "smtp" mailer, the default mailer and the sender). */
    public static function apply(): void
    {
        $s = self::current();
        if ($s === null) {
            return;
        }
        Config::set('mail.default', 'smtp');
        Config::set('mail.mailers.smtp', [
            'transport' => 'smtp',
            'scheme' => $s->encryption === 'ssl' ? 'smtps' : 'smtp',
            'host' => $s->host,
            'port' => $s->port,
            'username' => $s->username,
            'password' => self::password($s),
            'timeout' => self::TIMEOUT,
            'require_tls' => $s->encryption === 'tls',
            'auto_tls' => $s->encryption !== 'none',
            'local_domain' => config('mail.mailers.smtp.local_domain'),
        ]);
        Config::set('mail.from', ['address' => $s->from_address, 'name' => $s->from_name]);
        if (app()->resolved('mail.manager')) {
            app('mail.manager')->purge('smtp');
        }
    }

    /**
     * Saves the settings (validated by the controller; texts cleaned here). $data['password']: null or '' keeps the saved
     * one, $data['forget_password'] removes it. The last test result goes (it was about the earlier settings).
     *
     * @param  array{host: string, port: int, encryption: string, username?: ?string, password?: ?string, forget_password?: bool, from_address: string, from_name?: ?string}  $data
     */
    public static function save(User $admin, array $data): MailSetting
    {
        abort_unless($admin->isActiveAdmin(), 403);
        $s = self::current() ?? new MailSetting;
        $new = ! $s->exists;
        $password = (string) ($data['password'] ?? '');
        $passwordChanged = $password !== '' || (($data['forget_password'] ?? false) && $s->getRawOriginal('password') !== null);
        $s->forceFill([
            'host' => strtolower(TypedText::clean($data['host'])),
            'port' => (int) $data['port'],
            'encryption' => $data['encryption'],
            'username' => TypedText::clean($data['username'] ?? null) ?: null,
            'from_address' => strtolower(TypedText::clean($data['from_address'])),
            'from_name' => TypedText::clean($data['from_name'] ?? null) ?: (string) config('app.name', 'Contactfoot'),
            'updated_by' => $admin->id,
            'tested_at' => null,
            'test_ok' => null,
        ]);
        if ($password !== '') {
            $s->password = $password;
        } elseif ($data['forget_password'] ?? false) {
            $s->password = null;
        }
        $changed = array_values(array_diff(array_keys($s->getDirty()), ['password', 'updated_by', 'tested_at', 'test_ok']));
        $s->save();
        AuditLog::record($admin, $new ? 'mail_settings.created' : 'mail_settings.updated', $s, [
            'host' => $s->host, 'port' => $s->port, 'encryption' => $s->encryption, 'from_address' => $s->from_address,
            'changed' => $changed, 'password_changed' => $passwordChanged,
        ]);
        self::apply();

        return $s;
    }

    /** Turns email off: the saved settings go (.env MAIL_* again; guardian requests no longer emailed). */
    public static function remove(User $admin): void
    {
        abort_unless($admin->isActiveAdmin(), 403);
        $s = self::current();
        if ($s === null) {
            return;
        }
        AuditLog::record($admin, 'mail_settings.removed', $s, ['host' => $s->host]);
        $s->delete();
        if (app()->resolved('mail.manager')) {
            app('mail.manager')->purge('smtp');
        }
    }

    /**
     * Sends a test email to the admin's own address with the saved settings. Refused (admin.settings.errors.*) when
     * nothing is saved (not_set_up) or the sending fails: connect (host, port or encryption), auth (user name or
     * password), send (anything else). The result is kept on the settings (shown on the page) and in audit_log.
     */
    public static function sendTest(User $admin): void
    {
        abort_unless($admin->isActiveAdmin(), 403);
        $s = self::current();
        if ($s === null) {
            throw ValidationException::withMessages(['test' => 'admin.settings.errors.not_set_up']);
        }
        self::apply();
        $error = null;
        try {
            Mail::mailer('smtp')->to($admin->email)->locale(app()->getLocale())->send(new MailSettingsTestMail);
        } catch (Throwable $e) {
            $error = self::errorCode($e);
            // Only the kind of failure: the server's answer may hold the user name.
            Log::warning('Mail settings test failed', ['code' => $error, 'class' => $e::class]);
        }
        $s->forceFill(['tested_at' => now(), 'test_ok' => $error === null])->save();
        AuditLog::record($admin, 'mail_settings.tested', $s, array_filter(['ok' => $error === null, 'error' => $error], fn ($v) => $v !== null));
        if ($error !== null) {
            throw ValidationException::withMessages(['test' => 'admin.settings.errors.'.$error]);
        }
    }

    private static function errorCode(Throwable $e): string
    {
        if (! $e instanceof TransportExceptionInterface) {
            return 'send';
        }
        $text = strtolower($e->getMessage());

        return match (true) {
            str_contains($text, 'authenticat') || str_contains($text, 'username') || str_contains($text, 'password') => 'auth',
            str_contains($text, 'connection') || str_contains($text, 'tls') || str_contains($text, 'ssl') || str_contains($text, 'timed out') => 'connect',
            default => 'send',
        };
    }

    /** What the Settings tab shows: never the password, only whether one is saved. @return array<string, mixed>|null */
    public static function forPage(): ?array
    {
        $s = self::current();
        if ($s === null) {
            return null;
        }
        $s->loadMissing('updater:id,name');

        return [
            'host' => $s->host,
            'port' => $s->port,
            'encryption' => $s->encryption,
            'username' => $s->username,
            'has_password' => self::password($s) !== null,
            'password_unreadable' => $s->getRawOriginal('password') !== null && self::password($s) === null,
            'from_address' => $s->from_address,
            'from_name' => $s->from_name,
            'updated_at' => $s->updated_at?->toIso8601String(),
            'updated_by' => TypedText::clean($s->updater?->name) ?: null,
            'tested_at' => $s->tested_at?->toIso8601String(),
            'test_ok' => $s->test_ok,
        ];
    }
}
