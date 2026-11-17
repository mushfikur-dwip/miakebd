<?php

namespace App\Support;

use App\Enums\Status;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Structured data for the storefront's four product hubs: /product, /brands,
 * /offers and /most-popular.
 *
 * Every category, brand and collection page already carried CollectionPage +
 * BreadcrumbList + ItemList; these four - the all-products listing and the
 * directory that links all 118 brand pages among them - carried nothing at
 * all, so Google got no list or breadcrumb signal from the two biggest
 * indexable hubs and no entity context was passed down to the pages they
 * link.
 *
 * Shapes and rules are the resolvers': SAMPLE_PRODUCTS rows through
 * SeoSchema::sampleRow(), ItemList only when there is something real to list,
 * and the whole answer cached for 30 minutes (the pages themselves are not
 * cached - landing HTML must stay uncached).
 */
class HubSchema
{
    /** As many rows as a category page lists. */
    private const SAMPLE_PRODUCTS = 24;

    private const CACHE_MINUTES = 30;

    private const CACHE_KEY = 'suglow_hub_schema:v1:';

    /** @return array<string,mixed> */
    public static function listing(): array
    {
        return self::remember('product', fn () => self::products(
            '/product',
            'All products',
            'Every authentic cosmetic, skincare, hair care and fragrance product at Suglow.',
            fn (Builder $query) => $query->orderByDesc('id'),
            []
        ));
    }

    /** @return array<string,mixed> */
    public static function offers(): array
    {
        $now = now();

        return self::remember('offers', fn () => self::products(
            '/offers',
            'Offers & discounts',
            'Current offers and discounts on authentic skincare, makeup and cosmetics at Suglow.',
            fn (Builder $query) => $query
                ->where('products.offer_start_date', '<=', $now)
                ->where('products.offer_end_date', '>=', $now)
                ->orderByDesc('id'),
            [['name' => 'All products', 'path' => '/product']]
        ));
    }

    /** @return array<string,mixed> */
    public static function mostPopular(): array
    {
        return self::remember('most-popular', fn () => self::products(
            '/most-popular',
            'Most popular',
            'The skincare, makeup and beauty products Suglow customers buy most.',
            // The same order the page itself lists them in
            // (ProductService::mostPopularProducts).
            fn (Builder $query) => $query->withCount('orderCountable')
                ->orderBy('order_countable_count', 'desc')
                ->orderByDesc('id'),
            [['name' => 'All products', 'path' => '/product']]
        ));
    }

    /**
     * The brand directory: a Brand node per brand page, which is the entity
     * context those 118 pages never got from their own hub.
     *
     * @return array<string,mixed>
     */
    public static function brands(): array
    {
        return self::remember('brands', function () {
            $url      = self::siteUrl() . '/brands';
            $brands   = BrandMetaResolver::all();
            $entries  = [];

            foreach (array_values($brands) as $index => $brand) {
                $entries[] = [
                    '@type'    => 'ListItem',
                    'position' => $index + 1,
                    'name'     => $brand['name'],
                    'url'      => $brand['url'],
                    'item'     => [
                        '@type' => 'Brand',
                        '@id'   => $brand['url'] . '#brand',
                        'name'  => $brand['name'],
                        'url'   => $brand['url'],
                    ],
                ];
            }

            $graph = [
                self::collectionPage($url, 'Shop by brand', 'Every skincare, makeup and beauty brand at Suglow.', $entries !== []),
                self::breadcrumb($url, 'Shop by brand', []),
            ];

            if ($entries !== []) {
                $graph[] = [
                    '@type'           => 'ItemList',
                    '@id'             => $url . '#products',
                    'name'            => 'Brands at Suglow',
                    'numberOfItems'   => count($entries),
                    'itemListElement' => $entries,
                ];
            }

            return ['@context' => 'https://schema.org', '@graph' => $graph];
        });
    }

    /**
     * CollectionPage + BreadcrumbList + ItemList for a hub that lists products.
     *
     * @param  callable(Builder): Builder  $scope
     * @param  array<int,array{name: string, path: string}>  $parents
     * @return array<string,mixed>
     */
    private static function products(string $path, string $name, string $description, callable $scope, array $parents): array
    {
        $url = self::siteUrl() . $path;

        $products = $scope(
            Product::query()
                ->where('products.status', Status::ACTIVE)
                ->storefront()
                ->whereNotNull('slug')
                ->where('slug', '<>', '')
                // select() BEFORE every aggregate, and before the scope: it
                // REPLACES the column list, so an aggregate subquery added
                // earlier is thrown away - the stock sum would leave every row
                // "out of stock", and the most-popular count would leave an
                // ORDER BY on a column MySQL does not have (1054). This is the
                // order ProductService builds the same lists in.
                ->select(['products.id', 'products.name', 'products.slug', 'products.selling_price',
                    'products.variation_price', 'products.discount', 'products.offer_start_date',
                    'products.offer_end_date', 'products.product_brand_id', 'products.can_purchasable',
                    'products.show_stock_out'])
                ->with(['media', 'brand', 'variations'])
                ->withSum('stockItems', 'quantity')
        );

        $count = (clone $products)->count();
        $rows  = $count === 0 ? [] : (clone $products)
            ->limit(self::SAMPLE_PRODUCTS)
            ->get()
            ->map(fn (Product $product) => SeoSchema::sampleRow($product))
            ->all();

        $graph = [
            self::collectionPage($url, $name, $description, $rows !== []),
            self::breadcrumb($url, $name, $parents),
        ];

        // An empty ItemList is worse than none - Google reads it as a broken
        // signal - and the same rule the category pages follow.
        if ($rows !== []) {
            $graph[] = [
                '@type'           => 'ItemList',
                '@id'             => $url . '#products',
                'name'            => $name,
                'numberOfItems'   => $count,
                'itemListElement' => array_values(array_map(
                    fn (array $row, int $index) => SeoSchema::listItem($row, $index + 1),
                    $rows,
                    array_keys($rows)
                )),
            ];
        }

        return ['@context' => 'https://schema.org', '@graph' => $graph];
    }

    /** @return array<string,mixed> */
    private static function collectionPage(string $url, string $name, string $description, bool $hasList): array
    {
        $page = [
            '@type'       => 'CollectionPage',
            '@id'         => $url . '#collection',
            'name'        => $name,
            'description' => $description,
            'url'         => $url,
            'isPartOf'    => ['@id' => self::siteUrl() . '/#website'],
            'breadcrumb'  => ['@id' => $url . '#breadcrumb'],
        ];

        if ($hasList) {
            $page['mainEntity'] = ['@id' => $url . '#products'];
        }

        return $page;
    }

    /**
     * @param  array<int,array{name: string, path: string}>  $parents
     * @return array<string,mixed>
     */
    private static function breadcrumb(string $url, string $name, array $parents): array
    {
        $trail = [['name' => 'Home', 'url' => self::siteUrl() . '/']];

        foreach ($parents as $parent) {
            $trail[] = ['name' => $parent['name'], 'url' => self::siteUrl() . $parent['path']];
        }

        $trail[] = ['name' => $name, 'url' => $url];

        return [
            '@type'           => 'BreadcrumbList',
            '@id'             => $url . '#breadcrumb',
            'itemListElement' => array_map(fn ($step, $index) => [
                '@type'    => 'ListItem',
                'position' => $index + 1,
                'name'     => $step['name'],
                'item'     => $step['url'],
            ], $trail, array_keys($trail)),
        ];
    }

    /**
     * @param  callable(): array<string,mixed>  $build
     * @return array<string,mixed>
     */
    private static function remember(string $key, callable $build): array
    {
        try {
            return Cache::remember(self::CACHE_KEY . $key, now()->addMinutes(self::CACHE_MINUTES), $build);
        } catch (\Throwable $e) {
            // A hub page must still render without its markup.
            Log::warning('HubSchema::' . $key . ' failed: ' . $e->getMessage());

            return [];
        }
    }

    public static function forget(): void
    {
        foreach (['product', 'offers', 'most-popular', 'brands'] as $key) {
            Cache::forget(self::CACHE_KEY . $key);
        }
    }

    /**
     * Config-derived, never route(): this output is cached, so a hit on www
     * or on the bare IP must not fix the URLs for everyone.
     */
    private static function siteUrl(): string
    {
        return rtrim((string) config('app.url'), '/');
    }
}
