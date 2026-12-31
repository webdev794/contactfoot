<?php

namespace App\Models;

use App\Notifications\GuardianNotice;
use App\Notifications\NewMessage;
use App\Notifications\OfferRemovedNotice;
use App\Notifications\TrialDayAttendanceNotice;
use App\Notifications\TrialDayNotice;
use Database\Factories\GuardianFactory;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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
     * Either side ends the link (also an admin, from Administration › Guardian links: App\Services\AdminGuardians). The
     * row is deleted, so the guardian's adult rights (Q19), the copy of the child's conversations and every "consented
     * guardian" rule stop at once; the other side gets a bell. An admin ending it (after a hold check): both sides get
     * the bell, signed "Contactfoot" (the admin's name is never shown). Anyone else, a suspended admin too (B151): 403.
     * Written to the audit log (no names).
     */
    public function end(User $by): void
    {
        $isParty = in_array($by->id, [$this->guardian_user_id, $this->minor_user_id], true);
        abort_unless($isParty || $by->isActiveAdmin(), 403);
        $told = match (true) {
            $by->id === $this->guardian_user_id => [$this->minor],
            $by->id === $this->minor_user_id => [$this->guardian],
            default => [$this->minor, $this->guardian],
        };
        $name = $isParty ? $by->name : 'Contactfoot';
        DB::transaction(function () use ($by) {
            AuditLog::record($by, 'guardian.ended', $this, ['minor_user_id' => $this->minor_user_id, 'guardian_user_id' => $this->guardian_user_id]);
            $this->removeGuardianCopy();
            $this->delete();
        });
        foreach (array_filter($told) as $user) {
            $user->notify(new GuardianNotice('guardian_ended', ['name' => $name], $this->minor_user_id, $this->guardian_user_id));
        }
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
                ->whereIn('type', NewMessage::TYPES)->where('data->conversation_id', $id)->delete();
        }
        // B116: the Football › Trial days bells about the child ("{name} registered for…") go too, and (part 2b) the bells
        // "Contactfoot removed the offer {name} applied to".
        DatabaseNotification::where('notifiable_type', (new User)->getMorphClass())->where('notifiable_id', $this->guardian_user_id)
            ->whereIn('type', [...TrialDayNotice::wardTypes(), ...TrialDayAttendanceNotice::wardTypes(), ...OfferRemovedNotice::wardTypes()])->where('data->ward_id', $this->minor_user_id)->delete();
    }

    /**
     * B102: report types that may put a guardian's links on hold at once when someone other than the child reports
     * (Messages, account): a child at risk, harassment, a request for money (scam) and inappropriate content. The
     * others (fake_club, fake_profile, spam, other) are saved for the admin queue but hold nothing: they say nothing
     * about the child's safety, and "other" or "spam" would let anyone cut a link with no reason.
     */
    public const HOLDING_REPORT_TYPES = ['minor_safety', 'harassment', 'asks_for_money', 'inappropriate_content'];

    /** B102: reports by one account that may put guardian links on hold in 24 hours (later reports go to the admin queue only). */
    public const HOLDS_PER_REPORTER_PER_DAY = 1;

    /**
     * B104: seconds a report waits for another report by the same account that is checking/holding at the same moment
     * (the per-reporter lock). Past it the report is only saved for the admin queue. A property so tests can shorten it.
     */
    public static int $holdLockWait = 5;

    /**
     * Contactfoot Protect › "Report a parent or guardian link" (decisions.md 2026-12-31): reasons that let another parent
     * or guardian of the child hold this link: the safety reasons of B102 and "not the child's parent or guardian"
     * (fake_profile). "Other" goes to the team's queue only.
     */
    public const PARENT_HOLDING_REPORT_TYPES = [...self::HOLDING_REPORT_TYPES, 'fake_profile'];

    /**
     * Contactfoot Protect › "Report a parent or guardian link" (decisions.md 2026-12-31): the links $user may report. The
     * child: each of their own links. A parent or guardian whose link counts: the child's other links (another parent
     * or guardian of the same child). Never their own link as the guardian (they end it), nor anyone else's.
     */
    public static function reportableBy(User $user): Builder
    {
        $wards = self::counting()->where('guardian_user_id', $user->id)->select('minor_user_id');

        return self::query()->where(fn (Builder $q) => $q->where('minor_user_id', $user->id)
            ->orWhere(fn (Builder $o) => $o->whereIn('minor_user_id', $wards)->where('guardian_user_id', '!=', $user->id)));
    }

    /**
     * A report about this link (Report::created). The child's own report holds it at once, whatever the reason (Q20,
     * B102: neither limited nor counted). Another parent or guardian of the child (Contactfoot Protect) holds it only with
     * a reason of PARENT_HOLDING_REPORT_TYPES and within the B102 limit (one hold per reporter a day, counted); otherwise
     * the report waits in the team's queue (Administration › Reports). No bell either way.
     */
    public function reported(Report $report): void
    {
        if ($report->reporter_id !== null && $report->reporter_id === $this->minor_user_id) {
            $this->putOnHold($report, true);

            return;
        }
        self::holdWithinLimit($report, fn () => collect([$this]), self::PARENT_HOLDING_REPORT_TYPES);
    }

    /**
     * A report about the guardian (Report::created): on hold until an admin checks it. No bell (the guardian is not told who).
     * $byChild: the child's own report of the link, marked in the audit row so it never counts against the child's B102
     * limit, even once the link has ended.
     */
    public function putOnHold(Report $report, bool $byChild = false): void
    {
        if ($this->isOnHold()) {
            return;
        }
        $this->forceFill(['on_hold_at' => now()])->save();
        AuditLog::record(null, 'guardian.on_hold', $this, ['report_id' => $report->id, ...($byChild ? ['by' => 'child'] : [])]);
    }

    /**
     * Admin check done, link confirmed (Administration › Guardian links, AdminGuardians): the link counts again. The
     * reports are closed separately (Report::resolve). Nothing happens when it is not on hold. A suspended admin: 403.
     */
    public function releaseHold(User $admin): void
    {
        abort_unless($admin->isActiveAdmin(), 403);
        if (! $this->isOnHold()) {
            return;
        }
        $this->forceFill(['on_hold_at' => null])->save();
        AuditLog::record($admin, 'guardian.hold_released', $this);
    }

    /**
     * Undo of a release (Administration › Guardian links): the link is on hold again until the team decides. The audit
     * row has no report_id, so it never counts as a reporter's hold (B102).
     */
    public function holdAgainBy(User $admin): void
    {
        abort_unless($admin->isActiveAdmin(), 403);
        if ($this->isOnHold()) {
            return;
        }
        $this->forceFill(['on_hold_at' => now()])->save();
        AuditLog::record($admin, 'guardian.on_hold', $this, ['by' => 'admin']);
    }

    /**
     * Holds every link where $user is the guardian (a report about that account). Same B102 limits as Messages
     * reports (type, one per reporter a day). No route reports an account yet: one that does must also check that the
     * guardian was in contact with the reporter, as holdLinksInConversation does.
     */
    public static function holdLinksOf(User $user, Report $report): void
    {
        self::holdWithinLimit($report, fn () => self::where('guardian_user_id', $user->id)->get());
    }

    /**
     * B96 / B102: a report of a conversation (Messages) is about the people writing on the other side. A guardian's
     * links are held only when the guardian wrote at least one message in it before the report (e.g. an agent or a
     * photographer the guardian contacted): not the reporter, not club staff (a club is not a guardian there), not
     * guardians who only read a child's conversation (wrote nothing in it), and not a guardian someone else opened an empty
     * or one-sided conversation with (user ids are sequential: any account could otherwise cut children's links).
     * Also only for HOLDING_REPORT_TYPES and at most HOLDS_PER_REPORTER_PER_DAY reports per reporter; every report
     * is still saved for the admin queue.
     */
    public static function holdLinksInConversation(Conversation $conversation, Report $report): void
    {
        self::holdWithinLimit($report, function () use ($conversation, $report) {
            // A parent or guardian who replied in the child's conversation (decisions.md 2026-12-30) wrote there too, on the
            // child's side: only a report from the club's side counts them (B300: the child, or another parent, reporting
            // the club never holds the child's own parent).
            $reporterRole = $conversation->participants()->where('user_id', $report->reporter_id)->value('role');
            $roles = $reporterRole === ConversationParticipant::CLUB
                ? [ConversationParticipant::PERSON, ConversationParticipant::GUARDIAN]
                : [ConversationParticipant::PERSON];
            $people = $conversation->participants()->whereIn('role', $roles)
                ->where('user_id', '!=', $report->reporter_id)->pluck('user_id');
            $writers = $conversation->messages()->whereIn('user_id', $people)
                ->where('created_at', '<=', $report->created_at)->distinct()->pluck('user_id');

            return self::whereIn('guardian_user_id', $writers)->get();
        });
    }

    /**
     * B102: a report by someone other than the child (Messages, account) may hold links only with a safety type and
     * while its reporter has not held links with another report in the last 24 hours. The child's own report of
     * their link (target Guardian) is neither limited nor counted.
     *
     * B104: the limit check and the hold run under one lock per reporter (atomic cache lock: a unique row in
     * cache_locks with the database store, flock with the file store; works on SQLite and MySQL), so two reports sent
     * at the same moment can't both see "no hold used yet". The report row is already saved (Report::created) and no
     * caller wraps it in a transaction, so the second report sees the first one's audit row once it gets the lock.
     * If the lock can't be had in $holdLockWait seconds, nothing is held (the report stays in the admin queue).
     *
     * @param  \Closure(): Collection<int, self>  $links  the links this report would hold
     * @param  list<string>|null  $types  the report types that may hold (default HOLDING_REPORT_TYPES)
     */
    private static function holdWithinLimit(Report $report, \Closure $links, ?array $types = null): void
    {
        if ($report->reporter_id === null || ! in_array($report->type, $types ?? self::HOLDING_REPORT_TYPES, true)) {
            return;
        }
        try {
            Cache::lock('guardian-holds:'.$report->reporter_id, 30)->block(self::$holdLockWait, function () use ($report, $links) {
                if (self::reporterMayStillHold($report)) {
                    $links()->each->putOnHold($report);
                }
            });
        } catch (LockTimeoutException) {
            Log::warning('Guardian hold skipped: another report by the same account was still being handled.', ['report_id' => $report->id]);
        }
    }

    /** B102: true while the reporter has caused fewer than HOLDS_PER_REPORTER_PER_DAY holds in the last 24 hours. */
    private static function reporterMayStillHold(Report $report): bool
    {
        $since = now()->subDay();
        $heldBy = AuditLog::where('action', 'guardian.on_hold')->where('created_at', '>=', $since)->pluck('meta')
            ->map(fn ($meta) => ($meta['by'] ?? null) === 'child' ? null : ($meta['report_id'] ?? null))->filter()->unique()->values();
        if ($heldBy->isEmpty()) {
            return true;
        }
        // The child's own reports of their links are not counted (marked "by child" since 2026-12-31; older rows: the link's
        // child is the reporter); another parent's report of a link is.
        $used = Report::whereIn('id', $heldBy)->whereKeyNot($report->id)->where('reporter_id', $report->reporter_id)
            ->where(fn ($q) => $q->whereNull('reportable_type')->orWhereNot(fn ($own) => $own
                ->where('reportable_type', (new self)->getMorphClass())
                ->whereIn('reporter_id', fn ($s) => $s->select('minor_user_id')->from('guardians')->whereColumn('guardians.id', 'reports.reportable_id'))))
            ->count();

        return $used < self::HOLDS_PER_REPORTER_PER_DAY;
    }
}
