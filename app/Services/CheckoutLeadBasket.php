<?php

namespace App\Services;

use App\Enums\Status;
use App\Http\Resources\SimpleProductResource;
use App\Http\Resources\SimpleProductVariationResource;
use App\Models\CheckoutLead;
use App\Models\Product;
use App\Models\ProductVariation;
use Illuminate\Support\Collection;

/**
 * What the link in the "your order is waiting" text opens: the lead's
 * products, as the shop sells them now, for the /c/{code} page to put back
 * in the browser's basket.
 *
 * Only products. The text may have gone to a mistyped number, and whoever
 * holds the link must learn nothing about the shopper - no name, number or
 * address ever leaves here, and the code is treated as no more secret than
 * that.
 *
 * Never the saved prices either. The basket was written by a browser days
 * ago; every line is rebuilt from the catalogue through the same resources
 * the shop's own cards and product page use (SimpleProductResource,
 * SimpleProductVariationResource), so a restored line is priced and capped
 * exactly like one the shopper adds by hand - and passes OrderPriceGuard at
 * Confirm Order. A line that can no longer be bought is dropped and counted,
 * so the page can say so.
 *
 * The link opens while the lead is still an open one (not ordered since,
 * not closed by staff) and for LINK_DAYS after the text.
 */
class CheckoutLeadBasket
{
    private const MAX_LINES = 50;

    private const MAX_QUANTITY = 999;

    public function __construct(private ProductVariationService $variations)
    {
    }

    /**
     * @return array{lines: array<int,array{card: array, quantity: int, variation: ?array}>, skipped: int}|null
     *         null when the link opens nothing
     */
    public function open(string $code): ?array
    {
        if (!CheckoutLeadReminder::looksLikeCode($code)) {
            return null;
        }

        $lead = CheckoutLead::query()
            ->texted()
            ->open()
            ->where('sms_code', $code)
            ->where('sms_sent_at', '>=', now()->subDays(CheckoutLeadReminder::LINK_DAYS))
            ->first();

        if ($lead === null) {
            return null;
        }

        // The shopper may have ordered since the text (by phone, at the
        // till, from another browser) with nothing having stamped the row
        // yet. Handing them the same basket again would invite a second order.
        CheckoutLead::refreshOrdered([$lead]);

        if (!$lead->isOpen()) {
            return null;
        }

        // First opening only, and never last_seen_at: reading the link is
        // not checkout activity.
        if ($lead->sms_clicked_at === null) {
            CheckoutLead::query()->whereKey($lead->id)->whereNull('sms_clicked_at')->update(['sms_clicked_at' => now()]);
        }

        return $this->lines(is_array($lead->items) ? $lead->items : []);
    }

    /** @return array{lines: array, skipped: int} */
    private function lines(array $items): array
    {
        $items = array_slice(array_values(array_filter($items, 'is_array')), 0, self::MAX_LINES);

        $ids = array_values(array_unique(array_filter(
            array_map(fn (array $item) => (int) ($item['product_id'] ?? 0), $items),
            fn (int $id) => $id > 0
        )));

        // What the storefront sells right now, loaded the way its own cards
        // are. The wishlist relation is set to nothing: left unset, the
        // resource would lazy-load a row per product.
        $products = $ids === [] ? collect() : Product::storefront()
            ->where('products.status', Status::ACTIVE)
            ->whereIn('products.id', $ids)
            ->select('products.*')
            ->withStockQuantity()
            ->withReviewRating()
            ->with('media', 'variations', 'taxes')
            ->get()
            ->each(fn (Product $product) => $product->setRelation('wishlist', null))
            ->keyBy('id');

        $lines   = [];
        $skipped = 0;

        foreach ($items as $item) {
            $line = $this->line($item, $products);

            if ($line === null) {
                $skipped++;

                continue;
            }

            $lines[] = $line;
        }

        return ['lines' => $lines, 'skipped' => $skipped];
    }

    /** One saved line as it can be bought now, or null when it cannot. */
    private function line(array $item, Collection $products): ?array
    {
        $product = $products->get((int) ($item['product_id'] ?? 0));

        if ($product === null) {
            return null;
        }

        $quantity    = max(1, min(self::MAX_QUANTITY, (int) ($item['quantity'] ?? 1)));
        $variationId = (int) ($item['variation_id'] ?? 0);
        $card        = (new SimpleProductResource($product))->resolve(request());

        if ($variationId <= 0) {
            // A product that comes in sizes or shades cannot be bought
            // without one chosen; the shop's own card sends such a shopper
            // to the product page instead.
            if ($product->variations->isNotEmpty()) {
                return null;
            }

            if ($card['stock'] !== null && (int) $card['stock'] <= 0) {
                return null;
            }

            return ['card' => $card, 'quantity' => $quantity, 'variation' => null];
        }

        $variation = ProductVariation::query()
            ->where('id', $variationId)
            ->where('product_id', $product->id)
            ->with([
                'product:id,offer_start_date,offer_end_date,discount,show_stock_out,can_purchasable,maximum_purchase_quantity',
                'productAttribute:id,name',
                'productAttributeOption:id,name',
            ])
            ->withStockQuantity()
            ->first();

        // Gone, another product's, or no longer the last choice (it has
        // further options under it now): not something one can buy.
        if ($variation === null || $variation->children()->exists()) {
            return null;
        }

        $chosen = (new SimpleProductVariationResource($variation))->resolve(request());

        if ((int) $chosen['stock'] <= 0) {
            return null;
        }

        return [
            'card'      => $card,
            'quantity'  => $quantity,
            'variation' => [
                'id'        => $variation->id,
                'names'     => $this->variations->ancestorsToString($variation),
                'sku'       => (string) $chosen['sku'],
                'stock'     => (int) $chosen['stock'],
                'price'     => $chosen['price'],
                'old_price' => $chosen['old_price'],
                'discount'  => $chosen['discount'],
            ],
        ];
    }
}
