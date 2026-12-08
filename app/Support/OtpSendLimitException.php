<?php

namespace App\Support;

use Exception;

/**
 * A code was refused because its number has had too many (see
 * OtpSendLimit). The message is for the customer; answered as 429.
 */
class OtpSendLimitException extends Exception
{
    public function __construct(string $message, private readonly int $retryAfter = 0)
    {
        parent::__construct($message, 429);
    }

    public function retryAfter(): int
    {
        return $this->retryAfter;
    }
}
