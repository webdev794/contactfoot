<?php

namespace App\Policies;

use App\Models\User;
use App\Models\VirtualTrialSubmission;

/**
 * Only members of the trial's club review a sent trial, and only while the club is verified (the same
 * condition MediaPolicy uses for the videos). Drafts are never shown to the club.
 */
class VirtualTrialSubmissionPolicy
{
    public function review(User $user, VirtualTrialSubmission $submission): bool
    {
        $trial = $submission->trial;

        return $submission->status !== 'draft'
            && ! $user->isSuspended()
            && $user->isClub()
            && $trial !== null
            && $user->isMemberOf($trial->club_id)
            && (bool) $trial->club?->isVerified();
    }
}
