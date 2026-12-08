<?php

namespace App\Support;

/**
 * Where a brand comes from, for the five countries Suglow imports from.
 *
 * WHY THIS EXISTS: "Korean skincare" is how a large share of shoppers (and
 * the people asking an AI assistant) describe what they want, and the shop
 * had no way to say which of its 1,500 products are Korean. A product's
 * name sometimes states it ("Made in Korea"); far more often only the brand
 * does. This registry turns the brand into the country, so `seo:generate`
 * can write `products.seo_origin`, the product page can state "Origin:
 * South Korea", and /korean-skincare can list every Korean product.
 *
 * Only the five import countries are known, and only brands whose home is
 * beyond doubt. Multinationals (Nivea, Dove), Indian and Chinese brands get
 * no origin claim at all - a wrong country on a product page is worse than
 * none. The name's own "Made in" always wins over the brand (a Korean brand
 * can have a product made in Malaysia).
 */
class BrandOrigins
{
    /** code => label, adjective, the spellings a name uses, and the page (slug) if it has one */
    public const COUNTRIES = [
        // `short` and `synonyms`: the other names shoppers (and the people
        // asking an assistant) use, for the pages' wording and keywords.
        'KR' => ['label' => 'South Korea', 'adjective' => 'Korean', 'aliases' => ['korea', 'south korea', 'republic of korea'], 'page' => 'korean-skincare', 'tail' => 'Authentic K-Beauty',
            'short' => 'K-beauty', 'synonyms' => ['K-beauty', 'Korean cosmetics', 'Korean beauty products', 'Korean makeup']],
        'JP' => ['label' => 'Japan', 'adjective' => 'Japanese', 'aliases' => ['japan'], 'page' => 'japanese-skincare', 'tail' => 'Authentic J-Beauty',
            'short' => 'J-beauty', 'synonyms' => ['J-beauty', 'Japanese cosmetics', 'Japanese beauty products']],
        'MY' => ['label' => 'Malaysia', 'adjective' => 'Malaysian', 'aliases' => ['malaysia'], 'page' => null, 'tail' => null, 'short' => null, 'synonyms' => []],
        'TH' => ['label' => 'Thailand', 'adjective' => 'Thai', 'aliases' => ['thailand'], 'page' => null, 'tail' => null, 'short' => null, 'synonyms' => []],
        'ID' => ['label' => 'Indonesia', 'adjective' => 'Indonesian', 'aliases' => ['indonesia'], 'page' => null, 'tail' => null, 'short' => null, 'synonyms' => []],
    ];

    /** Brand names (any spelling the shop or a product name uses) per country. */
    public const BRANDS = [
        'KR' => [
            'COSRX', 'Beauty of Joseon', 'Anua', 'SKIN1004', 'Medicube', 'Purito', 'Isntree', 'Some By Mi', 'Laneige',
            'Missha', 'The Face Shop', 'Dr. Althea', 'Axis-Y', 'iUNIK', 'Arencia', 'Care:Nel', '3W Clinic', 'DABO',
            'Real Barrier', 'APLB', 'Innisfree', 'Etude', 'Etude House', 'Tony Moly', 'Nature Republic', 'Numbuzin',
            'Torriden', 'Round Lab', 'Mixsoon', 'Tocobo', 'Haruharu', 'Haruharu Wonder', 'Dr.Jart', 'Abib', 'TIRTIR',
            'Biodance', 'Mary & May', 'Mary and May', 'Goodal', 'Benton', 'Klairs', 'Dear Klairs', "I'm From", 'Heimish',
            'Celimax', 'By Wishtrend', 'Pyunkang Yul', 'rom&nd', 'Romand', 'Peripera', 'Clio', '3CE', 'Holika Holika',
            "A'pieu", 'Mediheal', 'Sulwhasoo', 'Banila Co', 'Neogen', 'Skinfood', "It's Skin", 'Secret Key', 'Elizavecca',
            'Mizon', 'Jumiso', 'Manyo', "d'Alba", 'Dr.G', 'Nacific', 'Ongredients', 'Beplain', 'Hanskin', 'Belif',
            'Primera', 'Mamonde', 'Hera', 'IOPE', 'Centellian24', 'Thank You Farmer', 'Frudia', 'Farmstay', 'Scinic',
            'Petitfee', 'Esfolio', "La'dor", 'Mise en Scene', 'Ryo', 'Kundal', 'Aromatica', 'Dr.Ceuracle', 'Dewytree',
            'Amorepacific', 'Atopalm', 'Illiyoon', 'Isoi', 'SNP', 'JM Solution', 'Dr. Oracle', 'Bring Green', 'Wellage',
            'Ohui', 'The History of Whoo', 'Su:m37', 'Dr. Belmeur', 'Son & Park', 'Espoir', 'Moonshot', 'Amuse', 'Fwee',
            'Lilybyred', 'Colorgram', 'Dasique', 'Hince', 'Wakemake', 'The Saem', 'Hanyul', 'Keep Cool', 'VT Cosmetics',
        ],
        'JP' => [
            'Hada Labo', 'Skin Aqua', 'Rohto', 'Senka', 'Biore', 'Shiseido', 'Anessa', 'Kose', 'Kao', 'DHC', 'Melano CC',
            'Curel', 'Cezanne', 'Canmake', 'Kate', 'Kanebo', 'Kracie', 'Lululun', 'Saborino', 'Naturie', 'Keana',
            'Tsubaki', 'Ichikami', 'Fino', 'Majolica Majorca', 'Heroine Make', 'Kiss Me', 'Dejavu', 'Sekkisei', 'Softymo',
            'Kiku-Masamune', 'Kikumasamune', 'Bifesta', 'Liese', 'Fancl', 'Orbis', 'Albion', 'Hatomugi',
        ],
        'MY' => [
            'Enchanteur', 'Safi', 'Simplysiti', 'Ginvera', 'Eversoft', 'Follow Me', 'Good Virtues Co', 'Romano', 'ANAKKU',
            'Pureen', 'Nutox', 'Silky Girl', 'Elianto', 'Tanamera', 'Dnars',
        ],
        'TH' => [
            'Mistine', 'Srichand', 'Smooth-E', 'Snail White', 'SnailWhite', 'Cathy Doll', 'Beauty Buffet', 'Oriental Princess',
            'Tros', 'Cute Press', 'Sasi', 'Dr. Somchai', 'Babi Mild', 'Twin Lotus', 'Supaporn', 'Yanhee', 'Baby Bright',
            'Karmart', 'Madame Heng', 'Abhaibhubejhr',
        ],
        'ID' => [
            'Wardah', 'Glad2Glow', 'Glad 2 Glow', 'Skintific', 'Somethinc', 'Azarine', 'Emina', 'Make Over', 'Scarlett',
            'MS Glow', 'Avoskin', 'Whitelab', 'Hanasui', 'Implora', 'Citra', 'Marina', 'Kahf', 'Viva', 'Sariayu',
            'Mustika Ratu', 'Purbasari', 'Y.O.U', 'Lacoco', 'Npure', 'Elformula', 'Originote', 'Dear Me Beauty',
            'Luxcrime', 'Rose All Day', 'Barenbliss', 'Erha',
        ],
    ];

    /** @var array<string,string>|null spaceless normalised brand => code, built once */
    private static ?array $index = null;

    /** The country code a brand belongs to, by any spelling, or null when its home is not claimed. */
    public static function ofBrand(?string $name): ?string
    {
        $name = trim((string) $name);

        if ($name === '') {
            return null;
        }

        // The shop's own spellings ("carenel", "IUNIK", "Dr. Jart+") resolve
        // through BrandMatcher's aliases first, so the two never disagree.
        $normalised = BrandMatcher::normalise($name);
        $canonical  = BrandMatcher::ALIASES[$normalised] ?? $name;

        return self::index()[self::key($canonical)] ?? self::index()[self::key($name)] ?? null;
    }

    /** "Korea", "South Korea" → "KR"; anything outside the five countries → null. */
    public static function codeFor(?string $label): ?string
    {
        $label = mb_strtolower(trim((string) $label));

        if ($label === '') {
            return null;
        }

        foreach (self::COUNTRIES as $code => $country) {
            if (in_array($label, $country['aliases'], true)) {
                return $code;
            }
        }

        return null;
    }

    /** "KR" → "South Korea". */
    public static function label(string $code): ?string
    {
        return self::COUNTRIES[$code]['label'] ?? null;
    }

    /** @return array<string,mixed>|null the registry entry for a code */
    public static function country(string $code): ?array
    {
        return self::COUNTRIES[$code] ?? null;
    }

    /**
     * ProductNameFacts with the origin filled in from the brand when the name
     * stated none: the brand the name names first, then the row the product
     * is filed under. A "Made in" in the name is never overridden.
     *
     * @param  array  $facts  ProductNameFacts::parse()
     */
    public static function enrich(array $facts, ?string $brandRowName): array
    {
        if (!blank($facts['origin'] ?? null)) {
            return $facts;
        }

        $code = self::ofBrand($facts['brand'] ?? null) ?? self::ofBrand($brandRowName);

        if ($code !== null) {
            $facts['origin'] = self::label($code);
        }

        return $facts;
    }

    /** The country code of (possibly enriched) facts, for products.seo_origin. */
    public static function codeOf(array $facts): ?string
    {
        return self::codeFor($facts['origin'] ?? null);
    }

    /**
     * The origins that publish a landing page, keyed by their URL slug.
     *
     * @return array<string,array{code: string, name: string, country: string, adjective: string, title_tail: string}>
     */
    public static function pages(): array
    {
        $pages = [];

        foreach (self::COUNTRIES as $code => $country) {
            if (empty($country['page'])) {
                continue;
            }
            $pages[$country['page']] = [
                'code'       => $code,
                'slug'       => $country['page'],
                'name'       => $country['adjective'] . ' Skincare',
                'country'    => $country['label'],
                'adjective'  => $country['adjective'],
                'title_tail' => (string) $country['tail'],
                'short'      => (string) $country['short'],
                'synonyms'   => $country['synonyms'],
                // Read by CollectionMetaResolver like a type's flag: only
                // entries with a page are ever published.
                'page'       => true,
            ];
        }

        return $pages;
    }

    /** The page slug for a country code, or null when that origin has no page. */
    public static function pageSlug(string $code): ?string
    {
        return self::COUNTRIES[$code]['page'] ?? null;
    }

    private static function index(): array
    {
        if (self::$index === null) {
            self::$index = [];
            foreach (self::BRANDS as $code => $brands) {
                foreach ($brands as $brand) {
                    self::$index[self::key($brand)] = $code;
                }
            }
        }

        return self::$index;
    }

    /** "Some By Mi", "SOMEBYMI" and "some-by-mi" are one key. */
    private static function key(string $name): string
    {
        return str_replace(' ', '', BrandMatcher::normalise($name));
    }
}
