<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\PaginateRequest;
use App\Http\Requests\StockAdjustmentRequest;
use App\Http\Resources\StockAdjustmentResource;
use App\Models\StockAdjustment;
use App\Services\StockAdjustmentService;
use App\Support\BranchAccess;
use Exception;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class StockAdjustmentController extends AdminController implements HasMiddleware
{
    public StockAdjustmentService $stockAdjustmentService;

    public function __construct(StockAdjustmentService $stockAdjustmentService)
    {
        parent::__construct();
        $this->stockAdjustmentService = $stockAdjustmentService;
    }

    public static function middleware(): array
    {
        return [
            new Middleware('permission:stock', only: ['index', 'show', 'store', 'destroy']),
        ];
    }

    public function index(PaginateRequest $request)
    {
        try {
            return StockAdjustmentResource::collection($this->stockAdjustmentService->list($request));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    /**
     * Branch-scoped staff stay inside their branches here too.
     *
     * The history list is already scoped (StockAdjustmentService::list uses
     * BranchAccess), but EnsureBranchAccess::BOUND knows only the outlet,
     * order and cashEntry route parameters - never {stockAdjustment} - so
     * these two endpoints answered for any branch. Checked here rather than
     * widening BOUND, which carries one column per parameter while an
     * adjustment has two.
     *
     * EITHER side being theirs is enough: a staff member's own outgoing
     * transfer to another branch must stay visible, and that is a daily
     * workflow. Admins and unassigned staff are unrestricted.
     *
     * Before the try blocks, so the 403 is not caught and turned into a 422.
     */
    private function assertBranchAllowed(StockAdjustment $stockAdjustment): void
    {
        $access = BranchAccess::current();
        if (!$access->restricted()) {
            return;
        }

        $sides = array_filter(
            [$stockAdjustment->from_outlet_id, $stockAdjustment->to_outlet_id],
            fn($id) => $id !== null
        );

        foreach ($sides as $outletId) {
            if ($access->allows($outletId)) {
                return;
            }
        }

        if ($sides !== []) {
            abort(403, trans('all.message.branch_not_allowed'));
        }
    }

    public function show(StockAdjustment $stockAdjustment)
    {
        $this->assertBranchAllowed($stockAdjustment);

        try {
            return new StockAdjustmentResource($this->stockAdjustmentService->show($stockAdjustment));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function store(StockAdjustmentRequest $request)
    {
        try {
            return new StockAdjustmentResource($this->stockAdjustmentService->store($request));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function destroy(StockAdjustment $stockAdjustment)
    {
        $this->assertBranchAllowed($stockAdjustment);

        try {
            $this->stockAdjustmentService->destroy($stockAdjustment);
            return response('', 204);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }
}
