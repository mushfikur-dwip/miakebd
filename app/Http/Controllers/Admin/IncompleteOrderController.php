<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\IncompleteOrderListRequest;
use App\Http\Requests\IncompleteOrderUpdateRequest;
use App\Http\Resources\CheckoutLeadResource;
use App\Models\CheckoutLead;
use App\Services\IncompleteOrderService;
use Exception;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Staff's worklist for abandoned checkouts ("incomplete orders"): list by
 * tab, count each tab, and set a status/note on one. See the design doc's
 * "Admin" section (2026-11-23-incomplete-orders-design.md); the Vue page
 * that calls this is a later task.
 */
class IncompleteOrderController extends AdminController implements HasMiddleware
{
    private IncompleteOrderService $service;

    public function __construct(IncompleteOrderService $service)
    {
        parent::__construct();
        $this->service = $service;
    }

    public static function middleware(): array
    {
        return [
            new Middleware('permission:incomplete-orders'),
        ];
    }

    public function index(IncompleteOrderListRequest $request)
    {
        try {
            CheckoutLead::refreshOrdered();

            $leads = $this->service->list(
                $request->string('tab', 'open')->toString(),
                $request->get('search'),
                $request->get('page') ? (int) $request->get('page') : null,
                $request->get('per_page') ? (int) $request->get('per_page') : null
            );

            return CheckoutLeadResource::collection($leads);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function summary()
    {
        try {
            CheckoutLead::refreshOrdered();

            return response(['data' => $this->service->summary()]);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function update(IncompleteOrderUpdateRequest $request, CheckoutLead $lead)
    {
        try {
            $lead = $this->service->update($lead, $request->user(), $request->validated());

            return new CheckoutLeadResource($lead);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }
}
