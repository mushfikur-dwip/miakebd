<?php

namespace App\Console\Commands;

use App\Enums\Ask;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Source;
use App\Enums\Status;
use App\Models\Order;
use App\Models\OrderAddress;
use App\Models\OrderCoupon;
use App\Models\OrderOutletAddress;
use App\Models\Stock;
use App\Models\StockTax;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Deletes website DRAFT orders nobody ever finished.
 *
 * Checkout writes the order row first and only activates it when the payment
 * comes back, so every abandoned checkout leaves an INACTIVE row behind with
 * its stock lines and its address. That used to be cleaned up on the
 * customer's NEXT checkout (FrontendOrderService::myOrderStore() deletes their
 * own untouched drafts), which means a shopper who never comes back leaves
 * theirs for ever - and the "sold beyond stock" and stock reports have to walk
 * past them. Nothing swept them shop-wide.
 *
 * What it will delete, and nothing else:
 *   - active = NO and payment_status = UNPAID (a placed or paid order is never
 *     a draft - a cash-on-delivery order is active and unpaid until delivery),
 *   - no transaction row of any type and wallet_discount = 0, so no money of
 *     any kind was ever moved on it (the two overlap on purpose: a wallet-paid
 *     draft carries both),
 *   - no capture row either, the same guard the checkout uses: a payment that
 *     is still in flight must keep the order the gateway's callback lands on,
 *   - not a till sale and not a staff-typed (Source::MANUAL) order - those are
 *     corrected, never deleted,
 *   - created more than --days ago (3 by default).
 *
 * It never throws: it runs from the scheduler and from ScheduleFallback after
 * a page has already been served, where nothing here is worth an error page.
 */
class SweepAbandonedDrafts extends Command
{
    protected $signature = 'orders:sweep-drafts {--days=3 : How old an abandoned draft must be} {--chunk=100 : Orders per batch}';

    protected $description = 'Delete abandoned website draft orders (inactive, unpaid, no money moved) older than --days';

    /**
     * How many drafts one run may take, oldest first.
     *
     * The daily schedule is not the only caller: ScheduleFallback runs this
     * from a shopper's own web request when the cron is dead, after their page
     * has been served but inside their PHP worker. A shop that has never been
     * swept has a backlog of thousands, and walking all of it there would hold
     * that worker for minutes. Tomorrow's run takes the next batch.
     */
    public const MAX_PER_RUN = 500;

    public function handle(): int
    {
        $days    = max(1, (int) $this->option('days'));
        $chunk   = max(1, (int) $this->option('chunk'));
        $deleted = 0;
        $seen    = 0;

        try {
            $this->drafts($days)->chunkById($chunk, function ($orders) use (&$deleted, &$seen) {
                foreach ($orders as $order) {
                    $deleted += $this->sweep($order) ? 1 : 0;
                    $seen++;

                    // Counted on the drafts looked at, not the ones deleted,
                    // so a row that cannot be deleted still ends the run.
                    if ($seen >= self::MAX_PER_RUN) {
                        return false;
                    }
                }
            });
        } catch (\Throwable $exception) {
            Log::error('orders:sweep-drafts failed: ' . $exception->getMessage());
        }

        $this->info('Deleted ' . $deleted . ' abandoned draft orders.');

        if ($seen >= self::MAX_PER_RUN) {
            $this->info('Stopped at the ' . self::MAX_PER_RUN . ' draft cap of one run; the next run takes the next batch.');
        }

        return self::SUCCESS;
    }

    /** @return \Illuminate\Database\Eloquent\Builder<Order> */
    private function drafts(int $days)
    {
        return Order::query()
            ->where('active', Ask::NO)
            ->where('payment_status', PaymentStatus::UNPAID)
            // A draft with no created_at at all is left alone: its age cannot
            // be told, and the row may have been written this minute.
            ->whereNotNull('created_at')
            ->where('created_at', '<=', now()->subDays($days))
            // No money moved: no transaction of any type, and no wallet money
            // declared on the row.
            ->whereNotExists(fn($query) => $query->selectRaw('1')->from('transactions')
                ->whereColumn('transactions.order_id', 'orders.id'))
            ->where(fn($query) => $query->whereNull('wallet_discount')->orWhere('wallet_discount', '<=', 0))
            // A payment still running keeps its order, as at checkout.
            ->whereNotExists(fn($query) => $query->selectRaw('1')->from('capture_payment_notifications')
                ->whereColumn('capture_payment_notifications.order_id', 'orders.id'))
            // Till sales and staff-typed orders are corrected, never deleted.
            ->where('order_type', '!=', OrderType::POS)
            ->where(fn($query) => $query->whereNull('source')
                ->orWhereNotIn('source', array_merge([Source::POS], Source::MANUAL)))
            ->orderBy('id');
    }

    /**
     * One draft, with the rows the checkout's own draft deletion takes with it
     * (FrontendOrderService::myOrderStore(), which is inline there and not
     * callable from outside, so the statements are repeated here). A draft
     * that fails is logged and skipped; the rest of the sweep carries on.
     */
    private function sweep(Order $order): bool
    {
        try {
            DB::transaction(function () use ($order) {
                $lines    = Stock::where(['model_id' => $order->id, 'model_type' => Order::class, 'status' => Status::INACTIVE]);
                $lineIds  = $lines->pluck('id');
                if (!blank($lineIds)) {
                    StockTax::whereIn('stock_id', $lineIds)->delete();
                }
                $lines->delete();
                OrderAddress::where('order_id', $order->id)->delete();
                OrderOutletAddress::where('order_id', $order->id)->delete();
                OrderCoupon::where('order_id', $order->id)->delete();
                $order->delete();
            });

            return true;
        } catch (\Throwable $exception) {
            Log::error('orders:sweep-drafts could not delete order ' . $order->id . ': ' . $exception->getMessage());

            return false;
        }
    }
}
