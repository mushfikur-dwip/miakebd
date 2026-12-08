<?php

namespace App\Support\Search;

/**
 * The Banglish sound key: different spellings of the same sound collapse to
 * the same key, so a catalogue token spelled "shampoo" and a customer's
 * typed "sampu" can be matched by equality once both are reduced to "smp".
 *
 * The second building block of Bangla/Banglish product search. Task 1
 * (BanglaTransliterator) turns Bangla script into a Latin spelling; Task 3
 * calls SoundKey::of() on every token - both the transliterated query and
 * the catalogue's own Banglish text - so spelling differences that remain
 * within the Latin alphabet wash out before tokens are compared.
 *
 * Three steps, run in order:
 *  1. Spelling to sound: a fixed sequence of string replacements folds
 *     digraphs that spell one sound several ways ("sh"/"ch" -> "s", "ph" ->
 *     "f", "tion"/"sion" -> "shon", ...), then two context-sensitive rules
 *     fold soft "g"/"c" the way English spelling does ("gel" -> "jel",
 *     "cerave" -> "serave") while leaving hard "g"/"c" to the elsewhere
 *     rule ("garnier" keeps its "g", "cream" -> "k").
 *  2. The first letter is kept as-is, except an initial vowel, "y" or "w"
 *     becomes "a" - the vowel a customer actually types for an initial
 *     unstressed sound ("oil"/"yardley" -> "al"/"ardl...") - since which
 *     vowel letter opens a Banglish spelling varies more than the
 *     consonants that follow it. An initial "h" is a consonant here and is
 *     kept, not dropped.
 *  3. In the rest of the token, every "a e i o u y w h" is dropped (vowels
 *     are the least reliable part of a Banglish spelling, and "h" there is
 *     usually silent or decorative); the first letter and the survivors are
 *     joined; consecutive repeats of the same letter collapse to one.
 *
 * Returns '' for a token with no a-z letter once lowercased (digits only,
 * or empty).
 */
final class SoundKey
{
    /**
     * Digraph/letter spellings folded to one sound, applied IN THIS ORDER
     * as a sequence of replacements over the whole token: each rule sees
     * the output of the one before it. For example "lotion" becomes
     * "loshon" under the "tion" rule and then "loson" under the "sh" rule
     * two rules later - which is also why "ch" must fold to "s" here
     * before the single-letter "c" rule below ever runs ("champu" must not
     * see its "c" treated on its own).
     */
    private const SPELLING_TO_SOUND = [
        'tion' => 'shon',
        'sion' => 'shon',
        'ph' => 'f',
        'sh' => 's',
        'ch' => 's',
        'th' => 't',
        'dh' => 'd',
        'bh' => 'b',
        'kh' => 'k',
        'gh' => 'g',
        'jh' => 'j',
        'ck' => 'k',
        'q' => 'k',
        'x' => 'ks',
        'z' => 'j',
        'v' => 'b',
    ];

    /** The first letter folds to 'a': the vowels, plus the glides 'y' and 'w'. */
    private const FIRST_LETTER_TO_A = ['a', 'e', 'i', 'o', 'u', 'y', 'w'];

    /** Dropped from every letter but the first. */
    private const DROPPED_FROM_REST = ['a', 'e', 'i', 'o', 'u', 'y', 'w', 'h'];

    public static function of(string $token): string
    {
        $token = strtolower($token);

        if (! preg_match('/[a-z]/', $token)) {
            return '';
        }

        foreach (self::SPELLING_TO_SOUND as $spelling => $sound) {
            $token = str_replace($spelling, $sound, $token);
        }

        $token = preg_replace('/g(?=[ei])/', 'j', $token);
        $token = preg_replace('/c(?=[eiy])/', 's', $token);
        $token = str_replace('c', 'k', $token);

        $first = in_array($token[0], self::FIRST_LETTER_TO_A, true) ? 'a' : $token[0];
        $rest = str_replace(self::DROPPED_FROM_REST, '', substr($token, 1));

        return preg_replace('/(.)\1+/', '$1', $first.$rest);
    }
}
