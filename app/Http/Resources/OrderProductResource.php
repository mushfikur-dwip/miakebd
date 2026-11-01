<?php

namespace App\Http\Resources;

use App\Enums\Ask;
use App\Enums\Status;
use App\Libraries\AppLibrary;
use App\Models\ProductTax;
use App\Models\ProductVariation;
use App\Models\Tax;
use Illuminate\Http\Resources\Json\JsonResource;
use Dipokhalder\Settings\Facades\Settings;

class OrderProductResource extends JsonResource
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
            'id'                      => (int) $this->id,
            'order_id'                => (int) $this->model_id,
            'product_id'              => (int) $this->product_id,
            'product_name'            => $this->product?->name,
            'product_image'           => $this->product?->thumb,
            'product_slug'            => $this->product?->slug,
            // The product's own SKU, for the pixel's Purchase when the
            // catalogue is keyed on SKU (META_CONTENT_ID=sku). The line's `sku`
            // column can be a variation's, which the catalogue does not list.
            'product_sku'             => $this->product?->sku,
            'category_name'           => $this?->product?->category?->name,
            'price'                   => $this->price,
            'currency_price'          => AppLibrary::currencyAmountFormat($this->price),
            'quantity'                => abs($this->quantity),
            'order_quantity'          => abs($this->quantity),
            'discount'                => $this->discount,
            'discount_currency_price' => AppLibrary::currencyAmountFormat($this->discount),
            'tax'                     => $this->tax,
            'tax_currency'            => AppLibrary::currencyAmountFormat($this->tax),
            'subtotal'                => AppLibrary::flatAmountFormat($this->subtotal),
            'total'                   => AppLibrary::flatAmountFormat($this->total),
            'subtotal_currency_price' => AppLibrary::currencyAmountFormat($this->subtotal),
            'total_currency_price'    => AppLibrary::currencyAmountFormat($this->total),
            'status'                  => (int) $this->status,
            'variation_names'         => $this->variation_names,
            'product_user_review'     => $this?->product?->userReview ? true : false,
            'product_user_review_id'  => $this?->product?->userReview?->id,
            // The viewer's own review of this line's product, for the order
            // page's "rate this" prompt; null until they leave one.
            'my_review'               => $this?->product?->userReview ? [
                'id'     => $this->product->userReview->id,
                'star'   => $this->product->userReview->star,
                'review' => $this->product->userReview->review,
                'images' => $this->product->userReview->images,
            ] : null,
            'is_refundable'           => $this?->product?->refundable === Ask::YES ? true : false,
            'has_variation'           => $this->item_type == ProductVariation::class ? true : false,
            'variation_id'            => $this->item_type == ProductVariation::class ? $this->item_id : '',
            'product_tax'             => $this->productTax($this->product_id),
            // Sold beyond stock (2026-10-31): units of this line the shop did
            // not hold when it was sold. Admin only; customers never see it. An
            // inactive line (cancelled or reversed sale) handed its units back.
            'beyond_stock'            => $this->when($request->is('api/admin/*'), fn() => (int) $this->status === Status::ACTIVE ? (int) $this->beyond_stock : 0),
        ];
    }

    public function productTax($productId)
    {

        return ProductTax::where('product_id', $productId)
            ->with('tax:id,name,tax_rate')
            ->get()
            ->map(function ($productTax) {
                return [
                    'tax_name' => $productTax->tax->name,
                    'tax_rate' => (float) $productTax->tax->tax_rate,
                ];
            })
            ->toArray();
    }
}
