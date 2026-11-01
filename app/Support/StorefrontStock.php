<?php

namespace App\Support;

use App\Enums\Activity;
use App\Enums\Ask;

/**
 * The stock figure a product or a variation reports (2026-10-31, "sold beyond
 * stock").
 *
 * The website marks a product "Stock out" when this figure is 0 or less, and
 * caps the cart at it. While the "stock cannot be zero" switch is off the shop
 * sells past stock, so a counted product is reported the way an uncounted one
 * always was: the site's non-purchase maximum quantity, or the real count when
 * that is higher. The admin's till always sees the real count; "show stock
 * out" is a website display flag and does not apply there.
 */
final class StorefrontStock
{
    public static function reported(int $real, int $canPurchasable, int $showStockOut, bool $forAdmin = false): int
    {
        $uncounted = $canPurchasable === Ask::NO;
        $ceiling   = (int) env('NON_PURCHASE_QUANTITY');

        if ($forAdmin) {
            return $uncounted ? $ceiling : $real;
        }
        if ($showStockOut !== Activity::DISABLE) {
            return 0;
        }
        if ($uncounted) {
            return $ceiling;
        }
        if (!app(StockPolicy::class)->cannotBeZero()) {
            return max($real, $ceiling);
        }

        return $real;
    }

    /**
     * What the product page prints as "Available: (N)": a counted product's
     * real count, never below 0. While the switch is off reported() is only
     * the cart's cap, so the page must not print it as what the shop holds.
     * Null for an uncounted product, which has no count; the page prints its
     * reported figure as it always has.
     */
    public static function shelf(int $real, int $canPurchasable): ?int
    {
        return $canPurchasable === Ask::NO ? null : max(0, $real);
    }
}
