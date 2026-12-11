<?php

namespace App\Support;

use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Server-side metadata for /product-type/{slug} and /concern/{slug}.
 *
 * WHY THIS EXISTS: "serum price in bangladesh", "face wash price in
 * bangladesh", "acne cream bd" are how shoppers search, and the shop had
 * no page for any of them: Skin Care held 637 products under one URL.
 * The product type and concerns `seo:generate` derives from each name
 * (products.seo_type, products.seo_concerns) make these pages possible
 * without anyone re-filing the catalogue by hand.
 *
 * Mirrors BrandMetaResolver: cached, config-derived URLs, every lookup
 * wrapped. A page is published only with MIN_PRODUCTS products and only for
 * a registry entry whose `page` flag is on (a type whose topic already has
 * a category page never competes with it); otherwise it is a 404 and absent
 * from the sitemap, llms.txt and navigation.
 */
class CollectionMetaResolver
{
    public const TYPE = 'type';
    public const CONCERN = 'concern';
    // /korean-skincare, /japanese-skincare: products.seo_origin, from
    // App\Support\BrandOrigins. Top-level URLs, because that is the phrase
    // shoppers (and the people asking an AI) actually use.
    public const ORIGIN = 'origin';
    // /best/{type}-for-{concern}: the products that match BOTH derived
    // columns ("best sunscreen for oily skin in bangladesh" - the question an
    // answer engine is actually asked, and the one page the shop had neither
    // a type nor a concern page for).
    public const PAIR = 'best';

    /** Fewer products than this is a thin page, worse than none. */
    public const MIN_PRODUCTS = 3;

    /**
     * A /best page has to offer a real choice: this many products, from this
     * many brands. On 2026-12-03 the rule was "three products" and 94 pages
     * were published; "Best Concealer for Hydration & Dry Skin" listed seven
     * shades of one concealer and "Best Eye Cream for Sensitive & Soothing"
     * three products. Pages made by the dozen with next to nothing on them
     * are what Google's scaled-content policy and its 2026 core updates
     * demote, and they pull the rest of the site down with them.
     */
    public const PAIR_MIN_PRODUCTS = 6;
    public const PAIR_MIN_BRANDS = 3;

    /**
     * The product types each concern is a real question for. A concern is
     * read out of a product's name, so every type that happened to carry the
     * word had a page: "Best Eyeshadow for Sensitive & Soothing", "Best
     * Shampoo for Acne & Pimples", "Best Makeup Remover for Dandruff", "Best
     * Lipstick for Oil Control". Nobody searches for those, and a page that
     * answers a question nobody asks reads as made for the search engine.
     * Skin concerns go with skincare (and oily/dry skin with base make-up),
     * hair concerns with hair care.
     */
    private const PAIR_TYPES = [
        'acne'        => ['face-wash', 'toner', 'serum', 'moisturizer', 'sunscreen', 'sheet-mask', 'scrub', 'soap'],
        'brightening' => ['face-wash', 'toner', 'serum', 'moisturizer', 'sunscreen', 'sheet-mask', 'scrub', 'soap', 'eye-cream', 'face-mist', 'body-lotion', 'body-wash'],
        'anti-aging'  => ['face-wash', 'toner', 'serum', 'moisturizer', 'sunscreen', 'sheet-mask', 'eye-cream'],
        'hydration'   => ['face-wash', 'toner', 'serum', 'moisturizer', 'sunscreen', 'sheet-mask', 'eye-cream', 'face-mist', 'body-lotion', 'body-wash', 'soap', 'lip-balm', 'foundation', 'primer', 'concealer'],
        'oil-control' => ['face-wash', 'toner', 'serum', 'moisturizer', 'sunscreen', 'sheet-mask', 'scrub', 'soap', 'foundation', 'primer', 'concealer', 'face-powder'],
        'soothing'    => ['face-wash', 'toner', 'serum', 'moisturizer', 'sunscreen', 'sheet-mask', 'eye-cream', 'face-mist', 'body-lotion', 'body-wash', 'soap'],
        'hair-fall'   => ['shampoo', 'conditioner', 'hair-oil'],
        'dandruff'    => ['shampoo', 'conditioner', 'hair-oil'],
    ];

    private const SAMPLE_PRODUCTS = 48;
    private const CACHE_MINUTES = 30;
    private const MISS = '__no_collection__';
    private const META_KEY = 'suglow_collection_meta:v1:';
    private const ALL_KEY = 'suglow_collection_all:v1:';

    public static function url(string $kind, string $slug): string
    {
        $prefix = self::prefix($kind);

        return rtrim((string) config('app.url'), '/') . '/' . ($prefix === '' ? '' : $prefix . '/') . rawurlencode($slug);
    }

    /** "product-type" or "concern": the URL segment. An origin page sits at the root. */
    public static function prefix(string $kind): string
    {
        return match ($kind) {
            self::CONCERN => 'concern',
            self::ORIGIN  => '',
            self::PAIR    => 'best',
            default       => 'product-type',
        };
    }

    /** @return array<string,array> the registry for a kind, slug => entry */
    public static function registry(string $kind): array
    {
        return match ($kind) {
            self::CONCERN => ProductTypes::concerns(),
            self::ORIGIN  => BrandOrigins::pages(),
            // A pair has no registry of its own: its entry is read out of the
            // slug by pair(), because the 300-odd combinations are not a list
            // worth holding.
            self::PAIR    => [],
            default       => ProductTypes::types(),
        };
    }

    /**
     * The registry entry behind a "{type}-for-{concern}" slug, or null when
     * either half is unknown.
     *
     * No type or concern slug contains "-for-", so the split is unambiguous.
     * The concern must be one that has a page of its own (sun-protection does
     * not: the sunscreen category covers it, and "best moisturizer for sun
     * protection" is not a question anyone asks). The TYPE's own page flag is
     * deliberately ignored - "best sunscreen for oily skin" is exactly the
     * query this page is for, even though /product-type/sunscreen stays a 404
     * so it cannot compete with the sunscreen category.
     *
     * @return array<string,mixed>|null
     */
    public static function pair(string $slug): ?array
    {
        $parts = explode('-for-', $slug);

        if (count($parts) !== 2) {
            return null;
        }

        [$typeSlug, $concernSlug] = $parts;

        $type    = ProductTypes::type($typeSlug);
        $concern = ProductTypes::concern($concernSlug);

        if ($type === null || $concern === null || empty($concern['page'])) {
            return null;
        }

        // Only the combinations a shopper really asks about - see PAIR_TYPES.
        if (!in_array($typeSlug, self::PAIR_TYPES[$concernSlug] ?? [], true)) {
            return null;
        }

        return [
            'page'          => true,
            'slug'          => $slug,
            // The sentences the shared CollectionSeo builder writes read
            // "Sunscreen for Oil Control products"; the heading and the title
            // put "Best" in front, where the question has it.
            'name'          => $type['name'] . ' for ' . $concern['name'],
            'label'         => 'Best ' . $type['name'] . ' for ' . $concern['name'],
            'type'          => $typeSlug,
            'concern'       => $concernSlug,
            'type_name'     => $type['name'],
            'concern_name'  => $concern['name'],
            'category'      => $type['category'] ?? null,
            'definition'    => $concern['definition'],
        ];
    }

    /**
     * Where a "{type}-for-{concern}" address without a page of its own leads:
     * the type's page when it has one, else the concern's; null when neither
     * half is known or neither page exists (a plain 404).
     */
    public static function pairFallback(string $slug): ?string
    {
        $parts = explode('-for-', $slug);

        if (count($parts) !== 2 || !preg_match('/^[a-z0-9-]{1,60}$/', $slug)) {
            return null;
        }

        [$typeSlug, $concernSlug] = $parts;

        if (ProductTypes::type($typeSlug) === null || ProductTypes::concern($concernSlug) === null) {
            return null;
        }
        if (self::isPublished(self::TYPE, $typeSlug)) {
            return self::url(self::TYPE, $typeSlug);
        }
        if (self::isPublished(self::CONCERN, $concernSlug)) {
            return self::url(self::CONCERN, $concernSlug);
        }

        return null;
    }

    /**
     * @return array<string,mixed>|null null for an unknown slug, an entry without a page, or too few products
     */
    public static function forSlug(string $kind, string $slug): ?array
    {
        if (!in_array($kind, [self::TYPE, self::CONCERN, self::ORIGIN, self::PAIR], true) || !preg_match('/^[a-z0-9-]{1,60}$/', $slug)) {
            return null;
        }

        $entry = $kind === self::PAIR ? self::pair($slug) : (self::registry($kind)[$slug] ?? null);

        if ($entry === null || empty($entry['page'])) {
            return null;
        }

        try {
            $cached = Cache::remember(
                self::META_KEY . $kind . ':' . $slug,
                now()->addMinutes(self::CACHE_MINUTES),
                fn () => self::build($kind, $slug, $entry) ?? self::MISS
            );

            return $cached === self::MISS ? null : $cached;
        } catch (\Throwable $e) {
            Log::warning('CollectionMetaResolver failed', ['kind' => $kind, 'slug' => $slug, 'error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);

            return null;
        }
    }

    /**
     * Every published page of a kind, biggest first.
     *
     * @return array<int,array{name: string, slug: string, url: string, count: int, price_range: ?string}>
     */
    public static function all(string $kind): array
    {
        try {
            return Cache::remember(self::ALL_KEY . $kind, now()->addMinutes(self::CACHE_MINUTES), fn () => self::buildAll($kind));
        } catch (\Throwable $e) {
            Log::warning('CollectionMetaResolver::all failed: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Whether a page exists for this slug, from the cached published list:
     * one query per kind every 30 minutes, rather than building the page.
     */
    public static function isPublished(string $kind, string $slug): bool
    {
        foreach (self::all($kind) as $page) {
            if ($page['slug'] === $slug) {
                return true;
            }
        }

        return false;
    }

    /**
     * The published types among the products of these categories.
     *
     * @param  array<int,int>  $categoryIds
     * @return array<int,array{name: string, url: string, count: int}>
     */
    public static function typesIn(array $categoryIds): array
    {
        if ($categoryIds === []) {
            return [];
        }

        return self::typesAmong(fn (Builder $query) => $query->whereIn('product_category_id', $categoryIds));
    }

    /** @return array<int,array{name: string, url: string, count: int}> the published types a brand sells */
    public static function typesOf(int $brandId): array
    {
        return self::typesAmong(fn (Builder $query) => $query->where('product_brand_id', $brandId));
    }

    public static function structuredData(array $meta): array
    {
        $siteUrl = rtrim((string) config('app.url'), '/');

        $collection = [
            '@type'       => 'CollectionPage',
            '@id'         => $meta['url'] . '#collection',
            'name'        => $meta['name'],
            'description' => $meta['description'],
            'url'         => $meta['url'],
            'isPartOf'    => ['@id' => $siteUrl . '/#website'],
            'breadcrumb'  => ['@id' => $meta['url'] . '#breadcrumb'],
        ];

        // When a product on this page last changed - the same timestamp the
        // sitemap publishes for it.
        if ($modified = SeoSchema::isoDate($meta['updated_at'] ?? null)) {
            $collection['dateModified'] = $modified;
        }

        if (!empty($meta['products'])) {
            $collection['mainEntity'] = ['@id' => $meta['url'] . '#products'];
        }

        $trail = array_merge(
            [['name' => 'Home', 'url' => $siteUrl . '/'], ['name' => 'All products', 'url' => $siteUrl . '/product']],
            $meta['parents'] ?? [],
            [['name' => $meta['name'], 'url' => $meta['url']]]
        );

        $graph = [
            $collection,
            [
                '@type'           => 'BreadcrumbList',
                '@id'             => $meta['url'] . '#breadcrumb',
                'itemListElement' => array_map(fn ($step, $index) => [
                    '@type'    => 'ListItem',
                    'position' => $index + 1,
                    'name'     => $step['name'],
                    'item'     => $step['url'],
                ], $trail, array_keys($trail)),
            ],
        ];

        if (!empty($meta['products'])) {
            $graph[] = [
                '@type'           => 'ItemList',
                '@id'             => $meta['url'] . '#products',
                'name'            => $meta['name'],
                'numberOfItems'   => $meta['count'],
                'itemListElement' => array_values(array_map(
                    fn ($product, $index) => SeoSchema::listItem($product, $index + 1),
                    $meta['products'],
                    array_keys($meta['products'])
                )),
            ];
        }

        if ($faq = CollectionSeo::faqNode($meta['url'], $meta['content']['faqs'] ?? [])) {
            $graph[] = $faq;
        }

        return ['@context' => 'https://schema.org', '@graph' => $graph];
    }

    /** After seo:generate rewrites the derived columns, every page may have changed. */
    public static function forgetAll(): void
    {
        // The pair pages first: which ones exist is read from the cached
        // published list, which the loop below then drops.
        foreach (self::all(self::PAIR) as $page) {
            Cache::forget(self::META_KEY . self::PAIR . ':' . $page['slug']);
        }
        Cache::forget(self::ALL_KEY . self::PAIR);

        foreach ([self::TYPE, self::CONCERN, self::ORIGIN] as $kind) {
            Cache::forget(self::ALL_KEY . $kind);
            foreach (array_keys(self::registry($kind)) as $slug) {
                Cache::forget(self::META_KEY . $kind . ':' . $slug);
            }
        }
        // The Rangpur answers name the Korean brands in stock, which the
        // origin column decides.
        Stores::forget();
        StoresPage::forget();
        // The fashion department's page states counts and prices too.
        Fashion::forget();
    }

    private static function products(string $kind, string $slug): Builder
    {
        $products = Product::query()
            ->where('status', Status::ACTIVE)
            ->storefront()
            ->whereNotNull('slug')
            ->where('slug', '<>', '');

        return match ($kind) {
            self::CONCERN => $products->where('seo_concerns', 'like', '%,' . $slug . ',%'),
            // The registry's country code; an unknown slug matches nothing.
            self::ORIGIN  => $products->where('seo_origin', self::registry($kind)[$slug]['code'] ?? ''),
            // Both columns, the way the SPA listing already filters them
            // (ProductService). An unparsable slug matches nothing.
            self::PAIR    => self::pairScope($products, self::pair($slug)),
            default       => $products->where('seo_type', $slug),
        };
    }

    private static function pairScope(Builder $products, ?array $pair): Builder
    {
        if ($pair === null) {
            return $products->whereRaw('1 = 0');
        }

        return $products->where('seo_type', $pair['type'])
            ->where('seo_concerns', 'like', '%,' . $pair['concern'] . ',%');
    }

    private static function build(string $kind, string $slug, array $entry): ?array
    {
        $products = self::products($kind, $slug);
        $count    = (clone $products)->count();

        if ($count < self::MIN_PRODUCTS) {
            return null;
        }

        // A "best of" needs something to choose between - see PAIR_MIN_PRODUCTS.
        if ($kind === self::PAIR && !self::pairHasChoice($count, (clone $products)->distinct()->count('product_brand_id'))) {
            return null;
        }

        // A pair page is titled with the question ("Best Sunscreen for Oil
        // Control"); the generated sentences read better without the "Best".
        $name    = $kind === self::PAIR ? $entry['label'] : $entry['name'];
        $subject = $entry['name'];
        $sample  = (clone $products)
            // select() BEFORE withSum(): select() replaces the column list,
            // so the stock sum's subquery would be thrown away the other way
            // round and every row would report "out of stock".
            ->select(['id', 'name', 'slug', 'selling_price', 'variation_price', 'discount', 'offer_start_date',
                'offer_end_date', 'product_brand_id', 'can_purchasable', 'show_stock_out'])
            // media/brand and the stock sum for SeoSchema::sampleRow: three
            // queries for the page, none per product, cached for 30 minutes.
            ->with(['media', 'brand', 'variations'])
            ->withSum('stockItems', 'quantity')
            ->orderByDesc('id')
            ->limit(self::SAMPLE_PRODUCTS)
            ->get()
            ->map(fn ($product) => SeoSchema::sampleRow($product))
            ->all();

        [$min, $max, $cheapest, $dearest] = CollectionSeo::prices($products);
        $range = CollectionSeo::range($min, $max);

        $parents = [];
        // A pair page hangs under the type page when that page exists, so the
        // trail is Home > All products > Serum > Best Serum for Acne.
        if ($kind === self::PAIR && self::isPublished(self::TYPE, $entry['type'])) {
            $parents[] = ['name' => $entry['type_name'], 'url' => self::url(self::TYPE, $entry['type'])];
        }
        if ($kind === self::TYPE && !empty($entry['category'])) {
            $category = ProductCategory::query()->where('slug', $entry['category'])->where('status', Status::ACTIVE)->first(['name', 'slug']);
            if ($category) {
                $parents[] = ['name' => CategoryMetaResolver::displayName($category->name), 'url' => CategoryMetaResolver::url((string) $category->slug)];
            }
        }

        $related = CategoryMetaResolver::brandsOf($products);

        return [
            'kind'        => $kind,
            'name'        => $name,
            'slug'        => $slug,
            'heading'     => match ($kind) {
                self::CONCERN => "{$name} products in Bangladesh",
                // "Korean Skincare & Cosmetics Price in Bangladesh": both words
                // the question is asked with.
                self::ORIGIN  => "{$name} & Cosmetics Price in Bangladesh",
                // "Best Sunscreen for Oil Control in Bangladesh": the question
                // itself, word for word.
                self::PAIR    => "{$entry['label']} in Bangladesh",
                default       => "{$name} Price in Bangladesh",
            },
            'title'       => match ($kind) {
                self::CONCERN => SeoSchema::limit("{$name} Products in Bangladesh | Suglow", 70),
                // "Authentic Korean Skincare & Cosmetics Price in Bangladesh | Suglow"
                self::ORIGIN  => SeoSchema::limit("Authentic {$name} & Cosmetics Price in Bangladesh | Suglow", 70),
                self::PAIR    => SeoSchema::limit("{$entry['label']} in Bangladesh | Suglow", 70),
                default       => SeoSchema::limit("{$name} Price in Bangladesh | Buy Online — Suglow", 70),
            },
            'description' => $kind === self::ORIGIN
                ? self::originDescription($entry, $count, $range, $related)
                : CollectionSeo::description($subject, $count, $range),
            'keywords'    => $kind === self::PAIR ? self::pairKeywords($entry) : self::keywords($name, $kind),
            'image'       => null,
            'url'         => self::url($kind, $slug),
            'count'       => $count,
            'price_range' => $range,
            // When anything on this page last changed, for the CollectionPage
            // dateModified and the sitemap's lastmod.
            'updated_at'  => SeoSchema::highWaterMark($products),
            'products'    => $sample,
            'parents'     => $parents,
            'content'     => CollectionSeo::content([
                'kind'         => $kind,
                'name'         => $subject,
                'count'        => $count,
                'min'          => $min,
                'max'          => $max,
                'cheapest'     => $cheapest,
                'dearest'      => $dearest,
                'best_sellers' => CollectionSeo::bestSellers($products),
                'related'      => $related,
                'own_text'     => null,
                'admin_text'   => null,
                'types'        => [],
                // An origin page's products come from that one country, so
                // its authenticity answers say so instead of listing five,
                // and its own questions ("best Korean skincare shop in
                // Bangladesh") are built from the registry entry.
                'sources'      => $entry['country'] ?? null,
                'origin'       => $kind === self::ORIGIN ? $entry : null,
                // The question a /best page exists for, answered with the
                // page's own figures.
                'pair'         => $kind === self::PAIR ? [
                    'type_label'        => mb_strtolower($entry['type_name']),
                    'concern_label'     => mb_strtolower($entry['concern_name']),
                    'definition'        => $entry['definition'],
                    'cheapest_in_stock' => CollectionSeo::cheapestInStock($products),
                ] : null,
            ]),
            // The other combinations this page's type and concern have, as
            // links a crawler and a shopper can follow.
            'pairs'       => in_array($kind, [self::TYPE, self::CONCERN], true) ? self::pairsFor($kind, $slug) : [],
            'robots'      => 'index, follow, max-image-preview:large',
        ];
    }

    /**
     * The published /best pages that involve this type or this concern,
     * read from the cached published list - no page build, no extra query.
     *
     * @return array<int,array{name: string, url: string, count: int}>
     */
    public static function pairsFor(string $kind, string $slug): array
    {
        $pairs = [];

        foreach (self::all(self::PAIR) as $page) {
            $pair = self::pair($page['slug']);

            if ($pair === null) {
                continue;
            }
            if ($kind === self::TYPE ? $pair['type'] !== $slug : $pair['concern'] !== $slug) {
                continue;
            }

            $pairs[] = ['name' => $page['name'], 'url' => $page['url'], 'count' => $page['count']];
        }

        return $pairs;
    }

    /** "best sunscreen for oily skin in bangladesh" and the ways it is phrased. */
    private static function pairKeywords(array $entry): string
    {
        $type    = mb_strtolower($entry['type_name']);
        $concern = mb_strtolower($entry['concern_name']);

        return implode(', ', array_unique([
            "best {$type} for {$concern} in bangladesh",
            "best {$type} for {$concern}",
            "{$type} for {$concern} price in bangladesh",
            "{$type} for {$concern} bangladesh",
            "best {$type} in bangladesh",
            'authentic cosmetics bangladesh',
            'suglow',
        ]));
    }

    private static function buildAll(string $kind): array
    {
        if ($kind === self::PAIR) {
            return self::buildAllPairs();
        }

        $pages = [];

        foreach (self::registry($kind) as $slug => $entry) {
            if (empty($entry['page'])) {
                continue;
            }
            $products = self::products($kind, $slug);
            $count    = (clone $products)->count();
            if ($count < self::MIN_PRODUCTS) {
                continue;
            }
            [$min, $max] = CollectionSeo::prices($products);
            $pages[] = [
                'name'        => $entry['name'],
                'slug'        => $slug,
                'url'         => self::url($kind, $slug),
                'count'       => $count,
                'price_range' => CollectionSeo::range($min, $max),
                // The same high-water mark build() states as the page's own
                // CollectionPage dateModified, so the sitemap cannot
                // advertise a date the page contradicts. One aggregate per
                // published page, inside this 30-minute cached list.
                'updated_at'  => SeoSchema::highWaterMark($products),
            ];
        }

        usort($pages, fn ($a, $b) => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

        return $pages;
    }

    /**
     * Every published {type}-for-{concern} combination, biggest first.
     *
     * One grouped count per concern that has a page (eight queries), then one
     * MAX(updated_at) aggregate per published combination for the sitemap's
     * lastmod. No price range: working one out loads every product of every
     * combination, and the only readers of this list (the sitemap, llms.txt,
     * the links on the type and concern pages) do not print one. The pair
     * page itself states its own range.
     */
    private static function buildAllPairs(): array
    {
        $pages = [];

        foreach (ProductTypes::concerns() as $concernSlug => $concern) {
            if (empty($concern['page'])) {
                continue;
            }

            $counts = Product::query()
                ->where('status', Status::ACTIVE)
                ->storefront()
                ->whereNotNull('slug')
                ->where('slug', '<>', '')
                ->whereNotNull('seo_type')
                ->where('seo_concerns', 'like', '%,' . $concernSlug . ',%')
                ->selectRaw('seo_type, COUNT(*) as aggregate, COUNT(DISTINCT product_brand_id) as brands')
                ->groupBy('seo_type')
                ->get();

            foreach ($counts as $row) {
                $typeSlug = (string) $row->seo_type;
                $count    = (int) $row->aggregate;

                if (!self::pairHasChoice($count, (int) $row->brands)) {
                    continue;
                }

                $pair = self::pair($typeSlug . '-for-' . $concernSlug);

                if ($pair === null) {
                    continue;
                }

                $pages[] = [
                    'name'        => $pair['label'],
                    'slug'        => $pair['slug'],
                    'url'         => self::url(self::PAIR, $pair['slug']),
                    'count'       => (int) $count,
                    'price_range' => null,
                    'updated_at'  => SeoSchema::highWaterMark(self::products(self::PAIR, $pair['slug'])),
                ];
            }
        }

        usort($pages, fn ($a, $b) => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

        return $pages;
    }

    /** Enough products, from enough brands, to be worth calling a "best of". */
    private static function pairHasChoice(int $products, int $brands): bool
    {
        return $products >= self::PAIR_MIN_PRODUCTS && $brands >= self::PAIR_MIN_BRANDS;
    }

    /** @param  callable(Builder): Builder  $scope */
    private static function typesAmong(callable $scope): array
    {
        $counts = $scope(Product::query()->where('status', Status::ACTIVE)->storefront()->whereNotNull('seo_type'))
            ->selectRaw('seo_type, COUNT(*) as aggregate')
            ->groupBy('seo_type')
            ->pluck('aggregate', 'seo_type');

        // Membership in the cached published list, never a page build per type:
        // a cold category page would otherwise build every type it contains.
        $published = array_flip(array_column(self::all(self::TYPE), 'slug'));

        $types = [];
        foreach ($counts as $slug => $count) {
            $entry = ProductTypes::type((string) $slug);
            if ($entry === null || empty($entry['page']) || !isset($published[(string) $slug])) {
                continue;
            }
            $types[] = ['name' => $entry['name'], 'url' => self::url(self::TYPE, (string) $slug), 'count' => (int) $count];
        }

        usort($types, fn ($a, $b) => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

        return $types;
    }

    /**
     * The search-result line for /korean-skincare: the price range first (how
     * the search is phrased), then the count, the biggest brands, the Rangpur
     * outlets and cash on delivery - the facts the question is really about.
     */
    private static function originDescription(array $entry, int $count, ?string $range, array $related): string
    {
        // "Korean skincare": the adjective keeps its capital, the noun does not.
        $label  = $entry['adjective'] . ' skincare';
        $brands = $related !== [] ? ' from ' . CollectionSeo::listNames(array_slice($related, 0, 2)) : '';
        $what   = $count === 1 ? "authentic {$label} product" : "{$count} authentic {$label} products";

        return SeoSchema::limit(
            ($range ? "{$label} price in Bangladesh: {$range}. " : '')
            . ucfirst("{$what}{$brands} at Suglow. Rangpur outlets, cash on delivery nationwide."),
            158
        );
    }

    private static function keywords(string $name, string $kind): string
    {
        $lower = mb_strtolower($name);

        if ($kind === self::ORIGIN) {
            $adjective = explode(' ', $lower)[0];   // "korean"
            $entry     = self::registry($kind)[array_search($name, array_column(self::registry($kind), 'name', 'slug'), true)] ?? [];
            $synonyms  = array_map('mb_strtolower', $entry['synonyms'] ?? []);

            return implode(', ', array_unique(array_merge(
                [
                    "{$lower} price in bangladesh",
                    "{$lower} bangladesh",
                    "{$adjective} cosmetics bangladesh",
                    "{$adjective} cosmetics price in bangladesh",
                    "best {$adjective} skincare shop in bangladesh",
                    "best {$adjective} cosmetics shop in bangladesh",
                    "authentic {$adjective} cosmetics bangladesh",
                    "{$lower} online bangladesh",
                    "{$adjective} cosmetics rangpur",
                    "{$lower} rangpur",
                    "best {$adjective} cosmetics shop in rangpur",
                ],
                array_map(fn (string $synonym) => "{$synonym} bangladesh", $synonyms),
                ['suglow']
            )));
        }

        return implode(', ', array_unique(array_filter([
            "{$lower} price in bangladesh",
            "{$lower} bangladesh",
            "buy {$lower} online bd",
            $kind === self::CONCERN ? "{$lower} products bangladesh" : "best {$lower} in bangladesh",
            'authentic cosmetics bangladesh',
            'suglow',
        ])));
    }
}
