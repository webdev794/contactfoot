<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A user taking part in a conversation. role: person (one side), club (staff of the conversation's club),
 * guardian (consented guardian of an under-18 person: reads, blocks and reports, does not write).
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
        return ['blocked_at' => 'datetime', 'seen_at' => 'datetime', 'last_read_message_id' => 'integer'];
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

    public function canWrite(): bool
    {
        return $this->role !== self::GUARDIAN;
    }
}
