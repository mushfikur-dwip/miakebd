<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\PriceSheetRequest;
use App\Http\Requests\SpecialPriceRequest;
use App\Http\Resources\PriceSheetRowResource;
use App\Services\PriceSheetService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * The Price Sheet: every product with one special price box.
 *
 * Its own permission, which only the Admin role holds until the owner gives it
 * to another role: whoever opens this page can change what every customer
 * pays. A campaign's prices ask for campaigns_edit as well (the requests).
 */
class PriceSheetController extends AdminController implements HasMiddleware
{
    private PriceSheetService $priceSheetService;

    public function __construct(PriceSheetService $priceSheetService)
    {
        parent::__construct();
        $this->priceSheetService = $priceSheetService;
    }

    public static function middleware(): array
    {
        return [
            new Middleware('permission:price-sheet'),
        ];
    }

    public function index(PriceSheetRequest $request)
    {
        try {
            return PriceSheetRowResource::collection(
                $this->priceSheetService->list($request->validated(), $request->campaign())
            );
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function options(Request $request)
    {
        try {
            return response(['data' => $this->priceSheetService->options($request->user())]);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function special(SpecialPriceRequest $request)
    {
        try {
            return response(['data' => $this->priceSheetService->save($request->validated('rows'), $request->campaign())]);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }
}
