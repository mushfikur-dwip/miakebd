<?php

namespace App\Services;

use Exception;
use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\ProductReview;
use App\Models\Stock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use App\Http\Requests\ChangeImageRequest;
use App\Http\Requests\ProductReviewRequest;
use App\Libraries\QueryExceptionLibrary;
use App\Support\CustomerPhoto;

class ProductReviewService
{
    /**
     * Photos one review may carry. ProductReviewRequest's 'images' => max:5
     * says the same for the write-review form; the add-a-photo endpoint
     * beside it counted nothing at all.
     */
    public const MAX_PHOTOS = 5;

    public object $productReview;

    /**
     * @throws Exception
     */
    public function store(ProductReviewRequest $request)
    {
        try {
            $this->productReview = $this->storeFor(
                (int) Auth::id(),
                (int) $request->validated('product_id'),
                (int) $request->validated('star'),
                $request->validated('review'),
                $request->file('images') ?? []
            );
            return $this->productReview;
        } catch (Exception $exception) {
            DB::rollBack();
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * Shared by the signed-in endpoint above and the token-guarded "rate
     * this" link (not built here): a star is required, the write-up is
     * optional and stored as '' rather than null so the review list and the
     * product's average never have to special-case a missing column.
     *
     * @throws Exception
     */
    public function storeFor(int $userId, int $productId, int $star, ?string $review, array $images = []): ProductReview
    {
        // Reviews are only offered on a delivered order's lines, but the
        // endpoint never checked: anyone with a token (and guest checkout
        // hands those out) could post unlimited reviews on any product.
        if (!$this->hasReceived($userId, $productId)) {
            throw new Exception(trans('all.message.review_requires_delivered_order'), 422);
        }

        if (ProductReview::where(['user_id' => $userId, 'product_id' => $productId])->exists()) {
            throw new Exception(trans('all.message.review_already_exists'), 422);
        }

        return DB::transaction(function () use ($userId, $productId, $star, $review, $images) {
            $productReview = ProductReview::create([
                'user_id'    => $userId,
                'product_id' => $productId,
                'star'       => $star,
                'review'     => $review ?? '',
            ]);

            // Rebuilt without EXIF/GPS, under a random name (CustomerPhoto).
            CustomerPhoto::addMany($productReview, $images, 'product-review');

            return $productReview;
        });
    }

    public function update(ProductReviewRequest $request, ProductReview $productReview)
    {
        try {
            return $this->updateFor($productReview, (int) $request->validated('star'), $request->validated('review'));
        } catch (Exception $exception) {
            DB::rollBack();
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function updateFor(ProductReview $review, int $star, ?string $text): ProductReview
    {
        // star and review only: product_id came along with validated(), so
        // a review could be moved onto a product never bought.
        DB::transaction(function () use ($review, $star, $text) {
            $review->update(['star' => $star, 'review' => $text ?? '']);
        });
        return $review;
    }

    public function show(ProductReview $productReview)
    {
        try {
            if ($productReview->user_id === Auth::user()->id) {
                return $productReview;
            } else {
                return  [];
            }
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * Products on this customer's delivered orders that still have no review
     * from them - what a "please rate what you bought" list offers. Till
     * sales (Order::isTillOrder) don't count: nobody leaves a web review for
     * something bought in person. Newest order wins when a product repeats
     * across orders, soft-deleted products are skipped, and the list is
     * capped at 20 - a reminder list, not a full purchase history.
     */
    public function pending(int $userId): Collection
    {
        $reviewedProductIds = ProductReview::where('user_id', $userId)->pluck('product_id')->all();

        $orders = Order::where('user_id', $userId)
            ->where('active', Ask::YES)
            ->where('status', OrderStatus::DELIVERED)
            ->orderByDesc('id')
            ->with('orderProducts.product')
            ->get();

        $pending        = collect();
        $seenProductIds = [];

        foreach ($orders as $order) {
            if ($order->isTillOrder()) {
                continue;
            }

            foreach ($order->orderProducts as $line) {
                $product = $line->product;

                if (!$product || $product->trashed()) {
                    continue;
                }

                if (in_array($product->id, $seenProductIds, true) || in_array($product->id, $reviewedProductIds, true)) {
                    continue;
                }

                $seenProductIds[] = $product->id;
                $pending->push((object) ['product' => $product, 'order' => $order]);

                if ($pending->count() >= 20) {
                    return $pending;
                }
            }
        }

        return $pending;
    }

    /**
     * @throws Exception
     */
    public function uploadImage(ChangeImageRequest $request, ProductReview $productReview): ProductReview
    {
        try {
            // The write-review form stops at five; this endpoint takes one file
            // at a time and counted nothing, so the same review id in a loop
            // filled the shared disk. Live media is counted, not a stored
            // number, so deleting a photo makes room again.
            if ($productReview->getMedia('product-review')->count() >= self::MAX_PHOTOS) {
                throw new Exception(trans('all.message.review_photo_limit', ['count' => self::MAX_PHOTOS]), 422);
            }

            // As in storeFor().
            CustomerPhoto::add($productReview, $request->file('image'), 'product-review');
            return $productReview;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function deleteImage(ProductReview $productReview, $index): ProductReview
    {
        try {
            $images = $productReview->getMedia('product-review');
            if (isset($images[$index])) {
                $images[$index]->delete();
            }
            return ProductReview::find($productReview->id);
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    // The same rule the storefront applies when it decides to show the review
    // button: the product was on one of this customer's delivered orders.
    public function hasReceived(int $userId, int $productId): bool
    {
        return Stock::where('model_type', Order::class)
            ->where('product_id', $productId)
            ->whereIn('model_id', Order::where('user_id', $userId)->where('status', OrderStatus::DELIVERED)->select('id'))
            ->exists();
    }
}
