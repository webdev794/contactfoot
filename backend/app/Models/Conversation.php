<?php

namespace App\Models;

use App\Notifications\NewMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\DB;

/**
 * A protected conversation (My space › Messages) between two sides: two people (direct contact), or a person
 * and a club (every member of the club takes part; the person sees the club's name). It may be about an
 * application or a virtual trial submission (context).
 *
 * Safety rules (notes/requirements.md, "Players under 18"; owner's rule for B50, 2026-12-17):
 * - A protected person (under 18, or a player without a date of birth) talks only with verified clubs/academies.
 *   No other adult (agent, scout, photographer, coach, sponsor, unverified club, adult player) ever writes in a
 *   conversation with them, even one the minor opened; the minor can't open one with such adults either.
 * - The verified club writes only while the person has a date of birth and a consented guardian; the minor
 *   writes only with a consented guardian. If consent is withdrawn or the club loses its verification, writing
 *   stops (checked on every message); what was written stays readable.
 * - Consented guardians of an under-18 person get a copy of the conversation (participant role "guardian"), can block
 *   and report it. In a conversation with a club they also reply, as themselves, while their link counts (decisions.md
 *   2026-12-30 "Messages: guardians reply"; their messages are marked by_guardian for every reader); they never start
 *   one for the child, and only read a direct conversation.
 * - Any participant can block the conversation (nobody writes until they unblock) or report it (Report model,
 *   admin queue).
 * Open conversations only through openWithClub()/openDirect() and write only through send().
 */
class Conversation extends Model
{
    protected $fillable = ['club_id', 'context_type', 'context_id', 'started_by', 'last_message_at'];

    protected function casts(): array
    {
        return ['last_message_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        // Messages go with the conversation (foreign key, no model events): their files are deleted here first, one by one
        // through the model so they leave the private disk (decisions.md 2026-12-31 "Messages: attachments").
        static::deleting(fn (Conversation $c) => MessageAttachment::whereIn('message_id', $c->messages()->select('id'))->get()->each->delete());
    }

    // ---- Relations -------------------------------------------------------

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    /** Application or VirtualTrialSubmission this conversation is about (null: direct contact). */
    public function context(): MorphTo
    {
        return $this->morphTo();
    }

    public function participants(): HasMany
    {
        return $this->hasMany(ConversationParticipant::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function participantFor(User $user): ?ConversationParticipant
    {
        return $this->participants->firstWhere('user_id', $user->id);
    }

    // ---- Who may write first ----------------------------------------------

    /**
     * Under 18, or a player without a date of birth (who could be under 18). The ONE place that decides who counts as
     * an adult for Messages, booking photographers (PhotoBooking) and posting in Community (CommunityPost).
     * Q19 (B76): a consented guardian (User::isConsentedGuardian) without a date of birth is not protected; when the
     * consent is withdrawn or the link removed, they are protected again. Not used by the clubs' talent search,
     * applications, virtual trials, scholarships or media visibility, which keep needing a date of birth.
     */
    public static function isProtected(User $user): bool
    {
        if ($user->isMinor()) {
            return true;
        }

        return $user->isPlayer() && $user->dateOfBirth() === null && ! $user->isConsentedGuardian();
    }

    /**
     * Why $by may not open a conversation between $club and $person, null when allowed. $by is either the
     * person (writing to the club) or a member of the club (writing to the person).
     * Codes (messages.errors.*): suspended, unavailable, protected, no_birth_date, guardian_required,
     * date_of_birth_required, own_guardian_required, clubs_only.
     */
    public static function clubBlockReason(Club $club, User $person, User $by): ?string
    {
        if ($by->isSuspended()) {
            return 'suspended';
        }
        if ($person->isSuspended() || $person->isAdmin() || $person->isMemberOf($club) || ! $club->members()->exists()) {
            return 'unavailable';
        }
        if ($by->is($person)) {
            // A protected person writes only to verified clubs/academies.
            return self::ownBlockReason($person)
                ?? (self::isProtected($person) && ! $club->isVerified() ? 'clubs_only' : null);
        }
        if (! $by->isMemberOf($club)) {
            return 'unavailable';
        }

        return self::protectedBlockReason($person, $club->isVerified());
    }

    /** Why $from may not open a direct conversation with $to (person to person), null when allowed. */
    public static function directBlockReason(User $from, User $to): ?string
    {
        if ($from->isSuspended()) {
            return 'suspended';
        }
        if ($to->is($from) || $to->isAdmin() || $to->isSuspended()) {
            return 'unavailable';
        }

        // Nobody talks person to person with a protected user, whoever opens it (B50).
        return self::protectedBlockReason($to, false) ?? (self::isProtected($from) ? 'clubs_only' : null);
    }

    /** Writing to a protected person: only a verified club/academy, with a consented guardian copied. */
    private static function protectedBlockReason(User $to, bool $byVerifiedClub): ?string
    {
        if (! self::isProtected($to)) {
            return null;
        }
        if (! $byVerifiedClub) {
            return 'protected';
        }
        if ($to->dateOfBirth() === null) {
            return 'no_birth_date';
        }

        return $to->hasLinkedGuardian() ? null : 'guardian_required';
    }

    /** A protected user writing (to a verified club): needs a date of birth, and a consented guardian when under 18. */
    private static function ownBlockReason(User $from): ?string
    {
        if (! self::isProtected($from)) {
            return null;
        }
        if ($from->dateOfBirth() === null) {
            return 'date_of_birth_required';
        }

        return $from->hasLinkedGuardian() ? null : 'own_guardian_required';
    }

    /**
     * B117 (Claude safety default, 2026-12-21): the offer (of an application) or trial day (of a registration) a
     * conversation is about is hidden after an "asks for money" report. While it is, the club neither starts nor
     * continues conversations through it (code "under_review"); the application or registration stays, the person
     * still writes, and an admin putting it back lifts it. A sent virtual trial: the club's trial (reported since
     * decisions.md 2026-12-31).
     */
    public static function contextHeldForMoney(?Model $context): bool
    {
        $item = match (true) {
            $context instanceof Application => $context->offer,
            $context instanceof TrialDayRegistration => $context->trialDay,
            $context instanceof VirtualTrialSubmission => $context->trial,
            // "Message the club" about a club's scholarship (decisions.md 2026-12-29): the scholarship itself.
            $context instanceof Scholarship => $context,
            default => null,
        };

        return $item !== null && $item->isHeldForMoneyReport();
    }

    // ---- Opening -----------------------------------------------------------

    /**
     * The conversation between $club and $person (about $context, or direct when null); created when missing.
     * Check clubBlockReason() first.
     */
    public static function openWithClub(Club $club, User $person, User $by, ?Model $context = null): self
    {
        return DB::transaction(function () use ($club, $person, $by, $context) {
            // One conversation per club, person and context, also when two staff click at once (MySQL; SQLite
            // already serialises writes): the context row (application, registration…) is locked first.
            $context?->newQuery()->whereKey($context->getKey())->lockForUpdate()->first();
            $existing = self::query()
                ->where('club_id', $club->id)
                ->when($context,
                    fn (Builder $q) => $q->where('context_type', $context->getMorphClass())->where('context_id', $context->getKey()),
                    fn (Builder $q) => $q->whereNull('context_type'))
                ->whereHas('participants', fn (Builder $q) => $q->where('user_id', $person->id)->where('role', ConversationParticipant::PERSON))
                ->first();
            if ($existing) {
                $existing->syncParticipants();

                return $existing;
            }

            $conversation = self::create([
                'club_id' => $club->id,
                'context_type' => $context?->getMorphClass(),
                'context_id' => $context?->getKey(),
                'started_by' => $by->id,
            ]);
            $conversation->participants()->create(['user_id' => $person->id, 'role' => ConversationParticipant::PERSON]);
            $conversation->syncParticipants();

            return $conversation;
        });
    }

    /** The direct conversation between two people; created when missing. Check directBlockReason() first. */
    public static function openDirect(User $from, User $to): self
    {
        return DB::transaction(function () use ($from, $to) {
            $existing = self::query()->whereNull('club_id')->whereNull('context_type')
                ->whereHas('participants', fn (Builder $q) => $q->where('user_id', $from->id)->where('role', ConversationParticipant::PERSON))
                ->whereHas('participants', fn (Builder $q) => $q->where('user_id', $to->id)->where('role', ConversationParticipant::PERSON))
                ->first();
            if ($existing) {
                $existing->syncParticipants();

                return $existing;
            }

            $conversation = self::create(['started_by' => $from->id]);
            $conversation->participants()->createMany([
                ['user_id' => $from->id, 'role' => ConversationParticipant::PERSON],
                ['user_id' => $to->id, 'role' => ConversationParticipant::PERSON],
            ]);
            $conversation->syncParticipants();

            return $conversation;
        });
    }

    /**
     * Adds the club's current members (club side) and the consented guardians of every under-18 person
     * (read-only copy). Nobody is removed: past staff and guardians keep what they already read.
     */
    public function syncParticipants(): void
    {
        $present = $this->participants()->pluck('user_id')->all();
        $add = [];
        if ($this->club_id && $this->club) {
            foreach ($this->club->members()->pluck('users.id') as $id) {
                $add[$id] ??= ConversationParticipant::CLUB;
            }
        }
        $persons = User::whereIn('id', $this->participants()->where('role', ConversationParticipant::PERSON)->pluck('user_id'))->get();
        foreach ($persons as $person) {
            if ($person->isMinor()) {
                foreach (Guardian::counting()->where('minor_user_id', $person->id)->pluck('guardian_user_id') as $id) {
                    $add[$id] ??= ConversationParticipant::GUARDIAN;
                }
            }
        }
        foreach ($add as $id => $role) {
            if (! in_array($id, $present, true)) {
                $this->participants()->create(['user_id' => $id, 'role' => $role]);
            }
        }
        $this->unsetRelation('participants');
    }

    // ---- Writing -----------------------------------------------------------

    public function isBlocked(): bool
    {
        return $this->participants->contains(fn (ConversationParticipant $p) => $p->blocked_at !== null);
    }

    /**
     * Why $by may not write here now, null when allowed. Codes (messages.errors.*): unavailable, read_only,
     * suspended, blocked, closed (the other side left), under_review (club side, B117: contextHeldForMoney()), and for conversations with a protected person:
     * protected (not a verified club: an adult in a direct conversation, or the club lost its verification),
     * clubs_only (the protected person, same cases), no_birth_date / guardian_required (club side) and
     * date_of_birth_required / own_guardian_required (the person), e.g. after the guardian's consent is withdrawn.
     */
    public function sendBlockReason(User $by): ?string
    {
        $me = $this->participantFor($by);
        if (! $me) {
            return 'unavailable';
        }
        if ($me->role === ConversationParticipant::GUARDIAN) {
            // A parent or guardian replies in the child's conversations with a club, only while the link counts
            // (Guardian::scopeCounting: child under 18 and active, guardian active, not on hold); a direct one is read only.
            if (! $this->club_id) {
                return 'read_only';
            }
            if (! $me->isCurrent()) {
                return 'unavailable';
            }
        }
        if ($by->isSuspended()) {
            return 'suspended';
        }
        if ($this->isBlocked()) {
            return 'blocked';
        }
        $writers = $this->participants->filter(fn (ConversationParticipant $p) => $p->canWrite());
        if ($me->role === ConversationParticipant::CLUB && (! $this->club || ! $by->isMemberOf($this->club))) {
            return 'unavailable';
        }
        // B117: the club doesn't write through an offer / trial day hidden after an "asks for money" report.
        if ($me->role === ConversationParticipant::CLUB && self::contextHeldForMoney($this->context)) {
            return 'under_review';
        }
        $protected = $writers->first(fn (ConversationParticipant $p) => $p->role === ConversationParticipant::PERSON
            && $p->user && self::isProtected($p->user))?->user;
        if ($protected && ($reason = $this->protectedSendReason($me, $by, $protected))) {
            return $reason;
        }
        if ($me->role === ConversationParticipant::CLUB) {
            return $writers->where('role', ConversationParticipant::PERSON)->isEmpty() ? 'closed' : null;
        }
        if ($me->role === ConversationParticipant::GUARDIAN) {
            // The other side of a guardian is the club: closed once it has no members left here.
            return $writers->contains(fn (ConversationParticipant $p) => $p->role === ConversationParticipant::CLUB
                && $p->user?->isMemberOf($this->club)) ? null : 'closed';
        }
        // The other side: another person, or a club that still has members.
        $others = $writers->filter(fn (ConversationParticipant $p) => $p->user_id !== $by->id
            && ($p->role === ConversationParticipant::PERSON || ($this->club && $p->user?->isMemberOf($this->club))));

        return $others->isEmpty() ? 'closed' : null;
    }

    /**
     * B50: with a protected person, only a verified club, that person and their counting parent or guardian write,
     * checked again on every message.
     */
    private function protectedSendReason(ConversationParticipant $me, User $by, User $person): ?string
    {
        if (! $this->club || ! $this->club->isVerified()) {
            return self::isProtected($by) ? 'clubs_only' : 'protected';
        }

        return match ($me->role) {
            ConversationParticipant::CLUB => self::protectedBlockReason($person, true),
            ConversationParticipant::GUARDIAN => null, // their link counts (checked above), so the child has one
            default => self::ownBlockReason($by),
        };
    }

    /**
     * Why $by may not send a file of $kind (MessageAttachment::PHOTO / PDF) here, besides sendBlockReason(); null when
     * allowed (decisions.md 2026-12-31 "Messages: attachments"): a player under 18 (or without a date of birth:
     * isProtected) sends and receives photos only, never a PDF (where contracts and fee requests come), so no PDF goes
     * into a conversation with such a person, whoever sends it (the club, the child, a parent or guardian).
     */
    public function fileBlockReason(User $by, string $kind): ?string
    {
        return $kind === MessageAttachment::PDF && ! $this->allowsPdf($by) ? 'file_minor_pdf' : null;
    }

    /** PDF files may be sent here by $by: neither $by nor a person side of the conversation is protected (under 18). */
    public function allowsPdf(User $by): bool
    {
        if (self::isProtected($by)) {
            return false;
        }

        return ! $this->participants->contains(fn (ConversationParticipant $p) => $p->role === ConversationParticipant::PERSON
            && $p->user !== null && self::isProtected($p->user));
    }

    /**
     * Stores a message (check sendBlockReason() first; for a file also fileBlockReason()) and rings the bell of those who
     * had nothing unread here and don't have the conversation open on screen (B51: the inbox's next reload marks it read).
     * $attachment: the file sent with it (stored by App\Services\MessageFiles, saved here with the message); its text, the
     * caption, may then be empty.
     */
    public function send(User $by, string $body, ?MessageAttachment $attachment = null): Message
    {
        $asGuardian = $this->participants()->where('user_id', $by->id)->value('role') === ConversationParticipant::GUARDIAN;
        $message = DB::transaction(function () use ($by, $body, $asGuardian, $attachment) {
            $this->syncParticipants();
            $message = $this->messages()->create(['user_id' => $by->id, 'body' => $body, 'by_guardian' => $asGuardian]);
            if ($attachment !== null) {
                $message->attachment()->save($attachment);
            }
            $this->forceFill(['last_message_at' => $message->created_at])->save();

            return $message;
        });

        $participants = $this->participants()->with('user')->get();
        $sender = $participants->firstWhere('user_id', $by->id);
        $senderName = $sender?->role === ConversationParticipant::CLUB && $this->club ? $this->club->name : $by->name;
        $minor = $participants->first(fn ($p) => $p->role === ConversationParticipant::PERSON && $p->user?->isMinor());

        foreach ($participants as $p) {
            if ($p->user_id === $by->id) {
                $p->forceFill(['last_read_message_id' => $message->id])->save();

                continue;
            }
            // Open on screen: no bell, the inbox's next reload shows and reads it (B51). A guardian whose link no
            // longer counts (on hold, child 18, account suspended) gets none either (Q20).
            if (! $p->user || $p->isOnScreen() || ! $p->isCurrent()) {
                continue;
            }
            // Only the first unread message of a conversation rings the bell (no flood while chatting); also when
            // the earlier unread ones rang none (they came while it was open, then it was closed).
            $alreadyRang = $this->messages()->where('id', '<', $message->id)
                ->where('id', '>', (int) $p->last_read_message_id)
                ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $p->user_id))
                ->exists()
                && $p->user->unreadNotifications()->whereIn('type', NewMessage::TYPES)
                    ->where('data->conversation_id', $this->id)->exists();
            if (! $alreadyRang) {
                if ($asGuardian && $minor?->user) {
                    // A parent or guardian wrote: "New message from Awa, parent or guardian of Kofi", for everyone here.
                    $p->user->notify(new NewMessage($this, $by->name, $minor->user->name, byGuardian: true));

                    continue;
                }
                if ($p->role === ConversationParticipant::GUARDIAN && $minor?->user_id === $by->id) {
                    // The child wrote: "Kofi wrote to FC Rivière-Nord" (not "Kofi wrote to Kofi").
                    $to = $this->club?->name ?? $participants->first(fn ($o) => $o->role === ConversationParticipant::PERSON && $o->user_id !== $by->id)?->user?->name;
                    $p->user->notify(new NewMessage($this, $senderName, $to));

                    continue;
                }
                $ward = $p->role === ConversationParticipant::GUARDIAN ? $minor?->user?->name : null;
                $p->user->notify(new NewMessage($this, $senderName, $ward));
            }
        }

        return $message;
    }

    /**
     * $user read the conversation: its messages and its bell notifications (B51) are read. $onScreen: shown in the
     * inbox now, so messages arriving in the next seconds don't ring the bell.
     */
    public function markReadFor(User $user, bool $onScreen = false): void
    {
        $max = $this->messages()->max('id');
        $values = array_filter(['last_read_message_id' => $max, 'seen_at' => $onScreen ? now() : null], fn ($v) => $v !== null);
        if ($values !== []) {
            $this->participants()->where('user_id', $user->id)->update($values);
        }
        $user->unreadNotifications()
            ->whereIn('type', NewMessage::TYPES)
            ->where('data->conversation_id', $this->id)
            ->update(['read_at' => now()]);
    }

    // ---- Unread ------------------------------------------------------------

    /** Conversations of $user with a message from someone else that $user has not read. */
    public static function unreadCountFor(User $user): int
    {
        return ConversationParticipant::where('user_id', $user->id)->current()
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('messages')
                ->whereColumn('messages.conversation_id', 'conversation_participants.conversation_id')
                ->whereRaw('messages.id > coalesce(conversation_participants.last_read_message_id, 0)')
                ->where(fn ($w) => $w->whereNull('messages.user_id')->orWhere('messages.user_id', '!=', $user->id)))
            ->count();
    }
}
