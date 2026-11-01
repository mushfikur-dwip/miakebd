<?php

namespace App\Support;

use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductBrand;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * What a product page says about its product, for every product.
 *
 * Built from live data at request time: the written description when there
 * is one (else the generated about paragraph, else a fallback sentence), the
 * questions a shopper asks (price, authenticity, cash on delivery, stock,
 * size and origin, how to use this kind of product) and a fact table. One
 * array feeds the crawler-visible HTML, the product API the Vue page draws
 * from, and the FAQPage and Product markup, so the three can never disagree.
 *
 * Answers never carry a stock count: the page is cached for 30 minutes and
 * a number would go stale while "in stock" stays true.
 */
class ProductSeoContent
{
    private const CACHE_MINUTES = 30;
    private const MAX_FAQS = 7;
    /** The shop's return window; the homepage answers state the same figure. */
    public const RETURN_DAYS = 7;

    /** @return array{about: string[], faqs: array<int,array{question: string, answer: string}>, facts: array<int,array{key: string, value: string, url: ?string}>} */
    public static function build(Product $product): array
    {
        try {
            return Cache::remember(
                self::cacheKey((string) $product->slug),
                now()->addMinutes(self::CACHE_MINUTES),
                fn () => self::compose($product)
            );
        } catch (\Throwable $e) {
            Log::warning('ProductSeoContent failed', ['slug' => $product->slug, 'error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);

            return ['about' => [], 'faqs' => [], 'facts' => []];
        }
    }

    public static function forget(string $slug): void
    {
        Cache::forget(self::cacheKey($slug));
    }

    /** ProductNameFacts for this product, with the shop's brand names known. */
    public static function nameFacts(Product $product): array
    {
        $brandNames = Cache::remember(
            'suglow_brand_names:v1',
            now()->addMinutes(self::CACHE_MINUTES),
            fn () => ProductBrand::query()->where('status', Status::ACTIVE)->storefront()->pluck('name')->all()
        );

        // With the brand's home country as the origin when the name states
        // none (BrandOrigins): what the fact table, the Product markup's
        // countryOfOrigin and the generated text all read.
        return BrandOrigins::enrich(ProductNameFacts::parse((string) $product->name, $brandNames), $product->brand?->name);
    }

    /** The product's type entry: the derived column first, else read from the name. */
    public static function type(Product $product, ?array $facts = null): ?array
    {
        $slug = $product->seo_type ?: ($facts ?? self::nameFacts($product))['type'];

        return $slug ? ProductTypes::type($slug) : null;
    }

    /** @return string[] concern slugs: the derived column first, else read from the name. */
    public static function concerns(Product $product, ?array $facts = null): array
    {
        $stored = ProductTypes::decodeConcerns($product->seo_concerns);

        return $stored !== [] ? $stored : ($facts ?? self::nameFacts($product))['concerns'];
    }

    private static function compose(Product $product): array
    {
        $name     = SeoSchema::cleanName($product->name);
        $facts    = self::nameFacts($product);
        $pricing  = SeoSchema::pricing($product);
        $inStock  = SeoSchema::isInStock($product);
        // In stock with nothing on the shelf: sold beyond stock while the
        // "stock cannot be zero" switch is off, so no promise of a day.
        $noShelf  = StorefrontStock::shelf((int) $product->stock_items_sum_quantity, (int) $product->can_purchasable) === 0;
        $type     = self::type($product, $facts);
        $concerns = self::concerns($product, $facts);
        $written  = self::writtenBlocks($product);
        $money    = CollectionSeo::money($pricing['current']);
        $rate     = CollectionSeo::money(SeoSchema::shippingRate());

        return [
            'about' => self::about($product, $written),
            'faqs'  => self::faqs($name, $facts, $pricing, $inStock, $type, $written, $money, $rate, $noShelf),
            'facts' => self::facts($product, $facts, $inStock, $type, $concerns, $written),
        ];
    }

    /**
     * The SEO description's blocks, as the 2025 import and seo:generate write
     * them: [0] about, [1] "Q: ..." question + answer, [2] "Product details —".
     *
     * @return array{about: ?string, question: ?array{question: string, answer: string}, pairs: array<string,string>}
     */
    private static function writtenBlocks(Product $product): array
    {
        $blocks = preg_split('/\R\s*\R/', trim((string) $product->seo?->description)) ?: [];
        $blocks = array_values(array_filter(array_map('trim', $blocks), 'strlen'));

        $question = null;
        $pairs    = [];

        foreach (array_slice($blocks, 1) as $block) {
            $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $block)), 'strlen'));
            if ($question === null && isset($lines[0]) && preg_match('/^Q\s*:\s*(.+)$/iu', $lines[0], $m) && count($lines) > 1) {
                $question = ['question' => SeoSchema::cleanName($m[1]), 'answer' => SeoSchema::cleanName(implode(' ', array_slice($lines, 1)))];
                continue;
            }
            if (preg_match('/^Product details\s*[—–-]\s*(.+)$/iu', $block, $m)) {
                foreach (preg_split('/\s*[|·]\s*/u', $m[1]) as $pair) {
                    [$key, $value] = array_pad(explode(':', $pair, 2), 2, '');
                    if (trim($key) !== '' && trim($value) !== '') {
                        $pairs[SeoSchema::cleanName($key)] = SeoSchema::cleanName($value);
                    }
                }
            }
        }

        return ['about' => isset($blocks[0]) ? SeoSchema::plainText($blocks[0]) : null, 'question' => $question, 'pairs' => $pairs];
    }

    /** @return string[] */
    private static function about(Product $product, array $written): array
    {
        if (filled($product->description) && SeoSchema::hasRealDescription($product)) {
            $paragraphs = SeoSchema::paragraphs($product->description);
            if ($paragraphs !== []) {
                return array_slice($paragraphs, 0, 60);
            }
        }

        if (filled($written['about'])) {
            return [$written['about']];
        }

        return [SeoSchema::fallbackDescription($product)];
    }

    /** @return array<int,array{question: string, answer: string}> */
    private static function faqs(string $name, array $facts, array $pricing, bool $inStock, ?array $type, array $written, string $money, string $rate, bool $noShelf = false): array
    {
        $faqs = [];

        if ($written['question']) {
            $faqs[] = $written['question'];
        }

        $price = "{$name} costs {$money} at Suglow.";
        if ($pricing['on_sale']) {
            $price .= ' That is the offer price; the regular price is ' . CollectionSeo::money($pricing['regular'])
                . ' and the offer ends on ' . date('d M Y', strtotime((string) $pricing['sale_ends'])) . '.';
        }
        $faqs[] = ['question' => "What is the price of {$name} in Bangladesh?", 'answer' => $price . ' Prices on suglow.com are always the current ones.'];

        $faqs[] = [
            'question' => "Is {$name} at Suglow original?",
            'answer'   => 'Yes. Suglow sells only 100% authentic products, imported directly from ' . CollectionSeo::SOURCES . ', with its own warehouse in Kuala Lumpur.',
        ];

        $faqs[] = [
            'question' => "Can I buy {$name} with cash on delivery?",
            'answer'   => "Yes. Order on suglow.com and pay in cash when it arrives. Delivery costs {$rate} anywhere in Bangladesh, including " . CollectionSeo::CITIES . ', and takes 1 to 3 days.',
        ];

        $faqs[] = [
            'question' => "Is {$name} in stock?",
            'answer'   => $inStock
                ? ($noShelf
                    ? 'Yes, you can order it now on suglow.com.'
                    : 'Yes, it is in stock now and ships within a day.')
                : 'It is out of stock right now. Check suglow.com again or call ' . SiteSchema::PHONE_TEXT . ' to ask when it is back.',
        ];

        $size   = $facts['size'] ?? null;
        $origin = $facts['origin'] ?? null;
        if ($size && $origin) {
            $faqs[] = ['question' => "What size is {$name} and where is it made?", 'answer' => "{$name} comes as {$size} and is made in {$origin}."];
        } elseif ($size) {
            $faqs[] = ['question' => "What size is {$name}?", 'answer' => "{$name} comes as {$size}."];
        } elseif ($origin) {
            $faqs[] = ['question' => "Where is {$name} made?", 'answer' => "{$name} is made in {$origin}."];
        }

        if ($type && !empty($type['usage'])) {
            $typeName = mb_strtolower($type['name']);
            $article  = preg_match('/^[aeiou]/u', $typeName) ? 'an' : 'a';
            $faqs[] = ['question' => "How do I use {$article} {$typeName}?", 'answer' => $type['usage']];
        }

        return array_slice($faqs, 0, self::MAX_FAQS);
    }

    /**
     * What the product is. The price and the delivery charge are not rows
     * here: the page already shows the price beside the gallery and the
     * questions state the delivery charge (owner's call, 2026-10-23).
     *
     * @return array<int,array{key: string, value: string, url: ?string}>
     */
    private static function facts(Product $product, array $facts, bool $inStock, ?array $type, array $concerns, array $written): array
    {
        $rows = [];
        $add  = function (string $key, ?string $value, ?string $url = null) use (&$rows): void {
            if ($value !== null && trim($value) !== '') {
                $rows[] = ['key' => $key, 'value' => trim($value), 'url' => $url];
            }
        };

        $brand = SeoSchema::brandName($product);
        $add('Brand', $brand, $brand && filled($product->brand?->slug) ? BrandMetaResolver::url((string) $product->brand->slug) : null);

        $category = $product->category;
        $add(
            'Category',
            CategoryMetaResolver::displayName($category?->name) ?: null,
            $category && filled($category->slug) ? CategoryMetaResolver::url((string) $category->slug) : null
        );

        // Linked only while the landing page is published (enough products,
        // and not a topic a category page already owns); plain text otherwise.
        if ($type) {
            $published = CollectionMetaResolver::isPublished(CollectionMetaResolver::TYPE, $type['slug']);
            $add('Type', $type['name'], $published ? CollectionMetaResolver::url(CollectionMetaResolver::TYPE, $type['slug']) : null);
        }
        foreach ($concerns as $slug) {
            if ($concern = ProductTypes::concern($slug)) {
                $published = CollectionMetaResolver::isPublished(CollectionMetaResolver::CONCERN, $slug);
                $add('Concern', $concern['name'], $published ? CollectionMetaResolver::url(CollectionMetaResolver::CONCERN, $slug) : null);
            }
        }

        $add('Size', $facts['size'] ?? null);
        $add('Origin', $facts['origin'] ?? null);

        $taken = array_map('mb_strtolower', array_column($rows, 'key'));
        foreach ($written['pairs'] as $key => $value) {
            if (!in_array(mb_strtolower($key), array_merge($taken, ['barcode', 'price', 'availability']), true)) {
                $add($key, $value);
            }
        }

        if ($gtin = SeoSchema::gtinFor($product)) {
            $add('Barcode', (string) reset($gtin));
        }

        $add('Availability', $inStock ? 'In stock' : 'Out of stock');
        $add('Returns', self::RETURN_DAYS . ' days, free returns');

        return $rows;
    }

    private static function cacheKey(string $slug): string
    {
        return 'suglow_product_content:v1:' . $slug;
    }
}
