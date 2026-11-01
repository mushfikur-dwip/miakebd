<?php

namespace App\Http\Resources;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Libraries\AppLibrary;
use App\Services\ProductReviewService;
use App\Support\ProductSeoContent;
use App\Support\ShippingReturnText;
use App\Support\StockPolicy;
use App\Support\StorefrontStock;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Auth;

class SimpleProductDetailsResource extends JsonResource
{

    public function toArray($request): array
    {
        $price   = count($this->variations) > 0 ? $this->variation_price : $this->selling_price;
        $content = ProductSeoContent::build($this->resource);

        return [
            'id'                        => $this->id,
            'name'                      => $this->name,
            'slug'                      => $this->slug,
            'price'                     => AppLibrary::isBetweenDate($this->offer_start_date, $this->offer_end_date) ? AppLibrary::convertAmountFormat($price - (($price / 100) * $this->discount)) : AppLibrary::convertAmountFormat($price),
            'currency_price'            => AppLibrary::currencyAmountFormat(AppLibrary::isBetweenDate($this->offer_start_date, $this->offer_end_date) ? AppLibrary::convertAmountFormat($price - (($price / 100) * $this->discount)) : AppLibrary::convertAmountFormat($price)),
            'old_price'                 => AppLibrary::convertAmountFormat($price),
            'old_currency_price'        => AppLibrary::currencyAmountFormat($price),
            'discount'                  => AppLibrary::isBetweenDate($this->offer_start_date, $this->offer_end_date) ? AppLibrary::convertAmountFormat(($price / 100) * $this->discount) : 0,
            'discount_percentage'       => AppLibrary::convertAmountFormat($this->discount),
            'flash_sale'                => $this->add_to_flash_sale == Ask::YES,
            'is_offer'                  => AppLibrary::isBetweenDate($this->offer_start_date, $this->offer_end_date),
            'rating_star'               => $this->rating_star,
            'rating_star_count'         => (int) $this->rating_star_count,
            // Per-user, so this rides on bearer requests - they bypass
            // cache.public - rather than the shared anonymous copy. Resolved
            // from the container rather than injected: JsonResource takes no
            // constructor arguments of its own. hasReceived only runs when
            // signed in and no review exists yet, so an anonymous or
            // already-reviewed request pays no extra query.
            'can_review'                => Auth::check() && !$this->userReview && app(ProductReviewService::class)->hasReceived((int) Auth::id(), (int) $this->id),
            'my_review'                 => $this->userReview ? [
                'id'     => $this->userReview->id,
                'star'   => $this->userReview->star,
                'review' => $this->userReview->review,
            ] : null,
            'image'                     => $this->cover,
            'images'                    => $this->previews,
            // Same photos, phone size where generated (Product::phonePreviews).
            'phone_images'              => $this->phonePreviews,
            'taxes'                     => SimpleTaxResource::collection($this->taxes),
            'reviews'                   => ProductReviewResource::collection($this->reviews),
            'videos'                    => ProductVideoResource::collection($this->videos),
            'seo'                       => new ProductSeoResource($this->seo),
            'wishlist'                  => (bool)$this->wishlist,
            // About, questions and facts for every product (ProductSeoContent):
            // what the page shows under the gallery and what the markup says.
            'about'                     => $content['about'],
            'faqs'                      => $content['faqs'],
            'facts'                     => $content['facts'],
            // The merchant's own text, else the generated about paragraph, so
            // the Product Details tab is never empty.
            'details'                   => filled($this->description) ? $this->description : '<p>' . e($content['about'][0] ?? '') . '</p>',
            // The product's own text when the admin wrote some, else the
            // shop-wide Bangla default - the tab was empty on every product.
            'shipping_and_return'       => ShippingReturnText::forProduct($this->shipping_and_return),
            'category_slug'             => $this->category?->slug,
            'unit'                      => $this->unit?->name,
            // Sold beyond stock (2026-10-31): the website's figure follows the
            // "stock cannot be zero" switch; the till (admin) sees the shelf and
            // gets its limit flags.
            'stock'                     => $stock = StorefrontStock::reported((int) $this->stock_items_sum_quantity,
                (int) $this->can_purchasable, (int) $this->show_stock_out, $forAdmin = $request->is('api/admin/*')),
            'stock_limited'             => $this->when($forAdmin, $limited = $forAdmin && app(StockPolicy::class)->cannotBeZero()
                && (int) $this->can_purchasable !== Ask::NO),
            'stock_out'                 => $this->when($forAdmin, $limited && $stock <= 0),
            // What "Available: (N)" prints; stock above is the cart's cap.
            'shelf_stock'               => StorefrontStock::shelf((int) $this->stock_items_sum_quantity, (int) $this->can_purchasable),
            'sku'                       => $this->sku,
            "maximum_purchase_quantity" => $this->maximum_purchase_quantity,
            'shipping'                  => [
                'shipping_type'                => $this->shipping_type,
                'shipping_cost'                => $this->shipping_cost,
                'is_product_quantity_multiply' => $this->is_product_quantity_multiply
            ]
        ];
    }
}
