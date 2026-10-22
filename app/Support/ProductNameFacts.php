<?php

namespace App\Support;

/**
 * The facts a product name states, and nothing more.
 *
 * Most of the catalogue was keyed in from the box: "Enchanteur Perfumed Body
 * Lotion 250ml (Charming) Made in Malaysia". That one line carries the brand,
 * the size, the origin and the variant, and the words say what kind of thing
 * it is. This reads those out so the generated text, the fact table and the
 * questions can state them, and never anything the name does not say.
 */
class ProductNameFacts
{
    private const COUNTRIES = [
        'south korea', 'korea', 'malaysia', 'thailand', 'indonesia', 'japan', 'india', 'china', 'bangladesh',
        'usa', 'united states', 'uk', 'united kingdom', 'england', 'france', 'germany', 'italy', 'spain',
        'pakistan', 'turkey', 'uae', 'dubai', 'vietnam', 'philippines', 'singapore', 'taiwan', 'hong kong',
        'australia', 'canada', 'egypt', 'saudi arabia', 'sri lanka', 'nepal', 'switzerland', 'netherlands',
        'poland', 'belgium', 'sweden',
    ];

    private const UPPERCASE_COUNTRIES = ['usa' => 'USA', 'uk' => 'UK', 'uae' => 'UAE', 'united states' => 'USA', 'united kingdom' => 'UK'];

    private const MEASURE = '(?<![\w.])(\d+(?:[.,]\d+)?)\s?(ml|l|g|gm|gms|kg|mg|oz)\b';
    private const MULTI   = '(?<![\w.])(\d+)\s?[x×]\s?(\d+(?:[.,]\d+)?)\s?(ml|l|g|gm|kg|oz)\b';
    private const COUNT   = '(?<![\w.])(\d+)\s?(pcs|pc|pieces|piece|pairs?|sheets?|tablets?|capsules?)\b';

    /** @var array<string,array> candidates per brand list, built once per list */
    private static array $candidates = [];

    /**
     * @param  array<int,string>  $brandNames  the shop's own brand names, for BrandMatcher
     * @return array{brand: ?string, size: ?string, origin: ?string, variant: ?string, audience: ?string, type: ?string, concerns: string[], clean_name: string}
     */
    public static function parse(string $name, array $brandNames = []): array
    {
        $clean = SeoSchema::cleanName($name);

        [$clean, $origin] = self::origin($clean);
        $clean = self::tidy($clean);

        return [
            'brand'      => BrandMatcher::match($clean, self::candidates($brandNames)),
            'size'       => self::size($clean),
            'origin'     => $origin,
            'variant'    => self::variant($clean),
            'audience'   => self::audience($clean),
            'type'       => ProductTypes::matchType($clean),
            'concerns'   => ProductTypes::matchConcerns($clean),
            'clean_name' => $clean,
        ];
    }

    /** @return array{0: string, 1: ?string} the name without the origin phrase, and the country */
    private static function origin(string $name): array
    {
        $countries = implode('|', array_map('preg_quote', self::COUNTRIES));

        if (!preg_match('/\s*[-–,|(]?\s*\b(?:made|manufactured|product)\s+(?:in|of)\s+(' . $countries . ')\b\)?/iu', $name, $match, PREG_OFFSET_CAPTURE)) {
            return [$name, null];
        }

        $country = mb_strtolower($match[1][0]);
        $label   = self::UPPERCASE_COUNTRIES[$country] ?? mb_convert_case($country, MB_CASE_TITLE, 'UTF-8');
        $without = substr($name, 0, $match[0][1]) . ' ' . substr($name, $match[0][1] + strlen($match[0][0]));

        return [$without, $label];
    }

    /** Doubled spaces, trailing separators and a digit glued to the last word ("premium0"). */
    private static function tidy(string $name): string
    {
        $name = preg_replace('/\s+/u', ' ', $name);
        $name = preg_replace('/(?<=\p{L})0+$/u', '', trim($name));

        return trim($name, " \t\n\r-–—|,:;");
    }

    private static function size(string $name): ?string
    {
        if (preg_match('/' . self::MULTI . '/iu', $name, $m)) {
            return $m[1] . 'x' . str_replace(',', '.', $m[2]) . strtolower($m[3]);
        }
        if (preg_match('/' . self::MEASURE . '/iu', $name, $m)) {
            return str_replace(',', '.', $m[1]) . strtolower($m[2]);
        }
        if (preg_match('/' . self::COUNT . '/iu', $name, $m)) {
            return $m[1] . ' ' . strtolower($m[2]);
        }

        return null;
    }

    /** Text in parentheses that is not a size: "(Charming)", never "(150ml)". */
    private static function variant(string $name): ?string
    {
        if (!preg_match_all('/\(([^()]+)\)/u', $name, $groups)) {
            return null;
        }

        foreach ($groups[1] as $inside) {
            $inside = trim($inside);
            if ($inside !== '' && self::size($inside) === null && !preg_match('/\b(?:made|manufactured)\s+in\b/iu', $inside)) {
                return $inside;
            }
        }

        return null;
    }

    private static function audience(string $name): ?string
    {
        $skin = '(?:normal|oily|dry|combination|sensitive|acne[- ]prone|all|mature|dull)';

        if (preg_match('/\b(for\s+(?:' . $skin . '(?:\s+(?:to|and|&)\s+' . $skin . ')?\s+skin(?:\s+types?)?|men|women|babies|baby|kids|children|unisex))\b/iu', $name, $m)) {
            return $m[1];
        }

        return null;
    }

    private static function candidates(array $brandNames): array
    {
        $key = md5(implode("\n", $brandNames));

        return self::$candidates[$key] ??= BrandMatcher::candidates($brandNames);
    }
}
