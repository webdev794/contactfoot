<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Links a guardian account to an under-18 account. The link counts once consent_at is set. */
class Guardian extends Model
{
    /** @use HasFactory<\Database\Factories\GuardianFactory> */
    use HasFactory;

    protected $fillable = ['guardian_user_id', 'minor_user_id', 'relationship', 'consent_at'];

    protected function casts(): array
    {
        return ['consent_at' => 'datetime'];
    }

    public function guardian(): BelongsTo
    {
        return $this->belongsTo(User::class, 'guardian_user_id');
    }

    public function minor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'minor_user_id');
    }

    public function isConsented(): bool
    {
        return $this->consent_at !== null;
    }
}
