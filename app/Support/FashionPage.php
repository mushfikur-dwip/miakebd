<?php

namespace App\Support;

use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * /fashion - the fashion department's own front page: a shop inside the shop.
 *
 * WHY THIS EXISTS: fashion was fifty bangles, bags and hair clips filed under
 * Personal Care, with no page of its own, no menu entry and nothing for a
 * search engine to rank for "women's fashion" or "saree price in Bangladesh".
 * This page gives the department a front door: the banner, one button per
 * department (Women, Men), one tile per category the owner adds under them,
 * the newest, best-selling and discounted fashion products, and the
 * questions shoppers ask - from one array that feeds the crawler block, the
 * JSON-LD and the app's screen, so the three never disagree.
 *
 * Everything is read from the category tree (App\Support\Fashion) and live
 * products. A category added in the admin shows here on the next request;
 * nothing on this page is typed into the code but its wording.
 *
 * Facts only: counts, prices, the shop's delivery and return terms. Nothing
 * about authenticity or imports - those are the cosmetics shop's claims.
 */
class FashionPage
{
    private const CACHE_KEY     = 'suglow_fashion_page:v1';
    private const CACHE_MINUTES = 30;
    private const MISS          = '__no_fashion__';

    /** Products in each row of the page. */
    public const ROW = 12;
    /** Newest products named in the crawler block and the ItemList. */
    private const SAMPLE = 24;
    /** Categories named in a sentence before it becomes a list nobody reads. */
    private const NAMED = 4;

    /**
     * The page, or null while there is no active fashion department.
     *
     * @return array<string,mixed>|null
     */
    public static function build(): ?array
    {
        try {
            $cached = Cache::get(self::CACHE_KEY);

            if ($cached !== null) {
                return $cached === self::MISS ? null : $cached;
            }

            $page = self::compose();

            // A missing department is remembered for a minute only: the owner
            // who has just created the Fashion category should not wait.
            Cache::put(self::CACHE_KEY, $page ?? self::MISS, now()->addMinutes($page === null ? 1 : self::CACHE_MINUTES));

            return $page;
        } catch (\Throwable $e) {
            Log::warning('FashionPage failed', ['error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);

            return null;
        }
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * What GET /api/frontend/fashion sends the app: the page without the
     * parts only the server's own HTML uses.
     */
    public static function payload(array $page): array
    {
        return array_diff_key($page, array_flip(['url', 'keywords', 'robots', 'products', 'updated_at', 'image']));
    }

    /**
     * The three product rows, as the shop's own product cards.
     *
     * Not part of build(): a card carries the signed-in shopper's wishlist
     * flag, so these are read per request and only anonymous answers are
     * shared (the route's cache.public, never "shared").
     *
     * @return array{new_arrivals: \Illuminate\Support\Collection, best_sellers: \Illuminate\Support\Collection, offers: \Illuminate\Support\Collection}
     */
    public static function rows(int $limit = self::ROW): array
    {
        $ids = Fashion::tree()['ids'];

        if ($ids === []) {
            return ['new_arrivals' => collect(), 'best_sellers' => collect(), 'offers' => collect()];
        }

        $now = Carbon::now();

        return [
            'new_arrivals' => self::cards($ids)->orderByDesc('products.id')->limit($limit)->get(),
            // Only what has really been ordered: a row headed "best sellers"
            // that lists products nobody bought would be a lie.
            'best_sellers' => self::cards($ids)
                ->has('orderCountable')
                ->withCount('orderCountable')
                ->orderByDesc('order_countable_count')
                ->orderByDesc('products.id')
                ->limit($limit)
                ->get(),
            'offers' => self::cards($ids)
                ->where('products.offer_start_date', '<=', $now)
                ->where('products.offer_end_date', '>=', $now)
                ->where('products.discount', '>', 0)
                ->orderByDesc('products.id')
                ->limit($limit)
                ->get(),
        ];
    }

    /** CollectionPage + BreadcrumbList + the categories + the newest products + FAQPage. */
    public static function structuredData(array $page): array
    {
        $siteUrl = rtrim((string) config('app.url'), '/');
        $url     = $page['url'];

        $collection = [
            '@type'       => 'CollectionPage',
            '@id'         => $url . '#collection',
            'url'         => $url,
            'name'        => $page['heading'],
            'description' => $page['description'],
            'inLanguage'  => 'en',
            'isPartOf'    => ['@id' => $siteUrl . '/#website'],
            'about'       => ['@id' => $siteUrl . '/#organization'],
            'breadcrumb'  => ['@id' => $url . '#breadcrumb'],
        ];

        if ($modified = SeoSchema::isoDate($page['updated_at'] ?? null)) {
            $collection['dateModified'] = $modified;
        }
        if (!empty($page['image'])) {
            $collection['primaryImageOfPage'] = ['@type' => 'ImageObject', 'url' => $page['image']];
        }
        if (!empty($page['products'])) {
            $collection['mainEntity'] = ['@id' => $url . '#products'];
        }

        $graph = [
            $collection,
            [
                '@type'           => 'BreadcrumbList',
                '@id'             => $url . '#breadcrumb',
                'itemListElement' => [
                    ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => $siteUrl . '/'],
                    ['@type' => 'ListItem', 'position' => 2, 'name' => $page['name'], 'item' => $url],
                ],
            ],
        ];

        // The department's own pages, in menu order: what a search engine
        // reads the section's structure from. Only pages with products -
        // an empty category is noindex and has no place in a list of them.
        $pages = [];
        foreach ($page['departments'] as $department) {
            if ($department['count'] > 0) {
                $pages[] = ['name' => $department['name'], 'url' => $department['url']];
            }
            foreach ($department['categories'] as $category) {
                if ($category['count'] > 0) {
                    $pages[] = ['name' => $category['name'], 'url' => $category['url']];
                }
            }
        }

        if ($pages !== []) {
            $graph[] = [
                '@type'           => 'ItemList',
                '@id'             => $url . '#categories',
                'name'            => $page['name'] . ' categories',
                'numberOfItems'   => count($pages),
                'itemListElement' => array_map(fn (array $entry, int $index) => [
                    '@type'    => 'ListItem',
                    'position' => $index + 1,
                    'name'     => $entry['name'],
                    'url'      => $entry['url'],
                ], $pages, array_keys($pages)),
            ];
        }

        if (!empty($page['products'])) {
            $graph[] = [
                '@type'           => 'ItemList',
                '@id'             => $url . '#products',
                'name'            => 'New arrivals in ' . mb_strtolower($page['name']),
                'numberOfItems'   => count($page['products']),
                'itemListElement' => array_values(array_map(
                    fn (array $product, int $index) => SeoSchema::listItem($product, $index + 1),
                    $page['products'],
                    array_keys($page['products'])
                )),
            ];
        }

        if ($faq = CollectionSeo::faqNode($url, $page['faqs'])) {
            $graph[] = $faq;
        }

        return ['@context' => 'https://schema.org', '@graph' => $graph];
    }

    private static function compose(): ?array
    {
        $tree = Fashion::tree();

        if ($tree['root'] === null) {
            return null;
        }

        $root = ProductCategory::query()->with('media')->find($tree['root']['id']);

        if ($root === null) {
            return null;
        }

        $siteUrl    = rtrim((string) config('app.url'), '/');
        $rootName   = $tree['root']['name'];
        $categories = $tree['parents'] === []
            ? collect()
            : ProductCategory::query()->with('media')
                ->whereIn('id', array_keys($tree['parents']))
                ->where('status', Status::ACTIVE)
                ->whereNotNull('slug')
                ->where('slug', '<>', '')
                ->orderBy('id')
                ->get();

        $counts = self::subtreeCounts($tree);
        $count  = (int) ($counts[$tree['root']['id']] ?? 0);

        $departments = [];
        foreach ($tree['departments'] as $department) {
            $model = $categories->firstWhere('id', $department['id']);

            if ($model === null) {
                continue;
            }

            $children = [];
            foreach ($categories->where('parent_id', $department['id']) as $child) {
                $name = CategoryMetaResolver::displayName($child->name);

                if ($name === '') {
                    continue;
                }

                $children[] = [
                    'id'    => (int) $child->id,
                    'name'  => $name,
                    'slug'  => (string) $child->slug,
                    'url'   => CategoryMetaResolver::url((string) $child->slug),
                    'image' => self::picture($child, 'thumb'),
                    'count' => (int) ($counts[$child->id] ?? 0),
                ];
            }

            $departments[] = [
                'id'         => $department['id'],
                'name'       => $department['name'],
                // "women", "men", "kids" - or null for a department named
                // after what it sells (Bags), which nobody shops "for".
                'audience'   => Fashion::audienceOf($department['id']),
                'label'      => Fashion::shortLabel($department['name']),
                'slug'       => $department['slug'],
                'url'        => CategoryMetaResolver::url($department['slug']),
                'image'      => self::picture($model, 'cover'),
                'count'      => (int) ($counts[$department['id']] ?? 0),
                'categories' => $children,
            ];
        }

        $products = self::onSale($tree['ids']);
        [$min, $max, $cheapest, $dearest] = $count > 0 ? CollectionSeo::prices($products) : [null, null, null, null];
        $range = CollectionSeo::range($min, $max);

        // "Fashion for Women & Men": only the departments named for who they
        // dress. A third one called Bags must not make it "... for Bags".
        $labels  = array_column(array_filter($departments, fn (array $department) => $department['audience'] !== null), 'label');
        $heading = $rootName . ($labels !== [] ? ' for ' . self::joined($labels, ' & ') : '');
        $banner  = $root->banner;
        $stocked = self::stockedCategories($departments);
        // The fullest few by name; "and more" only when there really are more.
        $named   = ['names' => array_slice($stocked, 0, self::NAMED), 'more' => count($stocked) > self::NAMED];

        $title = filled($root->seo_title)
            ? SeoSchema::cleanName($root->seo_title)
            : SeoSchema::limit("{$heading} in Bangladesh — Shop Online | Suglow", 65);

        return [
            'title'       => $title,
            'description' => self::description($root, $rootName, $count, $min, $named),
            'keywords'    => self::keywords($rootName, $departments),
            'url'         => $siteUrl . Fashion::PATH,
            'image'       => $banner ?: self::picture($root, 'cover'),
            // Nothing to sell yet: the page answers, so the menu link never
            // 404s, but it is thin and stays out of the index - the same rule
            // as an empty category.
            'robots'      => $count > 0 ? 'index, follow, max-image-preview:large' : 'noindex, follow',
            'eyebrow'     => 'Suglow ' . $rootName,
            'name'        => $rootName,
            'heading'     => $heading,
            'intro'       => self::intro($root, $rootName, $count, $range, $labels, $named),
            'banner'      => $banner,
            'departments' => $departments,
            'count'       => $count,
            'price_range' => $range,
            'updated_at'  => $count > 0 ? SeoSchema::highWaterMark($products) : null,
            'products'    => $count > 0 ? self::sample($tree['ids']) : [],
            'faqs'        => self::faqs($rootName, $count, $range, $cheapest, $dearest, $departments),
        ];
    }

    /** What the department sells online: active, on the website, in these categories. */
    private static function onSale(array $categoryIds): Builder
    {
        return Product::query()
            ->whereIn('product_category_id', $categoryIds)
            ->where('status', Status::ACTIVE)
            ->storefront();
    }

    /**
     * Products per category, each category's own plus everything beneath it
     * - the figure its listing page shows. One grouped query for the whole
     * department.
     *
     * @return array<int,int> category id => products
     */
    private static function subtreeCounts(array $tree): array
    {
        $own = self::onSale($tree['ids'])
            ->selectRaw('product_category_id, COUNT(*) as aggregate')
            ->groupBy('product_category_id')
            ->pluck('aggregate', 'product_category_id');

        $counts = [];

        foreach ($own as $categoryId => $products) {
            $id = (int) $categoryId;

            for ($hops = 0; $hops < 12; $hops++) {
                $counts[$id] = ($counts[$id] ?? 0) + (int) $products;

                if (!isset($tree['parents'][$id])) {
                    break;
                }

                $id = $tree['parents'][$id];
            }
        }

        return $counts;
    }

    /** The newest products, as the rows the category pages publish (SeoSchema::sampleRow). */
    private static function sample(array $categoryIds): array
    {
        try {
            return Product::query()
                ->select(['id', 'name', 'slug', 'selling_price', 'variation_price', 'discount',
                    'offer_start_date', 'offer_end_date', 'product_brand_id', 'can_purchasable', 'show_stock_out'])
                ->with(['media', 'brand', 'variations'])
                ->withSum('stockItems', 'quantity')
                ->whereIn('product_category_id', $categoryIds)
                ->where('status', Status::ACTIVE)
                ->storefront()
                ->whereNotNull('slug')
                ->where('slug', '<>', '')
                ->orderByDesc('id')
                ->limit(self::SAMPLE)
                ->get()
                ->map(fn (Product $product) => SeoSchema::sampleRow($product))
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** The shop's product card query (ProductService), kept to the department. */
    private static function cards(array $categoryIds): Builder
    {
        return Product::storefront()
            ->select('products.id', 'products.name', 'products.sku', 'products.slug', 'products.product_category_id',
                'products.selling_price', 'products.variation_price', 'products.add_to_flash_sale',
                'products.offer_start_date', 'products.offer_end_date', 'products.discount', 'products.status',
                'products.show_stock_out', 'products.can_purchasable', 'products.maximum_purchase_quantity',
                'products.shipping_type', 'products.shipping_cost', 'products.is_product_quantity_multiply')
            ->withStockQuantity()
            ->withReviewRating()
            ->with(['wishlist' => fn ($query) => $query->where('user_id', Auth::check() ? Auth::user()->id : 0)])
            ->with('media', 'variations', 'taxes')
            ->active('products.status')
            ->whereIn('products.product_category_id', $categoryIds);
    }

    /**
     * A category's uploaded picture, or null when it has none - the page
     * then draws its own tile instead of the grey placeholder.
     */
    private static function picture(ProductCategory $category, string $size): ?string
    {
        try {
            if ($category->getMedia('product-category')->isEmpty()) {
                return null;
            }

            $url = $size === 'cover' ? $category->cover : $category->thumb;

            return is_string($url) && $url !== '' ? $url : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The categories worth naming in a sentence: those with products, the
     * fullest first.
     *
     * @return array<int,array{name: string, count: int}>
     */
    private static function stockedCategories(array $departments): array
    {
        $stocked = [];

        foreach ($departments as $department) {
            // A department that is itself the shelf (Bags, with products
            // filed straight under it) is named like a category.
            if ($department['audience'] === null && $department['count'] > 0 && $department['categories'] === []) {
                $stocked[] = ['name' => $department['name'], 'count' => $department['count']];
            }

            foreach ($department['categories'] as $category) {
                if ($category['count'] > 0) {
                    $stocked[] = ['name' => $category['name'], 'count' => $category['count']];
                }
            }
        }

        usort($stocked, fn (array $a, array $b) => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

        return $stocked;
    }

    /** "Jewellery, Bags and Hair Accessories", with "and more" when the list was cut. Empty without categories. */
    private static function namedList(array $named): string
    {
        if ($named['names'] === []) {
            return '';
        }

        return $named['more']
            ? implode(', ', array_column($named['names'], 'name')) . ' and more'
            : CollectionSeo::listNames($named['names']);
    }

    private static function description(ProductCategory $root, string $rootName, int $count, ?float $min, array $named): string
    {
        if (filled($root->seo_description)) {
            return SeoSchema::limit(SeoSchema::plainText($root->seo_description), 158);
        }

        $terms = 'Cash on delivery across Bangladesh, ' . ProductSeoContent::RETURN_DAYS . '-day returns. Call ' . SiteSchema::PHONE_TEXT . '.';

        if ($count === 0) {
            return SeoSchema::limit("Suglow {$rootName}: clothing, jewellery, bags and accessories for women and men. {$terms}", 158);
        }

        $what = self::namedList($named) ?: "{$count} " . ($count === 1 ? 'item' : 'items');

        return SeoSchema::limit(
            "Shop {$what} at Suglow {$rootName}" . ($min ? ', from ' . CollectionSeo::money($min) : '') . ". {$terms}",
            158
        );
    }

    /** @return string[] */
    private static function intro(ProductCategory $root, string $rootName, int $count, ?string $range, array $labels, array $named): array
    {
        $written = CollectionSeo::paragraphs($root->seo_content);

        if ($written !== []) {
            return $written;
        }

        $intro = [];
        $own   = SeoSchema::plainText($root->description);

        if (mb_strlen($own) > 60) {
            $intro[] = $own;
        }

        $lower = mb_strtolower($rootName);
        $for   = $labels !== [] ? ' for ' . self::joined(array_map('mb_strtolower', $labels), ' and ') : '';

        if ($count > 0) {
            $price = $range ? (str_contains($range, '–') ? 'priced from ' . str_replace('–', ' to ', $range) : "at {$range}") : '';
            $list  = self::namedList($named);

            // "... 62 items for women and men — Jewellery, Bags and Hair
            // Accessories — priced from ৳10 to ৳2,200."
            $intro[] = "Suglow {$rootName} is the {$lower} section of Suglow, with {$count} " . ($count === 1 ? 'item' : 'items') . $for
                . ($list !== '' ? " — {$list}" . ($price !== '' ? ' — ' : '') : ($price !== '' ? ', ' : ''))
                . $price . '.';
        } else {
            $intro[] = "Suglow {$rootName} is the {$lower} section of Suglow{$for}. New styles are being added.";
        }

        $intro[] = 'Every item can be ordered online with cash on delivery anywhere in Bangladesh, is delivered in 1 to 3 days and comes with a '
            . ProductSeoContent::RETURN_DAYS . '-day return policy. Suglow has two outlets in Rangpur City; call '
            . SiteSchema::PHONE_TEXT . ' (24/7) to ask what is in store.';

        return $intro;
    }

    /** @return array<int,array{question: string, answer: string}> */
    private static function faqs(string $rootName, int $count, ?string $range, ?array $cheapest, ?array $dearest, array $departments): array
    {
        $faqs  = [];
        $lower = mb_strtolower($rootName);

        if ($count > 0) {
            $shelves = [];
            foreach ($departments as $department) {
                $stocked = array_values(array_filter($department['categories'], fn (array $category) => $category['count'] > 0));
                if ($stocked !== []) {
                    $shelves[] = "In {$department['name']}: " . CollectionSeo::listNames($stocked) . '.';
                }
            }

            $faqs[] = [
                'question' => "What can I buy at Suglow {$rootName}?",
                'answer'   => "Suglow {$rootName} has {$count} " . ($count === 1 ? 'item' : 'items') . '.'
                    . ($shelves !== [] ? ' ' . implode(' ', $shelves) : '') . ' New styles are added as they arrive.',
            ];
        }

        if ($range) {
            $answer = ucfirst($lower) . ' items at Suglow cost ' . (str_contains($range, '–') ? 'from ' . str_replace('–', ' to ', $range) : $range) . '.';

            if ($cheapest && $dearest && $cheapest['name'] !== $dearest['name']) {
                $answer .= " {$cheapest['name']} is " . CollectionSeo::money($cheapest['price'])
                    . " and {$dearest['name']} is " . CollectionSeo::money($dearest['price']) . '.';
            }

            $faqs[] = [
                'question' => "What is the price range at Suglow {$rootName}?",
                'answer'   => $answer . ' The prices on suglow.com are always the current ones.',
            ];
        }

        $rate = SeoSchema::shippingRate();

        $faqs[] = [
            'question' => "Can I order {$lower} items with cash on delivery in Bangladesh?",
            'answer'   => 'Yes. Order at suglow.com and pay in cash when it arrives. Suglow delivers nationwide, including ' . CollectionSeo::CITIES
                . ', in 1 to 3 days' . ($rate > 0 ? '; the delivery charge is ' . CollectionSeo::money($rate) . '.' : '.'),
        ];
        $faqs[] = [
            'question' => "Can I return a {$lower} item if it does not fit?",
            'answer'   => 'Yes. Every product at Suglow comes with a ' . ProductSeoContent::RETURN_DAYS . '-day return policy. Call '
                . SiteSchema::PHONE_TEXT . ' (24/7) to arrange it.',
        ];
        $faqs[] = [
            'question' => 'Does Suglow have a shop I can visit?',
            'answer'   => 'Yes. Suglow has two outlets in Rangpur City: ' . CollectionSeo::OUTLETS . '. Call ' . SiteSchema::PHONE_TEXT
                . " to check whether a {$lower} item is in store; everything on suglow.com can be ordered online.",
        ];
        $faqs[] = [
            'question' => "Is Suglow {$rootName} the same shop as Suglow?",
            'answer'   => "Yes. Suglow {$rootName} is a section of suglow.com, the cosmetics and skincare shop: one cart, one checkout and one delivery for beauty and {$lower} together.",
        ];

        return $faqs;
    }

    private static function keywords(string $rootName, array $departments): string
    {
        $lower = mb_strtolower($rootName);
        $terms = [
            "online {$lower} shop bangladesh",
            "{$lower} bd",
            "{$lower} price in bangladesh",
            "suglow {$lower}",
        ];

        foreach ($departments as $department) {
            $terms[] = mb_strtolower($department['name']) . ' bangladesh';
            $terms   = array_merge($terms, array_slice(FashionTerms::for($department['name'])['keywords'], 0, 2));

            foreach (array_slice($department['categories'], 0, 6) as $category) {
                $terms[] = mb_strtolower($category['name']) . ' price in bangladesh';
            }
        }

        return implode(', ', array_slice(array_values(array_unique($terms)), 0, 24));
    }

    /** "Women & Men", "women, men and kids". */
    private static function joined(array $words, string $last): string
    {
        $words = array_values($words);
        $tail  = array_pop($words);

        return $words === [] ? (string) $tail : implode(', ', $words) . $last . $tail;
    }
}
