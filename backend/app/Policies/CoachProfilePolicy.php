<?php

namespace App\Policies;

use App\Models\CoachProfile;
use App\Models\User;

class CoachProfilePolicy
{
    public function view(?User $user, CoachProfile $profile): bool
    {
        return true;
    }

    /** A user edits only their own profile. */
    public function update(User $user, CoachProfile $profile): bool
    {
        return $profile->user_id === $user->id;
    }

    public function delete(User $user, CoachProfile $profile): bool
    {
        return $profile->user_id === $user->id;
    }

    /** Only admins mark a declared licence as checked. */
    public function checkLicence(User $user, CoachProfile $profile): bool
    {
        return $user->isActiveAdmin();
    }
}
