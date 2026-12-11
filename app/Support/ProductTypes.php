<?php

namespace App\Support;

/**
 * What kind of thing a product is, read from its name.
 *
 * One registry feeds four readers: `seo:generate` (the type's definition and
 * usage note become the generated text), the product page's fact table and
 * questions, the /product-type and /concern landing pages, and navigation.
 * Entries are ordered so a specific type wins over a generic word: "lip
 * balm" before anything with "cream", "sunscreen" before "cream", "hair
 * mask" before "mask". The first type whose pattern matches is the type;
 * every concern whose pattern matches is a concern.
 *
 * Usage notes are generic to the type ("apply sunscreen before going out"),
 * never a claim about a specific product, because an answer engine will
 * quote them under the product's name.
 *
 * `page` is false for a type whose topic already has a category page
 * (/product-category/sunscreen, /moisturizer, /mask): it still describes
 * products, but never gets a landing page that would compete with the
 * category's.
 */
class ProductTypes
{
    private const TYPES = [
        'sunscreen' => [
            'name' => 'Sunscreen', 'category' => 'sunscreen', 'page' => false, 'step' => 'sunscreen',
            'patterns' => ['sunscreen', 'sun ?screen', 'sunblock', 'sun block', 'spf ?\d+', 'uv protect\w*'],
            'definition' => 'a sunscreen that shields the skin from the sun\'s UVA and UVB rays',
            'usage' => 'Apply it as the last skincare step about 15 minutes before going out, and reapply every two to three hours when you stay in the sun.',
        ],
        'makeup-remover' => [
            'name' => 'Makeup Remover', 'category' => 'make-up', 'page' => true,
            'patterns' => ['makeup remover', 'make ?up remover', 'micellar', 'cleansing water', 'remover wipes'],
            'definition' => 'a makeup remover that lifts makeup and sunscreen off the skin before washing',
            'usage' => 'Use it on a cotton pad or your hands as the first step at night, then wash the face as usual.',
        ],
        'face-wash' => [
            'name' => 'Face Wash', 'category' => 'skin-care', 'page' => true, 'step' => 'cleanser',
            'patterns' => ['face ?wash', 'facial cleanser', 'foaming cleanser', 'cleanser', 'cleansing foam', 'cleansing gel', 'cleansing balm', 'cleansing oil'],
            'definition' => 'a face wash used to clean the skin of dirt, oil and sweat',
            'usage' => 'Wet the face, work a small amount into a lather for about a minute, rinse with water and pat dry; morning and night.',
        ],
        'toner' => [
            'name' => 'Toner', 'category' => 'skin-care', 'page' => true, 'step' => 'treatment',
            'patterns' => ['toner', 'toning pad\w*', 'calming pad\w*'],
            'definition' => 'a toner applied after cleansing to refresh and prepare the skin',
            'usage' => 'Apply it to clean skin with a cotton pad or your palms before serum and moisturizer.',
        ],
        'serum' => [
            'name' => 'Serum', 'category' => 'skin-care', 'page' => true, 'step' => 'treatment',
            'patterns' => ['serum', 'essence', 'ampoule'],
            'definition' => 'a serum, a light leave-on treatment applied after toner',
            'usage' => 'Press a few drops into clean, toned skin and follow with moisturizer; most serums suit morning and night use.',
        ],
        'eye-cream' => [
            'name' => 'Eye Cream', 'category' => 'skin-care', 'page' => true,
            'patterns' => ['eye cream', 'eye gel', 'under ?eye'],
            'definition' => 'an eye cream made for the thin skin around the eyes',
            'usage' => 'Dab a rice-grain amount around the orbital bone with the ring finger, morning and night.',
        ],
        'lip-balm' => [
            'name' => 'Lip Balm', 'category' => 'lip-care', 'page' => true,
            'patterns' => ['lip balm', 'lip mask', 'lip scrub', 'lip oil'],
            'definition' => 'a lip care product that keeps the lips soft and moisturised',
            'usage' => 'Apply it to the lips whenever they feel dry, and before bed.',
        ],
        'lipstick' => [
            'name' => 'Lipstick', 'category' => 'lip-care', 'page' => true,
            'patterns' => ['lipstick', 'lip tint', 'lip gloss', 'liquid lip\w*', 'lip liner', 'lip crayon'],
            'definition' => 'a lip colour product',
            'usage' => 'Apply it to clean, dry lips; a lip balm underneath helps with a matte formula.',
        ],
        'shampoo' => [
            'name' => 'Shampoo', 'category' => 'hair-care', 'page' => true, 'step' => 'shampoo',
            'patterns' => ['shampoo'],
            'definition' => 'a shampoo that cleans the hair and scalp',
            'usage' => 'Massage it into wet hair and the scalp, rinse well, and follow with conditioner.',
        ],
        'conditioner' => [
            'name' => 'Conditioner', 'category' => 'hair-care', 'page' => true, 'step' => 'conditioner',
            'patterns' => ['conditioner'],
            'definition' => 'a hair conditioner used after shampoo to soften and detangle the hair',
            'usage' => 'Apply it to the lengths and ends of washed hair, leave for one to two minutes and rinse.',
        ],
        'hair-oil' => [
            'name' => 'Hair Oil & Treatment', 'category' => 'hair-care', 'page' => true, 'step' => 'hair-oil',
            'patterns' => ['hair oil', 'hair serum', 'hair mask', 'hair treatment', 'hair tonic'],
            'definition' => 'a hair oil or treatment used between washes to nourish the hair',
            'usage' => 'Work a small amount through the lengths of the hair; an oil or mask can be left on before washing.',
        ],
        'hair-color' => [
            'name' => 'Hair Colour', 'category' => 'hair-care', 'page' => true,
            'patterns' => ['hair colou?r', 'hair dye', 'henna'],
            'definition' => 'a hair colour product',
            'usage' => null,
        ],
        'sheet-mask' => [
            'name' => 'Face Mask', 'category' => 'mask', 'page' => false,
            'patterns' => ['sheet mask', 'face mask', 'facial mask', 'sleeping mask', 'clay mask', 'mud mask', 'peel ?off mask', 'mask pack', 'mask'],
            'definition' => 'a face mask used once or twice a week for extra care',
            'usage' => 'Apply it to clean skin, leave it on for the time stated on the pack, then remove or rinse as directed.',
        ],
        'scrub' => [
            'name' => 'Scrub', 'category' => 'skin-care', 'page' => true,
            'patterns' => ['scrub', 'exfoliat\w*', 'peeling gel'],
            'definition' => 'an exfoliating scrub that removes dead skin cells',
            'usage' => 'Massage it gently onto damp skin once or twice a week and rinse off.',
        ],
        'moisturizer' => [
            'name' => 'Moisturizer', 'category' => 'moisturizer', 'page' => false, 'step' => 'moisturizer',
            'patterns' => ['moistur\w*', 'face cream', 'night cream', 'day cream', 'gel cream', 'hydrating cream', 'cr[eè]me'],
            'definition' => 'a moisturizer that keeps the skin hydrated',
            'usage' => 'Apply it to clean skin after serum, morning and night; in the morning follow with sunscreen.',
        ],
        'face-mist' => [
            'name' => 'Face Mist', 'category' => 'skin-care', 'page' => true,
            'patterns' => ['face mist', 'facial mist', 'setting spray', 'fixing mist'],
            'definition' => 'a face mist sprayed on to refresh the skin or set makeup',
            'usage' => 'Hold it about 20 cm from the face and mist lightly whenever the skin or makeup needs refreshing.',
        ],
        'body-lotion' => [
            'name' => 'Body Lotion', 'category' => 'personal-care', 'page' => true,
            'patterns' => ['body lotion', 'body cream', 'body butter', 'body milk', 'hand cream', 'hand & body'],
            'definition' => 'a body lotion that moisturises the skin of the body',
            'usage' => 'Smooth it over the body after a shower while the skin is still slightly damp.',
        ],
        'body-wash' => [
            'name' => 'Body Wash', 'category' => 'personal-care', 'page' => true,
            'patterns' => ['body wash', 'shower gel', 'shower cream', 'bath gel'],
            'definition' => 'a body wash used in the shower instead of soap',
            'usage' => 'Lather a small amount on a loofah or your hands, wash and rinse.',
        ],
        'soap' => [
            'name' => 'Soap', 'category' => 'personal-care', 'page' => true,
            'patterns' => ['soap', 'beauty bar', 'bathing bar'],
            'definition' => 'a bar soap for washing',
            'usage' => null,
        ],
        'deodorant' => [
            'name' => 'Deodorant', 'category' => 'personal-care', 'page' => true,
            'patterns' => ['deodorant', 'deo\b', 'roll ?on', 'body spray', 'antiperspirant'],
            'definition' => 'a deodorant or body spray that controls odour',
            'usage' => 'Apply it to clean, dry underarms; a body spray can also be used over clothes.',
        ],
        'perfume' => [
            'name' => 'Perfume', 'category' => 'fragrance', 'page' => true,
            'patterns' => ['perfume', 'eau de parfum', 'eau de toilette', 'eau de cologne', 'cologne', '\bedp\b', '\bedt\b', 'attar', 'fragrance mist', 'body mist'],
            'definition' => 'a fragrance',
            'usage' => 'Spray it on pulse points such as the wrists and neck; it lasts longer on moisturised skin.',
        ],
        'foundation' => [
            'name' => 'Foundation', 'category' => 'make-up', 'page' => true,
            'patterns' => ['foundation', 'bb cream', 'cc cream', 'cushion'],
            'definition' => 'a foundation or base makeup that evens out the skin tone',
            'usage' => 'Apply it to moisturised skin with a sponge, brush or fingers and blend outwards.',
        ],
        'primer' => [
            'name' => 'Primer', 'category' => 'make-up', 'page' => true,
            'patterns' => ['primer'],
            'definition' => 'a makeup primer applied before foundation',
            'usage' => 'Smooth a pea-sized amount over moisturised skin and let it set for a minute before foundation.',
        ],
        'concealer' => [
            'name' => 'Concealer', 'category' => 'make-up', 'page' => true,
            'patterns' => ['concealer', 'corrector'],
            'definition' => 'a concealer that covers dark circles and spots',
            'usage' => 'Dab it where cover is needed and blend the edges with a fingertip or sponge.',
        ],
        'face-powder' => [
            'name' => 'Face Powder', 'category' => 'make-up', 'page' => true,
            'patterns' => ['loose powder', 'compact powder', 'pressed powder', 'setting powder', 'face powder', 'translucent powder'],
            'definition' => 'a face powder that sets makeup and controls shine',
            'usage' => 'Press it lightly over foundation with a puff or brush.',
        ],
        'mascara' => [
            'name' => 'Mascara', 'category' => 'make-up', 'page' => true,
            'patterns' => ['mascara'],
            'definition' => 'a mascara for the lashes',
            'usage' => 'Wiggle the wand from the roots to the tips of the lashes; add a second coat once the first is dry.',
        ],
        'eyeliner' => [
            'name' => 'Eyeliner', 'category' => 'make-up', 'page' => true,
            'patterns' => ['eyeliner', 'eye liner', 'kajal', 'kohl'],
            'definition' => 'an eyeliner or kajal',
            'usage' => 'Draw along the lash line from the inner to the outer corner.',
        ],
        'eyeshadow' => [
            'name' => 'Eyeshadow', 'category' => 'make-up', 'page' => true,
            'patterns' => ['eyeshadow', 'eye shadow', 'shadow palette'],
            'definition' => 'an eyeshadow',
            'usage' => 'Apply it to the lid with a brush and blend upwards; a primer helps it last.',
        ],
        'blush' => [
            'name' => 'Blush & Highlighter', 'category' => 'make-up', 'page' => true,
            'patterns' => ['blush', 'highlighter', 'contour', 'bronzer'],
            'definition' => 'a blush, highlighter or contour product for the cheeks',
            'usage' => 'Apply it to the cheeks with a brush and blend well.',
        ],
        'nail-polish' => [
            'name' => 'Nail Polish', 'category' => 'make-up', 'page' => true,
            'patterns' => ['nail polish', 'nail paint', 'nail enamel', 'nail colou?r'],
            'definition' => 'a nail polish',
            'usage' => null,
        ],
        'oral-care' => [
            'name' => 'Oral Care', 'category' => 'personal-care', 'page' => true,
            'patterns' => ['toothpaste', 'tooth paste', 'mouthwash', 'mouth wash', 'toothbrush'],
            'definition' => 'an oral care product',
            'usage' => null,
        ],
        'shaving' => [
            'name' => 'Shaving & Grooming', 'category' => 'men-care', 'page' => true,
            'patterns' => ['razor', 'shaving', 'after ?shave', 'beard oil', 'trimmer'],
            'definition' => 'a shaving or grooming product',
            'usage' => null,
        ],
        'wipes' => [
            'name' => 'Wipes & Pads', 'category' => 'accessories', 'page' => true,
            'patterns' => ['wipes', 'cotton pads?', 'cotton buds?', 'tissue', 'puff\b'],
            'definition' => 'a wipe, pad or similar everyday accessory',
            'usage' => null,
        ],
    ];

    private const CONCERNS = [
        'acne' => [
            'name' => 'Acne & Pimples', 'category' => 'skin-care', 'page' => true,
            'patterns' => ['acne', 'pimple\w*', 'blemish\w*', 'anti[- ]?acne', 'salicylic', 'tea tree'],
            'definition' => 'made for skin that gets pimples and breakouts',
        ],
        'brightening' => [
            'name' => 'Brightening & Whitening', 'category' => 'skin-care', 'page' => true,
            'patterns' => ['brighten\w*', 'whiten\w*', 'glow\w*', 'radian\w*', 'vitamin c', 'niacinamide', 'dark spot\w*', 'pigmentation'],
            'definition' => 'made to brighten the skin and even out its tone',
        ],
        'anti-aging' => [
            'name' => 'Anti-Aging', 'category' => 'skin-care', 'page' => true,
            'patterns' => ['anti[- ]?ag\w*', 'wrinkle\w*', 'retinol', 'collagen', 'peptide\w*', 'firming', 'lifting'],
            'definition' => 'made to soften the look of fine lines and keep the skin firm',
        ],
        'hydration' => [
            'name' => 'Hydration & Dry Skin', 'category' => 'skin-care', 'page' => true,
            'patterns' => ['hydrat\w*', 'moisturi[sz]ing', 'dry skin', 'hyaluronic', 'ceramide\w*', 'deep hydration'],
            'definition' => 'made for dry skin that needs moisture',
        ],
        'oil-control' => [
            'name' => 'Oil Control', 'category' => 'skin-care', 'page' => true,
            'patterns' => ['oil[- ]?control', 'oily skin', 'mattif\w*', 'matte', 'sebum', 'pore\w*'],
            'definition' => 'made for oily skin and visible pores',
        ],
        'soothing' => [
            'name' => 'Sensitive & Soothing', 'category' => 'skin-care', 'page' => true,
            'patterns' => ['sooth\w*', 'calming', 'sensitive', 'centella', 'cica\b', 'aloe', 'redness'],
            'definition' => 'made to calm sensitive or irritated skin',
        ],
        'hair-fall' => [
            'name' => 'Hair Fall', 'category' => 'hair-care', 'page' => true,
            'patterns' => ['hair ?fall', 'hairfall', 'anti[- ]?hair ?fall', 'hair growth', 'thinning'],
            'definition' => 'made for hair that is falling or thinning',
        ],
        'dandruff' => [
            'name' => 'Dandruff', 'category' => 'hair-care', 'page' => true,
            'patterns' => ['dandruff', 'anti[- ]?dandruff', 'scalp'],
            'definition' => 'made for a flaky or itchy scalp',
        ],
        'sun-protection' => [
            'name' => 'Sun Protection', 'category' => 'sunscreen', 'page' => false,
            'patterns' => ['spf ?\d+', '\bpa\+', 'uv\b', 'sunscreen', 'sunblock'],
            'definition' => 'made to protect the skin from the sun',
        ],
    ];

    /** @var array<string,string> slug => compiled regex, built once */
    private static array $compiled = [];

    /** @return array<string,array<string,mixed>> */
    public static function types(): array
    {
        return self::withSlugs(self::TYPES);
    }

    /** @return array<string,array<string,mixed>> */
    public static function concerns(): array
    {
        return self::withSlugs(self::CONCERNS);
    }

    public static function type(string $slug): ?array
    {
        return self::types()[$slug] ?? null;
    }

    public static function concern(string $slug): ?array
    {
        return self::concerns()[$slug] ?? null;
    }

    /**
     * The types that fill one step of the adviser's routines ("cleanser",
     * "treatment", "shampoo" ...), read from each type's `step`. A new type
     * joins a routine by getting a `step` above, not by code in the adviser.
     *
     * @return array<int,string> type slugs, in registry order
     */
    public static function stepTypes(string $step): array
    {
        return array_keys(array_filter(self::TYPES, fn (array $type) => ($type['step'] ?? null) === $step));
    }

    /** The first type whose pattern matches the name, or null. */
    public static function matchType(string $name): ?string
    {
        $name = SeoSchema::cleanName($name);

        foreach (array_keys(self::TYPES) as $slug) {
            if (preg_match(self::regex('type', $slug, self::TYPES[$slug]['patterns']), $name)) {
                return $slug;
            }
        }

        return null;
    }

    /** Every concern whose pattern matches the name, in registry order. */
    public static function matchConcerns(string $name): array
    {
        $name  = SeoSchema::cleanName($name);
        $found = [];

        foreach (array_keys(self::CONCERNS) as $slug) {
            if (preg_match(self::regex('concern', $slug, self::CONCERNS[$slug]['patterns']), $name)) {
                $found[] = $slug;
            }
        }

        return $found;
    }

    /**
     * Every concern a longer piece of text states, in registry order.
     *
     * `seo:generate` uses this over a haystack of the product's name, the SEO
     * description a PERSON wrote for it, its category and its type, because a
     * name alone said the concern for only a few dozen products in a catalogue
     * of fifteen hundred. The name-only matchConcerns() above stays as it is:
     * everything that renders a live page reads that one.
     *
     * A match the sentence rules out ("non-acne", "not for acne-prone skin",
     * "without salicylic acid", "acne-free") does not count.
     */
    public static function matchConcernsIn(string $haystack): array
    {
        $haystack = SeoSchema::cleanName($haystack);
        $found    = [];

        foreach (array_keys(self::CONCERNS) as $slug) {
            $regex = self::regex('concern', $slug, self::CONCERNS[$slug]['patterns']);

            if (!preg_match_all($regex, $haystack, $matches, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            foreach ($matches[0] as $match) {
                if (!self::ruledOut($haystack, (int) $match[1], strlen((string) $match[0]))) {
                    $found[] = $slug;
                    break;
                }
            }
        }

        return $found;
    }

    /** Is this match inside a phrase that denies it? */
    private static function ruledOut(string $haystack, int $offset, int $length): bool
    {
        // "not for acne", "non-acne", "without salicylic", "free of tea tree":
        // the negation, then at most one filler word, then the match.
        $before = substr($haystack, max(0, $offset - 40), min($offset, 40));

        if (preg_match('/\b(?:not|non|no|never|without|avoid|avoids|except|excluding)\b[\s\-–—]*(?:of|from|for|to|the|a|an|any|suitable|recommended)?[\s\-–—]*$/iu', $before)) {
            return true;
        }

        // "free OF tea tree", "free FROM salicylic acid" deny the ingredient;
        // "fragrance free FOR sensitive skin" states who the product is for,
        // which is the commonest sentence in the catalogue.
        if (preg_match('/\bfree\b[\s\-–—]*(?:of|from)[\s\-–—]*$/iu', $before)) {
            return true;
        }

        // "acne-free", "oil free".
        return (bool) preg_match('/^[\s\-–—]*free\b/iu', substr($haystack, $offset + $length, 10));
    }

    /** ",acne,soothing," for the products.seo_concerns column; null for none. */
    public static function encodeConcerns(array $slugs): ?string
    {
        $slugs = array_values(array_unique(array_filter(array_map('strval', $slugs), 'strlen')));

        return $slugs === [] ? null : ',' . implode(',', $slugs) . ',';
    }

    /** @return string[] */
    public static function decodeConcerns(?string $stored): array
    {
        return array_values(array_filter(explode(',', (string) $stored), 'strlen'));
    }

    private static function withSlugs(array $entries): array
    {
        $out = [];

        foreach ($entries as $slug => $entry) {
            // Union keeps the LEFT operand's values: the entry first, then the
            // defaults, or every usage note would be replaced by null.
            $out[$slug] = $entry + ['slug' => $slug, 'usage' => null];
        }

        return $out;
    }

    private static function regex(string $kind, string $slug, array $patterns): string
    {
        $key = $kind . ':' . $slug;

        return self::$compiled[$key] ??= '/\b(?:' . implode('|', $patterns) . ')\b/iu';
    }
}
