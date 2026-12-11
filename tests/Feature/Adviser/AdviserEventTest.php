<?php

namespace Tests\Feature\Adviser;

use App\Support\Adviser\AdviserEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The adviser's daily counters (2026-12-05): how often the panel was opened,
 * a quiz finished, a card opened, a product added. One row per day and
 * event, a number in it, nothing about who. The storefront fires these as it
 * goes, so the endpoint answers 204 whatever happens - a counter must never
 * be the reason a shopper sees an error.
 */
class AdviserEventTest extends TestCase
{
    use RefreshDatabase;

    private function send(array $body): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/frontend/adviser/event', $body);
    }

    public function test_a_known_event_is_counted_in_one_row_per_day(): void
    {
        $this->send(['event' => 'panel_opened'])->assertNoContent();
        $this->send(['event' => 'panel_opened'])->assertNoContent();
        $this->send(['event' => 'panel_opened'])->assertNoContent();
        $this->send(['event' => 'add_to_cart'])->assertNoContent();

        $rows = DB::table('adviser_daily_counts')->orderBy('event')->get();

        $this->assertCount(2, $rows);
        $this->assertSame(['add_to_cart' => 1, 'panel_opened' => 3], $rows->pluck('count', 'event')->map(fn ($n) => (int) $n)->all());
        $this->assertSame(now()->toDateString(), substr((string) $rows[0]->day, 0, 10));
    }

    public function test_tomorrow_starts_a_new_row(): void
    {
        $this->send(['event' => 'quiz_finished'])->assertNoContent();

        $this->travel(1)->days();
        $this->send(['event' => 'quiz_finished'])->assertNoContent();

        $this->assertSame(2, DB::table('adviser_daily_counts')->where('event', 'quiz_finished')->count());
    }

    public function test_an_unknown_event_is_a_quiet_204_and_counts_nothing(): void
    {
        $this->send(['event' => 'drop table'])->assertNoContent();
        $this->send(['event' => ['panel_opened']])->assertNoContent();
        $this->send([])->assertNoContent();

        $this->assertSame(0, DB::table('adviser_daily_counts')->count());
    }

    public function test_a_missing_table_is_still_a_204(): void
    {
        // A release is unzipped before its migrations run: for those minutes
        // the storefront already sends events and the table is not there.
        Schema::drop('adviser_daily_counts');

        $this->send(['event' => 'panel_opened'])->assertNoContent();
        $this->assertSame(0, AdviserEvents::figures()['today']['panel_opened']);
    }

    public function test_only_the_event_name_is_kept(): void
    {
        $this->send(['event' => 'card_opened', 'url' => '/rate/55/secret-token', 'phone' => '01711111111', 'message' => 'hello'])
            ->assertNoContent();

        // Nothing but a name and a number can be stored: there is no column
        // for anything else.
        $this->assertEqualsCanonicalizing(['id', 'day', 'event', 'count'], Schema::getColumnListing('adviser_daily_counts'));
        $this->assertSame(1, (int) DB::table('adviser_daily_counts')->where('event', 'card_opened')->value('count'));
    }

    public function test_a_stale_token_never_gets_a_401(): void
    {
        $this->withHeaders(['Authorization' => 'Bearer 999|no-such-token'])
            ->postJson('/api/frontend/adviser/event', ['event' => 'hand_off'])
            ->assertNoContent();
    }

    public function test_figures_cover_today_the_last_7_and_the_last_30_days(): void
    {
        foreach ([0 => 2, 5 => 3, 20 => 4, 40 => 9] as $daysAgo => $count) {
            DB::table('adviser_daily_counts')->insert([
                'day' => now()->subDays($daysAgo)->toDateString(), 'event' => 'quiz_finished', 'count' => $count,
            ]);
        }
        DB::table('adviser_daily_counts')->insert(['day' => now()->toDateString(), 'event' => 'buy_now', 'count' => 1]);

        $figures = AdviserEvents::figures();

        $this->assertSame(['today', 'last_7', 'last_30'], array_keys($figures));
        $this->assertSame(2, $figures['today']['quiz_finished']);
        $this->assertSame(5, $figures['last_7']['quiz_finished']);
        $this->assertSame(9, $figures['last_30']['quiz_finished']);
        $this->assertSame(1, $figures['last_30']['buy_now']);

        // Every counter is there, at zero when nothing happened.
        foreach ($figures as $range) {
            $this->assertSame(AdviserEvents::NAMES, array_keys($range));
        }
        $this->assertSame(0, $figures['today']['hand_off']);
    }

    public function test_the_counters_are_the_ones_the_design_names(): void
    {
        // Eight from stage 1, and the frequent questions of 2026-12-06.
        $this->assertSame(
            ['panel_opened', 'quiz_started', 'quiz_finished', 'search_typed', 'card_opened', 'add_to_cart', 'buy_now', 'hand_off', 'faq_answered'],
            AdviserEvents::NAMES
        );
    }
}
