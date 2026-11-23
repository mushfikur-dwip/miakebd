<?php

namespace App\Http\PaymentGateways\Gateways;

use Exception;
use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Order;
use App\Models\Product;
use App\Models\Stock;
use App\Enums\Activity;
use App\Models\PaymentGateway;
use App\Services\PaymentService;
use App\Services\PlacedOrderNotifications;
use App\Support\OrderSettled;
use App\Services\PaymentAbstract;
use App\Services\StockGuard;
use App\Support\PaymentErrorMessage;
use App\Support\OnlinePacking;
use App\Support\StorefrontOrderGuard;
use Illuminate\Support\Facades\DB;
use Dipokhalder\Settings\Facades\Settings;
use App\Models\CapturePaymentNotification;

class Cashondelivery extends PaymentAbstract
{
    public bool $response = false;

    public function __construct()
    {
        $paymentService = new PaymentService();
        parent::__construct($paymentService);
    }

    public function payment($order, $request): \Illuminate\Http\RedirectResponse
    {
        try {
            $site = Settings::group('site')->all();
            if ($site['site_cash_on_delivery'] == Activity::ENABLE) {
                $capturePaymentNotification = DB::table('capture_payment_notifications')->where([
                    ['order_id', $order->id]
                ]);
                $capturePaymentNotification?->delete();
                $token = rand(111111111, 999999999);
                CapturePaymentNotification::create([
                    'order_id'   => $order->id,
                    'token'      => $token,
                    'created_at' => now()
                ]);

                if ($token) {
                    return redirect()->away(route('payment.success', ['paymentGateway' => 'cashondelivery', 'order' => $order, 'token' => $token]));
                } else {
                    return redirect()->route('payment.index', ['order' => $order, 'paymentGateway' => 'cashondelivery'])->with('error', trans('all.message.something_wrong'));
                }
            } else {
                return redirect()->route('payment.index', ['order' => $order, 'paymentGateway' => 'cashondelivery'])->with('error', trans('all.message.something_wrong'));
            }
        } catch (Exception $e) {
            return redirect()->route('payment.index', ['order' => $order, 'paymentGateway' => 'cashondelivery'])->with(
                'error',
                PaymentErrorMessage::of($e, $order, 'cashondelivery')
            );
        }
    }

    public function status(): bool
    {
        $paymentGateways = PaymentGateway::where(['slug' => 'cashondelivery', 'status' => Activity::ENABLE])->first();
        if ($paymentGateways) {
            return true;
        }
        return false;
    }

    public function success($order, $request): \Illuminate\Http\RedirectResponse
    {
        try {
            DB::transaction(function () use ($order, $request) {
                // Only a token this gateway issued: payment() stores a number.
                // The table is shared with SSLCommerz, whose row holds the
                // tran_id the customer can read in their own browser - an
                // abandoned SSLCommerz payment must not confirm the order here.
                if (!is_scalar($request->token) || !ctype_digit((string) $request->token)) {
                    return;
                }

                $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
                $capturePaymentNotification = DB::table('capture_payment_notifications')->where([
                    ['token', $request->token]
                ]);
                $token = $capturePaymentNotification->first();

                if (blank($token) || $order->id != $token->order_id) {
                    return;
                }

                // One confirmation at a time per order, and per product: two
                // customers confirming the last unit together queue here, so
                // the second sees what the first took.
                if (OrderSettled::check($order)) {
                    $this->response = true;
                    return;
                }
                // A delivery order's lines come off the branch that packs the
                // website's orders (Stock page), when one is chosen.
                app(OnlinePacking::class)->assign($order);
                $placed     = Stock::where(['model_id' => $order->id, 'model_type' => Order::class, 'status' => Status::INACTIVE])->get();
                $productIds = $placed->pluck('product_id')->unique()->values()->all();
                Product::withTrashed()->whereIn('id', $productIds)->lockForUpdate()->get();

                // Taken off sale since the draft was written? Then it is not sold.
                StorefrontOrderGuard::assertOnSale($productIds);

                Stock::where(['model_id' => $order->id, 'model_type' => Order::class, 'status' => Status::INACTIVE])->update(['status' => Status::ACTIVE]);

                // The shelf, re-read now that these rows count. Checkout checked
                // it when the draft was written, but a draft holds nothing, so
                // two drafts for the last unit both passed - and both used to be
                // confirmed, taking the shelf to -1 with the "stock cannot be
                // zero" switch on. StockGuard refuses the one that would end
                // below zero (this transaction rolls back, the order stays a
                // draft) and announces an item down to its last. Judged on the
                // whole shop: a short packing branch still sells, billed beyond.
                app(StockGuard::class)->settle(app(StockGuard::class)->changesOf($placed, 1, false), true, true);

                $order->active = Ask::YES;
                $order->payment_method = PaymentGateway::where('slug', 'cashondelivery')->value('id')
                    ?? \App\Enums\PaymentGateway::CASH_ON_DELIVERY;
                $order->save();
                PlacedOrderNotifications::schedule($order);
                $capturePaymentNotification->delete();
                $this->response = true;
            });

            if ($this->response) {
                return redirect()->route('payment.successful', ['order' => $order])->with('success', trans('all.message.payment_successful'));
            }
            return redirect()->route('payment.fail', ['order' => $order, 'paymentGateway' => 'cashondelivery'])->with('error', trans('all.message.something_wrong'));
        } catch (Exception $e) {
            // No DB::rollBack() here: the transaction above has already rolled
            // itself back, and a second rollBack reaches past it to whatever
            // transaction wraps this request.
            return redirect()->route('payment.fail', ['order' => $order, 'paymentGateway' => 'cashondelivery'])->with(
                'error',
                PaymentErrorMessage::of($e, $order, 'cashondelivery')
            );
        }
    }

    public function fail($order, $request): \Illuminate\Http\RedirectResponse
    {
        return redirect()->route('payment.index', ['order' => $order, 'paymentGateway' => 'cashondelivery'])->with('error', trans('all.message.something_wrong'));
    }

    public function cancel($order, $request): \Illuminate\Foundation\Application|\Illuminate\Routing\Redirector|\Illuminate\Http\RedirectResponse|\Illuminate\Contracts\Foundation\Application
    {
        return redirect('/checkout/payment');
    }
}
