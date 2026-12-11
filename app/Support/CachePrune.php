<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Clears expired rows out of the database cache store.
 *
 * The server caches in MySQL (CACHE_STORE=database), and Laravel's database
 * store only drops an expired row when that exact key is read again. The
 * public catalogue copies are keyed by a version that every admin write bumps
 * (CachePublicResponse::flush), so the copies written before a bump are never
 * asked for again: nothing deleted them and the `cache` table only grew.
 *
 * Run nightly from routes/console.php, in small batches: one unbounded DELETE
 * on a large table can hold it long enough to stall the shop.
 */
class CachePrune
{
    /** Rows per DELETE. */
    public const CHUNK = 500;

    /** A ceiling on one night's work, so a huge table cannot run for ever. */
    public const MAX_BATCHES = 400;

    /** @return int how many rows were deleted */
    public static function expired(): int
    {
        // Nothing to prune when the copies live in files or in memory.
        if (config('cache.default') !== 'database') {
            return 0;
        }

        $store   = (array) config('cache.stores.database', []);
        $table   = $store['table'] ?? 'cache';
        $cutoff  = time();
        $deleted = 0;

        try {
            $connection = DB::connection($store['connection'] ?? null);

            for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
                $keys = $connection->table($table)
                    ->where('expiration', '<', $cutoff)
                    ->limit(self::CHUNK)
                    ->pluck('key')
                    ->all();

                if ($keys === []) {
                    break;
                }

                $deleted += $connection->table($table)->whereIn('key', $keys)->delete();
            }
        } catch (\Throwable $e) {
            // A missing table or a locked one is not worth an error page or a
            // failed cron: the copies still expire on their own.
            Log::error('Cache prune failed: ' . $e->getMessage());
        }

        return $deleted;
    }
}
