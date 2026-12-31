<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One message of a conversation. Written only through Conversation::send() (rules, guardians, bell). by_guardian: written
 * by a parent or guardian of the child in the child's conversation (shown "parent or guardian of {child}" to everyone).
 * It may carry one file (MessageAttachment, decisions.md 2026-12-31): then its text, the caption, may be empty.
 */
class Message extends Model
{
    public const MAX_LENGTH = 2000;

    protected $fillable = ['user_id', 'body', 'by_guardian'];

    protected function casts(): array
    {
        return ['by_guardian' => 'boolean'];
    }

    protected static function booted(): void
    {
        // A message deleted through the model takes its file with it (the attachment's own hook removes the files).
        static::deleting(fn (Message $m) => $m->attachment()->get()->each->delete());
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /** The author; null once they erased their account ("Deleted user"). */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The photo or PDF sent with this message, if any. */
    public function attachment(): HasOne
    {
        return $this->hasOne(MessageAttachment::class);
    }
}
