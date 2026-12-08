<?php

namespace App\Services;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\Source;
use App\Enums\Status;
use App\Enums\SwitchBox;
use App\Mail\OrderMail;
use App\Models\NotificationAlert;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductReview;
use App\Support\OrderMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * The one review nudge a delivered order ever gets.
 *
 * A candidate is a web/app order (never a till sale - nobody leaves a web
 * review for something bought in person) that has sat Delivered for 3 to 14
 * days, still has no `review_reminder_sent_at`, was not returned, and whose
 * customer is an active, non-deleted account (`user()` is withTrashed, so a
 * deleted customer would otherwise still match).
 *
 * `review_reminder_sent_at` is stamped before any channel is tried, not
 * after, so a gateway timeout or thrown exception can never leave an order
 * eligible for a second pass an hour later - the alternative is a customer
 * nudged twice because bulksmsbd was briefly down. The stamp is a claim
 * (claim(): set only while still empty), so of two overlapping runs holding
 * the same order only the one that set it sends. A fully-rated order is
 * stamped the same way and simply counted as skipped: it reached the window,
 * it just has nothing left to ask for.
 *
 * Nothing goes out before 10:00 or at/after 21:00 (the app's own clock) -
 * a transactional nudge arriving at 3am reads as spam, not as review of their
 * purchase. Outside that window the run does nothing at all, not even
 * stamping, so the order is still picked up once sending hours return. A dry
 * run ignores the hours: it lists and counts the candidates, and never sends
 * or stamps.
 *
 * Without the review_reminder_message alert row the run is paused: nothing
 * is stamped, so no order uses up its one reminder while there is no message
 * to send.
 */
class ReviewReminderService
{
    public const ALERT = 'review_reminder_message';

    public const DELAY_DAYS = 3;

    public const STALE_DAYS = 14;

    public const SEND_FROM_HOUR = 10;

    public const SEND_UNTIL_HOUR = 21;

    public function withinSendingHours(Carbon $now): bool
    {
        $hour = (int) $now->hour;

        return $hour >= self::SEND_FROM_HOUR && $hour < self::SEND_UNTIL_HOUR;
    }

    /**
     * Delivered, active, non-till orders in the 3-14 day window that have
     * not been reminded, were not returned, and belong to an active customer.
     */
    public function candidates(Carbon $now): Builder
    {
        $from = $now->copy()->subDays(self::STALE_DAYS);
        $to   = $now->copy()->subDays(self::DELAY_DAYS);

        return Order::query()
            ->where('status', OrderStatus::DELIVERED)
            ->where('active', Ask::YES)
            // source is nullable; only an explicit POS value - never a NULL
            // row - is excluded, per the till-sale rule above.
            ->where(function (Builder $query) {
                $query->whereNull('source')->orWhere('source', '!=', Source::POS);
            })
            ->where('order_type', '!=', OrderType::POS)
            ->whereNull('review_reminder_sent_at')
            ->whereBetween('delivered_at', [$from, $to])
            ->whereDoesntHave('returnAndRefund')
            ->whereHas('user', fn (Builder $query) => $query->where('status', Status::ACTIVE)->whereNull('deleted_at'));
    }

    /**
     * This order's line products that still exist (soft-deleted ones are
     * left out, as pending() and RateLinkResource leave them out) and have
     * no review yet from its customer.
     */
    public function unratedProductIds(Order $order): array
    {
        $lineProductIds = $order->orderProducts()->pluck('product_id')->unique()->values()->all();

        if (empty($lineProductIds)) {
            return [];
        }

        $productIds = Product::whereIn('id', $lineProductIds)->pluck('id')->all();

        $reviewedProductIds = ProductReview::where('user_id', $order->user_id)
            ->whereIn('product_id', $productIds)
            ->pluck('product_id')
            ->all();

        return array_values(array_diff($productIds, $reviewedProductIds));
    }

    /**
     * Stamps review_reminder_sent_at only if it is still empty. True for the
     * one caller whose update changed the row; false for anyone else holding
     * the same order (an overlapping run), who must not send.
     */
    public function claim(int $orderId, Carbon $now): bool
    {
        return Order::whereKey($orderId)->whereNull('review_reminder_sent_at')->update(['review_reminder_sent_at' => $now]) === 1;
    }

    /**
     * $onCandidate (dry runs only) is called with each candidate order and
     * its number of unrated products.
     *
     * @return array{sent: int, skipped: int, quiet: bool, paused: bool}
     */
    public function run(bool $dryRun = false, ?Carbon $now = null, ?callable $onCandidate = null): array
    {
        $now = $now ? $now->copy() : now();

        if (!$dryRun && !$this->withinSendingHours($now)) {
            return ['sent' => 0, 'skipped' => 0, 'quiet' => true, 'paused' => false];
        }

        $alert = NotificationAlert::where('language', self::ALERT)->first();

        if (!$alert) {
            Log::warning('Review reminders paused: the review_reminder_message notification alert row is missing.');

            return ['sent' => 0, 'skipped' => 0, 'quiet' => false, 'paused' => true];
        }

        $sent    = 0;
        $skipped = 0;

        $this->candidates($now)->with('user')->chunkById(100, function ($orders) use ($alert, $dryRun, $now, $onCandidate, &$sent, &$skipped) {
            foreach ($orders as $order) {
                $unratedProductIds = $this->unratedProductIds($order);

                if ($dryRun) {
                    if ($onCandidate) {
                        $onCandidate($order, count($unratedProductIds));
                    }

                    empty($unratedProductIds) ? $skipped++ : $sent++;
                    continue;
                }

                // Claimed before anything is sent: whatever happens below,
                // this order never qualifies for a second pass, and a run
                // that loses the claim leaves the order to the one that won.
                $claimed = $this->claim($order->id, $now);

                if (empty($unratedProductIds)) {
                    if ($claimed) {
                        $skipped++;
                    }
                    continue;
                }

                if (!$claimed) {
                    continue;
                }

                $this->notify($alert, $order);

                $sent++;
            }
        });

        return ['sent' => $sent, 'skipped' => $skipped, 'quiet' => false, 'paused' => false];
    }

    /**
     * Tries every switched-on channel the customer has an address for. Each
     * sits in its own try/catch: a dead SMS gateway must not stop the mail
     * (or the next order), and a bad push token must not stop the SMS.
     */
    private function notify(NotificationAlert $alert, Order $order): void
    {
        $user = $order->user;

        if (!$user) {
            return;
        }

        if ($alert->sms == SwitchBox::ON && !blank($alert->sms_message) && !blank($user->phone)) {
            try {
                $sms = app(SmsManagerService::class)->gateway(app(SmsService::class)->gateway());

                if ($sms->status()) {
                    $sms->send($user->country_code, $user->phone, OrderMessage::fill($alert->sms_message, $order, $user));
                }
            } catch (\Throwable $e) {
                Log::info($e->getMessage());
            }
        }

        if ($alert->mail == SwitchBox::ON && !blank($alert->mail_message) && !blank($user->email)) {
            try {
                Mail::to($user->email)->send(new OrderMail(
                    $user->name,
                    $order->order_serial_no,
                    OrderMessage::fill($alert->mail_message, $order, $user),
                    'How are you liking order #' . $order->order_serial_no . '?'
                ));
            } catch (\Throwable $e) {
                Log::info($e->getMessage());
            }
        }

        if ($alert->push_notification == SwitchBox::ON && !blank($alert->push_notification_message)
            && (!blank($user->web_token) || !blank($user->device_token))) {
            try {
                $tokens = array_values(array_filter([$user->web_token, $user->device_token], fn ($token) => !blank($token)));

                $push = (object) [
                    'title'       => 'Order Notification',
                    'description' => OrderMessage::fill($alert->push_notification_message, $order, $user),
                    'order_id'    => $order->id,
                ];

                (new FirebaseService())->sendNotification($push, $tokens, 'Order Notification');
            } catch (\Throwable $e) {
                Log::info($e->getMessage());
            }
        }
    }
}
