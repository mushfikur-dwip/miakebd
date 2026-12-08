<?php

namespace App\Support\Search;

use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Support\ProductTypes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * The word index the matching engine searches: every word of every product,
 * turned inside out so that one typed word finds its products in one array
 * lookup instead of a scan over the catalogue.
 *
 * Four tables, each one serving a tier of ProductSearch:
 *  - products: id => the product's normalised name. Used for the LIKE union
 *    (today's `name LIKE '%term%'`, kept so nothing today's search finds is
 *    lost) and for the name tiebreak between equal scores.
 *  - words: word => the ids that have it. The exact, prefix and translated
 *    tiers read this.
 *  - keys: SoundKey::of(word) => the words that sound like that. The sound
 *    key tier reads this directly; the near-key tier walks its keys.
 *  - lengths: strlen(word) => the words of that length, so the Levenshtein
 *    tier only compares words that could possibly be within its distance
 *    (a distance of d implies the two lengths differ by at most d).
 *
 * A product's words are the words of its name and of every "extra" string
 * the caller passes (brand name, category names, the product type read from
 * the name, tags, the admin's own "Search words"), plus, per string, each
 * pair of adjacent words joined: "Face Wash" also indexes "facewash",
 * "Dr.Jart" also indexes "drjart", and "100ml" - which normalising splits
 * into "100" and "ml" - is indexed whole again as "100ml". A name that is
 * already one word stays one word: "CeraVe" is lowercased before anything
 * is split, and only a letter-digit boundary splits, so it is the single
 * word "cerave" here. The query joins its own adjacent words the same way,
 * which is the side that catches the rest: a customer's "cera ve" finds
 * "cerave" by joining, and "feswash" finds "face wash" because the pair is
 * indexed joined.
 *
 * Task 5 adds load()/rows() here - reading the catalogue and caching the
 * built index under one fixed cache key, with the public-API cache's
 * version number stored inside the cached value rather than appended to the
 * key - a rebuild overwrites the previous copy instead of leaving it
 * unread. fromRows() itself stays pure PHP, with no database, cache or
 * facade, so it can be unit tested and reasoned about on its own.
 */
final class ProductSearchIndex
{
    /** The index's one cache key; the version number lives inside the stored value. */
    public const CACHE_KEY = 'product-search:index';

    /** Seconds the built index is kept once cached. */
    public const TTL = 86400;

    /**
     * The built index, read from cache when the catalogue has not changed
     * since it was built there.
     *
     * One fixed key holds the whole index; the version number
     * CachePublicResponse bumps on every admin write is stored inside the
     * cached value instead of appended to the key, so a new or edited
     * product is searchable on the very next request rather than when the
     * TTL above happens to expire, and a rebuild overwrites the previous
     * copy in place instead of leaving it to expire unread - on the
     * production file cache store, every admin write used to leave behind
     * another ~1MB file nothing would ever read again. A broken cache store
     * must never fail a search, so any \Throwable - a full disk, an
     * unreachable cache backend - falls back to building the index fresh,
     * uncached, from the database.
     *
     * Measured (scratch script, 1,200 synthetic rows, ~1.3MB serialised,
     * the same order of magnitude as a real catalogue): the file cache
     * driver - what production's `.env` configures - reads the cached array
     * back in about 7ms, under the 10ms this was checked against, so the
     * cache keeps all four keys rather than trimming `lengths` out and
     * rebuilding it here.
     *
     * @return array{
     *     products: array<int, string>,
     *     words: array<array-key, list<int>>,
     *     keys: array<string, list<string>>,
     *     lengths: array<int, list<string>>
     * }
     */
    public static function load(): array
    {
        try {
            $version = (int) Cache::get(CachePublicResponse::VERSION_KEY, 1);
            $cached  = Cache::get(self::CACHE_KEY);

            if (is_array($cached) && ($cached['version'] ?? null) === $version && is_array($cached['index'] ?? null)) {
                return $cached['index'];
            }

            $index = self::build();
            Cache::put(self::CACHE_KEY, ['version' => $version, 'index' => $index], self::TTL);

            return $index;
        } catch (\Throwable) {
            return self::build();
        }
    }

    /** The index built straight from the database, uncached. */
    private static function build(): array
    {
        return self::fromRows(self::rows());
    }

    /**
     * One row per non-deleted product (SoftDeletes applies its default
     * scope), ready for fromRows(): the brand name unless it is the brand
     * marked `is_default`, the category's name and its parents walking
     * parent_id, the product type the name implies, every tag, and the
     * admin's own search words.
     *
     * search_terms is only selected and read when the column exists, so a
     * rebuild on a deploy that has gone live ahead of its
     * `php artisan migrate --force` still succeeds instead of failing every
     * search until the migration runs.
     *
     * @return list<array{id: int, name: string, extra: list<string|null>}>
     */
    public static function rows(): array
    {
        $categories     = ProductCategory::query()->get(['id', 'name', 'parent_id'])->keyBy('id');
        $hasSearchTerms = Schema::hasColumn('products', 'search_terms');

        $columns = ['id', 'name', 'product_brand_id', 'product_category_id'];
        if ($hasSearchTerms) {
            $columns[] = 'search_terms';
        }

        return Product::query()
            ->with(['brand', 'tags'])
            ->get($columns)
            ->map(static function (Product $product) use ($categories, $hasSearchTerms): array {
                $extra = [];

                if ($product->brand !== null && ! $product->brand->is_default) {
                    $extra[] = $product->brand->name;
                }

                foreach (self::categoryChain($product->product_category_id, $categories) as $name) {
                    $extra[] = $name;
                }

                $slug = ProductTypes::matchType($product->name);
                $type = $slug !== null ? ProductTypes::type($slug) : null;

                if ($type !== null) {
                    $extra[] = $type['name'];
                }

                foreach ($product->tags as $tag) {
                    $extra[] = $tag->name;
                }

                $extra[] = $hasSearchTerms ? $product->search_terms : null;

                return ['id' => $product->id, 'name' => $product->name, 'extra' => $extra];
            })
            ->all();
    }

    /**
     * @param  iterable<array{id: int|string, name: string, extra?: array<int, string|null>}>  $rows
     * @return array{
     *     products: array<int, string>,
     *     words: array<array-key, list<int>>,
     *     keys: array<string, list<string>>,
     *     lengths: array<int, list<string>>
     * }
     */
    public static function fromRows(iterable $rows): array
    {
        $products = [];
        /** @var array<array-key, array<int, true>> $words word => set of ids */
        $words = [];

        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $name = (string) ($row['name'] ?? '');
            $products[$id] = SearchText::normalize($name);

            foreach ([$name, ...array_values($row['extra'] ?? [])] as $text) {
                foreach (self::wordsOf((string) $text) as $word) {
                    $words[$word][$id] = true;
                }
            }
        }

        ksort($products);
        ksort($words, SORT_STRING);

        $index = ['products' => $products, 'words' => [], 'keys' => [], 'lengths' => []];

        foreach ($words as $word => $ids) {
            $word = (string) $word;
            $ids = array_keys($ids);
            sort($ids);

            $index['words'][$word] = $ids;
            $index['lengths'][strlen($word)][] = $word;

            $key = SoundKey::of($word);
            if ($key !== '') {
                $index['keys'][$key][] = $word;
            }
        }

        // Every list above is built in the sorted order of $words, so the
        // key and length lists are sorted already; ordering their own keys
        // leaves the whole index identical whatever order the rows arrived
        // in, so the copy Task 5 caches is the same array each rebuild.
        ksort($index['keys'], SORT_STRING);
        ksort($index['lengths']);

        return $index;
    }

    /**
     * The words one string contributes: its own, then each adjacent pair of
     * them joined.
     *
     * @return list<string>
     */
    private static function wordsOf(string $text): array
    {
        $tokens = SearchText::tokens($text);

        $words = $tokens;
        for ($i = 0, $last = count($tokens) - 1; $i < $last; $i++) {
            $words[] = $tokens[$i].$tokens[$i + 1];
        }

        return $words;
    }

    /**
     * The category's own name first, then its parents walking parent_id, at
     * most 5 levels deep so a corrupted chain (a category wired as its own
     * ancestor) can never loop forever.
     *
     * @param  Collection<int, ProductCategory>  $categoriesById
     * @return list<string>
     */
    private static function categoryChain(?int $categoryId, Collection $categoriesById): array
    {
        $chain = [];
        $id = $categoryId;

        for ($level = 0; $level < 5 && $id !== null; $level++) {
            $category = $categoriesById->get($id);

            if ($category === null) {
                break;
            }

            $chain[] = $category->name;
            $id = $category->parent_id;
        }

        return $chain;
    }
}
