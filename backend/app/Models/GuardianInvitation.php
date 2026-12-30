<?php

namespace App\Models;

use App\Mail\GuardianInvitationMail;
use App\Notifications\GuardianNotice;
use App\Services\MailSettings;
use App\Services\ScamSignals;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * A child's request to link a parent or guardian (Q20, My passport › "Parent or guardian").
 *
 * - Only the child asks: a player or coach account under 18 by its date of birth names the guardian's email. The
 *   child never confirms anything: the link exists only once the account with that email accepts.
 * - The child always gets the same answer ("invitation sent, waiting"), whether or not an account has that email
 *   (no account enumeration). It waits until someone signs up with that email (matched when read, also after a
 *   change of email); the invitee gets a bell when it is sent, when they sign up and when they sign in.
 * - The invitee accepts from their own account, ticking "I am the parent or legal guardian and 18 or over":
 *   a Guardian row with consent_at. Not possible for an account under 18 by its date of birth, for the child
 *   itself, a suspended account or other roles than player/coach (guardians sign up as players, Q10).
 * - Declining keeps the row (declined_at) so the child sees it; the child may cancel it and ask again.
 * - B97: an invitee under 18 by date of birth never sees it (no bell, Home step or panel entry; answering it: 404),
 *   checked when read, so it shows once they are 18 if it still waits. The child's answer stays the same. The child's
 *   name is shown to the invitee only if it passes the contact/scam checker (shownName), else a sentence without it.
 * - By email (part 3a, Q21, B99; decisions.md 2026-12-24): a request sent while email is set up (MailSettings::isSetUp)
 *   is emailed to the address with a link (EMAIL_LINK_DAYS days); it can be accepted only by the account that opened
 *   that link while holding that address (confirmEmail; acceptBlockReason email_link_required). Sending again after a
 *   decline sends a new link (the old one stops working). Requests sent without email keep the flow above.
 * Actions through invite() / accept() / decline() / cancel(); each writes audit_log (no email in it).
 */
class GuardianInvitation extends Model
{
    /** Guardians linked plus invitations waiting, per child. */
    public const MAX_GUARDIANS = 4;

    /** Roles that can be a child or a guardian (person accounts with a passport). */
    public const ROLES = ['player', 'coach'];

    /** Days the emailed link works. */
    public const EMAIL_LINK_DAYS = 30;

    protected $fillable = ['minor_user_id', 'email'];

    protected $hidden = ['email_link_token'];

    protected function casts(): array
    {
        return ['declined_at' => 'datetime', 'email_sent_at' => 'datetime', 'email_confirmed_by' => 'integer', 'email_confirmed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        // The invitee's bell about it goes with it (it names the child).
        static::deleting(function (GuardianInvitation $invitation) {
            DatabaseNotification::where('type', GuardianNotice::TYPE_PREFIX.'guardian_invited')
                ->where('data->guardian_invitation_id', $invitation->id)->delete();
        });
    }

    public function minor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'minor_user_id');
    }

    public static function normalize(string $email): string
    {
        return Str::lower(trim($email));
    }

    /** Waiting invitations addressed to $user's email (declined ones are not shown again). */
    public function scopeWaitingFor(Builder $q, User $user): void
    {
        $q->where('email', self::normalize((string) $user->email))->whereNull('declined_at');
    }

    /**
     * Invitations $user sees and may answer (bell, Home step, panel): waiting for their email, not their own, and
     * nothing for an account under 18 by its date of birth (B97: it could never accept; read each time).
     */
    public function scopeShownTo(Builder $q, User $user): void
    {
        $q->waitingFor($user)->where('minor_user_id', '!=', $user->id);
        if ($user->isMinor()) {
            $q->whereRaw('1 = 0');
        }
    }

    public function isFor(User $user): bool
    {
        return $this->email === self::normalize((string) $user->email);
    }

    /** $user sees this invitation and may answer it (same rules as scopeShownTo). */
    public function isShownTo(User $user): bool
    {
        return $this->isFor($user) && $this->declined_at === null && $this->minor_user_id !== $user->id && ! $user->isMinor();
    }

    /**
     * The child's account name as shown to the invitee, or null when it fails the contact/scam checker (B97: names
     * are typed freely, e.g. "Coach Ali WhatsApp 77 123 45 67"); the page and the bell then use a sentence without it.
     */
    public static function shownName(?User $child): ?string
    {
        $name = trim((string) $child?->name);
        if ($name === '') {
            return null;
        }
        $check = ScamSignals::check($name);
        $unsafe = $check['outsideContact'] || array_intersect(['private_contact', 'asks_for_money'], $check['flags']) !== [];

        return $unsafe ? null : $name;
    }

    // ---- The child -------------------------------------------------------

    /**
     * Why $child may not ask $email, or null. Codes (guardian.errors.*): suspended, wrong_role,
     * date_of_birth_required, adult, own_email, already_invited, already_linked, too_many. Never depends on whether
     * an account has that email, except already_linked (the child already sees that guardian on the page).
     */
    public static function inviteBlockReason(User $child, string $email): ?string
    {
        $email = self::normalize($email);
        if ($child->isSuspended()) {
            return 'suspended';
        }
        if (! in_array($child->role, self::ROLES, true)) {
            return 'wrong_role';
        }
        if ($child->dateOfBirth() === null) {
            return 'date_of_birth_required';
        }
        if (! $child->isMinor()) {
            return 'adult';
        }
        if ($email === self::normalize((string) $child->email)) {
            return 'own_email';
        }
        if (self::where('minor_user_id', $child->id)->where('email', $email)->whereNull('declined_at')->exists()) {
            return 'already_invited';
        }
        if ($child->guardianLinks()->whereHas('guardian', fn (Builder $u) => $u->whereRaw('lower(email) = ?', [$email]))->exists()) {
            return 'already_linked';
        }
        $count = $child->guardianLinks()->count()
            + self::where('minor_user_id', $child->id)->whereNull('declined_at')->count();

        return $count >= self::MAX_GUARDIANS ? 'too_many' : null;
    }

    /** Sends (or sends again, after a decline) the invitation. Check inviteBlockReason() first. */
    public static function invite(User $child, string $email): self
    {
        $invitation = DB::transaction(function () use ($child, $email) {
            $invitation = self::firstOrNew(['minor_user_id' => $child->id, 'email' => self::normalize($email)]);
            $invitation->declined_at = null;
            // A new request: any earlier emailed link and its confirmation stop counting.
            $invitation->forceFill(['email_link_token' => null, 'email_sent_at' => null, 'email_confirmed_by' => null, 'email_confirmed_at' => null]);
            $invitation->save();
            AuditLog::record($child, 'guardian.invited', $invitation);

            return $invitation;
        });
        if (MailSettings::isSetUp()) {
            $invitation->sendEmail($child);
        }
        $invitee = User::whereRaw('lower(email) = ?', [$invitation->email])->first();
        if ($invitee) {
            self::notifyInvitee($invitee);
        }

        return $invitation;
    }

    /**
     * Emails the request with a new link (the token is stored hashed). The link is required from now on, even when
     * sending fails (the failure is logged without the address or the server's answer; email_sent_at stays empty, so
     * the child sees it and can "Send the email now" again, emailNowBlockReason). In the invitee's language when an
     * account has the address, else the child's. True when the email was handed to the mail server.
     */
    public function sendEmail(User $child): bool
    {
        $token = Str::random(48);
        // B304: updated_at is the day the child asked ("sent on"); emailing the request later must not move it.
        $this->saveKeepingDate(['email_link_token' => hash('sha256', $token), 'email_sent_at' => now(), 'email_confirmed_by' => null, 'email_confirmed_at' => null]);
        $until = now()->addDays(self::EMAIL_LINK_DAYS);
        $link = url(URL::temporarySignedRoute('guardian.email', $until, ['invitation' => $this->id, 'token' => $token], false));
        $invitee = User::whereRaw('lower(email) = ?', [$this->email])->first();
        $locale = collect([$invitee?->language, $child->language, app()->getLocale()])
            ->first(fn ($l) => is_string($l) && preg_match('/^[a-z]{2}$/', $l) === 1 && is_dir(lang_path($l))) ?? 'en';
        $name = self::shownName($child);
        try {
            MailSettings::apply();
            Mail::to($this->email)->locale($locale)->send(new GuardianInvitationMail(
                $name === null ? null : "\u{2068}{$name}\u{2069}",
                $link,
                $until->locale($locale)->isoFormat('LL'),
            ));
            AuditLog::record($child, 'guardian.invitation_emailed', $this);

            return true;
        } catch (Throwable $e) {
            Log::warning('Guardian invitation email failed', ['invitation' => $this->id, 'class' => $e::class]);
            AuditLog::record($child, 'guardian.invitation_email_failed', $this);
            $this->saveKeepingDate(['email_sent_at' => null]);

            return false;
        }
    }

    /**
     * Why the child can't "Send the email now" for this request, or null (decisions.md 2026-12-30). Requests made before
     * email was set up were never emailed, and one whose email failed was not received: once email is set up the child
     * sends it from the request on the guardian panel (rate-limited). Codes (guardian.errors.*): email_off (email is
     * not set up), already_emailed (it was sent: a new email would only replace the link), declined (the invitee
     * answered), suspended, adult (the child is 18 by now: no guardian needed).
     */
    public function emailNowBlockReason(User $child): ?string
    {
        return match (true) {
            ! MailSettings::isSetUp() => 'email_off',
            $this->declined_at !== null => 'declined',
            $this->email_sent_at !== null => 'already_emailed',
            $child->isSuspended() => 'suspended',
            ! $child->isMinor() => 'adult',
            default => null,
        };
    }

    /**
     * Saves the email link's bookkeeping without touching updated_at (B304): updated_at is shown as the day the request
     * was sent (to the child, the invited account and in Copy my data), so only a new request moves it.
     */
    private function saveKeepingDate(array $values): void
    {
        self::withoutTimestamps(fn () => $this->forceFill($values)->save());
    }

    /** An emailed request: it can be accepted only after the link was opened by the account holding the address. */
    public function needsEmailLink(): bool
    {
        return $this->email_link_token !== null;
    }

    /**
     * $user opened the emailed link with $token: true (and remembered) when the token is this request's and the request
     * is shown to $user (their account holds the address, it waits, they are not the child or under 18).
     */
    public function confirmEmail(User $user, string $token): bool
    {
        if (! $this->needsEmailLink() || ! hash_equals((string) $this->email_link_token, hash('sha256', $token)) || ! $this->isShownTo($user)) {
            return false;
        }
        if ($this->email_confirmed_by !== $user->id) {
            $this->saveKeepingDate(['email_confirmed_by' => $user->id, 'email_confirmed_at' => now()]);
            AuditLog::record($user, 'guardian.email_confirmed', $this);
        }

        return true;
    }

    /** The child takes the invitation back (waiting or declined). */
    public function cancel(User $child): void
    {
        abort_unless($child->id === $this->minor_user_id, 404);
        AuditLog::record($child, 'guardian.invitation_cancelled', $this);
        $this->delete();
    }

    // ---- The invitee -----------------------------------------------------

    /**
     * Why $user may not accept, or null. Codes (guardian.errors.*): suspended, wrong_role, guardian_minor (under 18
     * by their date of birth), own_child (the child's own account), child_unavailable (the child is suspended,
     * erased or 18 by now), already_linked, email_link_required (an emailed request whose link this account has not
     * opened, part 3a), email_unconfirmed (the account's address is not confirmed yet, Q21), confirm_required (the box is
     * not ticked).
     */
    public function acceptBlockReason(User $user, bool $confirmed): ?string
    {
        $child = $this->minor;
        if ($user->isSuspended()) {
            return 'suspended';
        }
        if (! in_array($user->role, self::ROLES, true)) {
            return 'wrong_role';
        }
        if ($user->isMinor()) {
            return 'guardian_minor';
        }
        if ($child && $child->id === $user->id) {
            return 'own_child';
        }
        if (! $child || $child->isSuspended() || ! $child->isMinor()) {
            return 'child_unavailable';
        }
        if (Guardian::where('guardian_user_id', $user->id)->where('minor_user_id', $child->id)->exists()) {
            return 'already_linked';
        }
        if ($this->needsEmailLink() && $this->email_confirmed_by !== $user->id) {
            return 'email_link_required';
        }
        // Q21: once email is set up, an account that must confirm its address (new, or a changed address) confirms it
        // first (App\Models\EmailCheck; opening an emailed request's link above confirms it too).
        if (EmailCheck::required($user)) {
            return 'email_unconfirmed';
        }

        return $confirmed ? null : 'confirm_required';
    }

    /**
     * $user accepts and declares being the parent or legal guardian and 18 or over: the link exists, consent given now.
     * Check acceptBlockReason() first. The guardian joins the child's conversations at once (read-only copy, B50).
     */
    public function accept(User $user): Guardian
    {
        $child = $this->minor;
        $link = DB::transaction(function () use ($user, $child) {
            $link = new Guardian(['guardian_user_id' => $user->id, 'minor_user_id' => $child->id]);
            $link->consent_at = now();
            $link->save();
            AuditLog::record($user, 'guardian.accepted', $link, ['minor_user_id' => $child->id]);
            $this->delete();

            return $link;
        });
        Conversation::whereHas('participants', fn (Builder $q) => $q->where('user_id', $child->id)->where('role', ConversationParticipant::PERSON))
            ->get()->each->syncParticipants();
        $child->notify(new GuardianNotice('guardian_accepted', ['name' => $user->name], $child->id, $user->id));

        return $link;
    }

    public function decline(User $user): void
    {
        $this->forceFill(['declined_at' => now()])->save();
        AuditLog::record($user, 'guardian.declined', $this);
        DatabaseNotification::where('type', GuardianNotice::TYPE_PREFIX.'guardian_invited')
            ->where('data->guardian_invitation_id', $this->id)->delete();
        $this->minor?->notify(new GuardianNotice('guardian_declined', [], $this->minor_user_id, $user->id));
    }

    /**
     * B97: when a saved date of birth makes an account under 18 (after a bell rang, e.g. at sign-up), its request bells
     * go (they name the child). Called by PlayerProfile / CoachProfile when the date of birth is saved.
     */
    public static function forgetBellsIfMinor(int $userId): void
    {
        $user = User::with('playerProfile', 'coachProfile')->find($userId);
        if ($user?->isMinor()) {
            $user->notifications()->where('type', GuardianNotice::TYPE_PREFIX.'guardian_invited')->delete();
        }
    }

    /**
     * Rings $user's bell once for each invitation waiting for their email (sent while they had an account, at sign-up
     * and at sign-in: no emails are sent yet). Only accounts that can be guardians get it, never one under 18 (B97).
     */
    public static function notifyInvitee(User $user): void
    {
        if (! in_array($user->role, self::ROLES, true) || $user->isSuspended()) {
            return;
        }
        foreach (self::shownTo($user)->with('minor.playerProfile', 'minor.coachProfile')->get() as $invitation) {
            if (! $invitation->minor) {
                continue;
            }
            $rang = $user->notifications()->where('type', GuardianNotice::TYPE_PREFIX.'guardian_invited')
                ->where('data->guardian_invitation_id', $invitation->id)->exists();
            if (! $rang) {
                $name = self::shownName($invitation->minor);
                $user->notify(new GuardianNotice('guardian_invited', $name === null ? [] : ['name' => $name], $invitation->minor_user_id, null,
                    $invitation->id, $name === null ? 'guardian_invited_unnamed' : null));
            }
        }
    }
}
