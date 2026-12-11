<?php

namespace App\Support;

use App\Models\Product;

/**
 * The SEO text `seo:generate` writes for a product nobody wrote any for.
 *
 * It states only what the name and the database say: the price, the brand,
 * the kind of product, its size and origin, the category, and the shop's
 * own site-wide claims about authenticity and delivery. It never describes
 * ingredients, results or who the product suits unless the name does.
 *
 * The description keeps the three-block convention the 2025 spreadsheet
 * import established, so every reader that already parses it (the meta
 * description, ProductSeoBlocks.vue, the feed) treats generated and written
 * rows alike: an about paragraph, a "Q:" question with its answer, and a
 * "Product details —" line of "Key: value" pairs.
 */
class ProductSeoText
{
    private const SUFFIX = ' Price in Bangladesh | Suglow';

    /**
     * @param  array  $facts  ProductNameFacts::parse() of the product's name
     * @return array{title: string, description: string, keywords: string[]}
     */
    public static function compose(Product $product, array $facts): array
    {
        $name     = $facts['clean_name'] ?: SeoSchema::cleanName($product->name);
        $brand    = SeoSchema::brandName($product) ?: ($facts['brand'] ?? null);
        // A fashion item (App\Support\Fashion) is written about as fashion:
        // no cosmetic type, and none of the import and authenticity claims.
        $fashion  = Fashion::has($product->product_category_id);
        $type     = !$fashion && $facts['type'] ? ProductTypes::type($facts['type']) : null;
        $typeName = $type['name'] ?? null;
        $category = CategoryMetaResolver::displayName($product->category?->name) ?: null;
        $size     = $facts['size'] ?? null;
        $origin   = $facts['origin'] ?? null;
        $audience = $facts['audience'] ?? null;
        $price    = SeoSchema::pricing($product)['current'];
        $money    = $price > 0 ? CollectionSeo::money($price) : null;
        $gtin     = ($g = SeoSchema::gtinFor($product)) ? (string) reset($g) : null;

        if ($fashion) {
            $wearer = Fashion::audienceOf($product->product_category_id);

            return [
                'title'       => self::title($name),
                'description' => implode("\n\n", array_filter([
                    self::fashionAbout($name, $brand, $category, $size, $origin, $money),
                    self::fashionQuestion($name, $brand, $category, $origin, $wearer, $money),
                    self::details($brand, null, $size, $origin, $category, $gtin),
                ])),
                'keywords'    => array_values(array_unique(array_merge(
                    self::keywords($name, $brand, null, $category),
                    $category ? [mb_strtolower($category) . ' price in bangladesh'] : [],
                    ['suglow fashion']
                ))),
            ];
        }

        return [
            'title'       => self::title($name),
            'description' => implode("\n\n", array_filter([
                self::about($name, $brand, $typeName, $category, $size, $origin, $money),
                self::question($name, $brand, $type, $category, $size, $origin, $audience, $money),
                self::details($brand, $typeName, $size, $origin, $category, $gtin),
            ])),
            'keywords'    => self::keywords($name, $brand, $typeName, $category),
        ];
    }

    /** The about paragraph of a fashion item: what it is filed under, the price, how it arrives. */
    private static function fashionAbout(string $name, ?string $brand, ?string $category, ?string $size, ?string $origin, ?string $money): string
    {
        $range = $category ? "the {$category} range at Suglow Fashion" : 'Suglow Fashion';

        $sentences = [
            "Buy {$name} in Bangladesh" . ($money ? " at {$money}" : '') . '.',
            ($brand ? "It is a {$brand} item in {$range}" : "It is part of {$range}")
                . ($size ? ", {$size}" : '') . ($origin ? ", made in {$origin}" : '') . '.',
            'Order online with cash on delivery anywhere in Bangladesh; every order comes with a ' . ProductSeoContent::RETURN_DAYS . '-day return policy.',
        ];

        return SeoSchema::limit(self::tidy(implode(' ', $sentences)), 320);
    }

    private static function fashionQuestion(string $name, ?string $brand, ?string $category, ?string $origin, ?string $wearer, ?string $money): string
    {
        $answer = "{$name} is from " . ($category ? "the {$category} range at Suglow Fashion" : 'Suglow Fashion')
            . ($wearer ? ", for {$wearer}" : '')
            . ($brand ? ", by {$brand}" : '')
            . ($origin ? ", made in {$origin}" : '')
            . '. Suglow sells it in Bangladesh' . ($money ? " at {$money}" : '')
            . ', with cash on delivery and a ' . ProductSeoContent::RETURN_DAYS . '-day return policy.';

        return "Q: What is {$name}?\n" . self::tidy($answer);
    }

    private static function title(string $name): string
    {
        $full = $name . self::SUFFIX;

        return mb_strlen($full) <= 65 ? $full : SeoSchema::limit($name, 50) . self::SUFFIX;
    }

    private static function about(string $name, ?string $brand, ?string $typeName, ?string $category, ?string $size, ?string $origin, ?string $money): string
    {
        $what = $typeName ? mb_strtolower($typeName) : ($category ? mb_strtolower($category) . ' product' : 'product');

        $sentences = [
            "Buy {$name} in Bangladesh" . ($money ? " at {$money}" : '') . '.',
            'It is a 100% authentic' . ($brand ? " {$brand}" : '') . " {$what}"
                . ($size ? ", {$size}" : '') . ($origin ? ", made in {$origin}" : '') . '.',
            "Order online with cash on delivery anywhere in Bangladesh or buy it at Suglow's two outlets in Rangpur.",
        ];

        return SeoSchema::limit(self::tidy(implode(' ', $sentences)), 320);
    }

    private static function question(string $name, ?string $brand, ?array $type, ?string $category, ?string $size, ?string $origin, ?string $audience, ?string $money): string
    {
        $is = $type['definition'] ?? ($category ? 'a ' . mb_strtolower($category) . ' product' : 'a product');

        $answer = "{$name} is {$is}"
            . ($brand ? " from {$brand}" : '')
            . ($size ? " in a {$size} pack" : '')
            . ($origin ? ", made in {$origin}" : '')
            . ($audience ? ", {$audience}" : '')
            . '. Suglow imports it directly from ' . CollectionSeo::SOURCES . ' and sells it in Bangladesh'
            . ($money ? " at {$money}" : '') . '.';

        return "Q: What is {$name}?\n" . self::tidy($answer);
    }

    private static function details(?string $brand, ?string $typeName, ?string $size, ?string $origin, ?string $category, ?string $gtin): ?string
    {
        $pairs = array_filter([
            'Brand'    => $brand,
            'Type'     => $typeName,
            'Size'     => $size,
            'Origin'   => $origin,
            'Category' => $category,
            'Barcode'  => $gtin,
        ], fn ($value) => $value !== null && $value !== '');

        if ($pairs === []) {
            return null;
        }

        return 'Product details — ' . implode(' | ', array_map(
            fn ($key, $value) => "{$key}: {$value}",
            array_keys($pairs),
            $pairs
        ));
    }

    /** @return string[] */
    private static function keywords(string $name, ?string $brand, ?string $typeName, ?string $category): array
    {
        $keywords = array_filter([
            $brand,
            $typeName,
            $name,
            $typeName ? "{$typeName} price in bangladesh" : null,
            "{$name} price in bangladesh",
            $category,
            'suglow',
        ]);

        return array_values(array_unique(array_map(fn ($keyword) => mb_strtolower(trim($keyword)), $keywords)));
    }

    private static function tidy(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text));
    }
}
