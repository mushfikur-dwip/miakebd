<?php

namespace App\Support;

/**
 * The arithmetic of the one-click price change (2026-11-16): one price in,
 * the new price out.
 *
 * Two promises hold whatever is typed. A price never moves the wrong way:
 * 11 raised by 2% and rounded to the nearest 5 would be 10, so it is rounded
 * to the whole taka instead. And a price never reaches zero: a change that
 * would leave nothing to charge is not made at all (null).
 */
final class PriceMath
{
    /** The steps a new price may be rounded to, in taka. */
    public const ROUND_TO = [1, 5, 10];

    /**
     * @param  string $direction  'increase' or 'decrease'
     * @param  string $mode       'percent' or 'fixed' (taka)
     * @return float|null  The new price; null when this price is not to be changed
     *                     (it has no price yet, or the change would take it below 1).
     */
    public static function apply(float $price, string $direction, string $mode, float $amount, int $roundTo): ?float
    {
        if ($price <= 0) {
            return null;
        }

        $up   = $direction === 'increase';
        $sign = $up ? 1 : -1;

        // To six places first: 70 x 1.05 is 73.49999999999999 in binary, and
        // must still round up like the 73.50 it is.
        $raw = round($mode === 'percent' ? $price * (1 + $sign * $amount / 100) : $price + $sign * $amount, 6);

        $wrongWay = fn (float $new): bool => $up ? $new < $price : $new > $price;

        $new = round($raw / $roundTo) * $roundTo;

        if ($roundTo > 1 && ($new <= 0 || $wrongWay($new))) {
            $new = round($raw);
        }

        // Only a price with paisa gets here (99.40 + 0.1% rounds to 99).
        if ($wrongWay($new)) {
            $new = $price;
        }

        return $new < 1 ? null : (float) $new;
    }
}
