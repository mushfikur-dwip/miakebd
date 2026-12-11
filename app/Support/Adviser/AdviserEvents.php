<?php

namespace App\Support\Adviser;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The storefront adviser's daily counters (2026-12-05).
 *
 * The panel reports what happened in it by name; each name is one number per
 * day in adviser_daily_counts. Nothing here ever throws: the storefront fires
 * these while a shopper is busy, and a release is unzipped before its
 * migrations run, so for a few minutes the table is not even there.
 */
final class AdviserEvents
{
    /** The only names that count. Anything else is dropped without a word. */
    public const NAMES = [
        'panel_opened',
        'quiz_started',
        'quiz_finished',
        'search_typed',
        'card_opened',
        'add_to_cart',
        'buy_now',
        'hand_off',
        // A frequent question answered from the owner's lessons, no AI (2026-12-06).
        'faq_answered',
    ];

    private const TABLE = 'adviser_daily_counts';

    /** The admin page's three columns: how many days back each one reaches. */
    private const RANGES = ['today' => 0, 'last_7' => 6, 'last_30' => 29];

    public static function record(string $event): void
    {
        if (!in_array($event, self::NAMES, true)) {
            return;
        }

        $row = ['day' => now()->toDateString(), 'event' => $event];

        try {
            if (DB::table(self::TABLE)->where($row)->increment('count') > 0) {
                return;
            }

            try {
                DB::table(self::TABLE)->insert($row + ['count' => 1]);
            } catch (QueryException) {
                // Two shoppers opened the day's first panel in the same
                // instant and the other request made the row: count on it.
                DB::table(self::TABLE)->where($row)->increment('count');
            }
        } catch (Throwable $exception) {
            Log::info('Adviser event not counted: ' . $exception->getMessage());
        }
    }

    /**
     * Every counter for today, the last 7 days and the last 30 days (today
     * included), zero where nothing happened.
     *
     * @return array{today: array<string,int>, last_7: array<string,int>, last_30: array<string,int>}
     */
    public static function figures(): array
    {
        $figures = [];
        $since   = [];

        foreach (self::RANGES as $range => $daysBack) {
            $figures[$range] = array_fill_keys(self::NAMES, 0);
            $since[$range]   = now()->subDays($daysBack)->toDateString();
        }

        try {
            $rows = DB::table(self::TABLE)
                ->where('day', '>=', $since['last_30'])
                ->whereIn('event', self::NAMES)
                ->get(['day', 'event', 'count']);
        } catch (Throwable $exception) {
            Log::info('Adviser figures not read: ' . $exception->getMessage());

            return $figures;
        }

        foreach ($rows as $row) {
            // "2026-12-05", with or without a time after it: compared as text.
            $day = substr((string) $row->day, 0, 10);

            foreach ($since as $range => $from) {
                if ($day >= $from) {
                    $figures[$range][$row->event] += (int) $row->count;
                }
            }
        }

        return $figures;
    }
}
