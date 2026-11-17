<?php

namespace App\Support;

use Illuminate\Support\Facades\Auth;

/**
 * The Cash Calculation figures stay locked until the branch PIN is typed.
 *
 * A balance viewer (cash-calculation_balance) opens the page on the drawer's
 * available cash only. The day's and the month's sales, profit, card/MFS,
 * the agent balances, the grand total, every count, the watch list and the
 * history open with that branch's PIN, for MINUTES.
 *
 * The unlock is a signed note the page keeps in memory and sends back in a
 * header: per browser tab, not per account - unlocking on the owner's phone
 * never opens the shop computer signed in to the same account - and gone on
 * a reload or on leaving the page. It names the person and the branch, so it
 * opens nothing else, and it carries its own expiry, so a cache clear on
 * deploy changes nothing.
 */
final class CashViewLock
{
    public const HEADER  = 'X-Cash-Unlock';
    public const MINUTES = 10;

    /**
     * A fresh unlock of $outletId for the signed-in person: the note to send
     * back, and how many seconds it lasts.
     *
     * @return array{token: string, expires_in: int}
     */
    public static function issue(int $outletId): array
    {
        $expires = now()->addMinutes(self::MINUTES)->getTimestamp();

        return [
            'token'      => $outletId . '.' . $expires . '.' . self::signature((int) Auth::id(), $outletId, $expires),
            'expires_in' => self::MINUTES * 60,
        ];
    }

    /**
     * Whether this request carries a live unlock of $outletId made by the
     * person signed in. Anything else - no note, another branch's, another
     * person's, an old or a doctored one - is locked.
     */
    public static function unlocked(int $outletId, ?string $token = null): bool
    {
        $token  ??= request()->header(self::HEADER);
        $userId = Auth::id();

        if (!is_string($token) || $userId === null) {
            return false;
        }

        $parts = explode('.', $token);
        if (count($parts) !== 3 || !ctype_digit($parts[0]) || !ctype_digit($parts[1])) {
            return false;
        }

        [$outlet, $expires, $mac] = $parts;

        if ((int) $outlet !== $outletId || (int) $expires <= now()->getTimestamp()) {
            return false;
        }

        return hash_equals(self::signature((int) $userId, $outletId, (int) $expires), $mac);
    }

    private static function signature(int $userId, int $outletId, int $expires): string
    {
        return hash_hmac('sha256', "cash-view|{$userId}|{$outletId}|{$expires}", (string) config('app.key'));
    }
}
