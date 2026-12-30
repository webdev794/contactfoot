<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message of a conversation. Written only through Conversation::send() (rules, guardians, bell). by_guardian: written
 * by a parent or guardian of the child in the child's conversation (shown "parent or guardian of {child}" to everyone).
 */
class Message extends Model
{
    public const MAX_LENGTH = 2000;

    protected $fillable = ['user_id', 'body', 'by_guardian'];

    protected function casts(): array
    {
        return ['by_guardian' => 'boolean'];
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
}
