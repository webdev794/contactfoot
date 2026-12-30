<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An admin account's two-factor sign-in (decisions.md 2026-12-30), read and changed only through
 * App\Services\AdminTwoFactors. The key is encrypted with the app key; neither it nor the recovery codes' hashes are ever
 * serialized. Confirmed = set up (a code was typed once); a row without confirmed_at is a set-up in progress.
 */
class AdminTwoFactor extends Model
{
    protected $fillable = ['user_id', 'secret', 'confirmed_at', 'last_step', 'recovery_codes', 'last_used_at'];

    protected $hidden = ['secret', 'recovery_codes', 'last_step'];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'recovery_codes' => 'array',
            'confirmed_at' => 'datetime',
            'last_used_at' => 'datetime',
            'last_step' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }

    public function recoveryCodesLeft(): int
    {
        return count($this->recovery_codes ?? []);
    }
}
