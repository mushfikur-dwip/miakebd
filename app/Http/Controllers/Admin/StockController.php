<?php

namespace App\Http\Controllers\Admin;

use Exception;
use App\Exports\StockExport;
use App\Services\StockService;
use Maatwebsite\Excel\Facades\Excel;
use App\Http\Resources\StockResource;
use App\Http\Requests\PaginateRequest;
use App\Http\Requests\StockForceTotalRequest;
use App\Http\Requests\StockItemUpdateRequest;
use App\Http\Requests\StockSetupRequest;
use App\Services\StockAdjustmentService;
use App\Services\StockSetupService;
use App\Enums\Status;
use App\Support\CashException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Routing\Controllers\HasMiddleware;

class StockController extends AdminController implements HasMiddleware
{
    public StockService $stockService;
    public StockAdjustmentService $stockAdjustmentService;

    public function __construct(
        StockService $stockService,
        StockAdjustmentService $stockAdjustmentService,
        private readonly StockSetupService $stockSetup
    ) {
        parent::__construct();
        $this->stockService = $stockService;
        $this->stockAdjustmentService = $stockAdjustmentService;
    }

    public static function middleware(): array
    {
        return [
            new Middleware('permission:stock', only: ['index']),
            new Middleware('permission:stock', only: ['export']),
            new Middleware('permission:stock', only: ['itemQuantity']),
            new Middleware('permission:stock', only: ['updateItem']),
            // Can take stock away, so it needs the branch PIN on top (see
            // StockAdjustmentService::forceTotal).
            new Middleware('permission:stock', only: ['forceTotal']),
            // The switch that decides whether the shop may sell what it does
            // not have. Reading it is part of the page; changing it needs the
            // branch PIN as well (see StockSetupService).
            new Middleware('permission:stock', only: ['setup', 'updateSetup']),
            // Which branch packs the website's delivery orders (OnlinePacking).
            new Middleware('permission:stock', only: ['onlinePacking']),
        ];
    }

    /** Chooses the branch the website's delivery orders take their stock from; null = the whole-shop pool. */
    public function onlinePacking(Request $request)
    {
        $request->validate([
            'outlet_id' => ['nullable', 'integer', Rule::exists('outlets', 'id')->where('status', Status::ACTIVE)],
        ]);

        return response(['status' => true, 'data' => $this->stockSetup->onlinePacking(
            $request->filled('outlet_id') ? (int) $request->input('outlet_id') : null
        )]);
    }

    /** Is the shop allowed to sell past its stock? */
    public function setup()
    {
        try {
            return response(['status' => true, 'data' => $this->stockSetup->list()]);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function updateSetup(StockSetupRequest $request)
    {
        try {
            return response(['status' => true, 'data' => $this->stockSetup->update($request)]);
        } catch (CashException $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], $exception->status());
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function index(PaginateRequest $request): \Illuminate\Foundation\Application|\Illuminate\Http\Response|\Illuminate\Http\Resources\Json\AnonymousResourceCollection|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            return  StockResource::collection($this->stockService->list($request));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    /**
     * What one item currently holds at one branch. The stock adjustment screen
     * calls this so a recalculate is typed over the real figure rather than
     * from memory.
     */
    public function itemQuantity(Request $request)
    {
        try {
            return response([
                'data' => [
                    'quantity' => $this->stockService->itemQuantity(
                        $request->get('product_id'),
                        $request->get('variation_id'),
                        $request->get('outlet_id')
                    ),
                ],
            ]);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    /**
     * Adds units to one product's stock, branch by branch - the edit dialog on
     * the stock screen. Each branch that received units becomes its own Add
     * adjustment in the history; stock never goes down this way.
     */
    public function updateItem(StockItemUpdateRequest $request)
    {
        try {
            $this->stockAdjustmentService->updateItemStock($request);

            return response(['status' => true]);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    /**
     * Force total correction: what was counted on the shelf becomes the stock
     * of each branch named, lower included. Wrong PIN 422, locked out 429.
     */
    public function forceTotal(StockForceTotalRequest $request)
    {
        try {
            $this->stockAdjustmentService->forceTotal($request);

            return response(['status' => true]);
        } catch (CashException $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], $exception->status());
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function export(PaginateRequest $request): \Illuminate\Foundation\Application|\Illuminate\Http\Response|\Symfony\Component\HttpFoundation\BinaryFileResponse|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            return Excel::download(new StockExport($this->stockService, $request), 'Stock.xlsx');
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }
}
