<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\ReviewReminderService;
use Illuminate\Console\Command;

/**
 * Hourly (routes/console.php), and in ScheduleFallback when the cron is
 * down: the thin wrapper around ReviewReminderService::run() - all the
 * candidate, quiet-hours and channel rules live there, not here.
 */
class SendReviewReminders extends Command
{
    protected $signature = 'reviews:remind {--dry-run : List and count what would be sent, at any hour, without sending or stamping}';

    protected $description = 'Send a one-time review reminder for delivered orders that still have something unrated';

    public function handle(ReviewReminderService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $result = $service->run($dryRun, null, $dryRun ? function (Order $order, int $unrated) {
            $this->line('#' . $order->order_serial_no . '  delivered ' . $order->delivered_at?->format('Y-m-d H:i') . '  unrated ' . $unrated);
        } : null);

        if ($result['quiet']) {
            $this->info('Quiet hours (10:00-21:00); nothing sent.');

            return self::SUCCESS;
        }

        if ($result['paused']) {
            $this->warn('Review reminders are paused: the Review Reminder Message is missing from Settings > Notification Alert.');

            return self::SUCCESS;
        }

        $this->info("Sent {$result['sent']} review reminder(s), skipped {$result['skipped']}.");

        return self::SUCCESS;
    }
}
