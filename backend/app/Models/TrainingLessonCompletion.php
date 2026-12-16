<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A training lesson the user finished (My space › Training). Created only by TrainingController::answer. */
class TrainingLessonCompletion extends Model
{
    protected $fillable = ['lesson'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
