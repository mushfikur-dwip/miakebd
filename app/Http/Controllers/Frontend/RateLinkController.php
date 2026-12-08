<?php

namespace App\Http\Controllers\Frontend;

use Exception;
use App\Http\Controllers\Controller;
use App\Http\Requests\RateLinkRequest;
use App\Http\Resources\RateLinkResource;
use App\Http\Resources\ProductReviewResource;
use App\Libraries\QueryExceptionLibrary;
use App\Models\Order;
use App\Models\ProductReview;
use App\Services\ProductReviewService;
use App\Support\ReviewLink;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * The no-login page a review-reminder message links to: the token (see
 * App\Support\ReviewLink) is the only authority, because a guest checkout
 * cannot log in to prove ownership any other way.
 */
class RateLinkController extends Controller
{
    private ProductReviewService $productReviewService;

    public function __construct(ProductReviewService $productReviewService)
    {
        $this->productReviewService = $productReviewService;
    }

    // $order is the raw path segment: open() gives a 404 unless it is all
    // digits and the token opens that order.
    public function show(string $order, string $token): RateLinkResource
    {
        $found = $this->open($order, $token) ?? abort(404);

        return new RateLinkResource($found->load('orderProducts.product', 'user'));
    }

    // Rates one product of the order for the order's customer: a new review,
    // or an update of the one they already left for that product.
    public function store(RateLinkRequest $request, string $order, string $token): \Illuminate\Http\Response | ProductReviewResource | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        $found = $this->open($order, $token) ?? abort(404);

        $productId = (int) $request->validated('product_id');

        if (!$found->orderProducts()->where('product_id', $productId)->exists()) {
            return response(['status' => false, 'message' => trans('all.message.review_product_not_on_order')], 422);
        }

        $existing = ProductReview::where(['user_id' => $found->user_id, 'product_id' => $productId])->first();

        try {
            if ($existing) {
                return new ProductReviewResource($this->productReviewService->updateFor(
                    $existing,
                    (int) $request->validated('star'),
                    $request->validated('review')
                ));
            }

            return new ProductReviewResource($this->productReviewService->storeFor(
                $found->user_id,
                $productId,
                (int) $request->validated('star'),
                $request->validated('review'),
                $request->file('images') ?? []
            ));
        } catch (Exception $exception) {
            // The full message is logged. The link holder is shown a database
            // error's safe text, the service's own message for its 422 errors
            // (not delivered, already reviewed), and a generic one for
            // anything else, whose message can carry a file path.
            Log::info('rate link ' . $found->id . ': ' . $exception->getMessage());

            if ($exception instanceof QueryException) {
                $message = QueryExceptionLibrary::message($exception);
            } elseif ($exception->getCode() === 422) {
                $message = $exception->getMessage();
            } else {
                $message = trans('all.message.something_wrong');
            }

            return response(['status' => false, 'message' => $message], 422);
        }
    }

    private function open(string $order, string $token): ?Order
    {
        if (!ctype_digit($order)) {
            return null;
        }

        return ReviewLink::open((int) $order, $token);
    }
}
