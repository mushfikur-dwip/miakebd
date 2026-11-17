<?php

namespace App\Services;

use Exception;
use App\Enums\Ask;
use App\Models\User;
use App\Enums\Status;
use App\Models\Order;
use App\Models\Stock;
use App\Enums\OrderStatus;
use App\Models\Transaction;
use App\Enums\PaymentStatus;
use App\Events\SendOrderSms;
use App\Events\SendOrderMail;
use App\Events\SendOrderPush;
use App\Events\SendOrderGotSms;
use App\Events\SendOrderGotMail;
use App\Events\SendOrderGotPush;
use App\Libraries\QueryExceptionLibrary;
use App\Support\OnlinePacking;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentService
{

    public object $transaction;

    /**
     * @throws Exception
     */
    public function payment($order, $gatewaySlug, $transactionNo): object
    {
        try {
            DB::transaction(function () use ($order, $gatewaySlug, $transactionNo) {
                // A gateway's success callback sits in the customer's browser
                // history and gets reloaded (and re-shared), and nothing above
                // here refused a replay: the order was saved again and all six
                // notifications fired again - two mails, two billable SMS and
                // two pushes, to the customer and to the shop.
                //
                // Settled means BOTH a payment row and a paid order: a
                // settlement that crashed half way through (a payment row but
                // the order not saved, or its stock rows left provisional) must
                // still be completed by a retry, so one condition alone is not
                // enough. Locked and re-read, so two callbacks racing with the
                // same payment cannot both pass this.
                $locked   = Order::whereKey($order->id)->lockForUpdate()->first();
                $settled  = Transaction::where('order_id', $order->id)->where('type', 'payment')->first();
                if ($settled && $locked && (int) $locked->payment_status === PaymentStatus::PAID) {
                    $this->transaction = $settled;

                    return;
                }

                $transaction = Transaction::where(['order_id' => $order->id])->first();
                if (!$transaction) {
                    $user = User::find($order->user_id);
                    $balanceAfter = $user ? $user->balance : 0;
                    
                    $transaction = Transaction::create([
                        'order_id'       => $order->id,
                        'transaction_no' => $transactionNo,
                        'amount'         => $order->total,
                        'payment_method' => $gatewaySlug,
                        'sign'           => '+',
                        'type'           => 'payment',
                        'user_id'        => $order->user_id,
                        'balance_after'  => $balanceAfter
                    ]);
                }
                $this->transaction     = $transaction;
                $order->active         = Ask::YES;
                $order->payment_status = PaymentStatus::PAID;
                $order->save();
                // Delivery lines come off the packing branch (Stock page), if one is chosen.
                app(OnlinePacking::class)->assign($order);
                $placed = Stock::where(['model_id' => $order->id, 'model_type' => Order::class, 'status' => Status::INACTIVE])->get();
                Stock::where(['model_id' => $order->id, 'model_type' => Order::class, 'status' => Status::INACTIVE])?->update(['status' => Status::ACTIVE]);
                // Its units are off the shelf now: one down to its last is announced.
                app(StockGuard::class)->settle(app(StockGuard::class)->changesOf($placed, 1, false), false, true);

                SendOrderMail::dispatch(['order_id' => $order->id, 'status' => OrderStatus::PENDING]);
                SendOrderSms::dispatch(['order_id' => $order->id, 'status' => OrderStatus::PENDING]);
                SendOrderPush::dispatch(['order_id' => $order->id, 'status' => OrderStatus::PENDING]);

                SendOrderGotMail::dispatch(['order_id' => $order->id]);
                SendOrderGotSms::dispatch(['order_id' => $order->id]);
                SendOrderGotPush::dispatch(['order_id' => $order->id]);
            });
            return $this->transaction;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            DB::rollBack();
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    public function cashBack($order, $gatewaySlug, $transactionNo)
    {
        return DB::transaction(function () use ($order, $gatewaySlug, $transactionNo) {
            // Lock an existing row before checking for a refund. Locking only
            // a refund query cannot serialise requests while no refund exists.
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $refund = Transaction::where('order_id', $order->id)->where('type', 'cash_back')->first();
            if ($refund) {
                return $refund;
            }

            // Cashback rewards and earlier refund rows are not payments.
            if (!Transaction::where('order_id', $order->id)->where('type', 'payment')->exists()) {
                return null;
            }

            $user = User::whereKey($order->user_id)->lockForUpdate()->first();
            $balanceBefore = $user ? (float) $user->balance : 0;
            $balanceAfter = $balanceBefore;
            if ($user) {
                $user->balance = $balanceBefore + (float) $order->total;
                $user->save();
                $balanceAfter = $user->balance;
            }

            return Transaction::create([
                'order_id'       => $order->id,
                'transaction_no' => $transactionNo,
                'amount'         => $order->total,
                'payment_method' => $gatewaySlug,
                'sign'           => '+',
                'type'           => 'cash_back',
                'user_id'        => $order->user_id,
                'balance_before' => $balanceBefore,
                'balance_after'  => $balanceAfter
            ]);
        });
    }
}
