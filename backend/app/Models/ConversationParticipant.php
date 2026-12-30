<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A user taking part in a conversation. role: person (one side), club (staff of the conversation's club),
 * guardian (consented guardian of an under-18 person: reads, blocks and reports; replies in a conversation with a club
 * while the link counts, Conversation::sendBlockReason).
 * A guardian's copy counts only while their link to the child counts (Guardian::scopeCounting, Q20): on hold, the child
 * turned 18 or an account suspended -> the conversation is hidden from them and rings no bell (scopeCurrent /
 * isCurrent); an ended link removes the guardian's rows (Guardian::end).
 */
class ConversationParticipant extends Model
{
    public const PERSON = 'person';

    public const CLUB = 'club';

    public const GUARDIAN = 'guardian';

    /** A conversation seen this recently is open on screen (the inbox reloads it every 30 s): no bell (B51). */
    public const ON_SCREEN_SECONDS = 45;

    protected $fillable = ['user_id', 'role', 'last_read_message_id', 'blocked_at'];

    protected $attributes = ['role' => self::PERSON];

    protected function casts(): array
    {
        return ['blocked_at' => 'datetime', 'seen_at' => 'datetime', 'emailed_at' => 'datetime', 'last_read_message_id' => 'integer'];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isOnScreen(): bool
    {
        return $this->seen_at !== null && $this->seen_at->gt(now()->subSeconds(self::ON_SCREEN_SECONDS));
    }

    /** Rows the user may see now: every person/club row, and guardian rows whose link to a person here counts. */
    public function scopeCurrent(Builder $q): void
    {
        $q->where(fn (Builder $w) => $w->where('conversation_participants.role', '!=', self::GUARDIAN)
            ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('conversation_participants as wp')
                ->whereColumn('wp.conversation_id', 'conversation_participants.conversation_id')
                ->where('wp.role', self::PERSON)
                ->whereIn('wp.user_id', Guardian::counting()
                    ->whereColumn('guardians.guardian_user_id', 'conversation_participants.user_id')
                    ->select('guardians.minor_user_id'))));
    }

    /** Same rule as scopeCurrent for one row. */
    public function isCurrent(): bool
    {
        if ($this->role !== self::GUARDIAN) {
            return true;
        }

        return Guardian::counting()->where('guardian_user_id', $this->user_id)
            ->whereIn('minor_user_id', self::where('conversation_id', $this->conversation_id)->where('role', self::PERSON)->select('user_id'))
            ->exists();
    }

    /** One of the conversation's two sides (person or club); a guardian's own replies follow Conversation::sendBlockReason. */
    public function canWrite(): bool
    {
        return $this->role !== self::GUARDIAN;
    }
}
