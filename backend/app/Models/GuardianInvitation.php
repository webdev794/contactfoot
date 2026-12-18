<?php

namespace App\Models;

use App\Notifications\GuardianNotice;
use App\Services\ScamSignals;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
 * Actions through invite() / accept() / decline() / cancel(); each writes audit_log (no email in it).
 */
class GuardianInvitation extends Model
{
    /** Guardians linked plus invitations waiting, per child. */
    public const MAX_GUARDIANS = 4;

    /** Roles that can be a child or a guardian (person accounts with a passport). */
    public const ROLES = ['player', 'coach'];

    protected $fillable = ['minor_user_id', 'email'];

    protected function casts(): array
    {
        return ['declined_at' => 'datetime'];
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
            $invitation->save();
            AuditLog::record($child, 'guardian.invited', $invitation);

            return $invitation;
        });
        $invitee = User::whereRaw('lower(email) = ?', [$invitation->email])->first();
        if ($invitee) {
            self::notifyInvitee($invitee);
        }

        return $invitation;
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
     * erased or 18 by now), already_linked, confirm_required (the box is not ticked).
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
