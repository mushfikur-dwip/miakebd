<?php

namespace App\Support;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use Exception;

/**
 * Refuses an online order for a product the storefront would not sell.
 *
 * A POS-only product is stocked for the till and hidden from every storefront
 * listing; a deactivated or deleted product disappears from the listings the
 * moment the admin saves. Either can only reach an order through a stale cart
 * saved before the change, a link someone kept, or a hand-made request - and
 * checkout never asked, so the order went through. These are the last places
 * that can stop it: checkout, and the cash-on-delivery confirmation (a product
 * can be taken off sale between the two).
 *
 * Deliberately NOT applied to POS or admin orders (OrderService): selling a
 * POS-only product at the till is the entire point of the flag.
 */
class StorefrontOrderGuard
{
    /**
     * @param  array|object[]  $products  Decoded `products` payload.
     *
     * @throws Exception 422 when a line is not orderable online.
     */
    public static function assertNoPosOnlyProducts(array $products): void
    {
        $productIds = self::productIds($products);

        if (blank($productIds)) {
            return;
        }

        // A variation belongs to a product, so checking the product covers the
        // variation lines too. withTrashed for the same reason OrderPriceGuard
        // uses it: whether a deleted product may be checked out is assertOnSale's
        // question, but a hidden one must be caught either way.
        $hidden = Product::withTrashed()
            ->whereIn('id', $productIds)
            ->where('pos_only', Ask::YES)
            ->exists();

        if ($hidden) {
            throw new Exception(trans('all.message.pos_only_product'), 422);
        }
    }

    /**
     * Every product must still be on sale: present (not deleted) and active.
     *
     * @param  int[]  $productIds
     *
     * @throws Exception 422 when one of them is not.
     */
    public static function assertOnSale(array $productIds): void
    {
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));

        if (blank($productIds)) {
            return;
        }

        // Product's default query leaves soft-deleted rows out, so a deleted
        // product simply is not counted.
        $onSale = Product::whereIn('id', $productIds)->where('status', Status::ACTIVE)->count();

        if ($onSale !== count($productIds)) {
            throw new Exception(trans('all.message.product_not_available'), 422);
        }
    }

    /**
     * The product ids in a decoded `products` payload.
     *
     * @param  array|object[]  $products
     * @return int[]
     */
    public static function productIds(array $products): array
    {
        $productIds = [];
        foreach ($products as $line) {
            $productId = (int) (is_array($line) ? ($line['product_id'] ?? 0) : ($line->product_id ?? 0));
            if ($productId > 0) {
                $productIds[] = $productId;
            }
        }

        return array_values(array_unique($productIds));
    }
}
