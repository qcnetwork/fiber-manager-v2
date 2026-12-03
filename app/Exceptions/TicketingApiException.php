<?php

namespace App\Exceptions;

use RuntimeException;

/** A failed call to the Ticketing API; the message is shown to admins as is. */
class TicketingApiException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }
}
