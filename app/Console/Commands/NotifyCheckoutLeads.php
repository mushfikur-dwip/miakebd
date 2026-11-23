<?php

namespace App\Console\Commands;

use App\Models\CheckoutLead;
use App\Services\TelegramNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * "Incomplete order" in the shop's Telegram chat - one message per shopper
 * who has gone quiet mid-checkout, sent while they are still worth calling
 * back. Runs every five minutes (routes/console.php / ScheduleFallback). See
 * the design doc's "Telegram" section.
 *
 * A lead qualifies once: status New, not yet ordered, idle between 30
 * minutes and 6 hours (younger is still typing; older is cold and a backlog
 * replay must never flood the chat), and never notified before. At most 20
 * leads per run, oldest idle first.
 *
 * `notified_at` is stamped on every lead this run looked at, whether the
 * message actually went out, Telegram is switched off, or the HTTP call
 * itself failed or threw - one try per lead, on purpose: Telegram being down
 * or off for a while must never queue up a flood of alerts once it is back.
 */
class NotifyCheckoutLeads extends Command
{
    protected $signature = 'checkout-leads:notify';

    protected $description = 'Telegram-alert staff about checkout leads idle 30 minutes to 6 hours';

    /** Leads per run, oldest idle first - the chat is for calling people back, not a backlog dump. */
    private const PER_RUN = 20;

    private const IDLE_MIN_MINUTES = 30;
    private const IDLE_MAX_HOURS = 6;

    /** Items listed in full in the message; the rest are counted. */
    private const ITEM_LIMIT = 5;

    public function handle(TelegramNotifier $telegram): int
    {
        try {
            // Picks up a late cash confirmation or staff Add Order before
            // deciding who still counts as "not yet ordered".
            CheckoutLead::refreshOrdered();

            $leads = CheckoutLead::query()
                ->open()
                ->where('status', CheckoutLead::STATUS_NEW)
                ->whereNull('notified_at')
                ->whereBetween('last_seen_at', [now()->subHours(self::IDLE_MAX_HOURS), now()->subMinutes(self::IDLE_MIN_MINUTES)])
                ->orderBy('last_seen_at')
                ->limit(self::PER_RUN)
                ->get();

            foreach ($leads as $lead) {
                $this->notify($telegram, $lead);
            }

            $this->info('Checked ' . $leads->count() . ' idle checkout leads.');
        } catch (\Throwable $exception) {
            Log::error('checkout-leads:notify failed: ' . $exception->getMessage());
        }

        return self::SUCCESS;
    }

    /** One lead: send (if Telegram is on), then stamp notified_at regardless of the outcome. */
    private function notify(TelegramNotifier $telegram, CheckoutLead $lead): void
    {
        try {
            $telegram->send($this->message($lead), 'incomplete order');
        } catch (\Throwable $exception) {
            Log::warning('checkout-leads:notify: Telegram send failed for lead ' . $lead->id . ': ' . $exception->getMessage());
        } finally {
            $lead->forceFill(['notified_at' => now()])->save();
        }
    }

    private function message(CheckoutLead $lead): string
    {
        $e = fn (?string $value) => TelegramNotifier::escape($value);

        $lines = ['<b>Incomplete order</b>'];

        if (filled($lead->name)) {
            $lines[] = 'Name: ' . $e($lead->name);
        }

        $lines[] = 'Phone: ' . $e('0' . $lead->phone);

        $area = $this->area($lead);
        if ($area !== null) {
            $lines[] = 'Area: ' . $e($area);
        }

        $items = collect($lead->items ?? []);
        foreach ($items->take(self::ITEM_LIMIT) as $item) {
            $name      = $item['name'] ?? 'Product';
            $variation = filled($item['variation'] ?? null) ? ' (' . $item['variation'] . ')' : '';
            $quantity  = (int) ($item['quantity'] ?? 1);
            $lines[]   = '• ' . $e($name . $variation) . ' × ' . $quantity;
        }
        if ($items->count() > self::ITEM_LIMIT) {
            $lines[] = '…and ' . ($items->count() - self::ITEM_LIMIT) . ' more';
        }

        if ($lead->total !== null) {
            $lines[] = 'Total: ' . $e('৳' . $lead->total);
        }

        $lines[] = 'Step: ' . $this->stepLabel((int) $lead->step);
        $lines[] = 'Last seen: ' . max(0, (int) $lead->last_seen_at->diffInMinutes(now())) . ' min ago';
        $lines[] = $e(rtrim((string) config('app.url'), '/') . '/admin/incomplete-orders');

        return implode("\n", $lines);
    }

    /** "thana, district" - the two blank-able parts, comma-joined, or null when both are blank. */
    private function area(CheckoutLead $lead): ?string
    {
        $parts = array_filter([$lead->city, $lead->state], fn ($part) => filled($part));

        return $parts === [] ? null : implode(', ', $parts);
    }

    private function stepLabel(int $step): string
    {
        return match ($step) {
            CheckoutLead::STEP_ADDRESS => 'Pressed Continue',
            CheckoutLead::STEP_PAYMENT => 'On payment page',
            CheckoutLead::STEP_CONFIRM => 'Pressed Confirm Order',
            default                    => 'Typing details',
        };
    }
}
