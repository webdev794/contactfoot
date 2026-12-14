<?php

namespace App\Exceptions;

use RuntimeException;

/** Thrown when an offer is set to "published" but breaks a publishing rule. $reason is a code A's UI can translate. */
class OfferNotPublishable extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Offer cannot be published: $reason");
    }
}
