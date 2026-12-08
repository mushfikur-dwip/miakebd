<?php

namespace App\Services;

use App\Enums\SearchMatch;
use App\Http\Requests\SearchLogListRequest;
use App\Models\SearchLog;
use App\Support\Search\ProductSearchResult;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Logs what shoppers typed into the storefront results page - one row per
 * distinct term, keyed by its normalized spelling and incremented on repeat
 * - so the admin Customer Searches page (Task 10) can show what people look
 * for, how often, how the Bangla/Banglish engine (App\Enums\SearchMatch)
 * answered it, and how many products it found.
 * ProductService::categoryWiseProducts() is the only caller, and only for an
 * unfiltered first page - see ProductService::unfilteredSearch().
 *
 * record() never throws: a broken search_logs table must cost logging, never
 * the search itself, so every failure is caught and only logged.
 */
class SearchLogService
{
    /** Rows prune() keeps by default, and search-log:prune's default --keep. */
    public const MAX_ROWS = 2000;

    /** How far past MAX_ROWS record() lets the table drift before pruning inline. */
    private const INLINE_PRUNE_SLACK = 200;

    /**
     * Records one search against its normalized term, or silently skips a
     * term too short to mean anything. $results is the caller's own total
     * (e.g. the results page paginator's ->total()) - not $result->count(),
     * which is capped at ProductSearch::MAX_RESULTS and would understate a
     * popular term's real hit count.
     */
    public function record(ProductSearchResult $result, int $results): void
    {
        try {
            $term = trim($result->term);

            if (mb_strlen($term) < 2) {
                return;
            }

            $term       = mb_substr($term, 0, 120);
            $normalized = mb_substr($result->normalized, 0, 120);

            $row = SearchLog::where('normalized', $normalized)->first();

            if ($row) {
                $row->update([
                    'searches'         => $row->searches + 1,
                    'results'          => $results,
                    'match'            => $result->match,
                    'last_searched_at' => now(),
                ]);

                return;
            }

            SearchLog::create([
                'term'             => $term,
                'normalized'       => $normalized,
                'searches'         => 1,
                'results'          => $results,
                'match'            => $result->match,
                'last_searched_at' => now(),
            ]);

            // Only a freshly inserted term can have pushed the table past the
            // cap; a repeat (the branch above) never grows the row count.
            if (SearchLog::count() > self::MAX_ROWS + self::INLINE_PRUNE_SLACK) {
                $this->prune();
            }
        } catch (Throwable $e) {
            // A failing log channel must not turn into a failed search on top
            // of the original failure it is trying to report.
            try {
                Log::warning('SearchLogService::record failed: ' . $e->getMessage());
            } catch (Throwable) {
            }
        }
    }

    /**
     * Deletes every row except the $keep newest - by last_searched_at, then
     * id so ties break on insertion order - and returns how many were
     * deleted. Selects the ids to keep first rather than a correlated
     * subquery, so it runs the same way on MySQL and SQLite.
     */
    public function prune(int $keep = self::MAX_ROWS): int
    {
        $keepIds = SearchLog::orderByDesc('last_searched_at')
            ->orderByDesc('id')
            ->limit($keep)
            ->pluck('id');

        return SearchLog::whereNotIn('id', $keepIds)->delete();
    }

    /**
     * The admin Customer Searches list: most-searched first, ties broken by
     * most recently searched. `guessed` narrows it to terms the Bangla/
     * Banglish engine could not match exactly (loose or no match at all).
     */
    public function list(SearchLogListRequest $request)
    {
        return SearchLog::query()
            ->when($request->boolean('guessed'), fn ($query) => $query->whereIn('match', [SearchMatch::LOOSE, SearchMatch::NONE]))
            ->orderByDesc('searches')
            ->orderByDesc('last_searched_at')
            ->paginate((int) ($request->per_page ?: 10));
    }

    public function destroy(SearchLog $log): void
    {
        $log->delete();
    }
}
