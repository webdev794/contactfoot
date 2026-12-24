<?php

namespace App\Policies;

use App\Models\Media;
use App\Models\User;

/**
 * Public media: anyone (also guests), but never a minor's media.
 * verified_clubs media: the owner, the owner's guardian, admins and members of verified clubs.
 */
class MediaPolicy
{
    public function view(?User $user, Media $media): bool
    {
        if ($media->isPublic()) {
            return true;
        }
        if ($user === null) {
            return false;
        }

        return $media->user_id === $user->id
            || $user->isActiveAdmin()
            || $user->isGuardianOf($media->user)
            || $user->isMemberOfVerifiedClub()
            || $user->isVerifiedScoutOrAgent(); // TODO: always false until scout/agent verification exists
    }

    public function create(User $user): bool
    {
        return ! $user->isSuspended();
    }

    public function update(User $user, Media $media): bool
    {
        return $media->user_id === $user->id;
    }

    /** Owner removes it; admins remove content too. */
    public function delete(User $user, Media $media): bool
    {
        return $media->user_id === $user->id || $user->isActiveAdmin();
    }
}
