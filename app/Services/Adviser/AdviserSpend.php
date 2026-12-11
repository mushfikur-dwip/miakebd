<?php

namespace App\Services\Adviser;

use App\Services\TelegramNotifier;
use App\Support\Adviser\AdviserAi;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What the AI adviser costs, and the daily cap (2026-12-06).
 *
 * The owner pays the AI company for every answer. Each request's cost is
 * worked out here from the token counts the API reports and the prices in
 * config/adviser.php, in millionths of a US dollar, rounded up, and added
 * to the day's row. Customers' chats count against the cap; the owner's
 * own tries in the admin are kept apart, so testing her never shuts the
 * customers out.
 *
 * The figure is an estimate: the bill is the AI company's, and a few
 * requests already in flight may finish after the cap is reached. The
 * deploy note tells the owner to set a monthly limit on the API account
 * as well, which nothing here can exceed.
 *
 * Telegram hears once when the day reaches 80% of the cap and once when it
 * reaches it. A warning that cannot be sent never stops the counting.
 *
 * A request that was sent and never answered in time is counted too, as the
 * most it can have cost (abandoned()): their side still bills it.
 *
 * Telegram also hears, once a day for each reason, when customers' questions
 * are failing for a reason that does not pass by itself (stopped()): a
 * refused key, no credit, a model the key cannot use. Without it the owner
 * would only find out by opening the admin page.
 */
final class AdviserSpend
{
    private const TABLE    = 'adviser_ai_days';
    private const COUNTERS = ['questions', 'answered', 'fell_back'];

    /**
     * Why customers' questions are failing, for the reasons that stay until
     * somebody acts. A busy or slow service, and an answer she declined, are
     * not in this list: they pass, or are hers to decide.
     */
    private const STOPPED = [
        'bad_key'    => ['the AI company refused the key', 'Open Admin → AI Helper and press "Check key", or paste a new key.'],
        'billing'    => ['the AI account has no credit left', 'Add credit in the Anthropic Console (console.anthropic.com).'],
        'permission' => ['the AI account may not do this', 'Open Admin → AI Helper and press "Check key"; the Anthropic Console says what the account may use.'],
        'no_model'   => ['this key cannot use the chosen model', 'Choose another model in Admin → AI Helper.'],
        'rate'       => ['the AI account\'s limit was reached', 'Too many questions at once pass by themselves. If it is the monthly spending limit, raise it in the Anthropic Console.'],
        'invalid'    => ['the AI company rejected the request itself', 'That is a fault in the shop\'s software, not in your settings: tell your developer. "Ask her" in Admin → AI Helper shows the exact words.'],
    ];

    /** The admin page's three columns: how many days back each one reaches. */
    private const RANGES = ['today' => 0, 'last_7' => 6, 'last_30' => 29];

    public function __construct(private readonly TelegramNotifier $telegram)
    {
    }

    /**
     * What one request cost, in millionths of a US dollar.
     *
     * A price in dollars per million tokens is millionths of a dollar per
     * token, so the sum needs no conversion.
     */
    public static function cost(string $model, object $usage): int
    {
        $price = config('adviser.models.' . $model);

        if (!is_array($price)) {
            return 0;
        }

        $count = fn (string $field) => is_numeric($usage->{$field} ?? null) ? max(0, (int) $usage->{$field}) : 0;

        $input  = $count('input_tokens');
        $output = $count('output_tokens');
        $read   = $count('cache_read_input_tokens');
        $write  = $count('cache_creation_input_tokens');

        $inPrice   = (float) $price['in'];
        $outPrice  = (float) $price['out'];
        $readPrice = (float) ($price['cache_read'] ?? $price['in']);

        // The dearer tier, when the whole prompt of one request is long.
        if (isset($price['long_over']) && $input + $read + $write > (int) $price['long_over']) {
            $readPrice *= (float) $price['long_in'] / $inPrice;
            $inPrice    = (float) $price['long_in'];
            $outPrice   = (float) $price['long_out'];
        }

        $micro = $input * $inPrice
            + $write * $inPrice * (float) config('adviser.cache_write_factor', 1.25)
            + $read * $readPrice
            + $output * $outPrice;

        return (int) ceil(round($micro, 4));
    }

    /**
     * A request that went out and was never answered in time: what it is
     * counted as. Every 3 bytes of what was sent count as one token in (on
     * the high side for English, about right for Bangla) and a whole answer
     * as the tokens out, at the full prices. An estimate that errs upward:
     * the cap then closes early rather than late.
     *
     * @return array{input: int, output: int, cost_micro: int}
     */
    public static function abandoned(string $model, string $json): array
    {
        $usage = [
            'input'  => (int) ceil(strlen($json) / 3),
            'output' => max(0, (int) config('adviser.api.max_tokens', 4000)),
        ];

        return $usage + ['cost_micro' => self::cost($model, (object) [
            'input_tokens'  => $usage['input'],
            'output_tokens' => $usage['output'],
        ])];
    }

    /**
     * A customer's question failed for this reason. Telegram is told once a
     * day for each reason that stays until somebody acts; every other reason
     * is ignored here. Never throws: this runs inside a customer's request.
     */
    public function stopped(string $kind): void
    {
        if (!isset(self::STOPPED[$kind])) {
            return;
        }

        try {
            // Only the request that sets the day's mark sends the message.
            if (!Cache::add('adviser-ai:stopped:' . $kind . ':' . now()->toDateString(), 1, 86400)) {
                return;
            }

            [$what, $then] = self::STOPPED[$kind];

            $this->telegram->send(
                '🤖 <b>AI helper has stopped answering customers:</b> ' . $what . '.'
                    . "\nCustomers get the shop search instead until this is put right. " . $then,
                'adviser AI stopped'
            );
        } catch (Throwable $exception) {
            Log::info('Adviser AI stopped warning not sent: ' . $exception::class);
        }
    }

    public function add(int $micro, bool $test): void
    {
        if ($micro <= 0) {
            return;
        }

        $this->bump($test ? 'test_cost_micro' : 'cost_micro', $micro);

        if (!$test) {
            $this->warn();
        }
    }

    /** One more question, answer or fall-back today. */
    public function count(string $column): void
    {
        if (in_array($column, self::COUNTERS, true)) {
            $this->bump($column, 1);
        }
    }

    /** What customers' chats have cost today. */
    public function todayMicro(): int
    {
        return (int) DB::table(self::TABLE)->where('day', now()->toDateString())->value('cost_micro');
    }

    /** No cap set is the same as a cap of nothing: she may not spend. */
    public function capReached(): bool
    {
        $budget = AdviserAi::load()->budgetMicro();

        return $budget <= 0 || $this->todayMicro() >= $budget;
    }

    /**
     * @return array<string,array{questions: int, answered: int, fell_back: int, cost_micro: int, test_cost_micro: int}>
     */
    public function figures(): array
    {
        $figures = [];
        $since   = [];

        foreach (self::RANGES as $range => $daysBack) {
            $figures[$range] = ['questions' => 0, 'answered' => 0, 'fell_back' => 0, 'cost_micro' => 0, 'test_cost_micro' => 0];
            $since[$range]   = now()->subDays($daysBack)->toDateString();
        }

        $rows = DB::table(self::TABLE)->where('day', '>=', $since['last_30'])->get();

        foreach ($rows as $row) {
            $day = substr((string) $row->day, 0, 10);

            foreach ($since as $range => $from) {
                if ($day < $from) {
                    continue;
                }

                foreach ($figures[$range] as $column => $sum) {
                    $figures[$range][$column] = $sum + (int) $row->{$column};
                }
            }
        }

        return $figures;
    }

    private function bump(string $column, int $by): void
    {
        $day = now()->toDateString();

        if (DB::table(self::TABLE)->where('day', $day)->increment($column, $by) > 0) {
            return;
        }

        try {
            DB::table(self::TABLE)->insert(['day' => $day, $column => $by]);
        } catch (QueryException) {
            // Two requests made the day's first row at once: the other one
            // won, so this one adds to it.
            DB::table(self::TABLE)->where('day', $day)->increment($column, $by);
        }
    }

    private function warn(): void
    {
        try {
            $budget = AdviserAi::load()->budgetMicro();
            $day    = now()->toDateString();
            $row    = DB::table(self::TABLE)->where('day', $day)->first(['cost_micro', 'alerted']);

            if ($budget <= 0 || $row === null) {
                return;
            }

            $spent = (int) $row->cost_micro;
            $level = $spent >= $budget ? 100 : ($spent * 100 >= $budget * 80 ? 80 : 0);

            if ($level === 0 || (int) $row->alerted >= $level) {
                return;
            }

            // Only the request that moves the mark sends the message.
            if (DB::table(self::TABLE)->where('day', $day)->where('alerted', '<', $level)->update(['alerted' => $level]) !== 1) {
                return;
            }

            $money = fn (int $micro) => '$' . number_format($micro / 1_000_000, 2);

            $this->telegram->send(
                $level === 100
                    ? '🤖 <b>AI helper: today\'s cap is reached</b> (' . $money($spent) . ' of ' . $money($budget) . ').'
                        . "\nUntil midnight she answers with the shop search instead of the AI. Raise the cap in Admin → AI Helper to bring her back sooner."
                    : '🤖 <b>AI helper: 80% of today\'s cap is used</b> (' . $money($spent) . ' of ' . $money($budget) . ').'
                        . "\nShe keeps answering until the cap is reached.",
                'adviser AI spending'
            );
        } catch (Throwable $exception) {
            Log::info('Adviser AI spending warning not sent: ' . $exception->getMessage());
        }
    }
}
