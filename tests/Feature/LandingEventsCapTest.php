<?php

namespace Tests\Feature;

use App\Support\LandingEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * How many landing rows the outbox will take.
 *
 * Every HTML page view with a browser-looking User-Agent stores a Meta
 * PageView (App\Support\LandingEvents), and the User-Agent is all that is
 * checked - so a scraper that lies about it turned each hit into a row and an
 * outbound Conversions API event: write load on the MySQL checkout needs, and
 * thousands of invented PageViews in the ad account the shop pays to
 * optimise. Past a generous ceiling of unsent rows the shop stops queueing
 * and keeps serving pages.
 *
 * The ceiling is NOT per IP on purpose: Bangladeshi mobile carriers put
 * thousands of real shoppers behind one address, and dropping their landing
 * hits would make the ad optimisation worse, not better.
 */
class LandingEventsCapTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = 'Mozilla/5.0 (Linux; Android 13; SM-A145F) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.meta_pixel.id'    => '1234567890123456',
            'services.meta_pixel.token' => 'meta-test-token',
        ]);
    }

    private function landOnTheHomePage(string $ip = '103.120.5.9'): void
    {
        $this->withHeaders(['User-Agent' => self::PHONE])
            ->withServerVariables(['REMOTE_ADDR' => $ip])
            ->get('/')
            ->assertOk();
    }

    private function fillOutbox(int $rows): void
    {
        foreach (array_chunk(range(1, $rows), 500) as $chunk) {
            DB::table('meta_events')->insert(array_map(fn ($n) => [
                'event_id'   => 'backlog-' . $n,
                'event_name' => 'PageView',
                'payload'    => '{}',
                'ready'      => true,
                'created_at' => now(),
            ], $chunk));
        }
    }

    public function test_a_full_outbox_stops_new_landing_rows_but_still_serves_the_page(): void
    {
        $backlog = LandingEvents::OUTBOX_LIMIT + 1;
        $this->fillOutbox($backlog);

        $this->landOnTheHomePage();

        $this->assertSame($backlog, DB::table('meta_events')->count(), 'nothing new may be queued');
    }

    public function test_many_shoppers_behind_one_address_are_all_still_counted(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->landOnTheHomePage();
        }

        $this->assertSame(20, DB::table('meta_events')->where('event_name', 'PageView')->count());
    }

    public function test_the_count_is_not_repeated_for_every_page_view(): void
    {
        $this->landOnTheHomePage();

        $this->assertNotNull(Cache::get(LandingEvents::OUTBOX_COUNT_KEY));
    }
}
