<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The outgoing mail settings entered on Administration › Settings (part 3a, Q21). One row at most, read and changed only
 * through App\Services\MailSettings. The password is encrypted with the app key and never sent to a page.
 */
class MailSetting extends Model
{
    protected $hidden = ['password'];

    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'password' => 'encrypted',
            'tested_at' => 'datetime',
            'test_ok' => 'boolean',
        ];
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
