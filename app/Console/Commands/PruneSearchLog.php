<?php

namespace App\Console\Commands;

use App\Services\SearchLogService;
use Illuminate\Console\Command;

/**
 * Daily (routes/console.php), and in ScheduleFallback when the cron is down:
 * keeps search_logs bounded. SearchLogService::record() already prunes
 * inline once the table drifts well past the cap, so this is normally a
 * light no-op - it exists for the server that never does a burst of new
 * terms big enough to trip that inline check.
 */
class PruneSearchLog extends Command
{
    protected $signature = 'search-log:prune {--keep=2000 : Rows to keep, newest first}';

    protected $description = 'Delete search log rows beyond the newest --keep';

    public function handle(SearchLogService $service): int
    {
        $keep    = max(1, (int) $this->option('keep'));
        $deleted = $service->prune($keep);

        $this->info("Deleted {$deleted} search log rows.");

        return self::SUCCESS;
    }
}
