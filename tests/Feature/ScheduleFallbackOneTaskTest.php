<?php

namespace Tests\Feature;

use App\Support\ScheduleFallback;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * How much of the scheduler one page view may take on.
 *
 * While the cron heartbeat is stale - a cron outage, or the minutes after a
 * cache clear wipes the claims - a single request used to claim every overdue
 * task and run all of them back to back, each after set_time_limit(300): the
 * product feed, the sitemap, seo:generate over the whole catalogue, IndexNow
 * and the review-reminder SMS in one PHP worker. It now takes one task per
 * request, so the queue drains over several page views instead of parking a
 * worker shoppers need.
 */
class ScheduleFallbackOneTaskTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $names;

    protected function setUp(): void
    {
        parent::setUp();

        // No heartbeat and no claims: the fallback is in charge.
        Cache::flush();

        $this->names = array_keys(ScheduleFallback::tasks());

        // Everything but the last two tasks is already taken, so the one turn
        // this request gets is a cheap one and the test never kicks off the
        // feed, the sitemap or seo:generate.
        foreach (array_slice($this->names, 0, count($this->names) - 2) as $name) {
            Cache::put('schedule-fallback:' . $name, time(), 3600);
        }
    }

    public function test_one_request_takes_one_task_and_stops(): void
    {
        ScheduleFallback::runDue();

        $this->assertTrue(
            Cache::has('schedule-fallback:' . $this->names[count($this->names) - 2]),
            'the first free task should have been claimed'
        );
        $this->assertFalse(
            Cache::has('schedule-fallback:' . $this->names[count($this->names) - 1]),
            'the rest of the overdue tasks must wait for the next request'
        );
    }

    public function test_the_next_request_takes_the_next_task(): void
    {
        ScheduleFallback::runDue();
        ScheduleFallback::runDue();

        $this->assertTrue(Cache::has('schedule-fallback:' . $this->names[count($this->names) - 1]));
    }

    public function test_the_two_event_senders_keep_their_place_at_the_head(): void
    {
        // One task per request means the order is the priority order: the
        // per-minute ad events must not queue behind the daily SEO jobs.
        $this->assertSame(['meta-events', 'tiktok-events'], array_slice($this->names, 0, 2));
    }

    /**
     * The nightly prune of the MySQL cache table (routes/console.php) needs the
     * same safety net as the rest: on a server whose cron is down the table only
     * ever grew. It sits at the very end, behind everything a shopper notices.
     */
    public function test_the_nightly_cache_prune_is_the_last_task(): void
    {
        $tasks = ScheduleFallback::tasks();

        $this->assertArrayHasKey('cache-prune', $tasks, 'the cache prune is not in the fallback');
        // Behind every job a shopper notices. The abandoned-draft sweeper
        // (2026-11-12) was put behind even this one, so the prune is now the
        // last but one rather than the last.
        $names = array_keys($tasks);
        $this->assertSame(['cache-prune', 'orders-sweep-drafts'], array_slice($names, -2));
        $this->assertSame(86400, $tasks['cache-prune'][0], 'once a day, like the scheduled run');
    }

    public function test_a_page_view_prunes_the_expired_cache_rows(): void
    {
        // The server caches in MySQL; the test default is the array store.
        config(['cache.default' => 'database']);

        DB::table('cache')->insert(['key' => 'public-api:1:old', 'value' => 'x', 'expiration' => time() - 120]);

        // Everything ahead of the prune is claimed on this store too, so the
        // one turn this request gets is the prune itself.
        foreach (array_keys(ScheduleFallback::tasks()) as $name) {
            if ($name !== 'cache-prune') {
                Cache::put('schedule-fallback:' . $name, time(), 3600);
            }
        }

        ScheduleFallback::runDue();

        $this->assertSame(0, DB::table('cache')->where('key', 'public-api:1:old')->count());
    }
}
