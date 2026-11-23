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
 * endpoint. The basket check is a SQL `whereJsonLength` filter, not a PHP one
 * after the fetch: a flood of basket-less rows (cheap to create, 30/hour/IP)
 * must never crowd a real lead out of the `limit(20)` fetch itself. At most
 * 20 leads are sent per run, oldest idle first.
 *
 * `notified_at` is stamped by claiming a lead atomically right before
 * sending it - see notify() - never in a blanket "stamp whatever this run
 * looked at" step. A lead the hourly send budget holds back is therefore
 * left completely unclaimed, so a later hour (or the next run, once the
 * budget resets) still sends it instead of silently losing it. A failed or
 * thrown send still leaves the lead claimed (one try per lead), since the
 * claim happens before the send is attempted.
 *
 * Cron and ScheduleFallback can both try to run this at once; a cache lock
 * means only one of them normally runs at a time (mirrors
 * ScheduleFallback::sendMetaEvents()), but the lock's 120-second expiry can
 * still be outlasted by twenty slow sends, so the atomic claim in notify()
 * is what actually prevents a lead being sent twice, not the lock alone.
 */
class NotifyCheckoutLeads extends Command
{
    protected $signature = 'checkout-leads:notify';

    protected $description = 'Telegram-alert staff about checkout leads idle 30 minutes to 6 hours';

    private const LOCK_KEY = 'checkout-leads:notify';

    /** Leads fetched (and, budget allowing, sent) per run, oldest idle first. */
    private const PER_RUN = 20;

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

            // Telegram off is not "nothing to do": the spec is still "rows
            // still get marked". With nothing actually being sent, the
            // hourly budget must not apply at all - see notify() - so every
            // eligible lead is claimed and stamped, not just the first 30.
            // Checked once per run, not per lead, to keep the loop's intent
            // in one place.
            $telegramEnabled = $telegram->enabled();

            foreach ($leads as $lead) {
                if ($telegramEnabled && !$this->budgetAvailable()) {
                    // Stop here, not just skip this one: every lead from
                    // here on is left completely unclaimed, so a later hour
                    // (or the next run once the budget resets) still sends
                    // them instead of them being silently stamped and lost.
                    $this->warnBudgetExhaustedOnce();

                    break;
                }

                $this->notify($telegram, $lead, $telegramEnabled);
            }

            $this->info('Looked at ' . $leads->count() . ' idle checkout leads.');
        } catch (\Throwable $exception) {
            $this->logFailureOnce($exception);
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }

    /** Oldest-idle-first, basket-less rows excluded in SQL (not after a limited fetch), capped at PER_RUN. */
    private function eligibleLeads(): Collection
    {
        return CheckoutLead::query()
            ->open()
            ->where('status', CheckoutLead::STATUS_NEW)
            ->whereNull('notified_at')
            ->whereBetween('last_seen_at', [now()->subHours(self::IDLE_MAX_HOURS), now()->subMinutes(self::IDLE_MIN_MINUTES)])
            // json_length()/json_array_length(): a flood of basket-less rows
            // must never be able to crowd a real lead out of this fetch -
            // see the class docblock. A null items column drops out too.
            ->whereJsonLength('items', '>', 0)
            ->orderBy('last_seen_at')
            ->limit(self::PER_RUN)
            ->get();
    }

    /**
     * One lead: claimed atomically first (the UPDATE is the stamp), then -
     * only if this call actually won the claim - charged against the hourly
     * budget and sent. A lead already claimed by another run (the lock
     * expired mid-run, or this is the fallback racing the real cron) is left
     * exactly as that other run leaves it; this call does nothing further.
     *
     * With Telegram switched off, claiming still happens (the spec's "rows
     * still marked"), but nothing past that: no budget charge, no send
     * attempt - telegram->send() would itself no-op on this, but charging
     * the budget for a send that was never going to happen would wrongly
     * start leaving leads unstamped once 30 of them went by in an hour.
     */
    private function notify(TelegramNotifier $telegram, CheckoutLead $lead, bool $telegramEnabled): void
    {
        $claimed = CheckoutLead::query()->whereKey($lead->id)->whereNull('notified_at')->update(['notified_at' => now()]);

        if ($claimed !== 1 || !$telegramEnabled) {
            return;
        }

        // Charged only now that a send is actually being attempted - a lead
        // someone else already claimed must not eat into the hour's budget.
        $this->chargeBudget();

        try {
            $telegram->send($this->message($lead), 'incomplete order');
        } catch (\Throwable $exception) {
            // Class only, never getMessage(): a connection exception's
            // message carries the request URL, which carries the bot token.
            Log::warning('checkout-leads:notify: Telegram send failed for lead ' . $lead->id . ' (' . $exception::class . ')');
        }
    }

    /**
     * Once per clock hour, not once per run: LOG_LEVEL=error in production
     * means Log::info never surfaces here, and this command runs every five
     * minutes - logging every one of those at error level would bury every
     * other alert under a repeat of the same failure.
     */
    private function logFailureOnce(\Throwable $exception): void
    {
        $key = 'checkout-leads:notify:logged:' . now()->format('YmdH');

        if (!Cache::add($key, true, 7200)) {
            return;
        }

        // Class, code and file:line only, never getMessage(): a thrown HTTP
        // exception's message carries the request URL, which carries the
        // bot token.
        Log::error('checkout-leads:notify failed', [
            'error' => $exception::class,
            'code'  => $exception->getCode(),
            'at'    => basename($exception->getFile()) . ':' . $exception->getLine(),
        ]);
    }

    /** Whether this clock hour still has sends left - checked before every claim, never after. */
    private function budgetAvailable(): bool
    {
        return (int) Cache::get($this->budgetKey(), 0) < self::HOURLY_BUDGET;
    }

    /**
     * Records one more send against this hour. get()-then-put() rather than
     * Cache::increment(): the database and file stores no-op an increment on
     * a key that was never put with a numeric value the same way, and this
     * only needs a soft cap, not a perfectly race-free one.
     */
    private function chargeBudget(): void
    {
        $key = $this->budgetKey();

        Cache::put($key, (int) Cache::get($key, 0) + 1, now()->addHours(self::BUDGET_TTL_HOURS));
    }

    private function budgetKey(): string
    {
        return 'checkout-leads:alerts:' . now()->format('YmdH');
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
