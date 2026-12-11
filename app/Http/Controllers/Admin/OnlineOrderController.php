<?php

namespace App\Http\Controllers\Admin;

use Exception;
use App\Enums\OrderType;
use App\Models\Order;
use App\Models\SteadfastParcel;
use App\Exports\OrderExport;
use App\Services\OrderService;
use App\Services\ManualOrderService;
use App\Services\SteadfastCourier;
use App\Enums\OrderStatus;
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
    private SteadfastCourier $steadfast;

    public function __construct(OrderService $order, ManualOrderService $manualOrderService, SteadfastCourier $steadfast)
    {
        parent::__construct();
        $this->steadfast          = $steadfast;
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
                // The order's parcel, sent to Steadfast Courier by hand; where it
                // is now; the customer's courier record (fraud check).
                'steadfast', 'steadfastStatus', 'steadfastStatuses', 'fraudCheck',
            ]),
        ];
    }

    public function index(PaginateRequest $request): \Illuminate\Http\Response | \Illuminate\Http\Resources\Json\AnonymousResourceCollection | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            $orders = $this->orderService->list($request);
            $list   = OrderDetailsResource::collection($orders);
            // Each row's parcel at Steadfast and the customer's courier record,
            // read for the whole page at once (see SteadfastCourier::rows).
            $rows = $this->steadfast->rows($list->collection->map(fn(OrderDetailsResource $row) => $row->resource));
            $list->collection->each(function (OrderDetailsResource $row) use ($rows) {
                $row->courier = $rows[$row->resource->id] ?? null;
            });

            return $list;
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    /** Places an order staff typed in; its items leave the packing branch at once. */
    public function store(ManualOrderRequest $request): \Illuminate\Http\Response | OrderDetailsResource | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            $order = $this->manualOrderService->store($request->validated(), $request->user());
            // Saved as Confirmed, so its parcel is booked with Steadfast at
            // once (delivery orders only; a refusal never stops the order).
            $this->steadfast->book($order);

            return new OrderDetailsResource($order);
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

    /** Catalogue and campaign prices, tax, the suggested delivery charge and the coupons for the form. */
    public function quote(Request $request): \Illuminate\Http\Response | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        $input = $request->validate([
            'order_type'           => ['required', 'integer', Rule::in([OrderType::DELIVERY, OrderType::PICK_UP])],
            'outlet_id'            => ['nullable', 'integer'],
            'state'                => ['nullable', 'string', 'max:100'],
            // Rangpur city and the rest of the district are charged differently.
            'thana'                => ['nullable', 'string', 'max:100'],
            // The customer's number: a coupon's per-customer limit is counted on it.
            'phone'                => ['nullable', 'string', 'max:30'],
            // Missing or null = the best coupon, 0 = none, else that coupon.
            'coupon_id'            => ['nullable', 'integer', 'min:0'],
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
            $expected = $request->filled('expected_status') ? (int) $request->input('expected_status') : null;
            if ($refusal = $this->refusedMove($order, (int) $request->status, $expected)) {
                return response(['status' => false, 'message' => $refusal], 422);
            }

            $accepted = (int) $order->status === OrderStatus::PENDING && (int) $request->status === OrderStatus::CONFIRMED;
            $order    = $this->orderService->changeStatus($order, $request, false);
            // Accepted just now: its parcel is booked with Steadfast. Only on
            // this step - moving an old order back to Confirmed sends nothing.
            if ($accepted) {
                $this->steadfast->book($order);
            }

            return new OrderDetailsResource($order);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    /** The Send to Steadfast button on the order page. */
    public function steadfast(Order $order): \Illuminate\Http\Response | OrderDetailsResource | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        if (!$this->steadfast->enabled()) {
            return response(['status' => false, 'message' => trans('all.message.steadfast_off')], 422);
        }
        if (!$this->steadfast->eligible($order)) {
            return response(['status' => false, 'message' => trans('all.message.steadfast_not_for_this_order')], 422);
        }

        $this->steadfast->book($order);

        return new OrderDetailsResource($order->fresh());
    }

    /**
     * Why an order may not take this status, or null.
     *
     * Reject is for a pending order only and Cancel for one not yet
     * delivered, so a second Reject or Cancel never refunds the payment
     * twice. The list's and the page's Accept say which status they saw
     * (expected_status): an order changed on another screen meanwhile -
     * accepted, rejected or cancelled - is not accepted from a stale screen.
     */
    private function refusedMove(Order $order, int $status, ?int $expected = null): ?string
    {
        $current = (int) $order->status;

        if ($expected !== null && $expected !== $current) {
            return trans('all.message.order_status_changed', ['status' => trans('orderStatus.' . $current)]);
        }
        if ($status === OrderStatus::REJECTED && $current !== OrderStatus::PENDING) {
            return trans('all.message.order_reject_only_pending');
        }
        if ($status === OrderStatus::CANCELED && !in_array($current, [OrderStatus::PENDING, OrderStatus::CONFIRMED, OrderStatus::ON_THE_WAY], true)) {
            return trans('all.message.order_cancel_not_allowed', ['status' => trans('orderStatus.' . $current)]);
        }

        return null;
    }

    /** The refresh button beside a parcel's status on the Online Orders list. */
    public function steadfastStatus(Order $order): \Illuminate\Http\Response | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        if (!$this->steadfast->enabled()) {
            return response(['status' => false, 'message' => trans('all.message.steadfast_off')], 422);
        }

        $parcel = SteadfastParcel::where('order_id', $order->id)->first();
        if (!$parcel || !$parcel->isBooked()) {
            return response(['status' => false, 'message' => trans('all.message.steadfast_no_parcel')], 422);
        }

        $this->steadfast->refreshParcel($parcel);
        $order = $order->fresh();

        // order_status: a parcel Steadfast has just delivered makes the order
        // Delivered, and the row's status follows without a reload.
        return response(['data' => $this->steadfast->row($order), 'order_status' => (int) $order->status]);
    }

    /**
     * The rows on the Online Orders list, brought up to date: their parcels
     * that can still move and were not asked about for 3 minutes are asked
     * now (15 at most). Answers each row's courier block and order status.
     */
    public function steadfastStatuses(Request $request): \Illuminate\Http\Response | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        $ids = collect($request->validate([
            'ids'   => ['required', 'array', 'max:100'],
            'ids.*' => ['integer', 'min:1'],
        ])['ids'])->map(fn($id) => (int) $id)->unique()->values();

        // Only orders this member of staff may see (branch-scoped staff).
        $orders = \App\Support\BranchAccess::current()->scopeOrNull(Order::query())->whereIn('id', $ids)->get();
        $this->steadfast->refreshOrders($orders->pluck('id')->all());

        $orders = Order::whereIn('id', $orders->pluck('id'))->get();
        $rows   = $this->steadfast->rows($orders);

        return response(['data' => $orders->map(fn(Order $order) => [
            'id'      => $order->id,
            'status'  => (int) $order->status,
            'courier' => $rows[$order->id] ?? null,
        ])->values()]);
    }

    /**
     * The customer's Steadfast record (parcels delivered and cancelled) for
     * the list's courier line. ?fresh=1 asks Steadfast again within the day.
     */
    public function fraudCheck(Order $order, Request $request): \Illuminate\Http\Response | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        $result = $this->steadfast->fraudCheck($order, $request->boolean('fresh'));
        if (!$result['ok']) {
            return response(['status' => false, 'message' => $result['message']], 422);
        }

        return response(['data' => $this->steadfast->row($order->fresh())]);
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
