<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\SearchMatch;
use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Models\SearchLog;
use App\Services\SearchLogService;
use App\Support\Search\ProductSearchResult;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class SearchLogTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private function product(string $name, array $attributes = []): Product
    {
        $n = ++$this->sequence;

        return Product::create($attributes + [
            'name' => $name, 'slug' => Str::slug($name) . '-' . $n, 'sku' => 'SKU' . $n,
            'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'buying_price' => 100, 'selling_price' => 150, 'variation_price' => 150,
        ]);
    }

    private function search(array $body): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/frontend/product/category-wise-products', $body + ['paginate' => 1, 'per_page' => 30])->assertOk();
    }

    public function test_a_results_page_search_is_recorded_with_how_it_was_matched(): void
    {
        $this->product('Dove Intense Repair Shampoo 340ml');

        $this->search(['name' => 'sampu']);
        $this->search(['name' => 'xqzw']);
        CachePublicResponse::flush();
        $this->search(['name' => 'Dove Intense Repair Shampoo']);

        $this->assertSame(
            ['dove intense repair shampoo' => 'exact', 'sampu' => 'loose', 'xqzw' => 'none'],
            SearchLog::query()->orderBy('normalized')->pluck('match', 'normalized')->all()
        );
        $this->assertSame(1, SearchLog::where('normalized', 'sampu')->value('results'));
    }

    public function test_the_results_page_payload_as_the_vue_app_sends_it_is_logged(): void
    {
        $this->product('Dove Shampoo');

        $this->postJson('/api/frontend/product/category-wise-products', [
            'name'       => 'sampu',
            'paginate'   => 1,
            'per_page'   => 30,
            'page'       => 1,
            'sort_by'    => null,
            'category'   => null,
            'brand'      => [],
            'variation'  => [],
            'min_price'  => null,
            'max_price'  => null,
            'brand_slug' => null,
            'type'       => null,
            'concern'    => null,
        ])->assertOk();

        $this->assertTrue(SearchLog::where('normalized', 'sampu')->exists());
    }

    public function test_repeats_increment_one_row(): void
    {
        $this->product('Dove Shampoo');
        $service = app(SearchLogService::class);
        $result  = new ProductSearchResult('Sampu ', 'sampu', [1], [1 => 0], SearchMatch::LOOSE);

        $service->record($result, 1);
        $service->record($result, 2);

        $row = SearchLog::sole();
        $this->assertSame(2, $row->searches);
        $this->assertSame(2, $row->results);
        $this->assertSame('Sampu', $row->term);
        $this->assertNotNull($row->last_searched_at);
    }

    public function test_only_unfiltered_first_pages_of_the_results_page_are_logged(): void
    {
        $this->product('Dove Shampoo');

        $this->search(['name' => 'sampu', 'page' => 2]);
        $this->search(['name' => 'sampu', 'brand' => json_encode([1])]);
        $this->search(['name' => 'sampu', 'min_price' => 0, 'max_price' => 500]);
        $this->getJson('/api/frontend/product?paginate=0&name=sampu&limit=8')->assertOk();

        $this->assertSame(0, SearchLog::count());
    }

    public function test_short_terms_are_skipped_and_long_terms_are_cut(): void
    {
        $service = app(SearchLogService::class);

        $service->record(new ProductSearchResult('a', 'a', [], [], SearchMatch::NONE), 0);
        $service->record(new ProductSearchResult(str_repeat('b', 150), str_repeat('b', 150), [], [], SearchMatch::NONE), 0);

        $this->assertSame(1, SearchLog::count());
        $this->assertSame(120, mb_strlen(SearchLog::sole()->term));
    }

    public function test_a_broken_log_table_never_fails_the_search(): void
    {
        $this->product('Dove Shampoo');
        Schema::drop('search_logs');

        $this->search(['name' => 'sampu'])->assertJsonCount(1, 'data.products');
    }

    public function test_prune_keeps_the_newest_two_thousand(): void
    {
        $rows = [];
        for ($i = 1; $i <= 2050; $i++) {
            $rows[] = ['term' => "t{$i}", 'normalized' => "t{$i}", 'searches' => 1, 'results' => 0, 'match' => 'none',
                'last_searched_at' => now()->subMinutes(3000 - $i), 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('search_logs')->insert($chunk);
        }

        $this->artisan('search-log:prune')->expectsOutputToContain('50')->assertSuccessful();

        $this->assertSame(2000, SearchLog::count());
        $this->assertFalse(SearchLog::where('normalized', 't1')->exists(), 'the oldest went');
        $this->assertTrue(SearchLog::where('normalized', 't2050')->exists());
    }

    public function test_prune_keeps_at_least_one_row(): void
    {
        $rows = [];
        for ($i = 1; $i <= 3; $i++) {
            $rows[] = ['term' => "t{$i}", 'normalized' => "t{$i}", 'searches' => 1, 'results' => 0, 'match' => 'none',
                'last_searched_at' => now()->subMinutes(10 - $i), 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('search_logs')->insert($rows);

        $this->artisan('search-log:prune', ['--keep' => 0])->assertSuccessful();

        $this->assertSame(1, SearchLog::count());
    }

    public function test_a_new_term_past_the_inline_cap_prunes(): void
    {
        $rows = [];
        for ($i = 1; $i <= 2201; $i++) {
            $rows[] = ['term' => "t{$i}", 'normalized' => "t{$i}", 'searches' => 1, 'results' => 0, 'match' => 'none',
                'last_searched_at' => now()->subMinutes(3000 - $i), 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('search_logs')->insert($chunk);
        }

        app(SearchLogService::class)->record(new ProductSearchResult('new one', 'new one', [], [], SearchMatch::NONE), 0);

        $this->assertSame(2000, SearchLog::count());
        $this->assertTrue(SearchLog::where('normalized', 'new one')->exists());
    }

    public function test_the_prune_is_scheduled_and_in_the_fallback(): void
    {
        $commands = collect(app(Schedule::class)->events())->map(fn ($event) => (string) $event->command);

        $this->assertTrue($commands->contains(fn ($c) => str_contains($c, 'search-log:prune')));
        $this->assertArrayHasKey('search-log-prune', \App\Support\ScheduleFallback::tasks());
    }
}
