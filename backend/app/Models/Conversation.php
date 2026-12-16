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
 * Safety rules (notes/requirements.md, "Players under 18"):
 * - Nobody but a verified club/academy writes first to a protected person (under 18, or a player without a date
 *   of birth), and only when the minor has a consented guardian.
 * - A minor writes first only with a consented guardian. Consented guardians of an under-18 person get a
 *   read-only copy of the conversation (participant role "guardian"), can block and report it.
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

    /** Under 18, or a player without a date of birth (who could be under 18). */
    public static function isProtected(User $user): bool
    {
        return $user->isMinor() || ($user->isPlayer() && $user->dateOfBirth() === null);
    }

    /**
     * Why $by may not open a conversation between $club and $person, null when allowed. $by is either the
     * person (writing to the club) or a member of the club (writing to the person).
     * Codes (messages.errors.*): suspended, unavailable, protected, no_birth_date, guardian_required,
     * date_of_birth_required, own_guardian_required.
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
            return self::ownBlockReason($person);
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

        return self::protectedBlockReason($to, false) ?? self::ownBlockReason($from);
    }

    /** Writing first to a protected person: only a verified club/academy, with a consented guardian copied. */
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

    /** A protected user writing first: needs a date of birth, and a consented guardian when under 18. */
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

    // ---- Opening -----------------------------------------------------------

    /**
     * The conversation between $club and $person (about $context, or direct when null); created when missing.
     * Check clubBlockReason() first.
     */
    public static function openWithClub(Club $club, User $person, User $by, ?Model $context = null): self
    {
        return DB::transaction(function () use ($club, $person, $by, $context) {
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
                foreach ($person->guardianLinks()->whereNotNull('consent_at')->pluck('guardian_user_id') as $id) {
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
     * suspended, blocked, closed (the other side left), protected (the club lost its verification).
     */
    public function sendBlockReason(User $by): ?string
    {
        $me = $this->participantFor($by);
        if (! $me) {
            return 'unavailable';
        }
        if (! $me->canWrite()) {
            return 'read_only';
        }
        if ($by->isSuspended()) {
            return 'suspended';
        }
        if ($this->isBlocked()) {
            return 'blocked';
        }
        $writers = $this->participants->filter(fn (ConversationParticipant $p) => $p->canWrite());
        if ($me->role === ConversationParticipant::CLUB) {
            if (! $this->club || ! $by->isMemberOf($this->club)) {
                return 'unavailable';
            }
            $persons = $writers->where('role', ConversationParticipant::PERSON);
            if ($persons->isEmpty()) {
                return 'closed';
            }
            // A club that lost its verification no longer writes to under-18s.
            if (! $this->club->isVerified() && $persons->contains(fn ($p) => $p->user && self::isProtected($p->user))) {
                return 'protected';
            }

            return null;
        }
        // The other side: another person, or a club that still has members.
        $others = $writers->filter(fn (ConversationParticipant $p) => $p->user_id !== $by->id
            && ($p->role === ConversationParticipant::PERSON || ($this->club && $p->user?->isMemberOf($this->club))));

        return $others->isEmpty() ? 'closed' : null;
    }

    /** Stores a message (check sendBlockReason() first) and rings the bell of those who had nothing unread here. */
    public function send(User $by, string $body): Message
    {
        $message = DB::transaction(function () use ($by, $body) {
            $this->syncParticipants();
            $message = $this->messages()->create(['user_id' => $by->id, 'body' => $body]);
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
            // Only the first unread message of a conversation rings the bell (no flood while chatting).
            $hadUnread = $this->messages()->where('id', '<', $message->id)
                ->where('id', '>', (int) $p->last_read_message_id)
                ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $p->user_id))
                ->exists();
            if (! $hadUnread && $p->user) {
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

    public function markReadFor(User $user): void
    {
        $max = $this->messages()->max('id');
        if ($max !== null) {
            $this->participants()->where('user_id', $user->id)->update(['last_read_message_id' => $max]);
        }
    }

    // ---- Unread ------------------------------------------------------------

    /** Conversations of $user with a message from someone else that $user has not read. */
    public static function unreadCountFor(User $user): int
    {
        return ConversationParticipant::where('user_id', $user->id)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('messages')
                ->whereColumn('messages.conversation_id', 'conversation_participants.conversation_id')
                ->whereRaw('messages.id > coalesce(conversation_participants.last_read_message_id, 0)')
                ->where(fn ($w) => $w->whereNull('messages.user_id')->orWhere('messages.user_id', '!=', $user->id)))
            ->count();
    }
}
