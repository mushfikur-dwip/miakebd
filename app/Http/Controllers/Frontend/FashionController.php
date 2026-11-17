<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Http\Resources\SimpleProductResource;
use App\Support\FashionPage;
use Illuminate\Http\JsonResponse;

/**
 * The app's /fashion screen (App\Support\FashionPage).
 *
 * Two answers, because they are shared differently: the page's structure -
 * banner, departments, categories, questions - is the same for everybody,
 * while the product rows carry the signed-in shopper's wishlist flags and may
 * only be shared between anonymous visitors (see routes/api.php).
 */
class FashionController extends Controller
{
    /** GET /api/frontend/fashion */
    public function index(): JsonResponse
    {
        $page = FashionPage::build();

        if ($page === null) {
            return response()->json(['status' => false, 'message' => 'Not found.'], 404);
        }

        return response()->json(['data' => FashionPage::payload($page)]);
    }

    /** GET /api/frontend/fashion/products */
    public function products(): JsonResponse
    {
        $rows = FashionPage::rows();

        return response()->json(['data' => [
            'new_arrivals' => SimpleProductResource::collection($rows['new_arrivals']),
            'best_sellers' => SimpleProductResource::collection($rows['best_sellers']),
            'offers'       => SimpleProductResource::collection($rows['offers']),
        ]]);
    }
}
