<?php

namespace App\Http\Resources;

use App\Enums\Ask;
use Carbon\Carbon;
use App\Enums\Activity;
use App\Libraries\AppLibrary;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Support\StorefrontStock;

class ProductAllVariationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param \Illuminate\Http\Request $request
     * @return array
     */
    public function toArray($request): array
    {
        return [
            'id'                            => $this->id,
            'product_attribute_id'          => $this->product_attribute_id,
            'product_attribute_option_id'   => $this->product_attribute_option_id,
            'product_attribute_name'        => $this->productAttribute?->name,
            'product_attribute_option_name' => $this->productAttributeOption?->name,
            'price'                         => AppLibrary::isBetweenDate($this->product?->offer_start_date, $this->product?->offer_end_date) ? AppLibrary::convertAmountFormat($this->price - (($this->price / 100) * $this->product->discount)) : AppLibrary::convertAmountFormat($this->price),
            'currency_price'                => AppLibrary::isBetweenDate($this->product?->offer_start_date, $this->product?->offer_end_date) ? AppLibrary::currencyAmountFormat($this->price - (($this->price / 100) * $this->product->discount)) : AppLibrary::currencyAmountFormat($this->price),
            'old_price'                     => AppLibrary::convertAmountFormat($this->price),
            'old_currency_price'            => AppLibrary::currencyAmountFormat($this->price),
            'discount'                      => AppLibrary::isBetweenDate($this->product?->offer_start_date, $this->product?->offer_end_date) ? AppLibrary::convertAmountFormat(($this->price / 100) * $this->product->discount) : 0,
            'discount_percentage'           => AppLibrary::convertAmountFormat($this->product?->discount),
            'sku'                           => $this->sku,
            'stock'                         => StorefrontStock::reported((int) $this->stock_items_sum_quantity, (int) $this->product?->can_purchasable,
                (int) $this->product?->show_stock_out, $request->is('api/admin/*')),
            'children'                      => ProductAllVariationResource::collection($this->children),
        ];
    }
}
