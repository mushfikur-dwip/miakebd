<?php

namespace App\Support\Search;

use Illuminate\Support\Str;

/**
 * The third building block of Bangla/Banglish product search: turning raw
 * text - a customer's typed query, or a product's own name/description -
 * into the plain lowercase ASCII tokens the search index and the search
 * query are both compared on.
 *
 * normalize() is the single funnel every piece of searchable text goes
 * through, in a fixed order where each step depends on the one before it:
 *  1. Force the text to valid UTF-8 first, dropping/replacing any invalid
 *     byte sequence, so a malformed byte from a live request never reaches
 *     mb_strtolower(), the transliterator, or any of the regexes below.
 *  2. Lowercase (mb_strtolower(), so multi-byte Latin accents fold too).
 *  3. Strip zero-width characters (U+200B-U+200D, U+FEFF) - invisible in a
 *     product name but, left in, they'd break a Bangla conjunct's lookup in
 *     BanglaTransliterator (which only recognises exact code points) and
 *     later survive as a stray space.
 *  4. Bangla digits to ASCII, ahead of the transliterator below - the two
 *     steps happen to agree on single digits, but doing this first keeps
 *     digit handling independent of the Bangla-letter table.
 *  5. BanglaTransliterator::toLatin() - Bangla script to a Latin spelling.
 *  6. Delete apostrophes (', the Unicode right single quote, and the
 *     Unicode left single quote) - "Pond's" and "L'Oreal" should read as
 *     one word each, not split on a punctuation mark.
 *  7. Str::ascii() for whatever Latin accents are left (e.g. "oréal"). This
 *     MUST run after step 5: voku/portable-ascii (which Str::ascii() calls)
 *     has its own Bengali transliteration chart that disagrees with
 *     BanglaTransliterator - Str::ascii('ক্রিম নিভিয়া') gives "krim niviza",
 *     not "krim nibhiya" - so Bangla script must already be gone by now.
 *  8. Everything that is not [a-z0-9] becomes a space (punctuation,
 *     symbols, emoji, whatever Str::ascii() couldn't resolve).
 *  9. A space is inserted between a letter and a digit, either direction
 *     ("100ml" -> "100 ml", "spf50" -> "spf 50"), so a trailing unit or a
 *     leading model number never glues itself to a word.
 *  10. Collapse runs of spaces to one and trim the ends.
 *
 * tokens() and queryTokens() split that normalised text into words for
 * indexing and for a customer's search box respectively; translations()
 * answers "what English word is this Bangla/Banglish word for?" by
 * comparing SoundKey::of() values rather than spellings, so "shaban",
 * "saban" and "sabun" all find "soap" despite none of them sharing a
 * TRANSLATIONS entry with each other.
 *
 * A shared sound key alone is not enough to call two spellings a match -
 * "chul" (hair) and "chele" (men) both reduce to "sl", and "chokh" (eye)
 * and "shushko" (dry) both reduce to "sk", despite being unrelated words.
 * translations() additionally requires the candidate form and the listed
 * spelling to be within Levenshtein distance 2 of each other when the form
 * has 5 or more letters, distance 1 otherwise - close enough to catch
 * genuine Banglish respellings ("sabun" vs "shaban", distance 2) without
 * also catching an unrelated word that merely happens to collapse to the
 * same sound key.
 */
final class SearchText
{
    /**
     * Bangla digit code points => ASCII digit. Folded before
     * BanglaTransliterator::toLatin() runs (step 4 above).
     */
    private const BANGLA_DIGITS = [
        "\u{09E6}" => '0',
        "\u{09E7}" => '1',
        "\u{09E8}" => '2',
        "\u{09E9}" => '3',
        "\u{09EA}" => '4',
        "\u{09EB}" => '5',
        "\u{09EC}" => '6',
        "\u{09ED}" => '7',
        "\u{09EE}" => '8',
        "\u{09EF}" => '9',
    ];

    /**
     * Whole tokens that carry no product meaning on their own - filler
     * words, possessive/measure suffixes typed as their own token, and
     * "how much / where / what" chatter around a product name. Dropped by
     * queryTokens() only; tokens() keeps them, since the index still needs
     * to match a catalogue description that happens to contain one.
     */
    public const FILLERS = [
        'er', 'r', 'ta', 'ti', 'ar', 'and', 'the', 'for', 'of',
        'price', 'dam', 'koto', 'kinbo', 'kinte', 'chai', 'lagbe', 'ki', 'kon',
    ];

    /**
     * Banglish spelling => English word(s) it means. Looked up by sound
     * key plus Levenshtein distance (see translations()), not by this
     * spelling directly, so any close-enough Banglish respelling of the
     * same sound finds the same words.
     */
    public const TRANSLATIONS = [
        'shaban' => ['soap'],
        'tel' => ['oil'],
        'chul' => ['hair'],
        'mukh' => ['face'],
        'thot' => ['lip'],
        'chokh' => ['eye'],
        'dat' => ['tooth'],
        'shorir' => ['body'],
        'tok' => ['skin'],
        'chele' => ['men'],
        'baccha' => ['baby'],
        'bachcha' => ['baby'],
        'shishu' => ['baby'],
        'sugondhi' => ['perfume'],
        'forsha' => ['fair', 'whitening', 'brightening'],
        'phorsa' => ['fair', 'whitening', 'brightening'],
        'bron' => ['acne', 'pimple'],
        'dag' => ['spot'],
        'rod' => ['sun'],
        'khushki' => ['dandruff'],
        'shushko' => ['dry'],
        'toilakto' => ['oily'],
        'gosol' => ['bath', 'shower'],
    ];

    /**
     * Lazily built, once per process: SoundKey::of(spelling) => every
     * TRANSLATIONS spelling that shares that key, with its words. A query
     * form's Levenshtein distance to each of these spellings decides which
     * of them actually count as a match (see translations()).
     *
     * @var array<string, array<string, list<string>>>|null
     */
    private static ?array $translationsByKey = null;

    public static function normalize(string $text): string
    {
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $text = mb_strtolower($text);
        $text = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $text);
        $text = strtr($text, self::BANGLA_DIGITS);
        $text = BanglaTransliterator::toLatin($text);
        $text = str_replace(["'", '’', '‘'], '', $text);
        $text = Str::ascii($text);
        $text = preg_replace('/[^a-z0-9]+/u', ' ', $text);
        $text = preg_replace('/(?<=[a-z])(?=[0-9])|(?<=[0-9])(?=[a-z])/', ' ', $text);
        $text = trim(preg_replace('/\s+/', ' ', $text));

        return $text;
    }

    /**
     * @return list<string>
     */
    public static function tokens(string $text): array
    {
        $tokens = explode(' ', self::normalize($text));

        return array_values(array_filter($tokens, static fn (string $token): bool => $token !== ''));
    }

    /**
     * @return list<string>
     */
    public static function queryTokens(string $text): array
    {
        $tokens = self::tokens(mb_substr($text, 0, 200));
        $tokens = array_values(array_diff($tokens, self::FILLERS));

        return array_slice($tokens, 0, 12);
    }

    /**
     * @return list<string>
     */
    public static function translations(string $token): array
    {
        $forms = [$token];

        $length = strlen($token);

        if ($length > 4 && str_ends_with($token, 'er')) {
            $forms[] = substr($token, 0, -2);
        }

        if ($length > 3 && str_ends_with($token, 'r')) {
            $forms[] = substr($token, 0, -1);
        }

        $map = self::translationsByKey();

        foreach ($forms as $form) {
            $spellings = $map[SoundKey::of($form)] ?? null;
            if ($spellings === null) {
                continue;
            }

            $limit = strlen($form) >= 5 ? 2 : 1;
            $hit = [];
            foreach ($spellings as $spelling => $words) {
                if (levenshtein($form, $spelling) <= $limit) {
                    $hit = array_values(array_unique(array_merge($hit, $words)));
                }
            }

            if ($hit !== []) {
                return $hit;
            }
        }

        return [];
    }

    /**
     * @return array<string, array<string, list<string>>>
     */
    private static function translationsByKey(): array
    {
        if (self::$translationsByKey === null) {
            $map = [];
            foreach (self::TRANSLATIONS as $spelling => $words) {
                $map[SoundKey::of($spelling)][$spelling] = $words;
            }
            self::$translationsByKey = $map;
        }

        return self::$translationsByKey;
    }
}
