<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by TrialDay / TrialDayRegistration when a rule refuses an action. $reason is a code the page translates
 * (trial_days.errors.<reason>). Posting: club_not_verified, free_trial_not_declared, date_missing, date_passed,
 * asks_for_money, guarantee, outside_contact, not_a_member, not_published. Registering: suspended, wrong_role,
 * trial_day_closed, already_registered, not_registered, date_of_birth_required, age_out_of_range, guardian_required, full.
 * Admin (putBack, Administration › Reports): not_hidden.
 */
class TrialDayRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Trial day action refused: $reason");
    }
}
