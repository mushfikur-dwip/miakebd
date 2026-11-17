<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\PriceChangeRequest;
use App\Http\Resources\PriceChangeResource;
use App\Models\PriceChange;
use App\Services\PriceChangeService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * The Price Sheet's "increase / decrease all prices": preview, the change
 * itself, its history and undo. Behind the Price Sheet's permission.
 */
class PriceChangeController extends AdminController implements HasMiddleware
{
    private PriceChangeService $priceChangeService;

    public function __construct(PriceChangeService $priceChangeService)
    {
        parent::__construct();
        $this->priceChangeService = $priceChangeService;
    }

    public static function middleware(): array
    {
        return [
            new Middleware('permission:price-sheet'),
        ];
    }

    public function index()
    {
        try {
            return PriceChangeResource::collection($this->priceChangeService->history());
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    /**
     * A GET on purpose. It writes nothing, and every successful POST under
     * /api/admin empties the storefront's response cache (FlushPublicResponses):
     * the dialog asks for a new preview each time a figure is typed.
     */
    public function preview(PriceChangeRequest $request)
    {
        try {
            return response(['data' => $this->priceChangeService->preview($request->validated())]);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function store(PriceChangeRequest $request)
    {
        try {
            return new PriceChangeResource($this->priceChangeService->apply($request->validated(), $request->user()));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function undo(Request $request, PriceChange $priceChange)
    {
        try {
            return new PriceChangeResource($this->priceChangeService->undo($priceChange, $request->user()));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }
}
