<?php

namespace App\Exceptions;

use RuntimeException;

/** Thrown by Application::submit(); $reason is the same code User::applyBlockReason() returns. */
class CannotApply extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Cannot apply: $reason");
    }
}
