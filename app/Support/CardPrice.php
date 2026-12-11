<?php

namespace App\Support;

use App\Libraries\AppLibrary;
use App\Models\Product;

/**
 * The price a product card prints and charges (2026-12-05).
 *
 * SimpleProductResource used to work this out inline. The adviser has to
 * check a shopper's budget against the same figure before the card exists,
 * and a second copy of the arithmetic would let a card show one price while
 * the budget was checked against another. So the arithmetic lives here and
 * the resource reads it.
 *
 * It is the card's rule, not a new one: a product with variations is priced
 * at its variation price, the offer is a percent off that price, and it
 * counts only inside its window. A typed special price (SpecialPrice) is
 * stored as exactly such a percent with an open end, so it needs no case of
 * its own.
 */
final class CardPrice
{
    private function __construct(
        /** The regular price the card shows (struck through during an offer). */
        public readonly float $price,
        /** The price after the offer percent, whether or not the offer is running. */
        public readonly float $discounted,
        /** Is the offer window open right now? */
        public readonly bool $isOffer,
    ) {
    }

    /** From a product whose `variations` relation is loaded (or may be). */
    public static function of(Product $product): self
    {
        return self::from(
            (float) $product->selling_price,
            (float) $product->variation_price,
            count($product->variations) > 0,
            (float) $product->discount,
            $product->offer_start_date,
            $product->offer_end_date,
        );
    }

    /** From the bare columns, for a query that did not load whole products. */
    public static function from(
        float $sellingPrice,
        float $variationPrice,
        bool $hasVariations,
        float $discount,
        mixed $offerStart,
        mixed $offerEnd,
    ): self {
        $price = $hasVariations ? $variationPrice : $sellingPrice;

        return new self(
            $price,
            $price - (($price / 100) * $discount),
            (bool) AppLibrary::isBetweenDate($offerStart, $offerEnd),
        );
    }

    /**
     * What one unit costs in the cart when added from the card: the offer
     * price while the offer runs, the regular price otherwise, rounded the
     * way the card prints it.
     */
    public function charged(): float
    {
        return AppLibrary::convertAmountFormat($this->isOffer ? $this->discounted : $this->price);
    }
}
