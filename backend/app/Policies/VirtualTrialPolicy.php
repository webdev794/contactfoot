<?php

namespace App\Policies;

use App\Models\User;
use App\Models\VirtualTrial;

/** A club's members manage (close, review) its virtual trials. */
class VirtualTrialPolicy
{
    public function manage(User $user, VirtualTrial $trial): bool
    {
        return ! $user->isSuspended() && $user->isClub() && $user->isMemberOf($trial->club_id);
    }
}
