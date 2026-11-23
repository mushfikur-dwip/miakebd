<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Events\SendOnlineOrderTelegram;
use App\Events\SendOrderGotMail;
use App\Events\SendOrderGotPush;
use App\Events\SendOrderGotSms;
use App\Events\SendOrderMail;
use App\Events\SendOrderPush;
use App\Events\SendOrderSms;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class PlacedOrderNotifications
{
    private const TABLE = 'placed_order_notifications';
    private const MAX_ATTEMPTS = 5;
    private const CHANNELS = [
        'customer-mail' => SendOrderMail::class,
        'customer-sms' => SendOrderSms::class,
        'customer-push' => SendOrderPush::class,
        'shop-mail' => SendOrderGotMail::class,
        'shop-sms' => SendOrderGotSms::class,
        'shop-push' => SendOrderGotPush::class,
        'shop-telegram' => SendOnlineOrderTelegram::class,
    ];

    /** Record delivery obligations in the transaction that places the order. */
    public static function schedule(Order $order): void
    {
        $id = $order->id;
        $rows = [];
        foreach (array_keys(self::CHANNELS) as $channel) {
            $rows[] = ['order_id' => $id, 'channel' => $channel, 'available_at' => now()];
        }
        DB::table(self::TABLE)->insertOrIgnore($rows);
        DB::afterCommit(fn () => defer(fn () => self::deliver($id))->always());
    }

    /** The scheduler also drains committed work left by an interrupted request. */
    public static function deliver(?int $orderId = null): void
    {
        $ready = DB::table(self::TABLE)->whereNull('dispatched_at')->where('available_at', '<=', now())
            ->where('attempts', '<', self::MAX_ATTEMPTS);
        if ($orderId !== null) {
            $ready->where('order_id', $orderId);
        }

        foreach ((clone $ready)->orderBy('id')->limit(70)->get() as $entry) {
            // Claim one channel at a time. A dead worker's claim expires, and
            // an earlier worker cannot finish a newer worker's attempt.
            $previous = (clone $ready)->where('id', $entry->id)->where('attempts', $entry->attempts);
            $attempt = (int) $entry->attempts + 1;
            if (!$previous->update(['attempts' => $attempt, 'available_at' => now()->addMinutes(10)])) {
                continue;
            }
            $claim = DB::table(self::TABLE)->where('id', $entry->id)->where('attempts', $attempt)->whereNull('dispatched_at');
            try {
                $info = ['order_id' => (int) $entry->order_id];
                if (str_starts_with($entry->channel, 'customer-')) {
                    $info['status'] = OrderStatus::PENDING;
                }
                $event = self::CHANNELS[$entry->channel];
                $event::dispatch($info);
                $claim->update(['dispatched_at' => now()]);
            } catch (Throwable $exception) {
                $claim->update(['available_at' => now()->addMinutes(2 ** ($attempt - 1))]);
                Log::error('Placed order notification failed', [
                    'order_id' => $entry->order_id, 'channel' => $entry->channel, 'attempt' => $attempt,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }
}
