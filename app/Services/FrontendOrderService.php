<?php

namespace App\Services;

use Exception;
use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Order;
use App\Models\Stock;
use App\Models\Outlet;
use App\Models\Address;
use App\Models\Product;
use App\Enums\OrderType;
use App\Models\StockTax;
use App\Enums\AddressType;
use App\Enums\OrderStatus;
use App\Models\OrderCoupon;
use App\Enums\PaymentStatus;
use App\Events\SendOrderSms;
use App\Models\OrderAddress;
use App\Events\SendOrderMail;
use App\Events\SendOrderPush;
use App\Models\ProductVariation;
use App\Models\OrderOutletAddress;
use App\Models\Transaction;
use App\Models\User;
use App\Support\OnlinePacking;
use App\Support\OrderPriceGuard;
use App\Support\OrderTotals;
use App\Support\StorefrontOrderGuard;
use App\Support\StorefrontStockGuard;
use Illuminate\Support\Facades\DB;
use App\Http\Requests\OrderRequest;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use App\Http\Requests\PaginateRequest;
use App\Http\Requests\OrderStatusRequest;
use App\Libraries\QueryExceptionLibrary;

class FrontendOrderService
{
    /** How long a leftover draft is left alone in case its payment is still running. */
    private const DRAFT_GRACE_MINUTES = 15;

    public object $order;
    protected array $frontendOrderFilter = [
        'order_serial_no',
        'user_id',
        'total',
        'order_type',
        'order_datetime',
        'payment_method',
        'payment_status',
        'status',
        'active'
    ];

    protected array $exceptFilter = [
        'excepts'
    ];

    /**
     * @throws Exception
     */
    public function myOrder(PaginateRequest $request)
    {
        try {
            $requests            = $request->all();
            $method              = $request->get('paginate', 0) == 1 ? 'paginate' : 'get';
            $methodValue         = $request->get('paginate', 0) == 1 ? $request->get('per_page', 10) : '*';
            $frontendOrderColumn = $request->get('order_column') ?? 'id';
            $frontendOrderType   = $request->get('order_by') ?? 'desc';

            return Order::where('order_type', "!=", OrderType::POS)->where(function ($query) use ($requests) {
                $query->where('user_id', auth()->user()->id);
                foreach ($requests as $key => $request) {
                    if (in_array($key, $this->frontendOrderFilter)) {
                        if ($key === "status") {
                            $query->where($key, (int)$request);
                        } else {
                            $query->where($key, 'like', '%' . $request . '%');
                        }
                    }
                    if (in_array($key, $this->exceptFilter)) {
                        $explodes = explode('|', $request);
                        if (is_array($explodes)) {
                            foreach ($explodes as $explode) {
                                $query->where('status', '!=', $explode);
                            }
                        }
                    }
                }
            })->orderBy($frontendOrderColumn, $frontendOrderType)->$method(
                $methodValue
            );
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function myOrderStore(OrderRequest $request): object
    {
        try {
            DB::transaction(function () use ($request) {
                // A draft whose payment is still running is not an abandoned
                // draft. Order has no soft deletes, so deleting it left the
                // gateway's callback (which finds the order by id) with
                // nothing to land on - and a gateway that takes the money
                // before the redirect would then hold money with no order.
                // A capture row covers the gateways that write one; the few
                // minutes cover bKash/PayPal/SSLCommerz, which write none.
                $oldOrder     = Order::where(['user_id' => Auth::user()->id, 'active' => Status::INACTIVE])
                    ->whereNotExists(fn($query) => $query->selectRaw('1')->from('capture_payment_notifications')
                        ->whereColumn('capture_payment_notifications.order_id', 'orders.id'))
                    ->where(fn($query) => $query->whereNull('created_at')
                        ->orWhere('created_at', '<=', now()->subMinutes(self::DRAFT_GRACE_MINUTES)));
                $orderReplace = $oldOrder;
                if (!blank($oldOrder->get())) {
                    $ids          = $oldOrder->pluck('id');

                    // A draft paid from the wallet whose success page never
                    // opened still holds the customer's money (the old code
                    // only committed wallet orders on that page). Give it back
                    // before the draft goes, with its own ledger line.
                    $this->refundWalletDebits($ids->all());

                    $stock        = Stock::whereIn('model_id', $ids)->where(['model_type' => Order::class, 'status' => Status::INACTIVE]);
                    $stockReplace = $stock;
                    $stock        = $stock->get();
                    $stockIds     = $stock->pluck('id');
                    if (!blank($stockIds)) {
                        StockTax::whereIn('stock_id', $stockIds)?->delete();
                    }
                    $stockReplace?->delete();
                    OrderAddress::whereIn('order_id', $ids)->where(['user_id' => Auth::user()->id])?->delete();
                    OrderOutletAddress::whereIn('order_id', $ids)->where(['user_id' => Auth::user()->id])?->delete();
                    OrderCoupon::whereIn('order_id', $ids)->where(['user_id' => Auth::user()->id])?->delete();
                    $orderReplace->delete();
                }

                $attributes = $request->validated();

                // Line prices, recomputed from the database. Same reasoning as
                // the wallet check below — validated before anything is written
                // so a bad price never reaches an order row.
                //
                // This is what makes campaign pricing safe to trust: a campaign
                // line only carries its special price because the browser sent
                // it, so the guard confirms that price really is the campaign's
                // and that the campaign is still running. A cart left sitting
                // past the end of a sale is refused here instead of quietly
                // ordering at the old price.
                // A POS-only product is stocked for the till and hidden from every
                // storefront listing, so it must never become a paid online order.
                StorefrontOrderGuard::assertNoPosOnlyProducts(
                    (array) json_decode($request->products)
                );

                // Deactivated or deleted since the cart was filled? The
                // storefront stopped showing it at once; checkout must stop
                // selling it too.
                StorefrontOrderGuard::assertOnSale(
                    StorefrontOrderGuard::productIds((array) json_decode($request->products))
                );

                // Before the price guard: it multiplies price by quantity, so a
                // negative quantity sailed through it and cut the total.
                OrderTotals::assertQuantities((array) json_decode($request->products));

                OrderPriceGuard::assertPricesAreGenuine(
                    (array) json_decode($request->products),
                    $attributes['subtotal'] ?? null
                );

                // While the "stock cannot be zero" switch is on, the website
                // may not sell what the shop does not have - the till could
                // not either. After the quantity guard above, so the figures
                // this reads have already been checked for sanity, and before
                // anything is written, so a refused order leaves no rows.
                StorefrontStockGuard::assertStockCovers(
                    (array) json_decode($request->products),
                    blank($attributes['outlet_id'] ?? null) ? null : (int) $attributes['outlet_id']
                );

                // Discount, tax, shipping and total, from the server. These were
                // written exactly as the browser sent them - "total": 1 was a
                // one-taka order. Every figure below (wallet check, cashback
                // base, the order row, the coupon row) uses these.
                $totals = OrderTotals::resolve($attributes, (array) json_decode($request->products), (int) Auth::id());
                $attributes['discount']        = $totals['discount'];
                $attributes['tax']             = $totals['tax'];
                $attributes['shipping_charge'] = $totals['shipping_charge'];
                $attributes['total']           = $totals['total'];

                // Wallet redemption. Validated up front so a bad amount rolls
                // back before anything is written. All-or-nothing by design:
                // every gateway charges orders.total, so a PARTIAL wallet
                // discount would make the customer pay the full total at the
                // gateway AND lose wallet balance. Full coverage is also the
                // only case /payment/successful can mark paid.
                $walletDiscount = (float) ($attributes['wallet_discount'] ?? 0);
                $walletUser     = null;

                // Derived here, never taken from the browser. This figure is
                // what OrderObserver multiplies by the cashback rate once the
                // order is delivered, so a client-supplied value was a cheque
                // the customer wrote themselves: place a 100 taka order,
                // declare 10,000,000 as the cashback base, and collect the
                // percentage of that in spendable wallet balance the moment it
                // was marked delivered. The price guard above never looked at
                // this field, and max_cashback_amount is nullable, so nothing
                // downstream bounded it either.
                //
                // Same definition the checkout screen intends - what the
                // customer actually pays out of pocket. Wallet-funded money is
                // excluded on purpose: earning cashback on wallet credit is a
                // loop that mints balance out of itself.
                $attributes['total_amount_for_cashback'] = max(
                    0,
                    (float) ($attributes['total'] ?? 0) - $walletDiscount
                );
                if ($walletDiscount > 0) {
                    // Locked for the life of this transaction, not read off the
                    // in-memory Auth::user(). The balance is checked here and
                    // overwritten ~170 lines below; without the row lock two
                    // confirms submitted together both read the same starting
                    // balance, both pass this check and the second save()
                    // clobbers the first — the customer spends the same money
                    // twice. lockForUpdate() serialises them so the second sees
                    // the debited balance and is rejected.
                    $walletUser = User::where('id', Auth::id())->lockForUpdate()->first();

                    if (round($walletDiscount, 2) !== round((float) ($attributes['total'] ?? 0), 2)) {
                        throw new Exception(trans('all.message.wallet_must_cover_full_total'), 422);
                    }

                    if ($walletDiscount > (float) $walletUser->balance) {
                        throw new Exception(trans('all.message.insufficient_wallet_balance'), 422);
                    }
                } else {
                    // Never let a stray client value land on the order row.
                    unset($attributes['wallet_discount']);
                }

                // orders.outlet_id is a foreign key to outlets, so 0 is not a
                // usable value — MySQL rejects the whole insert with a foreign
                // key error that reaches the customer as nothing more than
                // "A database error occurred". A delivery order legitimately
                // has no outlet, and every client that builds the payload from
                // an empty address object sends 0 rather than null.
                if (blank($attributes['outlet_id'] ?? null) || (int) $attributes['outlet_id'] === 0) {
                    $attributes['outlet_id'] = null;
                }

                $this->order = Order::create(
                    $attributes + [
                        'user_id'        => Auth::user()->id,
                        'status'         => OrderStatus::PENDING,
                        'payment_status' => PaymentStatus::UNPAID,
                        'order_datetime' => date('Y-m-d H:i:s')
                    ]
                );

                $products = json_decode($request->products);
                if (!blank($products)) {
                    foreach ($products as $index => $product) {
                        // Tax, taxes and line total from OrderTotals - the
                        // browser's copies of these were stored as sent.
                        $serverLine = $totals['lines'][$index];

                        $stockId = Stock::create([
                            'product_id'      => $product->product_id,
                            // Pickup orders carry the outlet the customer chose,
                            // so the goods leave that branch. Delivery orders
                            // have no outlet and stay on the unassigned pool.
                            'outlet_id'       => $this->order->outlet_id,
                            'model_type'      => Order::class,
                            'model_id'        => $this->order->id,
                            'item_type'       => $product->variation_id > 0 ? ProductVariation::class : Product::class,
                            'item_id'         => $product->variation_id > 0 ? $product->variation_id : $product->product_id,
                            'variation_names' => $product->variation_names,
                            'sku'             => $product->sku,
                            'price'           => $product->price,
                            'quantity'        => -$serverLine['quantity'],
                            // Informational only - nothing charges from it - but
                            // it is bounded so a crafted value cannot skew reports.
                            'discount'        => min(max(0, (float) ($product->discount ?? 0)), $serverLine['subtotal']),
                            'tax'             => number_format($serverLine['tax'], env('CURRENCY_DECIMAL_POINT'), '.', ''),
                            'subtotal'        => $serverLine['subtotal'],
                            'total'           => $serverLine['total'],
                            'status'          => Status::INACTIVE,
                        ]);
                        if ($serverLine['taxes']) {
                            $productTaxArray = [];
                            foreach ($serverLine['taxes'] as $tax) {
                                $productTaxArray[] = [
                                    'stock_id'   => $stockId->id,
                                    'product_id' => $product->product_id,
                                    'tax_id'     => $tax['id'],
                                    'name'       => $tax['name'],
                                    'code'       => $tax['code'],
                                    'tax_rate'   => $tax['tax_rate'],
                                    'tax_amount' => $tax['tax_amount'],
                                    'created_at' => now(),
                                    'updated_at' => now()
                                ];
                            }
                            StockTax::insert($productTaxArray);
                        }
                    }
                }

                $this->order->order_serial_no = date('dmy') . $this->order->id;
                $this->order->save();

                if ($request->order_type == OrderType::DELIVERY) {
                    $shippingAddress = Address::find($request->shipping_id);
                    $billingAddress  = Address::find($request->billing_id);

                    // The ids come from the client. Without an ownership check
                    // a customer could attach ANY user's saved address to their
                    // order and read the victim's name, phone and address back
                    // in their own order details.
                    foreach ([$shippingAddress, $billingAddress] as $deliveryAddress) {
                        if ($deliveryAddress && (int) $deliveryAddress->user_id !== (int) Auth::id()) {
                            throw new Exception(trans('all.message.address_does_not_belong_to_you'), 422);
                        }
                    }

                    if ($shippingAddress) {
                        OrderAddress::create([
                            'order_id'     => $this->order->id,
                            'user_id'      => $shippingAddress->user_id,
                            'address_type' => AddressType::SHIPPING,
                            'full_name'    => $shippingAddress->full_name,
                            'email'        => $shippingAddress->email,
                            'country_code' => $shippingAddress->country_code,
                            'phone'        => $shippingAddress->phone,
                            'country'      => $shippingAddress->country,
                            'address'      => $shippingAddress->address,
                            'state'        => $shippingAddress->state,
                            'city'         => $shippingAddress->city,
                            'zip_code'     => $shippingAddress->zip_code,
                            'latitude'     => $shippingAddress->latitude,
                            'longitude'    => $shippingAddress->longitude,
                        ]);
                    }
                    if ($billingAddress) {
                        OrderAddress::create([
                            'order_id'     => $this->order->id,
                            // Was $shippingAddress->user_id: a fatal null-pointer
                            // whenever only the billing id resolved, and the wrong
                            // owner on the row when both existed.
                            'user_id'      => $billingAddress->user_id,
                            'address_type' => AddressType::BILLING,
                            'full_name'    => $billingAddress->full_name,
                            'email'        => $billingAddress->email,
                            'country_code' => $billingAddress->country_code,
                            'phone'        => $billingAddress->phone,
                            'country'      => $billingAddress->country,
                            'address'      => $billingAddress->address,
                            'state'        => $billingAddress->state,
                            'city'         => $billingAddress->city,
                            'zip_code'     => $billingAddress->zip_code,
                            'latitude'     => $billingAddress->latitude,
                            'longitude'    => $billingAddress->longitude,
                        ]);
                    }
                } elseif ($request->order_type === OrderType::PICK_UP) {
                    $outletAddress = Outlet::find($request->outlet_id);
                    if ($outletAddress) {
                        OrderOutletAddress::create([
                            'order_id'     => $this->order->id,
                            'user_id'      => $this->order->user_id,
                            'name'         => $outletAddress->name,
                            'email'        => $outletAddress->email,
                            'phone'        => $outletAddress->phone,
                            'country_code' => $outletAddress->country_code,
                            'latitude'     => $outletAddress->latitude,
                            'longitude'    => $outletAddress->longitude,
                            'city'         => $outletAddress->city,
                            'state'        => $outletAddress->state,
                            'zip_code'     => $outletAddress->zip_code,
                            'address'      => $outletAddress->address,
                        ]);
                    }
                }

                if ($request->coupon_id > 0) {
                    OrderCoupon::create([
                        'order_id'  => $this->order->id,
                        'coupon_id' => $request->coupon_id,
                        'user_id'   => Auth::user()->id,
                        'discount'  => $attributes['discount']
                    ]);
                }

                // Debit the wallet the order was validated for above. The row
                // already carries wallet_discount from the create; this is the
                // money movement plus its audit trail. PaymentController's
                // /payment/successful route marks the order PAID when the
                // wallet covered the full total.
                if ($walletDiscount > 0 && $walletUser) {
                    $balanceBefore        = (float) $walletUser->balance;
                    $walletUser->balance  = $balanceBefore - $walletDiscount;
                    $walletUser->save();

                    Transaction::create([
                        'order_id'        => $this->order->id,
                        'transaction_no'  => 'TXN-' . time() . '-' . $this->order->id,
                        'amount'          => $walletDiscount,
                        'payment_method'  => 'wallet',
                        'type'            => 'payment',
                        'sign'            => '-',
                        'user_id'         => $walletUser->id,
                        'note'            => 'Wallet payment for order #' . $this->order->order_serial_no,
                        'balance_before'  => $balanceBefore,
                        'balance_after'   => $walletUser->balance,
                    ]);

                    // Paid in full, so it is a placed order NOW - not a draft
                    // waiting for /payment/successful to commit it. When that
                    // page never opened the order sat inactive, and the next
                    // checkout deleted it as an abandoned draft with the money
                    // already gone. Committed here exactly as a gateway's
                    // success() does: active, paid, stock rows counting.
                    $this->order->payment_status = PaymentStatus::PAID;
                    $this->order->active         = Ask::YES;
                    $this->order->save();

                    // Delivery lines come off the packing branch (Stock page), if one is chosen.
                    app(OnlinePacking::class)->assign($this->order);
                    $placed = Stock::where(['model_id' => $this->order->id, 'model_type' => Order::class, 'status' => Status::INACTIVE])->get();
                    // Queue behind any confirmation of the same products (the
                    // COD confirmation locks them too), then take the stock.
                    Product::withTrashed()->whereIn('id', $placed->pluck('product_id')->unique())->lockForUpdate()->get();
                    Stock::where(['model_id' => $this->order->id, 'model_type' => Order::class, 'status' => Status::INACTIVE])->update(['status' => Status::ACTIVE]);
                    // Re-checked now that the rows count: refused if they took
                    // the shelf below zero with the switch on, and one down to
                    // its last is announced. Judged on the whole shop: a short
                    // packing branch still sells, billed beyond stock.
                    app(StockGuard::class)->settle(app(StockGuard::class)->changesOf($placed, 1, false), true, true);
                }
            });
            return $this->order;
        } catch (Exception $exception) {
            DB::rollBack();
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * Credit back every wallet debit made for these (about to be discarded)
     * orders that has not been refunded yet, and record each refund.
     *
     * Orders written before wallet checkouts were committed at debit time can
     * still be sitting inactive with their debit standing; this is where that
     * money comes back to the customer.
     */
    private function refundWalletDebits(array $orderIds): void
    {
        $debits = Transaction::whereIn('order_id', $orderIds)
            ->where('payment_method', 'wallet')
            ->where('type', 'payment')
            ->where('sign', '-')
            ->get();

        if ($debits->isEmpty()) {
            return;
        }

        $refunded = Transaction::whereIn('order_id', $orderIds)
            ->where('type', 'cash_back')
            ->where('sign', '+')
            ->pluck('order_id')
            ->map(fn($id) => (int) $id)
            ->all();

        $user = User::where('id', Auth::id())->lockForUpdate()->first();
        if (!$user) {
            return;
        }

        foreach ($debits as $debit) {
            if (in_array((int) $debit->order_id, $refunded, true)) {
                continue;
            }

            $balanceBefore = (float) $user->balance;
            $user->balance = $balanceBefore + (float) $debit->amount;
            $user->save();

            Transaction::create([
                'order_id'       => $debit->order_id,
                'transaction_no' => 'RFD-' . time() . '-' . $debit->order_id,
                'amount'         => $debit->amount,
                'payment_method' => 'wallet',
                'type'           => 'cash_back',
                'sign'           => '+',
                'user_id'        => $user->id,
                'note'           => 'Refund: unfinished wallet order discarded',
                'balance_before' => $balanceBefore,
                'balance_after'  => $user->balance,
            ]);
        }
    }

    /**
     * @throws Exception
     */
    public function show(Order $order): Order|array
    {
        try {
            if ($order->user_id == Auth::user()->id) {
                return $order;
            }
            return [];
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function changeStatus(Order $order, OrderStatusRequest $request): Order
    {
        try {
            if ($order->user_id == Auth::user()->id) {
                if ($request->status == OrderStatus::CANCELED) {
                    if ($order->status >= OrderStatus::CONFIRMED) {
                        throw new Exception(trans('all.message.order_confirmed'), 422);
                    } else {
                        if ($order->transaction) {
                            app(PaymentService::class)->cashBack(
                                $order,
                                'credit',
                                rand(111111111111111, 99999999999999)
                            );
                        }
                        SendOrderMail::dispatch(['order_id' => $order->id, 'status' => $request->status]);
                        SendOrderSms::dispatch(['order_id' => $order->id, 'status' => $request->status]);
                        SendOrderPush::dispatch(['order_id' => $order->id, 'status' => $request->status]);

                        $stocks = Stock::where(['model_type' => Order::class, 'model_id' => $order->id])->get();
                        foreach ($stocks as $stock) {
                            $stock->status = Status::INACTIVE;
                            $stock->save();
                        };

                        $order->status = $request->status;
                        $order->save();
                    }
                }
            }
            return $order;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }
}
