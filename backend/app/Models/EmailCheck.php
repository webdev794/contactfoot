<?php

namespace App\Models;

use App\Mail\EmailCheckMail;
use App\Services\MailSettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * Email check (Q21, decisions.md 2026-12-30). Once email is set up (MailSettings::isSetUp: settings saved on
 * Administration › Settings, the same test as the guardian emails), a new account and an account that changes its address
 * must confirm the address with a link emailed to it, before it can accept a parent or guardian request (Q21's words;
 * GuardianInvitation::acceptBlockReason email_unconfirmed). The rest of the site works meanwhile.
 *
 * One row per account that must confirm, for the address to confirm (the account's current one: a row for an older
 * address no longer counts). Confirmed (the link, or the guardian request's own emailed link): the row goes and
 * users.email_verified_at is set. Accounts without a row (made before email was set up, or while it was off) count as
 * confirmed. Email off: nobody is asked (required() is false), rows stay for when it is on again.
 *
 * The link is signed (relative signature, so it works in the /ContactFoot subfolder), valid LINK_DAYS days, bound to the
 * address (sha1, as Laravel's), and works without signing in (opened from a phone's mail app, outside the app's session).
 */
class EmailCheck extends Model
{
    public const LINK_DAYS = 7;

    /** Set when a check starts in this request (EmailCheckNotice shows the "Confirm your email address" page next). */
    public static bool $started = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function normalize(?string $email): string
    {
        return mb_strtolower(trim((string) $email));
    }

    /** The row for the account's current address, or null (nothing to confirm). */
    public static function pendingFor(User $user): ?self
    {
        $row = self::where('user_id', $user->id)->first();

        return $row !== null && $row->email === self::normalize($user->email) ? $row : null;
    }

    /** Must $user still confirm their address (only while email is set up)? */
    public static function required(User $user): bool
    {
        return MailSettings::isSetUp() && self::pendingFor($user) !== null;
    }

    /**
     * A new account, or a changed address: while email is set up the address must be confirmed and the link is emailed;
     * while it is not, nothing is asked (an older row goes: the account counts as confirmed, as every account made then).
     */
    public static function start(User $user): void
    {
        if (! MailSettings::isSetUp()) {
            self::where('user_id', $user->id)->delete();

            return;
        }
        $row = self::firstOrNew(['user_id' => $user->id]);
        $row->forceFill(['email' => self::normalize($user->email), 'sent_at' => null])->save();
        if ($user->email_verified_at !== null) {
            $user->forceFill(['email_verified_at' => null])->saveQuietly();
        }
        self::$started = true;
        AuditLog::record($user, 'email_check.started', $user);
        self::send($user);
    }

    /** The signed link for the row's address (relative signature, absolute address for the email). */
    public static function link(User $user, self $row, \DateTimeInterface $until): string
    {
        return url(URL::temporarySignedRoute('verification.verify', $until, ['id' => $user->id, 'hash' => sha1($row->email)], false));
    }

    /**
     * Emails the link to the address to confirm, in the account's language. False when there is nothing to send or the
     * sending failed (logged without the address or the server's answer; the page offers "Send a new link").
     */
    public static function send(User $user): bool
    {
        $row = self::pendingFor($user);
        if ($row === null || ! MailSettings::isSetUp()) {
            return false;
        }
        $until = now()->addDays(self::LINK_DAYS);
        $locale = collect([$user->language, app()->getLocale()])
            ->first(fn ($l) => is_string($l) && preg_match('/^[a-z]{2}$/', $l) === 1 && is_dir(lang_path($l))) ?? 'en';
        try {
            MailSettings::apply();
            Mail::to($row->email)->locale($locale)->send(new EmailCheckMail(self::link($user, $row, $until), $until->locale($locale)->isoFormat('LL')));
            $row->forceFill(['sent_at' => now()])->save();
            AuditLog::record($user, 'email_check.emailed', $user);

            return true;
        } catch (Throwable $e) {
            Log::warning('Email check email failed', ['user' => $user->id, 'class' => $e::class]);
            AuditLog::record($user, 'email_check.email_failed', $user);

            return false;
        }
    }

    /**
     * The emailed link was opened (signature checked by the caller): 'confirmed' when it is the link of the account's
     * current address (also when that address was already confirmed), else 'invalid' (unknown account, an older address).
     */
    public static function openLink(int $userId, string $hash): string
    {
        $user = User::find($userId);
        if ($user === null || ! hash_equals(sha1(self::normalize($user->email)), $hash)) {
            return 'invalid';
        }
        if (self::pendingFor($user) !== null) {
            self::markConfirmed($user, 'link');
        }

        return 'confirmed';
    }

    /** The account opened its guardian request's emailed link while holding the address: that proves it too. */
    public static function confirmedByGuardianLink(User $user): void
    {
        if (self::pendingFor($user) !== null) {
            self::markConfirmed($user, 'guardian_link');
        }
    }

    private static function markConfirmed(User $user, string $via): void
    {
        self::where('user_id', $user->id)->delete();
        $user->forceFill(['email_verified_at' => now()])->saveQuietly();
        AuditLog::record($user, 'email_check.confirmed', $user, ['via' => $via]);
    }
}
