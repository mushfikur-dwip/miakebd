<?php

namespace App\Support\Search;

/**
 * Bangla script, letter by letter, into the Latin spelling a customer would
 * type for the same sound.
 *
 * The first building block of Bangla/Banglish product search: Task 3 calls
 * toLatin() on both a Bangla-script query and the catalogue's Banglish text
 * so the two can be compared, letting a customer typing "ক্রিম" find a
 * product whose name was only ever written as "Cream".
 *
 * One table, one sound each - this is not a full phonetic transliteration.
 * In particular there is no inherent-vowel insertion: a bare consonant with
 * no vowel sign of its own never gains an "o" it wasn't given.
 *
 * Two spellings are folded to one sound before the table is consulted:
 *  - য/ড/ঢ followed by the nukta (U+09BC) are the decomposed spelling of
 *    য়/ড়/ঢ়, and fold to that single code point.
 *  - হসন্ত + ব (ba-phala, ্ব) is a silent conjunct marker, not a "b" sound
 *    (ত্বক -> "tk", not "tbk"), and drops together with its hasanta.
 *  - হসন্ত + য (ya-phala, ্য) is a "y" glide, not an independent য's "j"
 *    (শ্যাম্পু -> "shyampu", not "shjampu"); it folds to the same য়/"y"
 *    as the nukta spelling above.
 *
 * Every other hasanta, and the chandrabindu, drop silently. Bangla digits
 * become ASCII digits, the danda becomes a space, and anything else - Latin
 * letters, spaces, punctuation - passes through unchanged.
 */
final class BanglaTransliterator
{
    /**
     * Bangla code point => lowercase Latin. Consonants, independent vowels,
     * vowel signs, digits, the danda (a space) and the marks that drop
     * silently (chandrabindu, hasanta), all as single code points: the
     * two-code-point spellings normalise to one of these before lookup.
     */
    private const MAP = [
        // Consonants
        "\u{0995}" => 'k',   // ক KA
        "\u{0996}" => 'kh',  // খ KHA
        "\u{0997}" => 'g',   // গ GA
        "\u{0998}" => 'gh',  // ঘ GHA
        "\u{0999}" => 'ng',  // ঙ NGA
        "\u{099A}" => 'ch',  // চ CA
        "\u{099B}" => 'chh', // ছ CHA
        "\u{099C}" => 'j',   // জ JA
        "\u{099D}" => 'jh',  // ঝ JHA
        "\u{099E}" => 'n',   // ঞ NYA
        "\u{099F}" => 't',   // ট TTA
        "\u{09A0}" => 'th',  // ঠ TTHA
        "\u{09A1}" => 'd',   // ড DDA
        "\u{09A2}" => 'dh',  // ঢ DDHA
        "\u{09A3}" => 'n',   // ণ NNA
        "\u{09A4}" => 't',   // ত TA
        "\u{09A5}" => 'th',  // থ THA
        "\u{09A6}" => 'd',   // দ DA
        "\u{09A7}" => 'dh',  // ধ DHA
        "\u{09A8}" => 'n',   // ন NA
        "\u{09AA}" => 'p',   // প PA
        "\u{09AB}" => 'ph',  // ফ PHA
        "\u{09AC}" => 'b',   // ব BA
        "\u{09AD}" => 'bh',  // ভ BHA
        "\u{09AE}" => 'm',   // ম MA
        "\u{09AF}" => 'j',   // য YA
        "\u{09B0}" => 'r',   // র RA
        "\u{09B2}" => 'l',   // ল LA
        "\u{09B6}" => 'sh',  // শ SHA
        "\u{09B7}" => 'sh',  // ষ SSA
        "\u{09B8}" => 's',   // স SA
        "\u{09B9}" => 'h',   // হ HA
        "\u{09DC}" => 'r',   // ড় RRA
        "\u{09DD}" => 'rh',  // ঢ় RHA
        "\u{09DF}" => 'y',   // য় YYA
        "\u{09CE}" => 't',   // ৎ KHANDA TA
        "\u{0982}" => 'ng',  // ং ANUSVARA
        "\u{0983}" => 'h',   // ঃ VISARGA

        // Independent vowels
        "\u{0985}" => 'o',   // অ A
        "\u{0986}" => 'a',   // আ AA
        "\u{0987}" => 'i',   // ই I
        "\u{0988}" => 'i',   // ঈ II
        "\u{0989}" => 'u',   // উ U
        "\u{098A}" => 'u',   // ঊ UU
        "\u{098B}" => 'ri',  // ঋ VOCALIC RR
        "\u{098F}" => 'e',   // এ E
        "\u{0990}" => 'oi',  // ঐ AI
        "\u{0993}" => 'o',   // ও O
        "\u{0994}" => 'ou',  // ঔ AU

        // Vowel signs (kar)
        "\u{09BE}" => 'a',   // া AA sign
        "\u{09BF}" => 'i',   // ি I sign
        "\u{09C0}" => 'i',   // ী II sign
        "\u{09C1}" => 'u',   // ু U sign
        "\u{09C2}" => 'u',   // ূ UU sign
        "\u{09C3}" => 'ri',  // ৃ VOCALIC RR sign
        "\u{09C7}" => 'e',   // ে E sign
        "\u{09C8}" => 'oi',  // ৈ AI sign
        "\u{09CB}" => 'o',   // ো O sign
        "\u{09CC}" => 'ou',  // ৌ AU sign

        // Digits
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

        // Danda -> space; chandrabindu and hasanta drop silently
        "\u{0964}" => ' ',
        "\u{0981}" => '',
        "\u{09CD}" => '',
    ];

    public static function toLatin(string $text): string
    {
        // Normalise the two-code-point spellings to the single code point
        // MAP above already knows, before the per-character walk:
        //   - য/ড/ঢ + nukta -> য়/ড়/ঢ় (decomposed nukta letters)
        //   - ্ব (ba-phala) -> dropped entirely, hasanta included
        //   - ্য (ya-phala) -> য়, the same "y" as the nukta spelling
        $text = str_replace(
            ["\u{09AF}\u{09BC}", "\u{09A1}\u{09BC}", "\u{09A2}\u{09BC}", "\u{09CD}\u{09AC}", "\u{09CD}\u{09AF}"],
            ["\u{09DF}", "\u{09DC}", "\u{09DD}", '', "\u{09DF}"],
            $text,
        );

        $result = '';
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) as $char) {
            $result .= self::MAP[$char] ?? $char;
        }

        return $result;
    }
}
