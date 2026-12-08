<?php

namespace App\Support;

use Exception;

/** A sign-in code that was wrong, expired, over its guesses or sent too often. Code is the HTTP status. */
class StaffLoginOtpException extends Exception
{
}
