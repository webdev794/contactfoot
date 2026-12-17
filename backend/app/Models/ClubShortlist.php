<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A player on a club's shortlist (Network › For clubs, the star). Private to the club: every member of the club
 * sees it, never the player or other clubs. Written only by ClubsController (verified clubs).
 */
class ClubShortlist extends Model
{
    protected $fillable = ['club_id', 'player_user_id', 'added_by'];

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(User::class, 'player_user_id');
    }
}
