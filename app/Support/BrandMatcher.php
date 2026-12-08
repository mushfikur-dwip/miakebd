<?php

namespace App\Support;

/**
 * Finds the brand a product name states.
 *
 * Shared by `brands:backfill` (which attaches the brand row) and
 * `ProductNameFacts` (which writes it into generated text), so the two can
 * never disagree about whose product something is. Suglow is the retailer,
 * never a brand, and is deliberately absent from the list.
 *
 * Three sources of candidates, longest name first so "Nivea Men" beats
 * "Nivea": the shop's own brand rows, the KNOWN list below, and ALIASES for
 * the spellings product names use ("Cera Ve", "Dot and Key", "POND'S"). A
 * shop row's own spelling always wins over the list's, because that is the
 * name the brand page already carries.
 *
 * A known brand matches anywhere in the name ("... Loose Powder by Sheglam");
 * a brand that is also an ordinary word (Simple, Clear, Plum) only when the
 * name starts with it, or "Oil Clear Face Wash" would belong to Clear. A
 * brand the shop added itself but the list does not know matches only at
 * the start, the conservative rule the backfill always had.
 */
class BrandMatcher
{
    /** Brands seen in the catalogue. Grow this list; never add Suglow. */
    public const KNOWN = [
        'Nivea', 'Nivea Men', 'Dove', 'Garnier', 'Garnier Men', 'Vaseline', 'CeraVe', 'Fogg', 'Lotus',
        'Enchanteur', 'Bioaqua', 'Sadoer', 'Sunsilk', 'Pantene', "Johnson's", 'Skin1004', 'JJ White',
        'Himalaya', "Pond's", "L'Oreal", 'Neutrogena', 'Olay', 'Clean & Clear', 'Head & Shoulders',
        'Rexona', 'Lux', 'Parachute', 'Meril', 'Kumarika', 'Emami', 'Fair & Lovely', 'Glow & Lovely',
        'Simple', 'St. Ives', 'Aveeno', 'Cetaphil', 'Eucerin', 'Bioderma', 'The Ordinary', 'Some By Mi',
        'Cosrx', 'Innisfree', 'Laneige', 'Sheglam', 'MARS', 'Swiss Beauty', 'Imagic', 'Beauty Glazed',
        'Dot & Key', 'Maybelline', 'Purito', 'Medicube', 'Beauty of Joseon', 'Anua', 'iUNIK', 'Hyaluvita',
        'Royal Mirage', "L'affair", 'Boroline', 'Colgate', 'Centella', 'Lavino', 'Wild Stone', 'Axis-Y',
        'Arencia', 'APLB', 'Care:Nel', 'Cappuvini', 'Chemist at Play', 'Gatsby', 'Yardley', 'Watsons',
        '3W Clinic', 'Citra', 'Insight', 'Kojie San', 'Numbuzin', 'Torriden', 'Round Lab', 'Isntree',
        'Mixsoon', 'Tocobo', 'Haruharu', 'Dr.Jart', 'Missha', 'Etude', 'Tony Moly', 'Nature Republic',
        'Mamaearth', 'Plum', 'Minimalist', 'Lakme', 'Nykaa', 'Pears', 'Dettol', 'Lifebuoy', 'Closeup',
        'Sensodyne', 'Oral-B', 'Gillette', 'Patanjali', 'Wow Skin Science', 'The Body Shop', 'Engage',
        'Denver', 'Axe', 'Secret Temptation', 'Bella Vita', 'Hemani', 'Laikou', 'Hchana', 'Oh My',
        'Tresemme', 'Clear', 'Wish Care', 'ANAKKU', 'BabyBoo', 'Bob', 'Bribrib',
        'Cadbury', 'Listerine', 'Sebamed', 'Vit', 'Hemani', 'Kiss Beauty', 'Milani', 'Revlon', 'Flormar',
        'Huda Beauty', 'NYX', 'Wet n Wild', 'Essence', 'Catrice', 'Makeup Revolution', 'Zaron',
    ];

    /** Spellings product names use, normalised, mapped to the KNOWN name. */
    public const ALIASES = [
        'cera ve'            => 'CeraVe',
        'dot and key'        => 'Dot & Key',
        'dot & key'          => 'Dot & Key',
        'ponds'              => "Pond's",
        'loreal'             => "L'Oreal",
        'l oreal'            => "L'Oreal",
        'iunik'              => 'iUNIK',
        'i unik'             => 'iUNIK',
        'beauty glaze'       => 'Beauty Glazed',
        'johnsons'           => "Johnson's",
        'johnson'            => "Johnson's",
        'bodyshop'           => 'The Body Shop',
        'body shop'          => 'The Body Shop',
        'care nel'           => 'Care:Nel',
        'carenel'            => 'Care:Nel',
        'wishcare'           => 'Wish Care',
        'head and shoulders' => 'Head & Shoulders',
        'clean and clear'    => 'Clean & Clear',
        'fair and lovely'    => 'Fair & Lovely',
        'glow and lovely'    => 'Glow & Lovely',
        'st ives'            => 'St. Ives',
        'dr jart'            => 'Dr.Jart',
        'drjart'             => 'Dr.Jart',
        'tonymoly'           => 'Tony Moly',
        'axis y'             => 'Axis-Y',
        'axisy'              => 'Axis-Y',
        'oralb'              => 'Oral-B',
        'cadbary'            => 'Cadbury',
        'listering'          => 'Listerine',
        'seba med'           => 'Sebamed',
        'laiko'              => 'Laikou',
        'swissbeauty'        => 'Swiss Beauty',
        'beautyglazed'       => 'Beauty Glazed',
        'the ordinary'       => 'The Ordinary',
        'ordinary'           => 'The Ordinary',
    ];

    /** Brands that are also ordinary words: only when the name starts with them. */
    public const START_ONLY = [
        'Simple', 'Clear', 'Plum', 'Insight', 'Lotus', 'Engage', 'Denver', 'Axe', 'Citra', 'Oh My',
        // "Madagascar Centella" is Skin1004's product line, not a brand, and
        // "centella" mid-name is an ingredient: neither names a brand.
        'Pears', 'Closeup', 'Minimalist', 'Essence', 'Centella', 'Vit', 'Bob',
        'Lux', 'Meril', 'Secret Temptation', 'Clean & Clear',
    ];

    /** "POND'S", "Pond’s" and "ponds" all become "ponds"; "Care:Nel" becomes "care nel". */
    public static function normalise(string $value): string
    {
        $value = mb_strtolower(str_replace(["'", '’', '`'], '', $value));
        $value = preg_replace('/[^a-z0-9&]+/u', ' ', $value);

        return trim(preg_replace('/\s+/', ' ', $value));
    }

    /**
     * Every spelling that names a brand, longest first.
     *
     * @param  array<int,string>  $existingNames  the shop's own brand names
     * @return array<string,array{name: string, anywhere: bool}> normalised key => canonical name and whether it may sit mid-name
     */
    public static function candidates(array $existingNames): array
    {
        $existing = [];
        foreach ($existingNames as $name) {
            $key = self::normalise((string) $name);
            if ($key !== '' && !isset($existing[$key])) {
                $existing[$key] = (string) $name;
            }
        }

        $known = [];
        foreach (self::KNOWN as $name) {
            $known[self::normalise($name)] = $name;
        }
        $startOnly = array_map([self::class, 'normalise'], self::START_ONLY);

        $candidates = [];
        foreach ($existing as $key => $name) {
            $candidates[$key] = ['name' => $name, 'anywhere' => isset($known[$key]) && !in_array($key, $startOnly, true)];
        }
        foreach ($known as $key => $name) {
            if (!isset($candidates[$key])) {
                $candidates[$key] = ['name' => $name, 'anywhere' => !in_array($key, $startOnly, true)];
            }
        }

        // An alias and its canonical name are one brand: whichever spelling
        // the shop already uses names both.
        foreach (self::ALIASES as $aliasKey => $canonical) {
            $canonicalKey = self::normalise($canonical);
            $resolved     = $existing[$aliasKey] ?? $existing[$canonicalKey] ?? $canonical;
            $anywhere     = $candidates[$canonicalKey]['anywhere'] ?? !in_array($canonicalKey, $startOnly, true);

            foreach ([$aliasKey, $canonicalKey] as $key) {
                if (!isset($existing[$key])) {
                    $candidates[$key] = ['name' => $resolved, 'anywhere' => $anywhere];
                } else {
                    $candidates[$key]['name'] = $resolved;
                }
            }
        }

        uksort($candidates, fn ($a, $b) => strlen(str_replace(' ', '', $b)) <=> strlen(str_replace(' ', '', $a)));

        return $candidates;
    }

    /**
     * The canonical brand named in a product name, or null.
     *
     * @param  array<string,array{name: string, anywhere: bool}>  $candidates  from candidates()
     */
    public static function match(string $productName, array $candidates): ?string
    {
        $words = array_values(array_filter(explode(' ', self::normalise($productName)), 'strlen'));

        if ($words === []) {
            return null;
        }

        // At the start: "Cera Ve Foaming" matches "cerave" once the words are
        // run together, which is how most names begin.
        foreach ($candidates as $key => $brand) {
            $needle = str_replace(' ', '', $key);
            $joined = '';
            foreach ($words as $word) {
                $joined .= $word;
                if (strlen($joined) >= strlen($needle)) {
                    break;
                }
            }
            if ($joined === $needle) {
                return $brand['name'];
            }
        }

        $haystack = ' ' . implode(' ', $words) . ' ';
        foreach ($candidates as $key => $brand) {
            if ($brand['anywhere'] && str_contains($haystack, ' ' . $key . ' ')) {
                return $brand['name'];
            }
        }

        return null;
    }
}
