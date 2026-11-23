<?php

namespace App\Console\Commands;

use App\Models\CheckoutLead;
use App\Services\TelegramNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * "Incomplete order" in the shop's Telegram chat - one message per shopper
 * who has gone quiet mid-checkout, sent while they are still worth calling
 * back. Runs every five minutes (routes/console.php / ScheduleFallback). See
 * the design doc's "Telegram" section.
 *
 * A lead qualifies once: status New, not yet ordered, idle between 30
 * minutes and 6 hours (younger is still typing; older is cold and a backlog
 * replay must never flood the chat), never notified before, and carrying a
 * basket - someone who only typed a number and left is not worth a call, and
 * is the easiest way to flood the chat by repeatedly hitting the capture
 * endpoint. At most 20 leads are sent per run, oldest idle first, out of up
 * to 100 fetched (so a run with many basket-less leads among the oldest
 * still reaches 20 real ones).
 *
 * `notified_at` is stamped on every eligible lead this run looked at,
 * whether the message actually went out, Telegram is switched off, the
 * hourly send budget is spent, or the HTTP call itself failed or threw - one
 * try per lead, on purpose: Telegram being down or off for a while must
 * never queue up a flood of alerts once it is back. A basket-less lead is
 * left alone entirely (not stamped), so it is picked up again if a basket
 * appears before it ages out of the window.
 *
 * Cron and ScheduleFallback can both try to run this at once; a cache lock
 * means only one of them actually sends anything for a given five-minute
 * window (mirrors ScheduleFallback::sendMetaEvents()).
 */
class NotifyCheckoutLeads extends Command
{
    protected $signature = 'checkout-leads:notify';

    protected $description = 'Telegram-alert staff about checkout leads idle 30 minutes to 6 hours';

    private const LOCK_KEY = 'checkout-leads:notify';

    /** Leads actually sent per run, oldest idle first. */
    private const PER_RUN = 20;

    /** Candidates looked at per run before the basket filter, so plenty of basket-less leads don't starve PER_RUN. */
    private const FETCH_LIMIT = 100;

    private const IDLE_MIN_MINUTES = 30;
    private const IDLE_MAX_HOURS = 6;

    /** Items listed in full in the message; the rest are counted. */
    private const ITEM_LIMIT = 5;

    /** Name/area text is cut here before it reaches the message. */
    private const TEXT_LIMIT = 60;

    /** At most this many Telegram sends per clock hour, shop-wide. */
    private const HOURLY_BUDGET = 30;

    /** How long the hourly counter and its "already warned" guard live. */
    private const BUDGET_TTL_HOURS = 2;

    public function handle(TelegramNotifier $telegram): int
    {
        $lock = Cache::lock(self::LOCK_KEY, 120);

        if (!$lock->get()) {
            // Someone else (the real cron, or ScheduleFallback from another
            // request) is already running this; leave every lead untouched
            // rather than risk a duplicate alert.
            return self::SUCCESS;
        }

        try {
            // Picks up a late cash confirmation or staff Add Order before
            // deciding who still counts as "not yet ordered".
            CheckoutLead::refreshOrdered();

            $leads = $this->eligibleLeads();

            foreach ($leads as $lead) {
                $this->notify($telegram, $lead);
            }

            $this->info('Sent or stamped ' . $leads->count() . ' idle checkout leads.');
        } catch (\Throwable $exception) {
            // Class only, never getMessage(): a thrown HTTP exception's
            // message carries the request URL, which carries the bot token.
            Log::error('checkout-leads:notify failed (' . $exception::class . ')');
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }

    /** Oldest-idle-first candidates, basket-less ones dropped, capped at PER_RUN. */
    private function eligibleLeads(): Collection
    {
        $candidates = CheckoutLead::query()
            ->open()
            ->where('status', CheckoutLead::STATUS_NEW)
            ->whereNull('notified_at')
            ->whereBetween('last_seen_at', [now()->subHours(self::IDLE_MAX_HOURS), now()->subMinutes(self::IDLE_MIN_MINUTES)])
            ->orderBy('last_seen_at')
            ->limit(self::FETCH_LIMIT)
            ->get();

        return $candidates->filter(fn (CheckoutLead $lead) => filled($lead->items))
            ->take(self::PER_RUN)
            ->values();
    }

    /** One lead: send (if Telegram is on and the hourly budget allows it), then stamp notified_at regardless of the outcome. */
    private function notify(TelegramNotifier $telegram, CheckoutLead $lead): void
    {
        if (!$this->consumeBudget()) {
            $this->warnBudgetExhaustedOnce();
            $lead->forceFill(['notified_at' => now()])->save();

            return;
        }

        try {
            $telegram->send($this->message($lead), 'incomplete order');
        } catch (\Throwable $exception) {
            // Class only, never getMessage(): a connection exception's
            // message carries the request URL, which carries the bot token.
            Log::warning('checkout-leads:notify: Telegram send failed for lead ' . $lead->id . ' (' . $exception::class . ')');
        } finally {
            $lead->forceFill(['notified_at' => now()])->save();
        }
    }

    /**
     * True while this clock hour has sends left. get()-then-put() rather
     * than Cache::increment(): the database and file stores no-op an
     * increment on a key that was never put with a numeric value the same
     * way, and this only needs a soft cap, not a perfectly race-free one.
     */
    private function consumeBudget(): bool
    {
        $key   = 'checkout-leads:alerts:' . now()->format('YmdH');
        $count = (int) Cache::get($key, 0) + 1;

        Cache::put($key, $count, now()->addHours(self::BUDGET_TTL_HOURS));

        return $count <= self::HOURLY_BUDGET;
    }

    /** One warning per hour, however many leads are held back by the budget. */
    private function warnBudgetExhaustedOnce(): void
    {
        $key = 'checkout-leads:alerts-budget-warned:' . now()->format('YmdH');

        if (Cache::add($key, true, now()->addHours(self::BUDGET_TTL_HOURS))) {
            Log::warning('checkout-leads:notify: hourly Telegram alert budget exhausted (' . self::HOURLY_BUDGET . '/hour).');
        }
    }

    private function message(CheckoutLead $lead): string
    {
        $e = fn (?string $value) => TelegramNotifier::escape($value);

        $lines = ['<b>Incomplete order</b>'];

        if (filled($lead->name)) {
            $lines[] = 'Name: ' . $e($this->clip($lead->name));
        }

        $lines[] = 'Phone: ' . $e('0' . $lead->phone);

        $area = $this->area($lead);
        if ($area !== null) {
            $lines[] = 'Area: ' . $e($this->clip($area));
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

    /** Visitor-typed text (name, area) is capped before it ever reaches Telegram. */
    private function clip(string $value): string
    {
        return mb_substr($value, 0, self::TEXT_LIMIT);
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
