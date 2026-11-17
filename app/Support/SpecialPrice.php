<?php

namespace App\Support;

use App\Enums\Ask;
use App\Libraries\AppLibrary;
use App\Models\Product;

/**
 * A special price typed as an amount (the Price Sheet, 2026-11-16).
 *
 * Every place that prints or charges a price - product cards, the product
 * page, the till, checkout's OrderPriceGuard, the feeds, the schema - reads
 * the product's offer: `discount`, a percent, inside the offer window. Rather
 * than teach all of them a second kind of price, a typed amount is kept in
 * products.special_price and the percent that produces it is written into the
 * offer. Those places go on working untouched and charge exactly the amount
 * that was typed.
 *
 * The amount is the truth, the percent is derived: when the regular price is
 * edited later (the product form, the one-click price change), keepInStep()
 * works the percent out again so the typed price stands. An offer typed as a
 * percent on the product page has no special_price and is left alone.
 */
final class SpecialPrice
{
    /**
     * A typed price lasts until its box is cleared, but an offer needs an end
     * date to count as running (AppLibrary::isBetweenDate).
     */
    public const NO_END = '2099-12-31 23:59:59';

    /** The offer percent that takes $regular down to $special. */
    public static function percent(float $regular, float $special): float
    {
        if ($regular <= 0) {
            return 0.0;
        }

        // Six places, as the column holds. On a price of 100,000 that is off
        // by less than a tenth of a paisa, so the amount comes back exactly
        // once it is rounded to the currency.
        return round(($regular - $special) / $regular * 100, 6);
    }

    /** What a percent offer charges, as every resource prints it. */
    public static function priceAt(float $regular, float $percent): float
    {
        return round($regular - ($regular / 100) * $percent, (int) env('CURRENCY_DECIMAL_POINT', 2));
    }

    /**
     * Puts a typed special price on the product. Not saved here.
     *
     * An offer that is already running keeps the day it started; the end is
     * always open, because a typed price has none.
     */
    public static function put(Product $product, float $special): void
    {
        $running = AppLibrary::isBetweenDate($product->offer_start_date, $product->offer_end_date);

        $product->special_price    = $special;
        $product->discount         = self::percent((float) $product->selling_price, $special);
        $product->offer_start_date = $running ? $product->offer_start_date : now()->format('Y-m-d H:i:s');
        $product->offer_end_date   = self::NO_END;

        // A typed price is not a flash sale. The homepage flash sale lists
        // every flagged product whose offer window is open, and this window
        // never closes: a product still flagged from an old, ended flash
        // sale would walk back into it and stay there for good. A flash sale
        // is a dated event, set on the product's own Offer tab.
        $product->add_to_flash_sale = Ask::NO;
    }

    /**
     * Lets go of a typed price, for the product page's Offer tab: a percent
     * saved there, or the offer cleared there, is what counts from then on.
     *
     * Only when the product was read with the column. A release is unzipped
     * before its migrations run, and a migration can be forgotten; the Offer
     * tab is older than this column and has to go on saving without it.
     */
    public static function forgetTyped(Product $product): void
    {
        if (array_key_exists('special_price', $product->getAttributes())) {
            $product->special_price = null;
        }
    }

    /** Ends the offer, typed or percent. Not saved here. */
    public static function clear(Product $product): void
    {
        $product->special_price     = null;
        $product->discount          = 0;
        $product->offer_start_date  = null;
        $product->offer_end_date    = null;
        $product->add_to_flash_sale = Ask::NO;
    }

    /**
     * The Product model's saving hook.
     *
     * Only for a typed price, and only when the regular price or the typed
     * price itself is being changed. A special price that is no longer below
     * the regular price is dropped: it must never be charged in place of a
     * lower regular price.
     */
    public static function keepInStep(Product $product): void
    {
        if ($product->special_price === null || !$product->isDirty(['special_price', 'selling_price'])) {
            return;
        }

        $regular = (float) $product->selling_price;
        $special = (float) $product->special_price;

        if ($special <= 0 || $special >= $regular) {
            self::clear($product);

            return;
        }

        $product->discount = self::percent($regular, $special);
    }
}
