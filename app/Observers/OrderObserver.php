<?php

namespace App\Observers;

use App\Enums\AddressType;
use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\Status;
use App\Models\Order;
use App\Models\Stock;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WalletSetting;
use App\Services\CashLedgerService;
use App\Services\MetaConversionsService;
use App\Services\TikTokEventsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OrderObserver
{
    /**
     * Handle the Order "saving" event (fires before both insert and update).
     *
     * delivered_at marks the moment an order *becomes* Delivered - the clock
     * every review reminder and signed review link is measured from - so it
     * is set once and never moved. `isDirty('status')` is what keeps it to
     * that moment: without it, any later unrelated save (payment captured,
     * payment status corrected, ...) of an order already sitting at
     * Delivered with a still-null delivered_at - every order delivered
     * before this release - would stamp it today instead of leaving it null.
     * A status bounce off Delivered and back - there is no state machine
     * stopping that - still never restarts the reminder or extends the
     * link's window, because delivered_at is only ever set, never cleared.
     */
    public function saving(Order $order): void
    {
        if ((int) $order->status === OrderStatus::DELIVERED && $order->isDirty('status') && $order->delivered_at === null) {
            $order->delivered_at = now();
        }
    }

    /**
     * Handle the Order "created" event.
     */
    public function created(Order $order): void
    {
        $this->reportPurchase($order);
        $this->syncCashDrawer($order);
    }

    /**
     * Keeps the branch drawer on the Cash Calculation page in step with a till
     * sale: posted as the sale is made, and reversed - in the name of whoever
     * did it - when it is cancelled, rejected, marked unpaid or deleted.
     *
     * `created` runs inside posOrderStore's transaction, so a sale that rolls
     * back takes its drawer row with it. A failure in the ledger itself is
     * logged, never thrown: the cash page must not be able to stop a sale.
     */
    private function syncCashDrawer(Order $order, bool $deleted = false): void
    {
        if (!$this->isTillOrder($order)) {
            return;
        }

        try {
            app(CashLedgerService::class)->syncOrder($order, $deleted);
        } catch (\Throwable $e) {
            Log::error('Cash ledger could not follow order ' . $order->id . ': ' . $e->getMessage());
        }
    }

    /**
     * The Purchase event, sent from here rather than only from the browser.
     *
     * The browser's copy is lost whenever an ad blocker, iOS or a closed tab
     * gets in the way, and a missing Purchase is a sale the ad never gets
     * credit for. Both copies carry the same event_id - "order-{id}" - so Meta
     * and TikTok each keep one and discard the duplicate.
     *
     * Deferred until the order's transaction commits: the order row is
     * inserted first and its product lines and delivery address after it, so
     * at the moment of `created` there is nothing yet to report. Still inside
     * the customer's own request, so their IP, browser and ad click id are the
     * ones Meta matches on.
     *
     * An online payment is stored but held until the money arrives - see
     * updated(). Till orders are excluded: nobody clicked an ad to reach the
     * counter, and reporting them would flatter every campaign. Orders staff
     * type in from a chat or a call go their own way - reportManualPurchase().
     */
    private function reportPurchase(Order $order): void
    {
        if ($this->isTillOrder($order)) {
            return;
        }

        if ($order->isManual()) {
            $this->reportManualPurchase($order);

            return;
        }

        DB::afterCommit(function () use ($order) {
            try {
                $meta   = app(MetaConversionsService::class);
                $tiktok = app(TikTokEventsService::class);

                if (!$meta->enabled() && !$tiktok->enabled()) {
                    return;
                }

                $order   = $order->fresh(['orderProducts', 'user']);
                $address = optional($order->address()->where('address_type', AddressType::SHIPPING)->first());
                $data    = $meta->orderCustomData($order);
                $url     = url('/account/order-details/' . $order->id);
                $isSale  = $meta->orderIsSale($order);

                // Each is a no-op when its own token is missing.
                $meta->queue(
                    'Purchase',
                    'order-' . $order->id,
                    // The district, never the thana in `city` - see userData().
                    $meta->userData($order->user, request(), [
                        'state'    => $address->state,
                        'zip_code' => $address->zip_code,
                        'country'  => $address->country,
                    ]),
                    $data,
                    $url,
                    $isSale
                );
                $tiktok->queue('Purchase', 'order-' . $order->id, $tiktok->userData($order->user, request()), $tiktok->properties($data), $url, $isSale);
            } catch (\Throwable $e) {
                // An ad platform must never be able to break an order.
                Log::warning('Could not queue the Purchase event: ' . $e->getMessage());
            }
        });
    }

    /**
     * A sale staff typed in from Facebook, Messenger, WhatsApp, Instagram or
     * a call (Online Orders -> Add Order), reported to Meta as what it is:
     * action_source `chat`, `phone_call` or `other`, never `website`. The
     * shop's Messages ads end in exactly these sales, and Meta credited them
     * nothing while it never heard of them (owner's yes, 2026-11-21).
     *
     * Only the customer goes with it - hashed phone, name, email if their
     * account has one, district and customer id (customerData()). The
     * request is the staff member's own, so its IP address, browser and
     * _fbp/_fbc cookies are never read: they would credit, and retarget, the
     * shop's staff. No browser ever reports these, so "order-{id}" simply has
     * no twin to deduplicate against.
     *
     * Meta only. TikTok's Events API here takes web events, and a chat sale
     * is not one.
     */
    private function reportManualPurchase(Order $order): void
    {
        DB::afterCommit(function () use ($order) {
            try {
                $meta = app(MetaConversionsService::class);

                if (!$meta->enabled()) {
                    return;
                }

                $order   = $order->fresh(['orderProducts', 'user']);
                $address = optional($order->address()->where('address_type', AddressType::SHIPPING)->first());
                $who     = $meta->customerData($order->user, [
                    'state'    => $address->state,
                    'zip_code' => $address->zip_code,
                    'country'  => $address->country,
                ]);

                // Nothing Meta could match a person on: it would refuse the event.
                if (!isset($who['ph']) && !isset($who['em'])) {
                    return;
                }

                $meta->queue('Purchase', 'order-' . $order->id, $who, $meta->orderCustomData($order), null, $meta->orderIsSale($order), $meta->actionSourceFor($order));
            } catch (\Throwable $e) {
                Log::warning('Could not queue the Purchase event of a manual order: ' . $e->getMessage());
            }
        });
    }

    private function isTillOrder(Order $order): bool
    {
        return $order->isTillOrder();
    }

    /**
     * A cancelled or rejected order hands its units back to the branch, on
     * whichever screen it was cancelled; taking the cancellation back takes
     * them again. Only a placed order's lines come back - an online order
     * still waiting for its payment never held any stock.
     */
    private function syncStock(Order $order): void
    {
        $closed     = [OrderStatus::CANCELED, OrderStatus::REJECTED];
        $wasClosed  = in_array((int) $order->getOriginal('status'), $closed, true);
        $isClosed   = in_array((int) $order->status, $closed, true);
        $lines      = fn() => Stock::where('model_type', Order::class)->where('model_id', $order->id);

        if ($isClosed && !$wasClosed) {
            $lines()->where('status', Status::ACTIVE)->update(['status' => Status::INACTIVE]);
        } elseif ($wasClosed && !$isClosed && (int) $order->active === Ask::YES) {
            $lines()->where('status', Status::INACTIVE)->update(['status' => Status::ACTIVE]);
        }
    }

    /**
     * Handle the Order "updated" event.
     */
    public function updated(Order $order): void
    {
        if ($order->isDirty('status') && $order->status == OrderStatus::DELIVERED) {
            $this->handleCashback($order);
        }

        if ($order->isDirty('status')) {
            $this->syncStock($order);
        }

        if ($order->wasChanged(['status', 'payment_status', 'pos_payment_method', 'total', 'outlet_id'])) {
            $this->syncCashDrawer($order);
        }

        // COD is confirmed by activation and online payments by settlement.
        // The event retains the shopper's details captured at draft creation.
        if ($order->wasChanged(['active', 'payment_status', 'payment_method']) && !$this->isTillOrder($order)) {
            try {
                if ($order->wasChanged('payment_method')) {
                    $order->unsetRelation('paymentMethod');
                }
                if ($order->isConfirmedPurchase()) {
                    app(MetaConversionsService::class)->release('order-' . $order->id);
                    app(TikTokEventsService::class)->release('order-' . $order->id);
                }
            } catch (\Throwable $e) {
                Log::warning('Could not release the Purchase event: ' . $e->getMessage());
            }
        }
    }

    private function handleCashback(Order $order)
    {
        $walletSetting = WalletSetting::first();
        if (!$walletSetting || !$walletSetting->cashback_status) {
            return;
        }

        // Money that came out of the customer's own balance earns nothing: the
        // checkout excludes the wallet part already (total_amount_for_cashback
        // = total - wallet_discount), but the wallet gateway on the payment
        // page spends the balance without touching those figures. The narrow
        // case only - an order funded ENTIRELY from the wallet.
        $walletPaid = (float) Transaction::where('order_id', $order->id)
            ->where('type', 'payment')
            ->whereIn('payment_method', ['credit', 'wallet'])
            ->sum('amount');

        if ($walletPaid > 0 && $walletPaid >= (float) $order->total) {
            return;
        }

        // wallet_settings.cashback_type is either 'percentage' of the order's
        // cashback-eligible total or a 'fixed' amount per order, capped by
        // max_cashback_amount when a cap is set.
        if ($walletSetting->cashback_type === 'fixed') {
            $cashbackAmount = (float) $walletSetting->cashback_amount;
        } else {
            $cashbackAmount = ((float) $order->total_amount_for_cashback * (float) $walletSetting->cashback_amount) / 100;
        }

        if ($walletSetting->max_cashback_amount !== null
            && (float) $walletSetting->max_cashback_amount > 0
            && $cashbackAmount > (float) $walletSetting->max_cashback_amount) {
            $cashbackAmount = (float) $walletSetting->max_cashback_amount;
        }

        if ($cashbackAmount <= 0) {
            return;
        }

        // Everything below is one transaction. The balance write and the
        // ledger row have to land together or not at all - a credit with no
        // Transaction row is money that appeared from nowhere as far as the
        // customer's wallet history is concerned.
        DB::transaction(function () use ($order, $cashbackAmount) {
            // Nothing stops an order's status being set to delivered, moved
            // off, and set to delivered again - the observer fires on each
            // change, and there is no state machine in changeStatus. Without
            // this check every such round trip paid the cashback afresh.
            // Scoped to this order, so a customer's other orders are unaffected.
            $alreadyPaid = Transaction::where('order_id', $order->id)
                ->where('type', 'cashback')
                ->lockForUpdate()
                ->exists();

            if ($alreadyPaid) {
                return;
            }

            // Locked and re-read rather than trusting the instance fetched
            // above: a cashback landing at the same moment as a wallet
            // redemption would otherwise both compute from the same starting
            // balance and one of the two would vanish.
            $user = User::where('id', $order->user_id)->lockForUpdate()->first();
            if (!$user) {
                return;
            }

            $balanceBefore  = $user->balance;
            $user->balance += $cashbackAmount;
            $user->save();

            Transaction::create([
                'order_id'       => $order->id,
                'transaction_no' => 'TXN-' . time() . '-' . $order->id,
                'amount'         => $cashbackAmount,
                'payment_method' => 'wallet',
                'type'           => 'cashback',
                'sign'           => '+',
                'user_id'        => $user->id,
                'note'           => 'Cashback for order ' . $order->order_serial_no,
                'balance_before' => $balanceBefore,
                'balance_after'  => $user->balance,
            ]);
        });
    }

    /**
     * Handle the Order "deleted" event.
     */
    public function deleted(Order $order): void
    {
        $this->syncCashDrawer($order, true);
    }

    /**
     * Handle the Order "restored" event.
     */
    public function restored(Order $order): void
    {
        //
    }

    /**
     * Handle the Order "force deleted" event.
     */
    public function forceDeleted(Order $order): void
    {
        //
    }
}
