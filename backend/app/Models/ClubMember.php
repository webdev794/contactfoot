<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/** A user who manages a club (club_members). member_role: owner | staff. */
class ClubMember extends Pivot
{
    /** @use HasFactory<\Database\Factories\ClubMemberFactory> */
    use HasFactory;

    protected $table = 'club_members';

    public $incrementing = true;

    protected $fillable = ['club_id', 'user_id', 'member_role'];

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
