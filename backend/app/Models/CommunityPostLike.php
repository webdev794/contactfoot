<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Network › Community: one like per member and post (unique index). Who liked is never shown, only the count. */
class CommunityPostLike extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['community_post_id', 'user_id'];

    public function post(): BelongsTo
    {
        return $this->belongsTo(CommunityPost::class, 'community_post_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
