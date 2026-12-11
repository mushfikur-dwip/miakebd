<?php

namespace App\Support\Adviser;

/**
 * Holds a request open for a number of seconds: the request-ceiling probe on
 * Admin -> AI Helper. A class of its own only so that a test can stand in for
 * it instead of sleeping.
 */
class Waiter
{
    public function wait(int $seconds): void
    {
        if ($seconds > 0) {
            sleep($seconds);
        }
    }
}
