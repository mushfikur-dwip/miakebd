<?php

namespace App\Http\PaymentGateways\Gateways;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\PaymentStatus;
use App\Models\CapturePaymentNotification;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Transaction;
use App\Models\User;
use App\Services\PaymentAbstract;
use App\Services\PaymentService;
use App\Support\OrderSettled;
use App\Support\PaymentErrorMessage;
use Exception;
use Illuminate\Support\Facades\DB;

class Credit extends PaymentAbstract
{
    public bool $response = false;

    public function __construct()
    {
        $paymentService = new PaymentService();
        parent::__construct($paymentService);
    }

    public function payment($order, $request) : \Illuminate\Http\RedirectResponse
    {
        try {
            // Already paid? Then there is nothing to pay. The payment page
            // refuses to open for a paid order, but a browser that had opened
            // it earlier could post the form again - and every post started a
            // fresh payment session that debited the wallet once more.
            if ($this->settled($order)) {
                return redirect()->route('payment.successful', ['order' => $order]);
            }

            if ($order?->user?->balance >= $order->total) {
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

                return redirect()->away(
                    route('payment.success', ['paymentGateway' => 'credit', 'order' => $order, 'token' => $token])
                );
            } else {
                return redirect()->route('payment.index', ['order' => $order, 'paymentGateway' => 'credit'])->with(
                    'error',
                    trans('all.message.something_wrong')
                );
            }
        } catch (Exception $e) {
            return redirect()->route('payment.index', ['order' => $order, 'paymentGateway' => 'credit'])->with(
                'error',
                PaymentErrorMessage::of($e, $order, 'credit')
            );
        }
    }

    public function status() : bool
    {
        $paymentGateways = PaymentGateway::where(['slug' => 'credit', 'status' => Activity::ENABLE])->first();
        if ($paymentGateways) {
            return true;
        }
        return false;
    }

    public function success($order, $request) : \Illuminate\Http\RedirectResponse
    {
        try {
            DB::transaction(function () use ($order, $request) {
                // Only a token this gateway issued (payment() stores a number):
                // the table is shared with SSLCommerz, whose tran_id the
                // customer can read - it must not be usable to debit the wallet.
                if (is_scalar($request->token) && ctype_digit((string) $request->token)) {
                    $capturePaymentNotification = DB::table('capture_payment_notifications')->where([
                        ['token', $request->token]
                    ]);
                    $token                      = $capturePaymentNotification->first();
                    if (!blank($token) && $order->id == $token->order_id) {
                        // Locked and re-read: the ORDER first. One order may be
                        // debited once, however many payment sessions were
                        // started for it - a replayed session debited a paid
                        // order again (500 -> 400 -> 300 on one transaction).
                        $current = Order::whereKey($order->id)->lockForUpdate()->first();
                        if (!$current || $this->settled($current)) {
                            $capturePaymentNotification->delete();
                            // Settled already: send the customer on to the order.
                            $this->response = true;
                            return;
                        }

                        // Then the balance. The check in payment() ran earlier;
                        // two orders confirmed together could otherwise both
                        // pass and drive the balance negative.
                        $user = User::where('id', $order->user_id)->lockForUpdate()->first();
                        if ($user && $user->balance >= $order->total) {
                            $user->balance = ($user->balance - $order->total);
                            $user->save();
                            $this->paymentService->payment($order, 'credit', $token->token);
                            $capturePaymentNotification->delete();
                            $this->response = true;
                        }
                    }
                }
            });

            if ($this->response) {
                return redirect()->route('payment.successful', ['order' => $order])->with(
                    'success',
                    trans('all.message.payment_successful')
                );
            }
            return redirect()->route('payment.fail', ['order' => $order, 'paymentGateway' => 'credit'])->with(
                'error',
                trans('all.message.something_wrong')
            );
        } catch (Exception $e) {
            // No DB::rollBack() here: the transaction above has already rolled
            // itself back, and a second rollBack reaches past it to whatever
            // transaction wraps this request.
            return redirect()->route('payment.fail', ['order' => $order, 'paymentGateway' => 'credit'])->with(
                'error',
                PaymentErrorMessage::of($e, $order, 'credit')
            );
        }
    }

    /**
     * Paid, placed, or carrying a payment row: nothing left to debit. The same
     * rule the payment page applies, kept in one place so the two cannot drift.
     */
    private function settled($order): bool
    {
        return OrderSettled::check($order);
    }

    public function fail($order, $request) : \Illuminate\Http\RedirectResponse
    {
        return redirect()->route('payment.index', ['order' => $order, 'paymentGateway' => 'credit'])->with(
            'error',
            trans('all.message.something_wrong')
        );
    }

    public function cancel($order, $request) : \Illuminate\Http\RedirectResponse
    {
        return redirect('/checkout/payment');
    }
}
