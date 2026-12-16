<?php

namespace App\Models;

use App\Models\Concerns\ValidatesCodes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a player's private scholarship tracker ("My applications" on My space › Scholarships): a listed
 * scholarship the player tracks, or a university the player typed in. The player sets the status himself;
 * nothing is sent to the university or to anyone else. Created only by ScholarshipsController (rules in
 * User::scholarshipBlockReason).
 */
class ScholarshipApplication extends Model
{
    use ValidatesCodes;

    public const MAX_PER_USER = 50;

    protected $fillable = ['scholarship_id', 'institution', 'level', 'deadline', 'status'];

    protected array $codeFields = ['status' => 'scholarship_statuses'];

    protected $attributes = ['status' => 'to_prepare'];

    protected function casts(): array
    {
        return ['deadline' => 'date'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scholarship(): BelongsTo
    {
        return $this->belongsTo(Scholarship::class);
    }
}
