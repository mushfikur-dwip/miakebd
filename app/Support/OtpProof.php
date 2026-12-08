<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Binds a verified code to the browser that verified it.
 *
 * Verifying a code used to flip is_verified on the number's (or address's)
 * row, and every later step - register, login-verify, reset-password - looked
 * only at that flag. Until the row was consumed, any other session that knew
 * the phone number could finish the signup under its own password, take the
 * login token, or set a new password.
 *
 * Now the verify step mints a random proof, stores only its hash on the row
 * (the `proof` column) and returns the proof to the caller. The later steps
 * must present it, and the last one consumes the row by hash - so two
 * requests racing with the same proof cannot both pass.
 */
class OtpProof
{
    public const FIELD = 'proof';

    public static function issue(): string
    {
        return Str::random(48);
    }

    public static function hash(string $proof): string
    {
        return hash('sha256', $proof);
    }

    /** True when $given is the proof whose hash is $stored. Blank on either side never matches. */
    public static function matches(?string $stored, mixed $given): bool
    {
        if (blank($stored) || !is_string($given) || $given === '') {
            return false;
        }

        return hash_equals($stored, self::hash($given));
    }
}
