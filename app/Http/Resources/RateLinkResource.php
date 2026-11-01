<?php

namespace App\Http\Resources;

use App\Models\ProductReview;
use App\Support\OrderMessage;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What the no-login /rate/{order}/{token} page shows: the order's products
 * to rate, and this customer's own review of each if one already exists.
 * Nothing about the customer beyond their first name - the link is opened
 * from an SMS/email a stranger could be holding, so phone, email and address
 * never belong here (see App\Support\ReviewLink).
 */
class RateLinkResource extends JsonResource
{
    public function toArray($request): array
    {
        $products = collect();

        foreach ($this->orderProducts as $line) {
            $product = $line->product;

            if (!$product || $product->trashed() || $products->has($product->id)) {
                continue;
            }

            $products->put($product->id, $product);
        }

        $myReviews = ProductReview::where('user_id', $this->user_id)
            ->whereIn('product_id', $products->keys())
            ->get()
            ->keyBy('product_id');

        return [
            'order_serial_no' => $this->order_serial_no,
            'first_name'      => OrderMessage::firstName($this->user?->name),
            'products'        => $products->map(function ($product) use ($myReviews) {
                $review = $myReviews->get($product->id);

                return [
                    'product_id' => $product->id,
                    'name'       => $product->name,
                    'slug'       => $product->slug,
                    'image'      => $product->thumb,
                    'my_review'  => $review ? [
                        'id'     => $review->id,
                        'star'   => $review->star,
                        'review' => $review->review,
                        'images' => $review->images,
                    ] : null,
                ];
            })->values(),
        ];
    }
}
