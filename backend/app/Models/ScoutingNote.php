<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A club's scouting note on a player (Network › For clubs › Scouting notes): 1-5 stars and an observation.
 * Private to the club (all its members), never shown to the player or other clubs. Removed with the player's
 * account; kept without author when the author's account goes.
 */
class ScoutingNote extends Model
{
    public const MAX_LENGTH = 500;

    /** Per club, so a script can't fill the table. */
    public const MAX_PER_CLUB = 2000;

    protected $fillable = ['club_id', 'player_user_id', 'author_id', 'rating', 'body'];

    protected function casts(): array
    {
        return ['rating' => 'integer'];
    }

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(User::class, 'player_user_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
