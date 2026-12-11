<?php

namespace App\Console\Commands;

use App\Models\CheckoutLead;
use App\Services\CheckoutLeadReminder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Every minute (routes/console.php), and in ScheduleFallback when the cron
 * is down: the thin wrapper around CheckoutLeadReminder::run() - who is
 * texted, the limits and the wording all live there, not here.
 *
 * Cron and ScheduleFallback can both try to run this at once; the cache
 * lock means only one normally does. The lock can still be outlasted by a
 * slow SMS company, so the atomic claim in CheckoutLeadReminder is what
 * actually stops a shopper being texted twice, not the lock alone.
 */
class SendCheckoutLeadSms extends Command
{
    protected $signature = 'checkout-leads:sms {--dry-run : List who would be texted now, without sending or stamping}';

    protected $description = 'Text shoppers who left checkout unfinished 5 to 30 minutes ago, once each, with a link back to their basket';

    private const LOCK_KEY = 'checkout-leads:sms';

    public function handle(CheckoutLeadReminder $reminder): int
    {
        if ($this->option('dry-run')) {
            $result = $reminder->run(true, function (CheckoutLead $lead) {
                $this->line('0' . $lead->phone
                    . '  idle ' . max(0, (int) $lead->last_seen_at->diffInMinutes(now())) . ' min'
                    . '  step ' . (int) $lead->step
                    . '  items ' . count($lead->items ?? []));
            });

            $this->info($result['sent'] . ' shopper(s) would be texted now.');
            $this->pausedLine($result['paused']);

            return self::SUCCESS;
        }

        $lock = Cache::lock(self::LOCK_KEY, 120);

        if (!$lock->get()) {
            return self::SUCCESS;
        }

        try {
            $result = $reminder->run();

            $this->info("Texted {$result['sent']}, not sent {$result['failed']}, held back {$result['held']}.");
            $this->pausedLine($result['paused']);
        } catch (\Throwable $exception) {
            $this->logFailureOnce($exception);
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }

    private function pausedLine(?string $paused): void
    {
        if ($paused === 'switch') {
            $this->warn('Paused: the Incomplete Order Reminder is off or has no text in Settings > Notification Alert > SMS.');
        } elseif ($paused === 'gateway') {
            $this->warn('Paused: no SMS gateway is switched on in Settings > SMS Gateway.');
        }
    }

    /**
     * Once per clock hour, not once per run: this command runs every minute,
     * and the same failure sixty times an hour would bury every other line.
     * Class and place only, never getMessage(): a failed query's message
     * carries its bindings (a shopper's number).
     */
    private function logFailureOnce(\Throwable $exception): void
    {
        try {
            if (!Cache::add('checkout-leads:sms:logged:' . now()->format('YmdH'), true, 7200)) {
                return;
            }
        } catch (\Throwable) {
            // The cache itself is what failed: log anyway.
        }

        Log::error('checkout-leads:sms failed', [
            'error' => $exception::class,
            'code'  => $exception->getCode(),
            'at'    => basename($exception->getFile()) . ':' . $exception->getLine(),
        ]);
    }
}
