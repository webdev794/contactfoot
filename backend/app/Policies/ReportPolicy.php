<?php

namespace App\Policies;

use App\Models\Report;
use App\Models\User;

/** Anyone signed in may report; only admins read and moderate reports (not a suspended admin, B151). */
class ReportPolicy
{
    public function create(User $user): bool
    {
        return true;
    }

    public function viewAny(User $user): bool
    {
        return $user->isActiveAdmin();
    }

    public function view(User $user, Report $report): bool
    {
        return $user->isActiveAdmin();
    }

    public function update(User $user, Report $report): bool
    {
        return $user->isActiveAdmin();
    }

    public function moderate(User $user, Report $report): bool
    {
        return $user->isActiveAdmin();
    }
}
