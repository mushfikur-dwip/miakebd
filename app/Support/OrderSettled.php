<?php

namespace App\Support;

use App\Enums\Ask;
use App\Enums\PaymentStatus;
use App\Models\Transaction;

/**
 * Has this order already been settled? Then there is nothing left to pay.
 *
 * Three states, because the gateways leave three different marks. An online
 * gateway sets payment_status = PAID and writes a Transaction row; cash on
 * delivery sets only active = YES (Cashondelivery::success() never touches
 * payment_status and never writes a Transaction row), because the money comes
 * to the courier.
 *
 * Reading only the first two is what let a confirmed, stock-committed COD
 * order - one the courier was already carrying - open its payment page again
 * and start a real bKash charge: the customer paid twice and the shop had to
 * refund by hand. The payment link is a static HMAC of the order id with no
 * expiry, so the customer keeps it for as long as the order exists.
 *
 * The honest flow is untouched: a draft is active = NO, UNPAID and carries no
 * payment row until a gateway settles it, so a customer retrying a FAILED
 * online payment still reaches the form.
 */
class OrderSettled
{
    public static function check($order): bool
    {
        return (int) $order->payment_status === PaymentStatus::PAID
            || (int) $order->active === Ask::YES
            || Transaction::where('order_id', $order->id)->where('type', 'payment')->exists();
    }
}
