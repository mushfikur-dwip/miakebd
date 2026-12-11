<?php

namespace App\Support;

use App\Enums\OrderStatus;
use Illuminate\Support\Facades\DB;

class AdPurchaseHold
{
    /** The conversion clock for a held purchase only starts when the order settles. */
    public static function pruneExpired(string $table, int $days): void
    {
        DB::table($table)->whereNull('sent_at')->where('created_at', '<', now()->subDays($days))
            ->where(function ($expired) {
                $expired->where('ready', true)->orWhere('event_name', '!=', 'Purchase')
                    ->orWhereNotExists(fn ($orders) => $orders->selectRaw('1')->from('orders')
                        // event_id belongs to the enclosing ad-event row ("order-{id}").
                        ->whereRaw('orders.id = SUBSTR(event_id, 7)')
                        ->whereNotIn('orders.status', [OrderStatus::CANCELED, OrderStatus::REJECTED]));
            })->delete();
    }
}
