<?php

namespace App\Policies;

use App\Models\Club;
use App\Models\User;

class ClubPolicy
{
    /** Verified clubs are public; pending or rejected ones only for their members and admins. */
    public function view(?User $user, Club $club): bool
    {
        return $club->isVerified() || ($user && ($user->isActiveAdmin() || $user->isMemberOf($club)));
    }

    public function update(User $user, Club $club): bool
    {
        return $user->isMemberOf($club);
    }

    /** Only admins verify or reject clubs (and review their documents). */
    public function verify(User $user, Club $club): bool
    {
        return $user->isActiveAdmin();
    }

    /** Active admins and the club's own staff (not suspended) open its verification documents (ClubDocument::canBeOpenedBy). */
    public function viewDocuments(User $user, Club $club): bool
    {
        return $user->isActiveAdmin() || (! $user->isSuspended() && $user->isMemberOf($club));
    }
}
