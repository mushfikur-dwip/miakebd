<?php

namespace App\Support;

use Exception;

/**
 * A refusal from the attendance rules, as CashException is for the cash
 * ledger - but this one carries a machine-readable `reason` as well as the
 * HTTP status and the numbers the page needs (tries left, minutes left, the
 * time the window closes).
 *
 * Admin API routes set no locale, so the server does not word these: the page
 * has its own English and Bengali text for every reason code and `message` is
 * only an English fallback.
 */
class AttendanceException extends Exception
{
    public function __construct(
        private readonly string $reason,
        string $message,
        private readonly int $statusCode = 422,
        private readonly array $data = []
    ) {
        parent::__construct($message);
    }

    public function reason(): string
    {
        return $this->reason;
    }

    public function status(): int
    {
        return $this->statusCode;
    }

    public function data(): array
    {
        return $this->data;
    }
}
