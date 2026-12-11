<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What a customer may be shown when a payment fails.
 *
 * Every gateway's catch block redirected with $e->getMessage(), and
 * payment.blade.php prints session('error') verbatim - so a shopper whose
 * bKash token call failed read the underlying client exception in the red
 * banner: host names, endpoint paths, gateway mode. With APP_DEBUG off a
 * database failure arrived the same way, since QueryExceptionLibrary only
 * rewrites a QueryException that carries errorInfo. It is also what an
 * attacker probing the page reads to learn which gateway the shop runs.
 *
 * The real text goes to laravel.log with the order id, so support can still
 * answer "it said something went wrong" from a screenshot, and only a
 * developer running with APP_DEBUG on sees it in the page.
 */
class PaymentErrorMessage
{
    /**
     * @param Throwable|string|null $detail the exception, or a gateway's own
     *                                      status message (bKash sends one)
     */
    public static function of($detail, $order = null, string $gateway = ''): string
    {
        $text = $detail instanceof Throwable ? $detail->getMessage() : (string) $detail;

        Log::error('Payment failed' . ($gateway !== '' ? ' on ' . $gateway : '')
            . ' for order #' . ($order->id ?? '?') . ': ' . $text);

        return config('app.debug') ? $text : (string) trans('all.message.something_wrong');
    }
}
