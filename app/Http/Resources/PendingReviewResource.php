<?php

namespace App\Http\Resources;

use App\Libraries\AppLibrary;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One product awaiting this customer's review, as returned by
 * ProductReviewService::pending() - a {product, order} pair rather than a
 * model, since the product can appear on several orders and only the newest
 * one is shown.
 */
class PendingReviewResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'product_id'      => $this->product->id,
            'product_name'    => $this->product->name,
            'product_slug'    => $this->product->slug,
            'product_image'   => $this->product->thumb,
            'order_id'        => $this->order->id,
            'order_serial_no' => $this->order->order_serial_no,
            'delivered_date'  => AppLibrary::date($this->order->delivered_at ?? $this->order->order_datetime),
        ];
    }
}
