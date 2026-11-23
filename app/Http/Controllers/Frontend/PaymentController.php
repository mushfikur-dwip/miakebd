<?php

namespace App\Http\Controllers\Frontend;


use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\PaymentStatus;
use App\Enums\Status;
use App\Http\Requests\PaymentRequest;
use App\Libraries\AppLibrary;
use App\Models\Currency;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Stock;
use App\Models\ThemeSetting;
use App\Services\PaymentManagerService;
use App\Support\OrderSettled;
use App\Services\StockGuard;
use App\Services\PlacedOrderNotifications;
use App\Support\OnlinePacking;
use App\Support\PaymentLink;
use App\Support\VerifiedGateways;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    private PaymentManagerService $paymentManagerService;

    public function __construct(PaymentManagerService $paymentManagerService)
    {
        $this->paymentManagerService = $paymentManagerService;
    }

    public function index(PaymentGateway $paymentGateway, Order $order, Request $request): \Illuminate\Contracts\View\Factory|\Illuminate\Foundation\Application|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application|\Illuminate\Http\RedirectResponse
    {
        // No user to compare against here (browser navigation, no Bearer
        // token), so the SPA's per-order token stands in - see PaymentLink.
        if (PaymentLink::isValid($order->id, $request->query('token'))) {
            PaymentLink::grant($request, $order->id);
        } elseif (!PaymentLink::granted($request, $order->id)) {
            return redirect()->route('home');
        }

        // Already paid, or already placed as cash on delivery: nothing left to
        // pay, so the form is not offered again - see OrderSettled. Before the
        // settings reads below, so a placed order never depends on them.
        if (OrderSettled::check($order)) {
            return redirect()->route('payment.successful', ['order' => $order]);
        }

        $credit          = false;
        $cashOnDelivery  = false;
        $paymentGateways = PaymentGateway::with('gatewayOptions')->where(['status' => Activity::ENABLE])->get();
        $company         = Settings::group('company')->all();
        $site            = Settings::group('site')->all();
        $logo            = ThemeSetting::where(['key' => 'theme_logo'])->first();
        $faviconLogo     = ThemeSetting::where(['key' => 'theme_favicon_logo'])->first();
        $currency        = Currency::findOrFail(Settings::group('site')->get('site_default_currency'));
        if ($order?->user?->balance >= $order->total) {
            $credit = true;
        }

        if ($site['site_cash_on_delivery'] == Activity::ENABLE) {
            $cashOnDelivery = true;
        }

        if (blank($order->transaction) && $order->payment_status === PaymentStatus::UNPAID) {
            return view('payment', [
                'company'         => $company,
                'logo'            => $logo,
                'currency'        => $currency,
                'faviconLogo'     => $faviconLogo,
                'paymentGateways' => $paymentGateways,
                'order'           => $order,
                'creditAmount'    => AppLibrary::currencyAmountFormat($order->user?->balance),
                'credit'          => $credit,
                'cashOnDelivery'  => $cashOnDelivery,
                'paymentMethod'   => $paymentGateway
            ]);
        }
        return redirect()->route('home')->with('error', trans('all.message.payment_canceled'));
    }

    public function payment(Order $order, PaymentRequest $request)
    {
        // Only the browser that opened this order's payment page may submit
        // it - otherwise anyone could spend a customer's wallet on their
        // unpaid order by posting its id.
        if (!PaymentLink::granted($request, $order->id)) {
            return redirect()->route('home');
        }

        // A paid order has nothing left to pay. index() refuses to show the
        // page for one, but a browser that opened it earlier could post the
        // form again: the wallet gateway debited the balance once more each
        // time, and an online gateway would start a second charge. A placed
        // cash-on-delivery order counts as settled too (OrderSettled).
        if (OrderSettled::check($order) || !blank($order->transaction)) {
            return redirect()->route('payment.successful', ['order' => $order]);
        }

        // paymentMethod becomes a class name; only real gateways get that far.
        try {
            PaymentManagerService::gatewayClass((string) $request->paymentMethod);
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->with('error', trans('all.message.payment_gateway_disable'));
        }

        // And only a gateway whose callback can be trusted to settle - see
        // VerifiedGateways. Refusing here as well as on the callback means a
        // gateway switched on in admin by mistake cannot even be started.
        if (!VerifiedGateways::allows($request->paymentMethod)) {
            Log::warning('Payment refused for an unverified gateway.', [
                'order_id' => $order->id,
                'gateway'  => (string) $request->paymentMethod,
            ]);

            return redirect()->route('payment.index', ['paymentGateway' => $request->paymentMethod, 'order' => $order])->with(
                'error',
                trans('all.message.payment_gateway_disable')
            );
        }

        if ($this->paymentManagerService->gateway($request->paymentMethod)->status()) {
            $className = 'App\\Http\\PaymentGateways\\PaymentRequests\\' . ucfirst($request->paymentMethod);
            $gateway   = new $className;
            $request->validate($gateway->rules());
            return $this->paymentManagerService->gateway($request->paymentMethod)->payment($order, $request);
        } else {
            return redirect()->route('payment.index', ['paymentGateway' => $request->paymentMethod, 'order' => $order])->with(
                'error',
                trans('all.message.payment_gateway_disable')
            );
        }
    }

    public function success(PaymentGateway $paymentGateway, Order $order, Request $request)
    {
        // payment() refuses disabled gateways, but this endpoint never did —
        // so a gateway switched off in admin still had a live URL that could
        // settle orders. Close it.
        if ($paymentGateway->status != Activity::ENABLE) {
            return redirect()->route('payment.fail', ['paymentGateway' => $paymentGateway->slug, 'order' => $order])->with(
                'error',
                trans('all.message.payment_gateway_disable')
            );
        }

        // Nine of the gateway classes settle an order from their callback query
        // string alone - no verification with the provider, no amount check -
        // and these URLs are public with CSRF excluded. Only a gateway that
        // verifies and binds its payment may settle; the rest are turned away
        // before their class is built. See VerifiedGateways.
        if (!VerifiedGateways::allows($paymentGateway->slug)) {
            Log::warning('Callback refused for an unverified gateway.', [
                'order_id' => $order->id,
                'gateway'  => $paymentGateway->slug,
            ]);

            return redirect()->route('payment.index', ['paymentGateway' => $paymentGateway->slug, 'order' => $order])->with(
                'error',
                trans('all.message.payment_gateway_disable')
            );
        }

        return $this->paymentManagerService->gateway($paymentGateway->slug)->success($order, $request);
    }

    public function fail(PaymentGateway $paymentGateway, Order $order, Request $request)
    {
        return $this->paymentManagerService->gateway($paymentGateway->slug)->fail($order, $request);
    }

    public function cancel(PaymentGateway $paymentGateway, Order $order, Request $request)
    {
        return $this->paymentManagerService->gateway($paymentGateway->slug)->cancel($order, $request);
    }

    public function successful(Order $order): \Illuminate\Foundation\Application|\Illuminate\Routing\Redirector|\Illuminate\Http\RedirectResponse|\Illuminate\Contracts\Foundation\Application
    {
        // Older checkouts debited a fully funded wallet order before activating
        // it. Finish that placement under the same lock as a gateway settlement.
        if ($order->wallet_discount > 0 && $order->wallet_discount >= $order->total && $order->payment_status === PaymentStatus::UNPAID) {
            DB::transaction(function () use ($order) {
                $order = Order::lockForUpdate()->findOrFail($order->id);
                if ($order->payment_status !== PaymentStatus::UNPAID) {
                    return;
                }
                $order->payment_method = PaymentGateway::where('slug', 'credit')->value('id')
                    ?? \App\Enums\PaymentGateway::E_WALLET;
                $order->payment_status = PaymentStatus::PAID;
                $order->active = Ask::YES;
                $order->save();
                app(OnlinePacking::class)->assign($order);
                $lines = Stock::where(['model_id' => $order->id, 'model_type' => Order::class, 'status' => Status::INACTIVE]);
                $placed = $lines->get();
                $lines->update(['status' => Status::ACTIVE]);
                app(StockGuard::class)->settle(app(StockGuard::class)->changesOf($placed, 1, false), false, true);
                PlacedOrderNotifications::schedule($order);
            });
            $order->refresh();
        }

        $url = '/account/order-details/' . $order->id;
        return redirect((int) $order->active === Ask::YES ? $url . '?status=success' : $url);
    }
}
