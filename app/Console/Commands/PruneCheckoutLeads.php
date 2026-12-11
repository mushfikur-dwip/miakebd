<?php

namespace App\Console\Commands;

use App\Models\CheckoutLead;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Deletes checkout_leads rows nobody has touched in 90 days. Runs daily
 * (routes/console.php / ScheduleFallback). See the design doc's
 * "Housekeeping" section. Never throws: a page view may drive this through
 * ScheduleFallback after the response has already been sent.
 */
class PruneCheckoutLeads extends Command
{
    protected $signature = 'checkout-leads:prune {--chunk=500 : Rows per delete batch}';

    protected $description = 'Delete checkout-lead rows not seen in the last 90 days';

    private const RETENTION_DAYS = 90;

    public function handle(): int
    {
        $chunk   = max(1, (int) $this->option('chunk'));
        $deleted = 0;

        try {
            $deleted = $this->prune($chunk);
        } catch (\Throwable $exception) {
            // Class only, never getMessage(): a DB exception's message can
            // carry a bound value (a phone number) straight into the log.
            Log::error('checkout-leads:prune failed (' . $exception::class . ')');
        }

        $this->info('Deleted ' . $deleted . ' checkout-lead rows older than ' . self::RETENTION_DAYS . ' days.');

        return self::SUCCESS;
    }

    /** Oldest first, by id, in bounded batches - a table that has never been pruned can hold years of rows. */
    private function prune(int $chunk): int
    {
        $cutoff  = now()->subDays(self::RETENTION_DAYS);
        $deleted = 0;

        do {
            $ids = CheckoutLead::query()
                ->where('last_seen_at', '<', $cutoff)
                ->orderBy('id')
                ->limit($chunk)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            CheckoutLead::query()->whereIn('id', $ids)->delete();
            $deleted += $ids->count();
        } while ($ids->count() === $chunk);

        return $deleted;
    }
}
