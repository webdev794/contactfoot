<?php

namespace App\Policies;

use App\Models\PlayerProfile;
use App\Models\User;

class PlayerProfilePolicy
{
    /** Adults' passports are public; a minor's passport only for the minor, guardian, admins and verified clubs. */
    public function view(?User $user, PlayerProfile $profile): bool
    {
        if (! $profile->isMinor()) {
            return true;
        }
        if ($user === null) {
            return false;
        }

        return $profile->user_id === $user->id
            || $user->isActiveAdmin()
            || $user->isGuardianOf($profile->user)
            || $user->isMemberOfVerifiedClub();
    }

    /** A user edits only their own profile (admins included). */
    public function update(User $user, PlayerProfile $profile): bool
    {
        return $profile->user_id === $user->id;
    }

    public function delete(User $user, PlayerProfile $profile): bool
    {
        return $profile->user_id === $user->id;
    }
}
