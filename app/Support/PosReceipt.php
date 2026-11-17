<?php

namespace App\Support;

use App\Models\Order;
use App\Models\PosReceiptLink;
use Illuminate\Support\Carbon;

/**
 * The private receipt page a till sale's SMS links to: /r/{16 characters}.
 *
 * The customer at the till has no account to sign in to, so the address is
 * the only key - and it has to be one nobody can work out. That is why it is
 * NOT built from the order (the invoice number, or an HMAC of the id as
 * ReviewLink and PaymentLink do, both of which name the order in the
 * address): it is sixteen characters from the system's random source, about
 * 2^89 possibilities, with nothing in it to count up or down from.
 *
 * Only a fingerprint of the secret is stored, keyed with APP_KEY, so a copy
 * of the table - a backup, an export - holds nothing that opens a receipt.
 * The secret itself exists in the SMS and nowhere else.
 *
 * A link opens for VALID_DAYS from the moment it is made. The check is made
 * when the link is used, so it stops on the minute whether or not anything
 * else runs; destroying it (the hourly `receipts:destroy-expired`, or the
 * first attempt to use it late) erases the fingerprint so it can never open
 * again. The row stays as the history the sale's page shows: when the SMS
 * went, to which number, how often it was opened, when it was destroyed.
 */
final class PosReceipt
{
    public const VALID_DAYS = 3;

    public const TOKEN_LENGTH = 16;

    /** The width of pos_receipt_links.failure. */
    public const FAILURE_LENGTH = 190;

    /**
     * Letters and digits only: an SMS app ends a link at the first character
     * it does not expect in one. No vowels, so sixteen random characters
     * never spell a word in a customer's message; no 0/O, 1/l/I.
     */
    private const ALPHABET = '23456789BCDFGHJKMNPQRSTVWXYZbcdfghjkmnpqrstvwxyz';

    /**
     * A new link for one till sale.
     *
     * @return array{0: PosReceiptLink, 1: string} the record, and the address
     *         for the SMS - the only time the secret is ever available
     */
    public static function issue(Order $order, ?string $phone = null, ?Carbon $now = null): array
    {
        $now   = $now ?: now();
        $token = self::newToken();

        $link = PosReceiptLink::create([
            'order_id'   => $order->id,
            'token_hash' => self::fingerprint($token),
            'phone'      => $phone !== null ? mb_substr($phone, 0, 32) : null,
            'expires_at' => $now->copy()->addDays(self::VALID_DAYS),
        ]);

        return [$link, rtrim((string) config('app.url'), '/') . '/r/' . $token];
    }

    /**
     * The link an address opens, counted as opened - or null for anything
     * that should show nothing: a made-up or altered secret, a link past its
     * three days (destroyed here and now), one already destroyed, or one
     * whose sale is gone.
     *
     * $counted is false for a visit that is not the customer's - a chat
     * app's link preview fetching the page - which still gets the receipt
     * but leaves the history's "opened" figures alone.
     *
     * The address is marked sensitive, here and wherever else it is passed:
     * a stack trace prints the first fifteen characters of every text
     * argument, the secret is sixteen, and traces are written to the log.
     */
    public static function open(#[\SensitiveParameter] string $address, ?Carbon $now = null, bool $counted = true): ?PosReceiptLink
    {
        $token = self::tokenIn($address);
        if ($token === null) {
            return null;
        }

        $link = PosReceiptLink::where('token_hash', self::fingerprint($token))->first();
        if (!$link) {
            return null;
        }

        $now = $now ?: now();

        if (!$link->isOpen($now)) {
            self::destroy($link, $now);

            return null;
        }

        if (!$link->order || !$link->order->isTillOrder()) {
            return null;
        }

        if ($counted) {
            // Both are single statements the database settles, so two phones
            // opening it together are both counted and the first time is kept.
            PosReceiptLink::whereKey($link->id)->whereNull('first_opened_at')->update(['first_opened_at' => $now]);
            PosReceiptLink::whereKey($link->id)->increment('open_count', 1, ['last_opened_at' => $now]);
        }

        return $link;
    }

    /**
     * Erases the fingerprint: the link can never open again. The row stays.
     *
     * $failure is what the SMS company answered when it refused the link's
     * message ("1007: Balance Insufficient"): kept for the history, cut to
     * what the column holds.
     */
    public static function destroy(PosReceiptLink $link, ?Carbon $now = null, ?string $failure = null): void
    {
        if ($link->destroyed_at !== null && $link->token_hash === null) {
            return;
        }

        $changes = [
            'token_hash'   => null,
            'destroyed_at' => $link->destroyed_at ?: ($now ?: now()),
        ];
        if ($failure !== null && trim($failure) !== '') {
            $changes['failure'] = mb_substr(trim($failure), 0, self::FAILURE_LENGTH);
        }

        $link->forceFill($changes)->save();
    }

    /**
     * Destroys every link past its three days, opened or not.
     *
     * @return int how many were destroyed
     */
    public static function destroyExpired(?Carbon $now = null): int
    {
        $now = $now ?: now();

        return PosReceiptLink::whereNull('destroyed_at')
            ->where('expires_at', '<=', $now)
            ->update(['token_hash' => null, 'destroyed_at' => $now]);
    }

    /** What is stored instead of the secret. */
    public static function fingerprint(#[\SensitiveParameter] string $token): string
    {
        return hash_hmac('sha256', 'pos-receipt|' . $token, (string) config('app.key'));
    }

    /**
     * The secret in what followed /r/, or null when it cannot be one.
     *
     * An SMS app often takes the full stop or comma after a link as part of
     * it, so trailing punctuation is dropped; anything else that is not
     * exactly a secret's shape is refused before the database is asked.
     */
    public static function tokenIn(#[\SensitiveParameter] string $address): ?string
    {
        $token = rtrim($address, " \t\n\r\0\x0B.,;:!?)]}>'\"");

        return preg_match('/^[' . self::ALPHABET . ']{' . self::TOKEN_LENGTH . '}$/', $token) ? $token : null;
    }

    /**
     * A path that is, or only looks like, a receipt's: "/r/...", and also
     * "/R/..." or "//r/...", which the route does not take. The shop's own
     * pages must never be served for any of them - see routes/web.php.
     */
    public static function looksLikeAddress(string $path): bool
    {
        return preg_match('#^/+r/#i', $path) === 1;
    }

    private static function newToken(): string
    {
        $last  = strlen(self::ALPHABET) - 1;
        $token = '';

        for ($i = 0; $i < self::TOKEN_LENGTH; $i++) {
            // random_int draws from the system's CSPRNG and is unbiased.
            $token .= self::ALPHABET[random_int(0, $last)];
        }

        return $token;
    }
}
