<?php

namespace App\Exceptions;

use RuntimeException;

/** A failed call to the Provolt NMS API; the message is shown to staff as is. */
class ProvoltApiException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }
}
