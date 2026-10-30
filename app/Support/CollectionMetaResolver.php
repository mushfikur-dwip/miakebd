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

    /** Fewer products than this is a thin page, worse than none. */
    public const MIN_PRODUCTS = 3;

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
            default       => 'product-type',
        };
    }

    /** @return array<string,array> the registry for a kind, slug => entry */
    public static function registry(string $kind): array
    {
        return match ($kind) {
            self::CONCERN => ProductTypes::concerns(),
            self::ORIGIN  => BrandOrigins::pages(),
            default       => ProductTypes::types(),
        };
    }

    /**
     * @return array<string,mixed>|null null for an unknown slug, an entry without a page, or too few products
     */
    public static function forSlug(string $kind, string $slug): ?array
    {
        if (!in_array($kind, [self::TYPE, self::CONCERN, self::ORIGIN], true) || !preg_match('/^[a-z0-9-]{1,60}$/', $slug)) {
            return null;
        }

        $entry = self::registry($kind)[$slug] ?? null;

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
                    fn ($product, $index) => [
                        '@type'    => 'ListItem',
                        'position' => $index + 1,
                        'name'     => $product['name'],
                        'url'      => $product['url'],
                    ],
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
            default       => $products->where('seo_type', $slug),
        };
    }

    private static function build(string $kind, string $slug, array $entry): ?array
    {
        $products = self::products($kind, $slug);
        $count    = (clone $products)->count();

        if ($count < self::MIN_PRODUCTS) {
            return null;
        }

        $name   = $entry['name'];
        $sample = (clone $products)
            ->with('variations')
            ->select(['id', 'name', 'slug', 'selling_price', 'variation_price', 'discount', 'offer_start_date', 'offer_end_date'])
            ->orderByDesc('id')
            ->limit(self::SAMPLE_PRODUCTS)
            ->get()
            ->map(fn ($product) => [
                'name'  => SeoSchema::cleanName($product->name),
                'url'   => rtrim((string) config('app.url'), '/') . '/product/' . rawurlencode($product->slug),
                'price' => SeoSchema::pricing($product)['current'],
            ])
            ->all();

        [$min, $max, $cheapest, $dearest] = CollectionSeo::prices($products);
        $range = CollectionSeo::range($min, $max);

        $parents = [];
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
                default       => "{$name} Price in Bangladesh",
            },
            'title'       => match ($kind) {
                self::CONCERN => SeoSchema::limit("{$name} Products in Bangladesh | Suglow", 70),
                // "Authentic Korean Skincare & Cosmetics Price in Bangladesh | Suglow"
                self::ORIGIN  => SeoSchema::limit("Authentic {$name} & Cosmetics Price in Bangladesh | Suglow", 70),
                default       => SeoSchema::limit("{$name} Price in Bangladesh | Buy Online — Suglow", 70),
            },
            'description' => $kind === self::ORIGIN
                ? self::originDescription($entry, $count, $range, $related)
                : CollectionSeo::description($name, $count, $range),
            'keywords'    => self::keywords($name, $kind),
            'image'       => null,
            'url'         => self::url($kind, $slug),
            'count'       => $count,
            'price_range' => $range,
            'products'    => $sample,
            'parents'     => $parents,
            'content'     => CollectionSeo::content([
                'kind'         => $kind,
                'name'         => $name,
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
            ]),
            'robots'      => 'index, follow, max-image-preview:large',
        ];
    }

    private static function buildAll(string $kind): array
    {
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
            ];
        }

        usort($pages, fn ($a, $b) => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

        return $pages;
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
