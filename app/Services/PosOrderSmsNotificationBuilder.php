<?php

namespace App\Services;

use App\Enums\SwitchBox;
use App\Libraries\AppLibrary;
use App\Models\NotificationAlert;
use App\Models\Order;
use App\Models\User;
use App\Support\PosReceipt;
use Dipokhalder\Settings\Facades\Settings;
use Throwable;

/**
 * The SMS a customer gets after buying at the till.
 *
 * Sent only when all of these hold, so switching it on cannot spray messages:
 * - Settings > Notification Alert > SMS has "POS Order Message" on, with a
 *   message - OR the cashier chose "E-receipt" for this sale in the till's
 *   payment box, which sends it whatever that switch says;
 * - the sale was booked to a real customer with both a name and a phone. The
 *   seeded Walking Customer carries a placeholder phone (125444455) and every
 *   anonymous sale is booked to it, so it is skipped by its username;
 * - an SMS gateway is configured and enabled.
 *
 * The message may use:
 *   {name}   the customer's name
 *   {order}  the invoice number
 *   {total}  the bare amount: no currency symbol, because a "৳" would make
 *            the whole SMS Unicode, which cuts each part from 160 characters
 *            to 70 and multiplies what it costs to send; and no ".00" on a
 *            whole amount
 *   {shop}   the shop and the branch that sold it ("Suglow RAMC"); the shop
 *            alone when the branch's name would push the message past one
 *            160-character SMS
 *   {time}   07:47PM
 *   {date}   19-09-2026
 *   {link}   the sale's private receipt page - every product and quantity -
 *            which opens for three days and then destroys itself
 *            (App\Support\PosReceipt)
 *
 * A link is made only for a message that uses {link}, and only once
 * everything above has passed, so there is never a link nobody was sent. If
 * the message then cannot be handed over - the gateway fails, or the SMS
 * company answers that it will not send it - the link is destroyed on the
 * spot and the history says so.
 */
class PosOrderSmsNotificationBuilder
{
    public const ALERT = 'pos_order_message';

    private const WALKING_CUSTOMER = 'default-customer';

    /**
     * The wording "POS Order Message" ships with (migration
     * 2026_11_14_000002). An e-receipt falls back to it when the shop has
     * rewritten its message without {link}.
     */
    private const E_RECEIPT_MESSAGE = 'Thanks for shopping at {shop} at {time} on {date}. Invoice: {order}, TK.{total}, Details: {link}';

    /** Why an e-receipt did not go when no SMS gateway is enabled: shown on the till and in the sale's history. */
    public const NO_GATEWAY = 'No SMS gateway is switched on.';

    /** The characters of one plain SMS; one more and it is sent, and paid for, as two. */
    private const ONE_SMS = 160;

    /**
     * $eReceipt is the cashier's choice in the till's payment box: this
     * sale's receipt goes by SMS, whether or not the shop sends a message
     * after every sale. It is still one message - the choice replaces the
     * automatic one, it is not added to it.
     */
    public function send(int $orderId, bool $eReceipt = false): void
    {
        $alert      = NotificationAlert::where('language', self::ALERT)->first();
        $switchedOn = $alert && $alert->sms == SwitchBox::ON && filled($alert->sms_message);
        if (!$eReceipt && !$switchedOn) {
            return;
        }

        $order = Order::find($orderId);
        $user  = $order ? User::find($order->user_id) : null;
        if (!self::canReach($user)) {
            return;
        }

        $template = $eReceipt ? $this->eReceiptWording($alert) : (string) $alert->sms_message;

        $sms = app(SmsManagerService::class)->gateway(app(SmsService::class)->gateway());
        if (!$sms->status()) {
            // The cashier was told an e-receipt would go, so the till has to
            // be able to say that it did not: the sale's history gets a link
            // that was never sent, with the reason.
            if ($eReceipt) {
                [$unsent] = PosReceipt::issue($order, $user->country_code . $user->phone);
                PosReceipt::destroy($unsent, null, self::NO_GATEWAY);
            }

            return;
        }

        $link     = null;
        $address  = '';
        if (str_contains($template, '{link}')) {
            [$link, $address] = PosReceipt::issue($order, $user->country_code . $user->phone);
        }

        try {
            $sms->send($user->country_code, $user->phone, $this->fill($template, $order, $user, $address));
        } catch (Throwable $exception) {
            // Nobody holds this address, so it must not stay open.
            if ($link) {
                PosReceipt::destroy($link);
            }

            throw $exception;
        }

        if (!$link) {
            return;
        }

        // The request went through - but the SMS company answers "yes" and
        // "no" the same way, and a "no" (an empty balance, a sender id
        // switched off) used to read as sent. Nobody received that address
        // either: it is destroyed, with the company's answer kept for the
        // history on the sale's page.
        $refusal = $sms->lastRefusal();

        if ($refusal !== null) {
            PosReceipt::destroy($link, null, $refusal);

            return;
        }

        $link->forceFill(['sent_at' => now()])->save();
    }

    /**
     * Somebody a till message can go to: a real customer with a name and a
     * phone. Never the Walking Customer - every anonymous sale is booked to
     * it, and the number it carries is a placeholder.
     *
     * Also what PosOrderRequest checks before a sale that asks for an
     * e-receipt is made, so the till is told while the customer is there.
     */
    public static function canReach(?User $user): bool
    {
        return $user !== null
            && $user->username !== self::WALKING_CUSTOMER
            && filled($user->name)
            && filled($user->phone);
    }

    /**
     * An e-receipt is the link, so its message must carry one: the shop's
     * own wording when that uses {link}, the receipt wording otherwise.
     */
    private function eReceiptWording(?NotificationAlert $alert): string
    {
        $own = (string) ($alert?->sms_message ?? '');

        return str_contains($own, '{link}') ? $own : self::E_RECEIPT_MESSAGE;
    }

    private function fill(string $template, Order $order, User $user, string $address): string
    {
        $message = $this->write($template, $order, $user, $address, true);

        // Past one SMS, every sale's message costs two. The branch is the
        // one part that can go without the message saying less than the
        // customer needs, so a branch name too long to fit is left out.
        if (mb_strlen($message) > self::ONE_SMS && str_contains($template, '{shop}')) {
            $message = $this->write($template, $order, $user, $address, false);
        }

        return $message;
    }

    private function write(string $template, Order $order, User $user, string $address, bool $withBranch): string
    {
        $placed = $order->order_datetime ?: $order->created_at;

        $message = strtr($template, [
            '{name}'  => $user->name,
            '{order}' => $order->order_serial_no,
            '{total}' => $this->amount($order->total),
            '{shop}'  => $this->shop($order, $withBranch),
            '{time}'  => $placed ? $placed->format('h:iA') : '',
            '{date}'  => $placed ? $placed->format('d-m-Y') : '',
            '{link}'  => $address,
        ]);

        // A placeholder with nothing to say must not leave a double space.
        return trim((string) preg_replace('/ {2,}/', ' ', $message));
    }

    /** "773" for a whole amount, "773.50" otherwise. */
    private function amount($total): string
    {
        return (string) preg_replace('/[.]0+$/', '', AppLibrary::flatAmountFormat($total));
    }

    /**
     * The shop and the branch, as one name: "Suglow RAMC". A branch whose own
     * name already carries the shop's ("Suglow RAMC") is not said twice, and
     * a sale with no branch - or a branch left out to keep the message in one
     * SMS - is just the shop.
     */
    private function shop(Order $order, bool $withBranch): string
    {
        $shop   = trim((string) (Settings::group('company')->get('company_name') ?: config('app.name')));
        $branch = $withBranch ? trim((string) ($order->outlet?->name ?? '')) : '';

        if ($branch !== '') {
            $shop = $shop === '' || stripos($branch, $shop) !== false ? $branch : $shop . ' ' . $branch;
        }

        // Typographic dashes and quotes in a name would turn the whole SMS
        // Unicode, like the currency symbol above.
        return strtr($shop, ['—' => '-', '–' => '-', '’' => "'", '‘' => "'", '“' => '"', '”' => '"']);
    }
}
