<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by Scholarship when a rule refuses a club's action. $reason is a code the page translates
 * (scholarships.errors.<reason>): not_a_member, club_not_verified, free_required, deadline_passed, asks_for_money,
 * guarantee, outside_contact, too_many_open, already_closed, not_closed; moderation (decisions.md 2026-12-29): under_review
 * (hidden while Contactfoot checks a report), removed (by Contactfoot), not_hidden (put back what is not hidden).
 */
class ScholarshipRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Scholarship action refused: $reason");
    }
}
