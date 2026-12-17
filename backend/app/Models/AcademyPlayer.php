<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "My academy" (Network › For clubs): a young player of the club's own academy, typed by the club (not an account),
 * with a category, a development goal and a progress the staff move by hand. Private to the club.
 */
class AcademyPlayer extends Model
{
    public const CATEGORIES = ['U13', 'U15', 'U17', 'U19', 'U21'];

    public const MAX_PER_CLUB = 300;

    protected $fillable = ['club_id', 'name', 'category', 'goal', 'progress', 'added_by'];

    protected $attributes = ['progress' => 0];

    protected function casts(): array
    {
        return ['progress' => 'integer'];
    }

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }
}
