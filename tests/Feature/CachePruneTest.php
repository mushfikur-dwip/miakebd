<?php

namespace Tests\Feature;

use App\Support\CachePrune;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The cache store on the server is the MySQL `cache` table, and Laravel's
 * database store only drops an expired row when that exact key is asked for
 * again. An admin write bumps the public-API version, so the copies written
 * before it are never read again and stayed in the table for good. A nightly
 * pass clears what has expired.
 */
class CachePruneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'database']);
    }

    private function row(string $key, int $expiration): void
    {
        DB::table('cache')->insert(['key' => $key, 'value' => 'x', 'expiration' => $expiration]);
    }

    public function test_expired_rows_go_and_live_ones_stay(): void
    {
        $this->row('public-api:1:old', time() - 120);
        $this->row('public-api:2:fresh', time() + 300);

        $this->assertSame(1, CachePrune::expired());

        $this->assertSame(['public-api:2:fresh'], DB::table('cache')->pluck('key')->all());
    }

    /** More rows than one chunk: the pass must keep going, not stop at the first batch. */
    public function test_it_keeps_going_past_the_first_chunk(): void
    {
        for ($i = 0; $i < CachePrune::CHUNK + 50; $i++) {
            $this->row('public-api:1:old-' . $i, time() - 120);
        }
        $this->row('public-api:1:fresh', time() + 300);

        $this->assertSame(CachePrune::CHUNK + 50, CachePrune::expired());
        $this->assertSame(1, DB::table('cache')->count());
    }

    /** On a machine caching in files or memory there is no table to prune. */
    public function test_it_does_nothing_when_the_store_is_not_the_database(): void
    {
        config(['cache.default' => 'array']);
        $this->row('public-api:1:old', time() - 120);

        $this->assertSame(0, CachePrune::expired());
        $this->assertSame(1, DB::table('cache')->count());
    }

    public function test_the_prune_runs_daily_from_the_scheduler(): void
    {
        $prune = collect(app(Schedule::class)->events())
            ->first(fn ($event) => $event->description === 'cache-prune');

        $this->assertNotNull($prune, 'cache-prune is not scheduled');
        $this->assertSame('0 3 * * *', $prune->expression);
    }
}
