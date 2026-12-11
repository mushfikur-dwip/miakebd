<?php

namespace App\Support\Adviser;

use Illuminate\Support\Str;

/**
 * Who is chatting with the AI adviser (2026-12-06): a random id the server
 * gives a browser, signed so that a browser cannot make one up.
 *
 * It is not a person. It carries no name, phone or account, and exists so
 * that a conversation can only be continued by the browser that began it
 * and so that one browser's questions in a day can be counted. The token
 * is `<20 random letters and digits>.<signature>`; the conversation stores
 * only the random part.
 */
final class AdviserVisitor
{
    private const TOKEN = '/^([A-Za-z0-9]{20})\.([a-f0-9]{16})$/';

    public static function issue(): string
    {
        $id = Str::random(20);

        return $id . '.' . self::sign($id);
    }

    /** The visitor's id, when the token is one this shop issued. */
    public static function id(mixed $token): ?string
    {
        if (!is_string($token) || preg_match(self::TOKEN, $token, $parts) !== 1) {
            return null;
        }

        return hash_equals(self::sign($parts[1]), $parts[2]) ? $parts[1] : null;
    }

    private static function sign(string $id): string
    {
        return substr(hash_hmac('sha256', 'adviser-visitor:' . $id, (string) config('app.key')), 0, 16);
    }
}
