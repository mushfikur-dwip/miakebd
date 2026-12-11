<?php

namespace App\Support;

use App\Services\MetaConversionsService;
use App\Services\TikTokEventsService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Keeps the scheduled jobs running on a server whose cron job does not.
 *
 * Three things only ever ran from `schedule:run`: sending the Meta Conversions
 * API outbox (every minute), the product feed for catalogue ads (hourly) and
 * the sitemap (daily). On 2026-09-25 the product feed was 21 hours old and the
 * sitemap had not been rebuilt for seven weeks - the cron was not running - so
 * every server-side ad event sat in `meta_events` until it was pruned unsent,
 * and Meta only ever saw what browsers without an ad blocker reported.
 *
 * So storefront traffic drives the same jobs as a fallback: after a response
 * has been sent (RunOverdueTasks::terminate), a job whose interval has passed
 * runs in that PHP process. The visitor never waits for it. Each job is claimed
 * with an atomic cache add, so a burst of requests starts it once.
 *
 * It stands down on its own when cron works: `schedule:run` writes a heartbeat
 * every minute (routes/console.php), and while that is fresh the fallback does
 * nothing, so the two never run the same job side by side.
 */
class ScheduleFallback
{
    /** Written by the scheduler each minute; see routes/console.php. */
    public const HEARTBEAT_KEY = 'schedule:heartbeat';

    /** How stale the heartbeat may get before the fallback takes over. */
    public const HEARTBEAT_GRACE = 180;

    /** Shared with `meta:send-events`, so the two never post the same rows. */
    public const META_LOCK = 'meta:sending';

    /** Shared with `tiktok:send-events`. */
    public const TIKTOK_LOCK = 'tiktok:sending';

    public static function heartbeat(): void
    {
        Cache::put(self::HEARTBEAT_KEY, time(), self::HEARTBEAT_GRACE * 4);
    }

    public static function cronIsAlive(): bool
    {
        $beat = (int) Cache::get(self::HEARTBEAT_KEY, 0);

        return $beat > 0 && (time() - $beat) < self::HEARTBEAT_GRACE;
    }

    /**
     * Name => [interval in seconds, what to run].
     *
     * @return array<string, array{0: int, 1: callable}>
     */
    public static function tasks(): array
    {
        return [
            'meta-events' => [60, fn () => self::sendMetaEvents()],
            'tiktok-events' => [60, fn () => self::sendTikTokEvents()],
            'placed-order-notifications' => [60, fn () => \App\Services\PlacedOrderNotifications::deliver()],
            // The text to a shopper who left checkout unfinished five minutes
            // ago. Up here with the per-minute jobs: it is worth nothing late.
            'checkout-lead-sms' => [60, fn () => Artisan::call('checkout-leads:sms')],
            // Steadfast parcel statuses for the Online Orders list (and the
            // order turning Delivered when Steadfast delivered it).
            'steadfast-status' => [600, fn () => Artisan::call('steadfast:sync-status', ['--limit' => 40])],
            'product-feed' => [3600, fn () => Artisan::call('feeds:products')],
            // The same quarter-hourly check the cron runs: a few aggregate
            // queries, and the build only when something listed changed or a
            // new day began (GenerateSitemap --if-changed).
            'sitemap' => [900, fn () => Artisan::call('sitemap:generate', ['--if-changed' => true])],
            'llms' => [86400, fn () => Artisan::call('seo:llms')],
            'seo-generate' => [86400, fn () => Artisan::call('seo:generate')],
            'indexnow' => [3600, fn () => Artisan::call('indexnow:submit')],
            'search-log-prune' => [86400, fn () => Artisan::call('search-log:prune')],
            'review-reminders' => [3600, fn () => Artisan::call('reviews:remind')],
            // Till receipt links past their three days. They already refuse
            // to open; this erases them. One indexed UPDATE.
            'receipt-links' => [3600, fn () => PosReceipt::destroyExpired()],
            // "Incomplete order" Telegram alert for a checkout saved mid-way.
            'checkout-lead-alerts' => [300, fn () => Artisan::call('checkout-leads:notify')],
            // Clears out checkout_leads rows not seen in 90 days.
            'checkout-lead-prune' => [86400, fn () => Artisan::call('checkout-leads:prune')],
            // The AI adviser's chats older than 60 days (never what she was taught).
            'adviser-prune' => [86400, fn () => Artisan::call('adviser:prune')],
            // Last on purpose: the MySQL cache table growing for ever matters,
            // but never before an ad event, the feed or a review reminder.
            'cache-prune' => [86400, fn () => CachePrune::expired()],
            // After the cache prune, so this is the very last thing a page
            // view ever pays for: nothing breaks while an abandoned draft sits
            // in the orders table for one more day.
            'orders-sweep-drafts' => [86400, fn () => Artisan::call('orders:sweep-drafts')],
        ];
    }

    /**
     * Runs whichever jobs are due. Never throws: this happens after a page has
     * already been served, and nothing here is worth an error page.
     */
    public static function runDue(): void
    {
        try {
            if (self::cronIsAlive()) {
                return;
            }

            foreach (self::tasks() as $name => [$interval, $task]) {
                // add() is atomic, so of a hundred simultaneous requests only
                // one claims the slot; the rest move straight on.
                if (!Cache::add('schedule-fallback:' . $name, time(), $interval)) {
                    continue;
                }

                try {
                    // The feed and the sitemap walk the whole catalogue.
                    @set_time_limit(300);
                    $task();
                } catch (\Throwable $e) {
                    Log::warning("Scheduled task fallback '{$name}' failed: " . $e->getMessage());
                }

                // One job per request. Claiming all nine at once held a single
                // PHP worker for minutes - the feed, the sitemap, seo:generate
                // over the whole catalogue and the review SMS back to back -
                // on a plan with sixty of them. The rest get the next page
                // view, which is why the per-minute event senders are first in
                // tasks(): they must not queue behind the daily SEO jobs.
                // Outside the try: a task that failed still used up its turn.
                break;
            }
        } catch (\Throwable $e) {
            Log::warning('Scheduled task fallback skipped: ' . $e->getMessage());
        }
    }

    /**
     * One batch to Meta, under the same lock the artisan command takes. Two
     * senders reading the same pending rows would post them twice.
     *
     * @return int events Meta accepted
     */
    public static function sendMetaEvents(): int
    {
        $lock = Cache::lock(self::META_LOCK, 120);

        if (!$lock->get()) {
            return 0;
        }

        try {
            $meta = app(MetaConversionsService::class);
            $sent = $meta->sendPending();
            $meta->prune();

            return $sent;
        } finally {
            $lock->release();
        }
    }

    /** The same for TikTok's Events API, under its own lock. */
    public static function sendTikTokEvents(): int
    {
        $lock = Cache::lock(self::TIKTOK_LOCK, 120);

        if (!$lock->get()) {
            return 0;
        }

        try {
            $tiktok = app(TikTokEventsService::class);
            $sent = $tiktok->sendPending();
            $tiktok->prune();

            return $sent;
        } finally {
            $lock->release();
        }
    }
}
