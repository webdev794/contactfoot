<?php

namespace App\Services;

use App\Mail\EmailChangedMail;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * When Settings › Profile changes an account's email address, the OLD address is told (decisions.md 2026-12-30 "Email
 * change: the old address is told"): "Your Contactfoot email address was changed to {masked new address} on {date}. If
 * this was not you: contact the team" (a password reset would now go to the new address, so the team comes first) and
 * "if you can still sign in: change your password", in the account's language. Only while email is set up
 * (MailSettings::isSetUp, as the other emails); not when the old address was itself still to confirm (the email check:
 * it may be someone else's); sent after the response (no queue worker on the hosting); never the full new address, in the
 * email or in audit_log; a failure is logged (class only) and in audit_log (email_change.notice_failed), the page is not
 * affected.
 */
final class OldAddressNotice
{
    /** Called by Settings › Profile after a saved change of users.email. */
    public static function afterChange(User $user, string $oldEmail, bool $oldWasUnconfirmed): void
    {
        $old = trim($oldEmail);
        $new = trim((string) $user->email);
        if ($oldWasUnconfirmed || $old === '' || mb_strtolower($old) === mb_strtolower($new) || ! MailSettings::isSetUp()) {
            return;
        }
        $userId = $user->id;
        $changedAt = now();
        app()->terminating(fn () => self::send($userId, $old, $new, $changedAt));
    }

    /** Sends the notice now (after the response; tests call it through the request). */
    public static function send(int $userId, string $old, string $new, \DateTimeInterface $changedAt): void
    {
        $user = User::find($userId);
        if ($user === null) {
            return;
        }
        $locale = BellEmails::localeOf($user);
        $masked = self::mask($new);
        try {
            MailSettings::apply();
            Mail::to($old)->locale($locale)->send(new EmailChangedMail(
                // Arabic: the Latin address keeps its order inside the right-to-left sentence.
                $locale === 'ar' ? "\u{2068}{$masked}\u{2069}" : $masked,
                Carbon::instance($changedAt)->locale($locale)->isoFormat('LL'),
                route('protect'), // the team's contact details
                route('password.edit'),
            ));
            AuditLog::record($user, 'email_change.notice_sent', $user);
        } catch (Throwable $e) {
            // Only the kind of failure: the server's answer may hold an address or the user name.
            Log::warning('Old address notice failed', ['user' => $user->id, 'class' => $e::class]);
            AuditLog::record($user, 'email_change.notice_failed', $user, ['error' => $e instanceof TransportExceptionInterface ? 'transport' : 'send']);
        }
    }

    /**
     * The new address masked: the first letter of the name, the first letter of the domain and its last part
     *
     * ("jean.dupont@gmail.com" → "j***@g***.com"); never more, so a stranger who changed it learns nothing new from it.
     */
    public static function mask(string $email): string
    {
        $at = mb_strrpos($email, '@');
        if ($at === false || $at === 0) {
            return '***';
        }
        $local = mb_substr($email, 0, $at);
        $domain = mb_substr($email, $at + 1);
        $labels = array_values(array_filter(explode('.', $domain), fn ($l) => $l !== ''));
        $host = $labels[0] ?? '';
        $tld = count($labels) > 1 ? '.'.end($labels) : '';

        return mb_substr($local, 0, 1).'***@'.($host === '' ? '' : mb_substr($host, 0, 1)).'***'.$tld;
    }
}
