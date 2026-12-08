<?php

namespace App\Support;

use App\Enums\Role;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Tokens stop working after a stretch of not being used.
 *
 * SANCTUM_TOKEN_EXPIRATION is an absolute lifetime: switching it on signs out
 * every customer at once, and from then on everyone has to sign in again on a
 * schedule however often they shop. So it stays off, and this is the limit
 * instead: a token that has not been used for a while is refused and deleted.
 * A customer who comes back within three months, or a staff member who works
 * within two weeks, never notices; a token copied out of a lost phone or an
 * old laptop stops opening the account on its own.
 *
 * Staff tokens are named at sign-in (LoginController), so telling them apart
 * costs no query. Older tokens, all named auth_token, are judged by the
 * account's roles - loaded once here and reused by the permission checks.
 */
class TokenIdle
{
    public const STAFF_TOKEN    = 'staff_token';
    public const CUSTOMER_TOKEN = 'auth_token';
    public const GUEST_TOKEN    = 'guest_token';

    /** True - and the token is gone - when it has sat unused for too long. */
    public static function expired(PersonalAccessToken $token): bool
    {
        $minutes = self::limitFor($token);
        if ($minutes <= 0) {
            return false;
        }

        $lastUsed = $token->last_used_at ?? $token->created_at;
        if ($lastUsed === null || $lastUsed->gt(now()->subMinutes($minutes))) {
            return false;
        }

        $token->delete();

        return true;
    }

    public static function limitFor(PersonalAccessToken $token): int
    {
        return (int) config(self::isStaff($token) ? 'sanctum.idle.staff' : 'sanctum.idle.customer', 0);
    }

    public static function isStaff(PersonalAccessToken $token): bool
    {
        if ($token->name === self::STAFF_TOKEN) {
            return true;
        }
        if ($token->name === self::GUEST_TOKEN) {
            return false;
        }

        $user = $token->tokenable;
        if (!$user || !method_exists($user, 'roles')) {
            return false;
        }

        return $user->roles->contains(fn($role) => (int) $role->id !== Role::CUSTOMER);
    }

    /** The name a new token gets for this account. */
    public static function nameFor($user): string
    {
        $staff = $user->roles->contains(fn($role) => (int) $role->id !== Role::CUSTOMER);

        return $staff ? self::STAFF_TOKEN : self::CUSTOMER_TOKEN;
    }
}
