<?php

namespace App\Exceptions;

use RuntimeException;

/** $uncertain: register may or may not have reached QCNet (timeout/connection/5xx) - never retry blindly. */
class QcnetPsbException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $uncertain = false, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }
}
