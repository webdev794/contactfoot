<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by VirtualTrial / VirtualTrialSubmission when a rule refuses an action. $reason is a code the
 * page translates (virtual_trials.errors.<reason>): suspended, wrong_role, trial_closed,
 * date_of_birth_required, age_out_of_range, guardian_required, already_sent, not_a_drill, media_not_owned, videos_missing,
 * club_not_verified, free_trial_not_declared, deadline_missing, deadline_passed.
 */
class TrialActionRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Virtual trial action refused: $reason");
    }
}
