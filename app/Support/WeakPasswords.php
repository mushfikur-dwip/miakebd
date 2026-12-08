<?php

namespace App\Support;

/**
 * Passwords an install ships with, or that everyone tries first.
 *
 * The seeders create every demo account with 123456, and a live store that
 * was set up from them keeps those until somebody changes them. The login
 * still works with one of these - locking the owner out of their own shop
 * is worse than the warning - but the response says so, the admin sees a
 * warning, and `php artisan security:audit` lists the accounts.
 */
class WeakPasswords
{
    public const LIST = [
        '123456', '1234567', '12345678', '123456789', '1234567890',
        'password', 'password1', 'admin', 'admin123', 'qwerty', 'qwerty123',
        '111111', '000000', 'abc123', 'suglow', 'suglow123', 'shopking', 'secret',
    ];

    public static function isWeak(?string $password): bool
    {
        return $password !== null && in_array(strtolower(trim($password)), self::LIST, true);
    }
}
