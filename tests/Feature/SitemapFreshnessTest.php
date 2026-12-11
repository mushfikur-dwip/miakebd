<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\BlogPost;
use App\Models\Product;
use App\Support\ScheduleFallback;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\Concerns\ReadsSitemap;
use Tests\TestCase;

/**
 * How soon a change reaches the sitemap (SITEMAP-2026-11-19).
 *
 * It used to be rebuilt once a day at 02:00, so a product added at 09:00
 * waited 17 hours before Google was told about it. Now `--if-changed` runs
 * every fifteen minutes: a handful of COUNT/MAX queries, and the whole build
 * only when one of their answers moved. Nothing happens when an admin saves,
 * so a save is not one millisecond slower.
 */
class SitemapFreshnessTest extends TestCase
{
    use RefreshDatabase;
    use ReadsSitemap;

    private int $sequence = 0;
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://suglow.com']);
        Cache::flush();
    }

    private function product(string $slug): Product
    {
        $n = ++$this->sequence;

        return Product::create([
            'name'            => 'Product ' . $n,
            'slug'            => $slug,
            'sku'             => 'SKU' . $n,
            'status'          => Status::ACTIVE,
            'can_purchasable' => Ask::YES,
            'buying_price'    => 800,
            'selling_price'   => 1220,
            'variation_price' => 1220,
        ]);
    }

    /** A full build, then a marker in a section file that only a rebuild would remove. */
    private function builtAndMarked(): void
    {
        $this->dir = $this->generateSitemapInto();
        File::put($this->dir . '/sitemap-pages.xml', 'MARKER');
    }

    private function checkForChanges(): void
    {
        $this->generateSitemapInto(['--if-changed' => true], $this->dir);
    }

    private function wasRebuilt(): bool
    {
        return File::get($this->dir . '/sitemap-pages.xml') !== 'MARKER';
    }

    public function test_nothing_changed_means_nothing_is_rebuilt(): void
    {
        $this->product('cleanser');
        $this->builtAndMarked();

        $this->checkForChanges();

        $this->assertFalse($this->wasRebuilt());
    }

    public function test_a_new_product_is_listed_at_the_next_check(): void
    {
        $this->product('cleanser');
        $this->builtAndMarked();

        $this->travel(5)->minutes();
        $this->product('new-serum');
        $this->checkForChanges();

        $this->assertTrue($this->wasRebuilt());
        $this->assertArrayHasKey('https://suglow.com/product/new-serum', $this->sitemapEntries($this->dir));
    }

    public function test_a_product_switched_off_is_dropped_at_the_next_check(): void
    {
        $this->product('cleanser');
        $gone = $this->product('discontinued');
        $this->builtAndMarked();

        $this->travel(5)->minutes();
        $gone->delete();
        $this->checkForChanges();

        $this->assertTrue($this->wasRebuilt());
        $this->assertArrayNotHasKey('https://suglow.com/product/discontinued', $this->sitemapEntries($this->dir));
    }

    /** Scheduled posts go live by the clock alone: no row changes when they do. */
    public function test_a_scheduled_post_is_listed_once_its_time_comes(): void
    {
        BlogPost::create([
            'title' => 'Evening routine', 'slug' => 'evening-routine', 'content' => '<p>Cleanse.</p>',
            'published_at' => now()->addMinutes(10), 'status' => Status::ACTIVE,
        ]);
        $this->builtAndMarked();

        $this->travel(20)->minutes();
        $this->checkForChanges();

        $this->assertTrue($this->wasRebuilt());
        $this->assertArrayHasKey('https://suglow.com/blog/evening-routine', $this->sitemapEntries($this->dir));
    }

    /** Offers starting and ending, and the nightly SEO jobs, change pages without touching a row's date. */
    public function test_the_first_check_of_a_new_day_always_rebuilds(): void
    {
        $this->product('cleanser');
        $this->builtAndMarked();

        $this->travel(1)->days();
        $this->checkForChanges();

        $this->assertTrue($this->wasRebuilt());
    }

    public function test_a_missing_sitemap_is_built_even_when_nothing_changed(): void
    {
        $this->product('cleanser');
        $this->builtAndMarked();
        File::delete($this->dir . '/sitemap.xml');

        $this->checkForChanges();

        $this->assertFileExists($this->dir . '/sitemap.xml');
        $this->assertTrue($this->wasRebuilt());
    }

    public function test_the_scheduler_checks_every_fifteen_minutes_and_rebuilds_after_the_nightly_seo_run(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'sitemap:generate'))
            ->mapWithKeys(fn ($event) => [trim(substr((string) $event->command, strpos((string) $event->command, 'sitemap:generate'))) => $event->expression]);

        $this->assertSame('*/15 * * * *', $events['sitemap:generate --if-changed'] ?? null);
        // seo:generate (02:20) changes which product-type pages exist without
        // touching products.updated_at, so a full rebuild follows it.
        $this->assertSame('40 2 * * *', $events['sitemap:generate'] ?? null);
    }

    /** With the cron down, page views drive the same check (App\Support\ScheduleFallback). */
    public function test_the_storefront_fallback_checks_every_fifteen_minutes(): void
    {
        $this->assertSame(900, ScheduleFallback::tasks()['sitemap'][0]);
    }
}
