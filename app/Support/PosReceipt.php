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
 * The address alone opens nothing (since 2026-12-04). It leads to a lock
 * that asks for the last four digits of the number the SMS went to, and five
 * wrong answers close the link for good - see unlock(). A link somebody was
 * forwarded, or read off a screen, is therefore not the receipt.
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

    /** How many digits of the customer's number the link asks for. */
    public const KEY_LENGTH = 4;

    /** The wrong answer that locks a link for good. */
    public const MAX_WRONG_TRIES = 5;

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
     * The link an address belongs to - or null for anything that should show
     * nothing: a made-up or altered secret, a link past its three days
     * (destroyed here and now), one already destroyed or locked, one whose
     * sale is gone, or one with no number on record to check its holder
     * against.
     *
     * Finding it opens nothing and counts nothing: the receipt is shown only
     * once unlock() has been given the right digits.
     *
     * The address is marked sensitive, here and wherever else it is passed:
     * a stack trace prints the first fifteen characters of every text
     * argument, the secret is sixteen, and traces are written to the log.
     */
    public static function find(#[\SensitiveParameter] string $address, ?Carbon $now = null): ?PosReceiptLink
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

        return self::keyOf($link) === null ? null : $link;
    }

    /**
     * The second key. The address used to be the only one, so whoever was
     * forwarded the SMS, or read the link off a screen or out of a browser's
     * history, had the receipt. Now the link asks for the last four digits
     * of the number its SMS went to - which the address does not say and the
     * page never shows.
     *
     * True when $typed (four Latin digits, see typedKey()) is right: the
     * receipt may be shown, and the opening is counted for the history. A
     * chat app's link preview used to be told apart from the customer here;
     * it no longer needs to be, because a preview fetches the address and
     * gets the lock - it never answers it.
     *
     * False when it is wrong. Each wrong answer is counted on the link, in
     * the database, and the fifth locks it: the fingerprint is erased, so
     * not even the right digits open it afterwards. Four digits are ten
     * thousand possibilities; five tries are all anyone gets at them.
     */
    public static function unlock(PosReceiptLink $link, #[\SensitiveParameter] string $typed, ?Carbon $now = null): bool
    {
        $now = $now ?: now();
        $key = self::keyOf($link);

        if ($key !== null && hash_equals($key, $typed)) {
            // Both are single statements the database settles, so two phones
            // opening it together are both counted and the first time is kept.
            PosReceiptLink::whereKey($link->id)->whereNull('first_opened_at')->update(['first_opened_at' => $now]);
            PosReceiptLink::whereKey($link->id)->increment('open_count', 1, ['last_opened_at' => $now]);

            return true;
        }

        // One statement, so two wrong answers sent together are both counted.
        PosReceiptLink::whereKey($link->id)->increment('wrong_tries');
        $link->refresh();

        if ($link->triesLeft() === 0) {
            self::destroy($link, $now);
            $link->forceFill(['locked_at' => $now])->save();
        }

        return false;
    }

    /**
     * The digits that open a link: the last four of the number its SMS went
     * to, as recorded when it was sent. Null when there is no such number -
     * a link like that can never be opened.
     */
    public static function keyOf(PosReceiptLink $link): ?string
    {
        $digits = (string) preg_replace('/[^0-9]/', '', (string) $link->phone);

        return strlen($digits) >= self::KEY_LENGTH ? substr($digits, -self::KEY_LENGTH) : null;
    }

    /**
     * What was typed at the lock, as four Latin digits - or null when it is
     * not four digits, which is a slip to ask again about and not a guess.
     * Bengali digits from a Bangla keyboard count as the digits they are.
     */
    public static function typedKey(#[\SensitiveParameter] mixed $typed): ?string
    {
        if (!is_string($typed) && !is_int($typed)) {
            return null;
        }

        $typed = strtr((string) $typed, [
            '০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4',
            '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9',
        ]);
        $typed = (string) preg_replace('/\s+/u', '', $typed);

        return preg_match('/^[0-9]{' . self::KEY_LENGTH . '}$/', $typed) ? $typed : null;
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
