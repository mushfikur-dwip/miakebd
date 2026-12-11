<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\ManualWishRequest;
use App\Http\Requests\WishlistBoxRequest;
use App\Http\Resources\WishlistBoxRowResource;
use App\Models\ManualWish;
use App\Services\WishlistBoxService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * The Wishlist Box: what customers saved on the website, and the wishes staff
 * note down by hand. One permission for the whole page - noting a wish at the
 * counter is what the page is for.
 */
class WishlistBoxController extends AdminController implements HasMiddleware
{
    private WishlistBoxService $wishlistBoxService;

    public function __construct(WishlistBoxService $wishlistBoxService)
    {
        parent::__construct();
        $this->wishlistBoxService = $wishlistBoxService;
    }

    public static function middleware(): array
    {
        return [
            new Middleware('permission:wishlist-box'),
        ];
    }

    public function index(WishlistBoxRequest $request)
    {
        try {
            return WishlistBoxRowResource::collection($this->wishlistBoxService->list($request->validated()));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function customers(Request $request)
    {
        try {
            return response(['data' => $this->wishlistBoxService->customers((string) $request->query('search', ''))->values()]);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function products(Request $request)
    {
        try {
            return response(['data' => $this->wishlistBoxService->products((string) $request->query('search', ''))->values()]);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function store(ManualWishRequest $request)
    {
        try {
            return new WishlistBoxRowResource($this->wishlistBoxService->store($request->validated(), $request->user()));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function destroy(ManualWish $manualWish)
    {
        try {
            $this->wishlistBoxService->destroy($manualWish);

            return response(['status' => true, 'message' => 'Deleted']);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }
}
