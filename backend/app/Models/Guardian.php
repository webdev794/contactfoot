<?php

namespace App\Models;

use App\Notifications\GuardianNotice;
use App\Notifications\NewMessage;
use Database\Factories\GuardianFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;

/**
 * Links a parent or guardian account to a child's account (Q20). Rows are created only when the guardian accepts the
 * child's invitation from their own account (GuardianInvitation::accept), with consent_at set.
 *
 * The link COUNTS (scopeCounting / counts(), checked when read, nothing is updated) only while: consent is given, it
 * is not on hold (a report about the guardian, until an admin checks it), the child is under 18 by their date of
 * birth, the guardian is not under 18 by theirs, and both accounts are active. Every rule that needs "a consented
 * guardian" goes through it: applications, Messages (B50, guardian copy), talent search (Q18), the guardian's adult
 * rights (Q19), Sponsors "for my child", media/passport/offer policies.
 * End it (either side) through end(); hold through putOnHold() / releaseHold() (audit_log).
 */
class Guardian extends Model
{
    /** @use HasFactory<GuardianFactory> */
    use HasFactory;

    protected $fillable = ['guardian_user_id', 'minor_user_id', 'relationship', 'consent_at'];

    protected function casts(): array
    {
        return ['consent_at' => 'datetime', 'on_hold_at' => 'datetime'];
    }

    public function guardian(): BelongsTo
    {
        return $this->belongsTo(User::class, 'guardian_user_id');
    }

    public function minor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'minor_user_id');
    }

    public function isConsented(): bool
    {
        return $this->consent_at !== null;
    }

    public function isOnHold(): bool
    {
        return $this->on_hold_at !== null;
    }

    /** Links that count now (see the class comment). Dates compared as dates (SQLite and MySQL). */
    public function scopeCounting(Builder $q): void
    {
        $cutoff = today()->subYears(User::ADULT_AGE)->toDateString();
        $q->whereNotNull('guardians.consent_at')->whereNull('guardians.on_hold_at')
            ->whereHas('minor', fn (Builder $u) => self::whereUnder18($u->where('status', 'active'), $cutoff))
            ->whereHas('guardian', fn (Builder $u) => $u->where('status', 'active')
                ->whereNot(fn (Builder $w) => self::whereUnder18($w, $cutoff)));
    }

    /** Users whose date of birth (player passport first, else coach passport, as User::dateOfBirth) is after $cutoff. */
    private static function whereUnder18(Builder $u, string $cutoff): Builder
    {
        return $u->where(fn (Builder $w) => $w
            ->whereHas('playerProfile', fn (Builder $p) => $p->whereDate('date_of_birth', '>', $cutoff))
            ->orWhere(fn (Builder $c) => $c
                ->whereDoesntHave('playerProfile', fn (Builder $p) => $p->whereNotNull('date_of_birth'))
                ->whereHas('coachProfile', fn (Builder $p) => $p->whereDate('date_of_birth', '>', $cutoff))));
    }

    /** This link counts now (same rules as scopeCounting). */
    public function counts(): bool
    {
        return $this->exists && self::counting()->whereKey($this->id)->exists();
    }

    /**
     * Why the link does not count, for the page: on_hold, adult (the child is 18 or over, or has no date of birth any
     * more), unavailable (an account is suspended), guardian_minor; null when it counts.
     */
    public function stateReason(): ?string
    {
        $minor = $this->minor;
        $guardian = $this->guardian;

        return match (true) {
            $this->isOnHold() => 'on_hold',
            ! $minor || ! $guardian || $minor->isSuspended() || $guardian->isSuspended() => 'unavailable',
            ! $minor->isMinor() => 'adult',
            $guardian->isMinor() => 'guardian_minor',
            ! $this->isConsented() => 'unavailable',
            default => null,
        };
    }

    /**
     * Either side ends the link (also an admin, later from the Administration page). The row is deleted, so the
     * guardian's adult rights (Q19), the copy of the child's conversations and every "consented guardian" rule stop
     * at once; the other side gets a bell. Written to the audit log (no names).
     */
    public function end(User $by): void
    {
        $other = $by->id === $this->guardian_user_id ? $this->minor : ($by->id === $this->minor_user_id ? $this->guardian : null);
        DB::transaction(function () use ($by) {
            AuditLog::record($by, 'guardian.ended', $this, ['minor_user_id' => $this->minor_user_id, 'guardian_user_id' => $this->guardian_user_id]);
            $this->removeGuardianCopy();
            $this->delete();
        });
        $other?->notify(new GuardianNotice('guardian_ended', ['name' => $by->name], $this->minor_user_id, $this->guardian_user_id));
    }

    /**
     * The guardian's copy of the child's conversations goes, with its bells (they name the child). Used when the link
     * ends and when the child's account is erased (B98).
     */
    public function removeGuardianCopy(): void
    {
        $conversationIds = ConversationParticipant::where('user_id', $this->minor_user_id)
            ->where('role', ConversationParticipant::PERSON)->pluck('conversation_id')->all();
        ConversationParticipant::where('user_id', $this->guardian_user_id)->where('role', ConversationParticipant::GUARDIAN)
            ->whereIn('conversation_id', $conversationIds)->delete();
        foreach ($conversationIds as $id) {
            DatabaseNotification::where('notifiable_type', (new User)->getMorphClass())->where('notifiable_id', $this->guardian_user_id)
                ->whereIn('type', [NewMessage::TYPE, NewMessage::WARD_TYPE])->where('data->conversation_id', $id)->delete();
        }
    }

    /** A report about the guardian (Report::created): on hold until an admin checks it. No bell (the guardian is not told who). */
    public function putOnHold(Report $report): void
    {
        if ($this->isOnHold()) {
            return;
        }
        $this->forceFill(['on_hold_at' => now()])->save();
        AuditLog::record(null, 'guardian.on_hold', $this, ['report_id' => $report->id]);
    }

    /** Admin check done, link confirmed (Administration page, to build). */
    public function releaseHold(User $admin): void
    {
        abort_unless($admin->isAdmin(), 403);
        $this->forceFill(['on_hold_at' => null])->save();
        AuditLog::record($admin, 'guardian.hold_released', $this);
    }

    /** Holds every link where $user is the guardian (a report about that account). */
    public static function holdLinksOf(User $user, Report $report): void
    {
        self::where('guardian_user_id', $user->id)->get()->each->putOnHold($report);
    }

    /**
     * B96: a report of a conversation (Messages) is about the people writing on the other side: every link where one
     * of them is the guardian is held (as holdLinksOf). Not the reporter, not club staff (a club is not a guardian
     * there), and not guardians who only read a child's conversation (read-only copy, they wrote nothing in it:
     * otherwise any club could cut a child's link, and the child's access, with one report).
     */
    public static function holdLinksInConversation(Conversation $conversation, Report $report): void
    {
        $reported = $conversation->participants()->where('role', ConversationParticipant::PERSON)
            ->where('user_id', '!=', $report->reporter_id)->pluck('user_id');
        self::whereIn('guardian_user_id', $reported)->get()->each->putOnHold($report);
    }
}
