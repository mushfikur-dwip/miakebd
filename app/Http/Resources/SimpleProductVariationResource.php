<?php

namespace App\Http\Resources;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Libraries\AppLibrary;
use App\Support\StockPolicy;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Support\StorefrontStock;

class SimpleProductVariationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param \Illuminate\Http\Request $request
     * @return array
     */
    public function toArray($request): array
    {
        $isOfferActive = AppLibrary::isBetweenDate($this->product?->offer_start_date, $this->product?->offer_end_date);

        $discountedPrice = $isOfferActive
            ? $this->price - (($this->price / 100) * $this->product->discount)
            : $this->price;

        $stock = StorefrontStock::reported((int) $this->stock_items_sum_quantity, (int) $this->product?->can_purchasable,
            (int) $this->product?->show_stock_out, $request->is('api/admin/*'));
        // The till's limit (2026-10-31): only for the admin, whose POS stops a
        // counted variation at this count while the switch is on.
        $limited = $request->is('api/admin/*') && app(StockPolicy::class)->cannotBeZero()
            && (int) $this->product?->can_purchasable !== Ask::NO;

        return [
            'id'                            => $this->id,
            'product_attribute_id'          => (int) $this->product_attribute_id,
            'product_attribute_option_id'   => (int) $this->product_attribute_option_id,
            'product_attribute_name'        => $this->productAttribute?->name,
            'product_attribute_option_name' => $this->productAttributeOption?->name,
            'price'                         => AppLibrary::convertAmountFormat($discountedPrice),
            'currency_price'                => AppLibrary::currencyAmountFormat($discountedPrice),
            'old_price'                     => AppLibrary::convertAmountFormat($this->price),
            'old_currency_price'            => AppLibrary::currencyAmountFormat($this->price),
            'discount'                      => $isOfferActive ? AppLibrary::convertAmountFormat(($this->price / 100) * $this->product->discount) : 0,
            'discount_percentage'           => AppLibrary::convertAmountFormat($this->product?->discount),
            'sku'                           => $this->sku,
            'stock'                         => $stock,
            'stock_limited'                 => $this->when($request->is('api/admin/*'), $limited),
            'stock_out'                     => $this->when($request->is('api/admin/*'), $limited && $stock <= 0),
            // What "Available: (N)" prints; stock above is the cart's cap.
            'shelf_stock'                   => StorefrontStock::shelf((int) $this->stock_items_sum_quantity, (int) $this->product?->can_purchasable),
            "maximum_purchase_quantity"     => $this->product?->maximum_purchase_quantity,
        ];
    }
}