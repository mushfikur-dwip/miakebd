<?php

namespace App\Http\PaymentGateways\Gateways;


use App\Enums\Activity;
use App\Enums\GatewayMode;
use App\Models\CapturePaymentNotification;
use App\Models\Currency;
use App\Models\PaymentGateway;
use App\Models\Transaction;
use App\Services\PaymentAbstract;
use App\Support\PaymentErrorMessage;
use Exception;
use App\Services\PaymentService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Dipokhalder\Settings\Facades\Settings;

class Sslcommerz extends PaymentAbstract
{
    public mixed $response;

    public function __construct()
    {
        $paymentService = new PaymentService();
        parent::__construct($paymentService);
        $this->paymentGateway       = PaymentGateway::with('gatewayOptions')->where(['slug' => 'sslcommerz'])->first();
        $this->paymentGatewayOption = $this->paymentGateway->gatewayOptions->pluck('value', 'option');
    }

    public function payment($order, $request): \Illuminate\Routing\Redirector|\Illuminate\Contracts\Foundation\Application|\Illuminate\Http\RedirectResponse
    {
        try {
            $currencyCode = 'USD';
            $currencyId   = Settings::group('site')->get('site_default_currency');
            if (!blank($currencyId)) {
                $currency = Currency::find($currencyId);
                if ($currency) {
                    $currencyCode = $currency->code;
                }
            }

            $array['store_id']         = $this->paymentGatewayOption['sslcommerz_store_id'];
            $array['store_passwd']     = $this->paymentGatewayOption['sslcommerz_store_password'];
            $array['total_amount']     = $order->total;
            $array['currency']         = $currencyCode;
            $array['tran_id']          = "SSLCZ_" . uniqid();
            $array['shipping_method']  = "NO";
            $array['cus_name']         = $order->user->name;
            $array['cus_email']        = $order->user->email;
            $array['cus_add1']         = $order->address;
            $array['cus_city']         = "";
            $array['cus_state']        = "";
            $array['cus_postcode']     = "";
            $array['cus_country']      = "";
            $array['cus_phone']        = $order->user->phone;
            $array['product_name']     = $order->order_serial_no;
            $array['product_category'] = "Food";
            $array['product_profile']  = "general";
            $array['product_amount']   = $order->subtotal;
            $array['discount_amount']  = $order->discount;
            $array['convenience_fee']  = $order->delivery_charge;
            $array['success_url']      = route('payment.success', [
                'order'          => $order,
                'paymentGateway' => 'sslcommerz'
            ]);
            $array['fail_url']         = route('payment.fail', [
                'order'          => $order,
                'paymentGateway' => 'sslcommerz'
            ]);
            $array['cancel_url']       = route('payment.cancel', [
                'order'          => $order,
                'paymentGateway' => 'sslcommerz'
            ]);
            // The tran_id this order's payment is starting with, remembered the
            // way the other gateways remember their payment id: success() has
            // nothing else to tie SSLCommerz's answer to this order, and the
            // answer alone fits every order of the same total. One row per
            // order, so a retry replaces the one before it.
            DB::table('capture_payment_notifications')->where('order_id', $order->id)->delete();
            CapturePaymentNotification::create([
                'order_id'   => $order->id,
                'token'      => $array['tran_id'],
                'created_at' => now()
            ]);

            $apiUrl                    = $this->paymentGatewayOption['sslcommerz_mode'] == GatewayMode::SANDBOX ? "https://sandbox.sslcommerz.com/gwprocess/v4/api.php" : "https://securepay.sslcommerz.com/gwprocess/v4/api.php";

            $handle = curl_init();
            curl_setopt($handle, CURLOPT_URL, $apiUrl);
            curl_setopt($handle, CURLOPT_TIMEOUT, 30);
            curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, 30);
            curl_setopt($handle, CURLOPT_POST, 1);
            curl_setopt($handle, CURLOPT_POSTFIELDS, $array);
            curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($handle, CURLOPT_SSL_VERIFYPEER, !($this->paymentGatewayOption['sslcommerz_mode'] == GatewayMode::SANDBOX));

            $content = curl_exec($handle);
            $code    = curl_getinfo($handle, CURLINFO_HTTP_CODE);
            if ($code == 200 && !(curl_errno($handle))) {
                curl_close($handle);
                $sslcommerzResponse = $content;
            } else {
                curl_close($handle);
                return redirect()->route('payment.index', [
                    'order'          => $order,
                    'paymentGateway' => 'sslcommerz'
                ])->with('error', "Failed to connect with SSLCOMMERZ API");
            }

            $response = json_decode($sslcommerzResponse, true);
            if (isset($response['GatewayPageURL']) && $response['GatewayPageURL'] != "") {
                return redirect($response['GatewayPageURL']);
            } else {
                return redirect()->route('payment.index', [
                    'order'          => $order,
                    'paymentGateway' => 'sslcommerz'
                ])->with('error', "JSON Data parsing error!");
            }
        } catch (Exception $e) {
            return redirect()->route('payment.index', [
                'order'          => $order,
                'paymentGateway' => 'sslcommerz'
            ])->with('error', PaymentErrorMessage::of($e, $order, 'sslcommerz'));
        }
    }

    public function status(): bool
    {
        $paymentGateways = PaymentGateway::where(['slug' => 'sslcommerz', 'status' => Activity::ENABLE])->first();
        if ($paymentGateways) {
            return true;
        }
        return false;
    }

    public function success($order, $request): \Illuminate\Http\RedirectResponse
    {
        try {
            // The callback POST alone is forgeable — anyone can send a
            // bank_tran_id. val_id must be confirmed against SSLCommerz's
            // validation API, and the amount and currency must match the order.
            $valId = $request['val_id'] ?? null;
            if (blank($valId)) {
                return redirect()->route('payment.fail', [
                    'order'          => $order,
                    'paymentGateway' => 'sslcommerz'
                ])->with('error', trans('all.message.something_wrong'));
            }

            $validation = $this->validation((string) $valId);

            $currencyCode = 'USD';
            $currencyId   = Settings::group('site')->get('site_default_currency');
            if (!blank($currencyId)) {
                $currency = Currency::find($currencyId);
                if ($currency) {
                    $currencyCode = $currency->code;
                }
            }

            $valid = is_array($validation)
                && in_array($validation['status'] ?? '', ['VALID', 'VALIDATED'], true)
                && abs((float) ($validation['amount'] ?? 0) - (float) $order->total) < 0.01
                && strcasecmp((string) ($validation['currency'] ?? ''), $currencyCode) === 0;

            if ($valid) {
                // VALID with the right amount and currency still says nothing
                // about WHICH order was paid: every order of the same total
                // matches. A shopper placed two identical carts, paid one, and
                // replayed ?val_id= onto the other - the shop shipped twice for
                // one payment. Two things tie the payment to this order, both
                // of them Bkash::success()'s (the model of a correct callback):
                // the tran_id this order's payment was started with, and a bank
                // transaction that has not already settled another order.
                $bankTranId = (string) ($validation['bank_tran_id'] ?? $request['bank_tran_id'] ?? '');
                $tranId     = (string) ($validation['tran_id'] ?? '');
                $started    = $tranId !== '' && CapturePaymentNotification::where([
                    'order_id' => $order->id,
                    'token'    => $tranId,
                ])->exists();

                if ($bankTranId === '' || !$started) {
                    Log::warning('SSLCommerz payment is not this order\'s.', [
                        'order_id'     => $order->id,
                        'order_no'     => $order->order_serial_no,
                        'tran_id'      => $tranId,
                        'bank_tran_id' => $bankTranId,
                    ]);

                    return redirect()->route('payment.fail', [
                        'order'          => $order,
                        'paymentGateway' => 'sslcommerz'
                    ])->with('error', trans('all.message.something_wrong'));
                }

                // Serialised per bank transaction so two callbacks racing with
                // the same payment cannot both pass the "unused" check.
                $settled = Cache::lock('sslcz-trx-' . $bankTranId, 30)->block(10, function () use ($order, $bankTranId) {
                    if (Transaction::where('transaction_no', $bankTranId)->where('order_id', '!=', $order->id)->exists()) {
                        return false;
                    }

                    $this->paymentService->payment($order, 'sslcommerz', $bankTranId);

                    return true;
                });

                if ($settled) {
                    return redirect()->route('payment.successful', ['order' => $order])->with('success', trans('all.message.payment_successful'));
                }

                Log::warning('SSLCommerz bank_tran_id already settled another order.', [
                    'order_id'     => $order->id,
                    'bank_tran_id' => $bankTranId,
                ]);

                return redirect()->route('payment.fail', [
                    'order'          => $order,
                    'paymentGateway' => 'sslcommerz'
                ])->with('error', trans('all.message.something_wrong'));
            }

            return redirect()->route('payment.fail', [
                'order'          => $order,
                'paymentGateway' => 'sslcommerz'
            ])->with('error', $this->response['message'] ?? trans('all.message.something_wrong'));
        } catch (Exception $e) {
            DB::rollBack();
            return redirect()->route('payment.fail', [
                'order'          => $order,
                'paymentGateway' => 'sslcommerz'
            ])->with('error', PaymentErrorMessage::of($e, $order, 'sslcommerz'));
        }
    }

    /**
     * SSLCommerz's own verdict on a val_id, asked server to server. Its own
     * method so the one outbound call is separate from the decisions
     * success() makes with the answer - and so those decisions can be
     * exercised without reaching the network.
     *
     * Null when SSLCommerz could not be reached or did not answer with JSON:
     * success() then settles nothing.
     */
    protected function validation(string $valId): ?array
    {
        $isSandbox = $this->paymentGatewayOption['sslcommerz_mode'] == GatewayMode::SANDBOX;
        $apiUrl    = ($isSandbox ? "https://sandbox.sslcommerz.com" : "https://securepay.sslcommerz.com")
            . "/validator/api/validationserverAPI.php?" . http_build_query([
                'val_id'       => $valId,
                'store_id'     => $this->paymentGatewayOption['sslcommerz_store_id'],
                'store_passwd' => $this->paymentGatewayOption['sslcommerz_store_password'],
                'v'            => 1,
                'format'       => 'json',
            ]);

        $handle = curl_init();
        curl_setopt($handle, CURLOPT_URL, $apiUrl);
        curl_setopt($handle, CURLOPT_TIMEOUT, 30);
        curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, 30);
        curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($handle, CURLOPT_SSL_VERIFYPEER, !$isSandbox);
        $content = curl_exec($handle);
        curl_close($handle);

        $validation = json_decode($content, true);

        return is_array($validation) ? $validation : null;
    }

    public function fail($order, $request): \Illuminate\Http\RedirectResponse
    {
        return redirect()->route('payment.index', ['order' => $order,'paymentGateway' => 'sslcommerz'])->with('error', trans('all.message.something_wrong'));
    }

    public function cancel($order, $request): \Illuminate\Http\RedirectResponse
    {
        return redirect('/checkout/payment');
    }
}
