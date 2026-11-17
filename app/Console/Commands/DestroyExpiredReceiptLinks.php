<?php

namespace App\Console\Commands;

use App\Support\PosReceipt;
use Illuminate\Console\Command;

/**
 * Destroys the receipt links of till sales that are past their three days.
 *
 * A link already stops opening on the minute it runs out - that is checked
 * when it is used (App\Support\PosReceipt::open). This erases what is left
 * of it, the stored fingerprint, for links nobody tried again. The rows stay:
 * they are the history the sale's page in the admin shows.
 *
 * Runs hourly from the scheduler, and from ScheduleFallback when the cron is
 * not running. One UPDATE on an indexed column, so it costs nothing either way.
 */
class DestroyExpiredReceiptLinks extends Command
{
    protected $signature = 'receipts:destroy-expired';

    protected $description = 'Destroy the receipt links of till sales that are past their three days';

    public function handle(): int
    {
        $this->info('Destroyed ' . PosReceipt::destroyExpired() . ' expired receipt link(s).');

        return self::SUCCESS;
    }
}
