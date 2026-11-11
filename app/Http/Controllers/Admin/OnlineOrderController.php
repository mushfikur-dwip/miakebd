<?php

namespace App\Http\Controllers\Admin;

use Exception;
use App\Enums\OrderType;
use App\Models\Order;
use App\Exports\OrderExport;
use App\Services\OrderService;
use App\Services\ManualOrderService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use App\Http\Requests\PaginateRequest;
use App\Http\Requests\ManualOrderRequest;
use App\Http\Requests\OrderStatusRequest;
use App\Http\Requests\PaymentStatusRequest;
use App\Http\Resources\OrderDetailsResource;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Routing\Controllers\HasMiddleware;

class OnlineOrderController extends AdminController implements HasMiddleware
{
    private OrderService $orderService;
    private ManualOrderService $manualOrderService;

    public function __construct(OrderService $order, ManualOrderService $manualOrderService)
    {
        parent::__construct();
        $this->orderService       = $order;
        $this->manualOrderService = $manualOrderService;
    }

    public static function middleware(): array
    {
        return [
            new Middleware('permission:online-orders', only: [
                'index', 'show', 'export', 'changeStatus', 'changePaymentStatus',
                // Add Order: orders typed in from Facebook, Messenger, WhatsApp...
                'store', 'items', 'customer', 'quote',
            ]),
        ];
    }

    public function index(PaginateRequest $request): \Illuminate\Http\Response | \Illuminate\Http\Resources\Json\AnonymousResourceCollection | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            return OrderDetailsResource::collection($this->orderService->list($request));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    /** Places an order staff typed in; its items leave the packing branch at once. */
    public function store(ManualOrderRequest $request): \Illuminate\Http\Response | OrderDetailsResource | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            return new OrderDetailsResource($this->manualOrderService->store($request->validated(), $request->user()));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    /** The Add Order product search: items by name or SKU, with the branch's stock. */
    public function items(Request $request): \Illuminate\Http\Response | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        $request->validate([
            'q'         => ['nullable', 'string', 'max:100'],
            'outlet_id' => ['nullable', 'integer'],
        ]);

        return response(['data' => $this->manualOrderService->items((string) $request->get('q', ''), $request->get('outlet_id'))]);
    }

    /** Who a phone number belongs to, and the addresses it used before. */
    public function customer(Request $request): \Illuminate\Http\Response | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        $request->validate(['phone' => ['nullable', 'string', 'max:30']]);

        return response(['data' => $this->manualOrderService->customer($request->get('phone'))]);
    }

    /** Catalogue prices, tax and the suggested delivery charge for the form. */
    public function quote(Request $request): \Illuminate\Http\Response | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        $input = $request->validate([
            'order_type'           => ['required', 'integer', Rule::in([OrderType::DELIVERY, OrderType::PICK_UP])],
            'outlet_id'            => ['nullable', 'integer'],
            'state'                => ['nullable', 'string', 'max:100'],
            'lines'                => ['present', 'array', 'max:100'],
            'lines.*.product_id'   => ['required', 'integer', 'min:1'],
            'lines.*.variation_id' => ['nullable', 'integer', 'min:0'],
            'lines.*.quantity'     => ['required', 'integer', 'min:1', 'max:10000'],
        ]);

        try {
            return response(['data' => $this->manualOrderService->quote($input)]);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function show(Order $order): \Illuminate\Http\Response | OrderDetailsResource | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            return new OrderDetailsResource($this->orderService->show($order, false));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function export(PaginateRequest $request): \Illuminate\Http\Response | \Symfony\Component\HttpFoundation\BinaryFileResponse | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            return Excel::download(new OrderExport($this->orderService, $request), 'Online-Order.xlsx');
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function changeStatus(Order $order, OrderStatusRequest $request): \Illuminate\Http\Response | OrderDetailsResource | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            return new OrderDetailsResource($this->orderService->changeStatus($order, $request, false));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function changePaymentStatus(Order $order, PaymentStatusRequest $request): \Illuminate\Http\Response | OrderDetailsResource | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            return new OrderDetailsResource($this->orderService->changePaymentStatus($order, $request, false));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }
}
