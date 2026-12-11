<?php

namespace App\Support;

/**
 * The payment gateways allowed to settle an order.
 *
 * Nine of the gateway classes in this tree mark an order PAID from their
 * callback query string alone - Skrill on isset($request['transaction_id']),
 * Flutterwave on ?status=successful, Easypaisa on ?responseCode=000, and so on
 * - with no server-to-server verification, no signature check and no
 * comparison against the order's amount. The callback URLs are public and CSRF
 * is excluded for them, so each of those gateways becomes free goods for every
 * order the moment somebody switches it on in admin to try it.
 *
 * A gateway may settle only when its success() both confirms the payment with
 * the provider AND ties it to this order:
 *   cashondelivery - no money online at all; a signed capture token for THIS
 *                    order, and the shelf re-checked under lock
 *   credit         - the shop's own wallet, debited under lock
 *   bkash          - executePayment/queryPayment, plus amount, invoice and an
 *                    unused trxID under a lock
 *   sslcommerz     - the validation API, plus amount, currency, the tran_id the
 *                    order's payment started with and an unused bank_tran_id
 *
 * The gateway classes stay where they are (the admin settings screen resolves
 * them by slug): this list is what the payment page and the callback read.
 * Before adding a slug here, give its success() the same two guarantees.
 */
class VerifiedGateways
{
    public const SLUGS = ['cashondelivery', 'credit', 'bkash', 'sslcommerz'];

    public static function allows($slug): bool
    {
        return in_array(strtolower((string) $slug), self::SLUGS, true);
    }
}
