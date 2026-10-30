<?php

namespace App\Support\Search;

use App\Enums\SearchMatch;

/**
 * The matching engine: a typed term in, the ids of the products it means
 * out, closest first.
 *
 * One typed word matches one index word through six tiers, each with the
 * score it contributes; a word keeps the best score it reaches.
 *
 *   strict  exact       the same word                                 1.0
 *           prefix      the typed word (3+ letters) starts the word   0.9
 *           translated  the English word a Bangla word stands for     0.9
 *   loose   sound key   the same SoundKey                             0.75
 *           close       Levenshtein 1 (4-6 letters) / 2 (7+)   0.65 / 0.5
 *           near key    sound keys of 5+ letters one letter apart     0.5
 *
 * The loose tiers are consulted for a word only when the strict tiers found
 * it fewer than STRICT_LIMIT products: a word the catalogue knows well
 * ("men", "oil", "cream") never drags in sound-alikes, so a precise search
 * stays precise and its "N products found" stays honest, while a word the
 * catalogue has never seen ("nivia", "sanskrin") is guessed at freely.
 * Translations are tried only when neither exact nor prefix found anything,
 * so an English word that happens to sound Banglish is never translated,
 * and a word holding a digit never gets the loose tiers at all (hasDigit()).
 *
 * Each adjacent pair of typed words is matched joined as well, through the
 * same six tiers, and what the join finds counts for both of its words - so
 * "cera ve" reaches CeraVe and "sun screen" reaches the Sunscreen, exactly
 * as "cerave" and "sunscreen" do.
 *
 * A product's score is the sum of its words' best scores, and it is shown
 * when it matched every typed word; if no product did, those that matched
 * the most are shown, as long as that is at least half of them ("face
 * cream", with no product called a face cream, still shows the creams).
 * On top of that, every product today's `name LIKE '%term%'` would find is
 * in the set with a bonus of 1.0 and every word counted as matched and
 * strict, so nothing today's search shows is lost, mid-word hits included.
 *
 * No facade, container or database: Task 5 hands the built index in.
 */
final class ProductSearch
{
    /** A word the strict tiers found this many products never gets the loose tiers. */
    public const STRICT_LIMIT = 8;

    /** At most this many products come back from one search. */
    public const MAX_RESULTS = 500;

    private const EXACT = 1.0;
    private const PREFIX = 0.9;
    private const TRANSLATED = 0.9;
    private const SAME_KEY = 0.75;
    private const CLOSE_SHORT = 0.65;
    private const CLOSE_LONG = 0.5;
    private const NEAR_KEY = 0.5;

    /** What a product whose name contains the whole typed term adds to its score. */
    private const LIKE_BONUS = 1.0;

    /** Letters a typed word needs before it may count as the start of another. */
    private const PREFIX_MIN = 3;

    /** Letters a typed word, and its sound key, need for the sound key tier. */
    private const SAME_KEY_MIN = 3;
    private const SAME_KEY_MIN_KEY = 2;

    /** Letters a typed word needs for the Levenshtein tier, and where 1 becomes 2. */
    private const CLOSE_MIN = 4;
    private const CLOSE_SHORT_MAX = 6;

    /** Length a sound key needs before the near-key tier looks at it. */
    private const NEAR_KEY_MIN = 5;

    /**
     * @param  array{
     *     products: array<int, string>,
     *     words: array<array-key, list<int>>,
     *     keys: array<string, list<string>>,
     *     lengths: array<int, list<string>>
     * }  $index  from ProductSearchIndex
     */
    public function __construct(private readonly array $index)
    {
    }

    /** A search engine over the live catalogue's cached index. */
    public static function forCatalogue(): self
    {
        return new self(ProductSearchIndex::load());
    }

    /**
     * null when the term holds no word to search on (only fillers, or only
     * punctuation): the caller keeps today's LIKE for those.
     */
    public function search(string $term): ?ProductSearchResult
    {
        $term = trim($term);
        $tokens = SearchText::queryTokens($term);

        if ($tokens === []) {
            return null;
        }

        $normalized = SearchText::normalize(mb_substr($term, 0, 200));
        $wordCount = count($tokens);

        // Per typed word: the best score each product reached for it, and
        // which products reached it through a strict tier.
        $matches = $this->matchWords($tokens);

        $matched = [];  // product id => how many typed words it matched
        $scores = [];   // product id => the sum of those words' scores

        foreach ($matches as ['scores' => $wordScores]) {
            foreach ($wordScores as $id => $score) {
                $matched[$id] = ($matched[$id] ?? 0) + 1;
                $scores[$id] = ($scores[$id] ?? 0.0) + $score;
            }
        }

        foreach ($this->likeHits($normalized) as $id) {
            $matched[$id] = $wordCount;
            $scores[$id] = ($scores[$id] ?? 0.0) + self::LIKE_BONUS;

            // The name holds the term as typed, so nothing was guessed:
            // every word counts as matched, and strictly, for this product.
            foreach (array_keys($matches) as $position) {
                $matches[$position]['strict'][$id] = true;
            }
        }

        // 0.9 and 0.65 are not exact binary fractions, so two products that
        // matched the same way could otherwise differ in the last bit and
        // miss each other's rank.
        $scores = array_map(static fn (float $score): float => round($score, 6), $scores);

        $ids = $this->order($this->select($matched, $wordCount), $scores);

        return new ProductSearchResult(
            $term,
            $normalized,
            $ids,
            $this->ranks($ids, $scores),
            $this->matchKind($ids, $matches),
        );
    }

    /**
     * Each typed word matched on its own and through the adjacent pairs it
     * belongs to, keeping the best score and every strict hit of both.
     *
     * @param  list<string>  $tokens
     * @return list<array{scores: array<int, float>, strict: array<int, true>}>
     */
    private function matchWords(array $tokens): array
    {
        $byToken = [];
        $matches = [];

        foreach ($tokens as $position => $token) {
            $byToken[$token] ??= $this->matchToken($token);
            $matches[$position] = $byToken[$token];
        }

        for ($position = 0, $last = count($tokens) - 1; $position < $last; $position++) {
            $joined = $tokens[$position].$tokens[$position + 1];
            $byToken[$joined] ??= $this->matchToken($joined);

            // What the pair found belongs to both of the words it joined.
            $matches[$position] = self::merge($matches[$position], $byToken[$joined]);
            $matches[$position + 1] = self::merge($matches[$position + 1], $byToken[$joined]);
        }

        return $matches;
    }

    /**
     * The six tiers, for one typed word or one joined pair of them.
     *
     * @return array{scores: array<int, float>, strict: array<int, true>}
     */
    private function matchToken(string $token): array
    {
        $strict = [];
        $this->addWord($token, self::EXACT, $strict);
        $this->addStartsWith($token, self::PREFIX, $strict);

        if ($strict === []) {
            foreach (SearchText::translations($token) as $english) {
                $this->addWord($english, self::TRANSLATED, $strict);
                $this->addStartsWith($english, self::TRANSLATED, $strict);
            }
        }

        $scores = $strict;
        $key = SoundKey::of($token);

        if (count($strict) < self::STRICT_LIMIT && $key !== '' && ! self::hasDigit($token)) {
            $this->addSameKey($token, $key, $scores);
            $this->addClose($token, $scores);
            $this->addNearKey($key, $scores);
        }

        return ['scores' => $scores, 'strict' => array_fill_keys(array_keys($strict), true)];
    }

    /**
     * A word with a digit in it is a size, a pack count or a model number
     * ("250", "250ml", "spf50"), and one digit out is a different product:
     * those take the strict tiers only, so "250ml" never reaches the 50 ml
     * bottle's "50ml" by sound or by spelling distance.
     */
    private static function hasDigit(string $token): bool
    {
        return (bool) preg_match('/[0-9]/', $token);
    }

    /**
     * Tier 1 and 3: the products holding exactly this index word.
     *
     * @param  array<int, float>  $out
     */
    private function addWord(string $word, float $score, array &$out): void
    {
        foreach ($this->index['words'][$word] ?? [] as $id) {
            $out[$id] = max($out[$id] ?? 0.0, $score);
        }
    }

    /**
     * Tier 2 and 3: the products holding an index word this one starts.
     *
     * @param  array<int, float>  $out
     */
    private function addStartsWith(string $word, float $score, array &$out): void
    {
        if (strlen($word) < self::PREFIX_MIN) {
            return;
        }

        foreach ($this->index['words'] ?? [] as $indexed => $ids) {
            if (! str_starts_with((string) $indexed, $word)) {
                continue;
            }

            foreach ($ids as $id) {
                $out[$id] = max($out[$id] ?? 0.0, $score);
            }
        }
    }

    /**
     * Tier 4: the index words that sound the same ("sampu" -> "shampoo").
     *
     * @param  array<int, float>  $out
     */
    private function addSameKey(string $token, string $key, array &$out): void
    {
        if (strlen($token) < self::SAME_KEY_MIN || strlen($key) < self::SAME_KEY_MIN_KEY) {
            return;
        }

        foreach ($this->index['keys'][$key] ?? [] as $indexed) {
            $this->addWord($indexed, self::SAME_KEY, $out);
        }
    }

    /**
     * Tier 5: the index words a letter or two away ("sunscren", "lipstik").
     * A distance of d means the two lengths differ by at most d, so only
     * those length buckets are worth visiting.
     *
     * @param  array<int, float>  $out
     */
    private function addClose(string $token, array &$out): void
    {
        $length = strlen($token);

        if ($length < self::CLOSE_MIN) {
            return;
        }

        [$distance, $score] = $length <= self::CLOSE_SHORT_MAX
            ? [1, self::CLOSE_SHORT]
            : [2, self::CLOSE_LONG];

        for ($bucket = $length - $distance; $bucket <= $length + $distance; $bucket++) {
            foreach ($this->index['lengths'][$bucket] ?? [] as $indexed) {
                if (levenshtein($token, $indexed) <= $distance) {
                    $this->addWord($indexed, $score, $out);
                }
            }
        }
    }

    /**
     * Tier 6: index words whose sound key is one letter from this one's
     * ("moscharizer" -> "msrjr", "moisturizer" -> "mstrjr"). Only long keys
     * qualify, where one letter is a small part of the whole sound.
     *
     * @param  array<int, float>  $out
     */
    private function addNearKey(string $key, array &$out): void
    {
        $length = strlen($key);

        // One letter cannot bridge a gap of two, so a key this short can
        // reach none of the keys long enough to be visited below.
        if ($length < self::NEAR_KEY_MIN - 1) {
            return;
        }

        foreach ($this->index['keys'] ?? [] as $indexedKey => $indexedWords) {
            $indexedLength = strlen((string) $indexedKey);

            if ($indexedLength < self::NEAR_KEY_MIN || abs($indexedLength - $length) > 1) {
                continue;
            }

            if (levenshtein($key, (string) $indexedKey) !== 1) {
                continue;
            }

            foreach ($indexedWords as $indexed) {
                $this->addWord($indexed, self::NEAR_KEY, $out);
            }
        }
    }

    /**
     * The products today's `name LIKE '%term%'` would find, mid-word hits
     * ("ivea") included.
     *
     * @return list<int>
     */
    private function likeHits(string $normalized): array
    {
        if ($normalized === '') {
            return [];
        }

        $ids = [];

        foreach ($this->index['products'] ?? [] as $id => $name) {
            if (str_contains($name, $normalized)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * The products that matched every typed word; failing that, the ones
     * that matched the most, as long as that was at least half of them.
     *
     * @param  array<int, int>  $matched
     * @return list<int>
     */
    private function select(array $matched, int $wordCount): array
    {
        if ($matched === []) {
            return [];
        }

        $best = max($matched);

        if ($best < $wordCount && $best < (int) ceil($wordCount / 2)) {
            return [];
        }

        return array_keys($matched, $best, true);
    }

    /**
     * Closest first; equally close products by name, as the catalogue lists
     * them, so the order never depends on how the rows arrived.
     *
     * @param  list<int>  $ids
     * @param  array<int, float>  $scores
     * @return list<int>
     */
    private function order(array $ids, array $scores): array
    {
        $names = $this->index['products'] ?? [];

        usort($ids, static function (int $a, int $b) use ($scores, $names): int {
            $closest = $scores[$b] <=> $scores[$a];

            return $closest !== 0 ? $closest : strcmp($names[$a] ?? '', $names[$b] ?? '');
        });

        return array_slice($ids, 0, self::MAX_RESULTS);
    }

    /**
     * A dense rank from 0 over the ordered ids: equal scores share a rank.
     *
     * @param  list<int>  $ids
     * @param  array<int, float>  $scores
     * @return array<int, int>
     */
    private function ranks(array $ids, array $scores): array
    {
        $ranks = [];
        $rank = -1;
        $previous = null;

        foreach ($ids as $id) {
            if ($scores[$id] !== $previous) {
                $rank++;
                $previous = $scores[$id];
            }

            $ranks[$id] = $rank;
        }

        return $ranks;
    }

    /**
     * EXACT only when every typed word was matched strictly by at least one
     * of the products being shown - one guessed word makes the whole search
     * a guess, which is what the admin page needs to see.
     *
     * @param  list<int>  $ids
     * @param  list<array{scores: array<int, float>, strict: array<int, true>}>  $matches
     */
    private function matchKind(array $ids, array $matches): string
    {
        if ($ids === []) {
            return SearchMatch::NONE;
        }

        $shown = array_fill_keys($ids, true);

        foreach ($matches as ['strict' => $strict]) {
            if (array_intersect_key($strict, $shown) === []) {
                return SearchMatch::LOOSE;
            }
        }

        return SearchMatch::EXACT;
    }

    /**
     * @param  array{scores: array<int, float>, strict: array<int, true>}  $match
     * @param  array{scores: array<int, float>, strict: array<int, true>}  $other
     * @return array{scores: array<int, float>, strict: array<int, true>}
     */
    private static function merge(array $match, array $other): array
    {
        foreach ($other['scores'] as $id => $score) {
            $match['scores'][$id] = max($match['scores'][$id] ?? 0.0, $score);
        }

        $match['strict'] += $other['strict'];

        return $match;
    }
}
