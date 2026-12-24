<?php

namespace App\Policies;

use App\Models\AuditLog;
use App\Models\User;

/** Only admins read the audit log (not a suspended admin, B151); nobody edits or deletes it. */
class AuditLogPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActiveAdmin();
    }

    public function view(User $user, AuditLog $entry): bool
    {
        return $user->isActiveAdmin();
    }

    public function update(User $user, AuditLog $entry): bool
    {
        return false;
    }

    public function delete(User $user, AuditLog $entry): bool
    {
        return false;
    }
}
