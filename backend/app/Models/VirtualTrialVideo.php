<?php

namespace App\Models;

use App\Models\Concerns\ValidatesCodes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The video a player chose for one drill of a virtual trial. media_id is null when the video was deleted. */
class VirtualTrialVideo extends Model
{
    use ValidatesCodes;

    protected $fillable = ['drill', 'media_id'];

    protected array $codeFields = ['drill' => 'drills'];

    public function submission(): BelongsTo
    {
        return $this->belongsTo(VirtualTrialSubmission::class, 'virtual_trial_submission_id');
    }

    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class);
    }
}
