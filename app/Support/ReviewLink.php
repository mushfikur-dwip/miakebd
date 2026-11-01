<?php

namespace App\Support;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Support\Carbon;

/**
 * Who may open /rate/{order}/{token} - the one-tap page a delivered order's
 * SMS/mail/push message links to, letting that customer rate that order's
 * products.
 *
 * Storefront web routes run without a signed-in user, and guest-checkout
 * customers cannot log in at all, so the token is the only authority. It is
 * an HMAC of the order id under APP_KEY - the same construction PaymentLink
 * uses for /payment - so anyone holding the exact link from the message may
 * open it, and nobody can forge another order's.
 *
 * The window is measured from delivered_at, not from when the link was
 * issued, so a message a customer never opened stops working the same day a
 * fresh one would. A till sale has no customer to rate a stranger's receipt,
 * and an order marked inactive after delivery closes its link along with
 * everything else about that order.
 */
final class ReviewLink
{
    public const VALID_DAYS = 60;

    public static function token(int $orderId): string
    {
        return substr(hash_hmac('sha256', 'order-review|' . $orderId, (string) config('app.key')), 0, 32);
    }

    public static function url(Order $order): string
    {
        return rtrim(config('app.url'), '/') . '/rate/' . $order->id . '/' . self::token($order->id);
    }

    public static function open(int $orderId, string $token, ?Carbon $now = null): ?Order
    {
        if (!hash_equals(self::token($orderId), $token)) {
            return null;
        }

        $order = Order::find($orderId);

        if (!$order || $order->delivered_at === null) {
            return null;
        }

        $now = $now ?: now();

        if ((int) $order->active !== Ask::YES
            || (int) $order->status !== OrderStatus::DELIVERED
            || $order->isTillOrder()
            || !$order->delivered_at->gt($now->copy()->subDays(self::VALID_DAYS))
        ) {
            return null;
        }

        return $order;
    }
}
