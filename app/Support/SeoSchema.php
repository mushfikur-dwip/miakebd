<?php

namespace App\Support;

use App\Libraries\AppLibrary;
use App\Models\Product;

class SeoSchema
{
    /**
     * The product's price as the customer sees it, and its regular price when
     * an offer is running. One place, because the JSON-LD, the social preview,
     * the catalogue feed and the product page must never disagree on a price -
     * Google and Meta both disapprove items whose markup contradicts the page.
     *
     * @return array{current: float, regular: float, on_sale: bool, sale_ends: ?string, sale_starts: ?string}
     */
    public static function pricing(Product $product): array
    {
        $regular = (float) (count($product->variations) > 0 ? $product->variation_price : $product->selling_price);
        $onSale  = AppLibrary::isBetweenDate($product->offer_start_date, $product->offer_end_date)
            && (float) $product->discount > 0;
        $current = $onSale ? $regular - (($regular / 100) * (float) $product->discount) : $regular;

        return [
            'current'     => round($current, 2),
            'regular'     => round($regular, 2),
            'on_sale'     => $onSale && $current < $regular,
            'sale_starts' => $onSale ? date('c', strtotime((string) $product->offer_start_date)) : null,
            'sale_ends'   => $onSale ? date('c', strtotime((string) $product->offer_end_date)) : null,
        ];
    }

    /**
     * A name as it should be shown to a search engine: no control characters
     * (a category here is stored as "\x1DSkin Care"), no doubled spaces.
     */
    public static function cleanName(?string $value): string
    {
        $value = html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value);

        return trim(preg_replace('/\s+/u', ' ', $value));
    }

    /**
     * The brand worth naming - never the placeholder brand that products
     * without one are filed under.
     */
    public static function brandName(Product $product): ?string
    {
        $brand = $product->brand;

        if (!$brand || (bool) ($brand->is_default ?? false)) {
            return null;
        }

        return self::cleanName($brand->name) ?: null;
    }

    /**
     * A real description for a product nobody has written one for yet.
     *
     * Products added after the SEO import have no product_seos row, and some
     * have no description either, so their only "description" was their own
     * name repeated - which is what Google showed under the link, and all an
     * AI assistant had to go on. This says
     * what a shopper searching for the product wants to know: that it is
     * genuine, what it costs, who makes it and how it arrives.
     */
    public static function fallbackDescription(Product $product): string
    {
        $name     = self::cleanName($product->name);
        $brand    = self::brandName($product);
        $category = self::cleanName($product->category?->name);
        $price    = self::pricing($product)['current'];

        // A fashion item (App\Support\Fashion) is named for its range:
        // "100% authentic" is what the shop says of its imported cosmetics.
        $what = Fashion::has($product->product_category_id)
            ? ucfirst(trim(($brand ? "{$brand} " : '') . ($category ? mb_strtolower($category) : 'fashion item') . ' from Suglow Fashion'))
            : trim(($brand ? "100% authentic {$brand}" : '100% authentic') . ($category ? ' ' . mb_strtolower($category) : ''));

        $parts = ["Buy {$name} in Bangladesh"];
        if ($price > 0) {
            $parts[0] .= ' at ৳' . number_format($price, 0);
        }
        // Kept near Google's ~160-character snippet: the shop's name is
        // already in the title, so it is not repeated here.
        $parts[] = $what;
        $parts[] = 'Cash on delivery across Bangladesh, delivered in 1-3 days';

        return implode('. ', $parts) . '.';
    }

    /**
     * Whether a stored description is real text rather than the product's
     * name pasted back in.
     */
    public static function hasRealDescription(Product $product): bool
    {
        $description = self::plainText($product->seo?->description ?: $product->description);
        $name        = self::cleanName($product->name);

        return $description !== ''
            && mb_strtolower(self::cleanName($description)) !== mb_strtolower($name)
            && mb_strlen($description) >= 40;
    }

    /** The description to publish: the written one, or the generated one. */
    public static function description(Product $product): string
    {
        if (!self::hasRealDescription($product)) {
            return self::fallbackDescription($product);
        }

        // leadBlock() only for an SEO row: that is where the import's extra
        // blocks are. A product's own description is published as written.
        $written = filled($product->seo?->description)
            ? self::leadBlock(self::plainText($product->seo->description))
            : self::plainText($product->description);

        // A row that is nothing but the question block or the keyword list
        // leaves no sentence to publish.
        return mb_strlen($written) >= 40 ? $written : self::fallbackDescription($product);
    }

    /**
     * The sentence or two that describe the product, without what the 2025
     * SEO import appended to them.
     *
     * An imported row is "description, question and answer, Product details,
     * Related search keywords", separated by blank lines - which plainText()
     * cuts at. Where the import lost the blank lines the row is one block,
     * and the whole of it was published as the page's meta description, its
     * social preview and the Product markup's description: 3,379 characters
     * on /product/lotus-herbals-oil-control-facewash-100g, some sixty search
     * phrases among them. A list of search phrases in a description is what
     * Google's spam policy calls keyword stuffing, so the cut is made on the
     * blocks' own opening words as well.
     */
    public static function leadBlock(string $text): string
    {
        $lead = preg_split(
            '/\s*(?:\bQ\s*:|\bProduct details\s*[—–-]|\bRelated search keywords\s*[—–:-]|\bProduct\s*\|)/iu',
            $text
        )[0] ?? '';

        // Still glued: the question block opens with a question word starting
        // a fresh sentence. Only past 175 characters, so a short description
        // that happens to contain "What" is left whole.
        if (mb_strlen($lead) > 175) {
            $lead = preg_split(
                '/(?<=[.!?])\s+(?=(?:What|Is|Are|Does|Do|How|Where|Which|Why|When|Can|Should)\b)/u',
                $lead
            )[0] ?? $lead;
        }

        return trim($lead);
    }

    public static function product(Product $product): array
    {
        $pricing = self::pricing($product);
        $currentPrice = $pricing['current'];
        $inStock = self::isInStock($product);
        // Config-derived for the same reason as the canonical in
        // RootController: this URL becomes the schema @id and Offer.url, and
        // must not vary with the host the request happened to use.
        $siteUrl = rtrim((string) config('app.url'), '/');
        $url = $siteUrl . '/product/' . rawurlencode($product->slug);

        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            '@id' => $url.'#product',
            // Google rejects a Merchant listing name over 150 characters
            // ("Invalid string length in field name"). Ten products here run to
            // 190. Capped for the markup only — the page and the database keep
            // the full name.
            'name' => self::limit(self::cleanName($product->name), 150),
            // Google caps this at 5,000 characters.
            'description' => self::limit(self::description($product), 5000),
            'url' => $url,
            'image' => self::images($product) ?: null,
            'sku' => $product->sku,
            'category' => self::cleanName($product->category?->name) ?: null,
            // When these facts were last confirmed. Answer engines prefer a
            // source they can date, and the sitemap already publishes the
            // same timestamp for the same page.
            'dateModified' => $product->updated_at?->toIso8601String(),
            'offers' => self::offers($product, $pricing, $inStock, $url, $siteUrl),
        ];

        // Global identifier. Only a genuine, check-digit-valid manufacturer
        // barcode — see gtinFor() for why internally generated codes are
        // deliberately excluded.
        if ($gtin = self::gtinFor($product)) {
            $schema += $gtin;
        }

        if ($brand = self::brandName($product)) {
            // The same @id the brand page declares, so the product graph and
            // the brand page graph describe one brand entity.
            $schema['brand'] = array_filter([
                '@type' => 'Brand',
                '@id'   => filled($product->brand?->slug) ? BrandMetaResolver::url((string) $product->brand->slug) . '#brand' : null,
                'name'  => $brand,
            ]);
        }

        // Size, origin and type as the name states them, and the country of
        // origin as its own property. See ProductNameFacts.
        $facts      = ProductSeoContent::nameFacts($product);
        $type       = ProductSeoContent::type($product, $facts);
        $properties = [];
        foreach (['Size' => $facts['size'], 'Origin' => $facts['origin'], 'Type' => $type['name'] ?? null] as $property => $value) {
            if ($value !== null && $value !== '') {
                $properties[] = ['@type' => 'PropertyValue', 'name' => $property, 'value' => $value];
            }
        }
        if ($properties !== []) {
            $schema['additionalProperty'] = $properties;
        }
        if (!empty($facts['origin'])) {
            $schema['countryOfOrigin'] = ['@type' => 'Country', 'name' => $facts['origin']];
        }

        if ((int) $product->rating_star_count > 0 && (float) $product->rating_star > 0) {
            $schema['aggregateRating'] = [
                '@type' => 'AggregateRating',
                'ratingValue' => round((float) $product->rating_star / (int) $product->rating_star_count, 2),
                'reviewCount' => (int) $product->rating_star_count,
            ];
        }

        if ($reviews = self::reviews($product)) {
            $schema['review'] = $reviews;
        }

        return array_filter($schema, fn ($value) => $value !== null && $value !== '');
    }

    /**
     * The newest updated_at behind a set of products: the date a listing page
     * last really changed.
     *
     * One aggregate query, never one per product, and the callers all cache
     * their result for 30 minutes. Used for the CollectionPage dateModified
     * and for the sitemap's lastmod, so the two always agree.
     */
    public static function highWaterMark(\Illuminate\Database\Eloquent\Builder $products): ?\Illuminate\Support\Carbon
    {
        try {
            $value = (clone $products)->max('updated_at');

            return $value ? \Illuminate\Support\Carbon::parse($value) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * One row of a listing page, as the three meta resolvers cache it and as
     * listItem() publishes it: enough for an engine to answer "cheapest
     * sunscreen in Bangladesh" from the collection page alone.
     *
     * The `cover` conversion, not `preview`: the same ~30 KB file the shop's
     * own product grid shows, where the preview is a 1536px original that can
     * run to 3 MB - 48 of those per list page is crawl budget nobody has.
     *
     * @return array{name: string, url: string, price: float, image: ?string, brand: ?string, in_stock: bool}
     */
    public static function sampleRow(Product $product): array
    {
        $image = $product->getMedia('product')->first() ? $product->cover : null;

        return [
            'name'     => self::cleanName($product->name),
            // Config-derived, never route(): these rows are cached, so a hit
            // on www or on the bare IP must not fix the URL for everyone.
            'url'      => rtrim((string) config('app.url'), '/') . '/product/' . rawurlencode((string) $product->slug),
            'price'    => self::pricing($product)['current'],
            'image'    => $image && !str_contains($image, '/images/default/') ? $image : null,
            'brand'    => self::brandName($product),
            'in_stock' => self::isInStock($product),
        ];
    }

    /**
     * One ItemList entry: the plain name and URL it always had, plus the
     * product itself with price, availability, image and brand.
     *
     * A list of names and links made an engine fetch 48 product pages to
     * learn a single price, so it quoted a competitor whose collection markup
     * states prices inline. Everything here comes out of sampleRow(), which
     * the page's own crawler rows are built from, so the two cannot disagree.
     *
     * @param  array<string,mixed>  $product  a sampleRow()
     * @return array<string,mixed>
     */
    public static function listItem(array $product, int $position): array
    {
        $url   = $product['url'] ?? null;
        $price = (float) ($product['price'] ?? 0);

        $item = array_filter([
            '@type'  => 'Product',
            '@id'    => $url ? $url . '#product' : null,
            'name'   => $product['name'] ?? null,
            'url'    => $url,
            'image'  => $product['image'] ?? null,
            'brand'  => !empty($product['brand'])
                ? ['@type' => 'Brand', 'name' => $product['brand']]
                : null,
            'offers' => $price > 0 ? array_filter([
                '@type'         => 'Offer',
                'url'           => $url,
                'priceCurrency' => 'BDT',
                'price'         => number_format($price, 2, '.', ''),
                'availability'  => array_key_exists('in_stock', $product)
                    ? ($product['in_stock'] ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock')
                    : null,
            ]) : null,
        ], fn ($value) => $value !== null && $value !== '');

        return [
            '@type'    => 'ListItem',
            'position' => $position,
            'name'     => $product['name'] ?? null,
            'url'      => $url,
            'item'     => $item,
        ];
    }

    /**
     * A stored timestamp as schema.org wants it, from whatever the cache
     * handed back (a Carbon, or a string once a cache driver has been through
     * it). Null for anything unparseable - a wrong date is worse than none.
     */
    public static function isoDate(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return \Illuminate\Support\Carbon::instance($value)->toIso8601String();
        }

        if (is_string($value) && $value !== '') {
            try {
                return \Illuminate\Support\Carbon::parse($value)->toIso8601String();
            } catch (\Throwable $e) {
                return null;
            }
        }

        return null;
    }

    /**
     * What the product costs, as one Offer - or, when it is sold in several
     * sizes at several prices, as an AggregateOffer stating the whole range.
     *
     * The single Offer used to state products.variation_price, which is the
     * CHEAPEST variant: a 30ml/50ml product told Google the 30ml price while
     * the page charged the 50ml one as soon as the shopper picked a size.
     * Google reads that as a price mismatch and Merchant Center disapproves
     * the item.
     *
     * @return array<string,mixed>
     */
    private static function offers(Product $product, array $pricing, bool $inStock, string $url, string $siteUrl): array
    {
        $range = self::variationRange($product, $pricing);

        $money = [
            'priceCurrency' => 'BDT',
        ] + ($range === null
            ? ['price' => number_format((float) $pricing['current'], 2, '.', '')]
            : [
                'lowPrice'   => number_format($range['low'], 2, '.', ''),
                'highPrice'  => number_format($range['high'], 2, '.', ''),
                'offerCount' => $range['count'],
            ]);

        return array_filter([
            '@type' => $range === null ? 'Offer' : 'AggregateOffer',
            'url' => $url,
        ] + $money + [
            // Only when the price really does expire - an offer's end.
            // Google warns when it is missing, but an invented date would
            // tell it the regular price stops being valid on that day, and
            // the shop makes no such promise for an ordinary price.
            'priceValidUntil' => $pricing['on_sale'] ? substr((string) $pricing['sale_ends'], 0, 10) : null,
            // The regular price, shown struck through in Google's results
            // while an offer runs. Not for a range: the struck-through price
            // would describe only the cheapest size.
            'priceSpecification' => $pricing['on_sale'] && $range === null ? [
                '@type' => 'UnitPriceSpecification',
                'priceType' => 'https://schema.org/StrikethroughPrice',
                'price' => number_format($pricing['regular'], 2, '.', ''),
                'priceCurrency' => 'BDT',
            ] : null,
            'itemCondition' => 'https://schema.org/NewCondition',
            'availability' => $inStock
                ? 'https://schema.org/InStock'
                : 'https://schema.org/OutOfStock',
            // The same entity the site-wide graph declares, so Google and
            // AI answers attribute every offer to one known retailer.
            'seller' => ['@id' => $siteUrl . '/#organization'],
            'hasMerchantReturnPolicy' => self::returnPolicy(),
            'shippingDetails' => self::shippingDetails(),
        ], fn ($value) => $value !== null && $value !== '');
    }

    /**
     * The cheapest and dearest variant, and how many are priced - null when
     * the product is not sold at two different prices, which is when a plain
     * Offer is the right markup.
     *
     * @return array{low: float, high: float, count: int}|null
     */
    private static function variationRange(Product $product, array $pricing): ?array
    {
        $prices = collect($product->variations)
            ->map(fn ($variation) => (float) $variation->price)
            ->filter(fn (float $price) => $price > 0)
            ->values();

        if ($prices->count() < 2 || $prices->max() <= $prices->min()) {
            return null;
        }

        // The offer is a percentage off whatever the chosen size costs, so it
        // moves both ends of the range by the same percentage.
        $discount = $pricing['on_sale'] ? (float) $product->discount : 0.0;
        $sale     = fn (float $price) => round($discount > 0 ? $price - (($price / 100) * $discount) : $price, 2);

        return [
            'low'   => $sale((float) $prices->min()),
            'high'  => $sale((float) $prices->max()),
            'count' => $prices->count(),
        ];
    }

    /**
     * The product's own photos. The stock "no image" placeholder is not a
     * photo of this product: 1,052 of 1,553 products had no media row at all,
     * and publishing /images/default/product/cover.png as `image` told Google
     * and every AI crawler that grey square WAS the product - a false fact,
     * and grounds for Merchant Center disapproval. Same rule as the image
     * sitemap (GenerateSitemap::productImages()); with nothing real left the
     * markup carries no image at all, which is the honest state.
     *
     * @return list<string>
     */
    public static function images(Product $product): array
    {
        try {
            $urls = $product->previews ?: [$product->cover];
        } catch (\Throwable $e) {
            return [];
        }

        return array_values(array_filter(
            $urls,
            fn ($url) => is_string($url) && $url !== '' && !str_contains($url, '/images/default/')
        ));
    }

    /**
     * Individual reviews, and ONLY real ones.
     *
     * Search Console reports `review` as missing because the store genuinely has
     * none yet. That is the correct state to be in: marking up reviews that were
     * not written by customers breaches Google's structured data policy and
     * risks a manual action against the whole site. This emits nothing until a
     * customer actually writes one, then starts working on its own.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function reviews(Product $product): array
    {
        if (!$product->relationLoaded('reviews')) {
            return [];
        }

        return $product->reviews
            ->filter(fn ($review) => filled($review->review) && (int) $review->star > 0)
            ->sortByDesc('created_at')
            // Five is plenty for the rich result; the page itself lists them all.
            ->take(5)
            ->map(fn ($review) => array_filter([
                '@type' => 'Review',
                'reviewRating' => [
                    '@type' => 'Rating',
                    'ratingValue' => (int) $review->star,
                    'bestRating' => 5,
                    'worstRating' => 1,
                ],
                'author' => [
                    '@type' => 'Person',
                    // Reviewer name is required; fall back rather than emit an
                    // empty author, which Google flags as invalid.
                    'name' => $review->user?->name ?: 'Verified buyer',
                ],
                'reviewBody' => self::plainText($review->review),
                'datePublished' => $review->created_at?->toDateString(),
            ]))
            ->values()
            ->all();
    }

    /**
     * Return policy, as confirmed by the store: 7 days, free returns.
     *
     * @return array<string,mixed>
     */
    private static function returnPolicy(): array
    {
        return [
            '@type' => 'MerchantReturnPolicy',
            'applicableCountry' => 'BD',
            'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
            'merchantReturnDays' => 7,
            'returnMethod' => 'https://schema.org/ReturnByMail',
            'returnFees' => 'https://schema.org/FreeReturn',
        ];
    }

    /**
     * Delivery: flat rate nationwide, 0-1 day handling, 1-3 days transit.
     *
     * The rate is read from the shipping_setup settings rather than hardcoded,
     * so changing it in the admin panel updates what Google is told.
     *
     * @return array<string,mixed>
     */
    private static function shippingDetails(): array
    {
        $rate = self::shippingRate();

        return [
            '@type' => 'OfferShippingDetails',
            'shippingRate' => [
                '@type' => 'MonetaryAmount',
                'value' => number_format($rate, 2, '.', ''),
                'currency' => 'BDT',
            ],
            'shippingDestination' => [
                '@type' => 'DefinedRegion',
                'addressCountry' => 'BD',
            ],
            'deliveryTime' => [
                '@type' => 'ShippingDeliveryTime',
                'handlingTime' => [
                    '@type' => 'QuantitativeValue',
                    'minValue' => 0,
                    'maxValue' => 1,
                    'unitCode' => 'DAY',
                ],
                'transitTime' => [
                    '@type' => 'QuantitativeValue',
                    'minValue' => 1,
                    'maxValue' => 3,
                    'unitCode' => 'DAY',
                ],
            ],
        ];
    }

    /**
     * The nationwide flat delivery charge, as configured in the admin panel.
     *
     * Public because the product questions and the agent feed quote the same
     * figure the shipping markup declares.
     */
    public static function shippingRate(): float
    {
        $rate = 130.0;

        try {
            $configured = \Settings::group('shipping_setup')->get('shipping_setup_flat_rate_wise_cost');

            if (is_numeric($configured)) {
                $rate = (float) $configured;
            }
        } catch (\Throwable $e) {
            // Settings unavailable (console context, fresh install) — the
            // default above still produces valid markup.
        }

        return $rate;
    }

    /**
     * The product's GTIN, if its SKU is genuinely one.
     *
     * Two guards, both deliberate:
     *
     * 1. The check digit must validate. A malformed GTIN is worse than none —
     *    Google Merchant Center verifies them and disapproves items that fail.
     *
     * 2. GS1 reserves prefixes 02 and 20-29 for restricted circulation, i.e.
     *    codes a shop generates for its own shelves. `barcodes:backfill` uses
     *    that range for products with no manufacturer barcode, so they can be
     *    printed and scanned in-store. Those are NOT globally unique and must
     *    never be published as a gtin — doing so would claim another company's
     *    identifier.
     *
     * @return array<string,string>|null
     */
    public static function gtinFor(Product $product): ?array
    {
        $code = preg_replace('/\D/', '', (string) $product->sku);

        if (!self::isValidGtin($code)) {
            return null;
        }

        // Restricted-circulation range — internal only, never advertised.
        if (str_starts_with($code, '02') || preg_match('/^2[0-9]/', $code)) {
            return null;
        }

        return match (strlen($code)) {
            8 => ['gtin8' => $code],
            12 => ['gtin12' => $code],
            13 => ['gtin13' => $code],
            14 => ['gtin14' => $code],
            default => null,
        };
    }

    /**
     * GTIN-8/12/13/14 with a valid mod-10 check digit.
     *
     * Public so the backfill command can reuse exactly the same rule the schema
     * applies — two copies would inevitably drift.
     */
    public static function isValidGtin(?string $code): bool
    {
        $code = preg_replace('/\D/', '', (string) $code);

        if (!in_array(strlen($code), [8, 12, 13, 14], true)) {
            return false;
        }

        return self::gtinCheckDigit(substr($code, 0, -1)) === (int) substr($code, -1);
    }

    /**
     * Mod-10 check digit for a GTIN body (the code without its final digit).
     *
     * Weighting runs right-to-left from the body's last character: 3, 1, 3, 1…
     * which is what makes the same routine correct for all four GTIN lengths.
     */
    public static function gtinCheckDigit(string $body): int
    {
        $digits = array_reverse(str_split($body));
        $sum = 0;

        foreach ($digits as $index => $digit) {
            $sum += (int) $digit * ($index % 2 === 0 ? 3 : 1);
        }

        return (10 - ($sum % 10)) % 10;
    }

    /**
     * Trim to a length on a word boundary. Mirrors CategoryMetaResolver::limit().
     */
    public static function limit(string $value, int $length): string
    {
        $value = trim($value);

        if (mb_strlen($value) <= $length) {
            return $value;
        }

        $cut = mb_substr($value, 0, $length);
        $lastSpace = mb_strrpos($cut, ' ');

        if ($lastSpace !== false && $lastSpace > $length * 0.6) {
            $cut = mb_substr($cut, 0, $lastSpace);
        }

        return rtrim($cut, " \t\n\r\0\x0B-–—,.|");
    }

    /**
     * A description at the length a search result shows: cut at the end of
     * a sentence when one ends in time, else at a word, with an ellipsis.
     */
    public static function metaDescription(string $value, int $length = 200): string
    {
        $value = trim($value);

        if (mb_strlen($value) <= $length) {
            return $value;
        }

        $cut = mb_substr($value, 0, $length);

        // The last sentence that ends inside the limit, when that keeps most
        // of it.
        if (preg_match('/^(.{' . (int) ($length * 0.6) . ',}[.!?।])\s/su', $cut . ' ', $match)) {
            return trim($match[1]);
        }

        return self::limit($value, $length - 1) . '…';
    }

    /**
     * The full product-page graph: the Product entity plus a BreadcrumbList.
     *
     * Kept separate from product() because RootController reads price facts
     * straight out of product()'s top level; wrapping that output in a @graph
     * there would break the og/product:* tag extraction.
     *
     * @return array<string,mixed>
     */
    public static function productPage(Product $product): array
    {
        $graph = [
            self::product($product),
            self::breadcrumb($product),
        ];

        // The same questions the page shows, word for word (ProductSeoContent).
        $url = rtrim((string) config('app.url'), '/') . '/product/' . rawurlencode($product->slug);
        if ($faq = CollectionSeo::faqNode($url, ProductSeoContent::build($product)['faqs'])) {
            $graph[] = $faq;
        }

        return [
            '@context' => 'https://schema.org',
            '@graph' => $graph,
        ];
    }

    /**
     * Home > Category > Product. The category link is the clean
     * /product-category/{slug} path — the same URL the category route
     * canonicalises to — never the legacy query-string form.
     *
     * @return array<string,mixed>
     */
    private static function breadcrumb(Product $product): array
    {
        $siteUrl = rtrim((string) config('app.url'), '/');
        $url = $siteUrl . '/product/' . rawurlencode($product->slug);

        $items = [
            [
                '@type' => 'ListItem',
                'position' => 1,
                'name' => 'Home',
                'item' => $siteUrl . '/',
            ],
        ];

        $category = $product->category;
        $position = 2;

        if ($category && !empty($category->name) && !empty($category->slug)) {
            $items[] = [
                '@type' => 'ListItem',
                'position' => 2,
                'name' => (string) $category->name,
                'item' => $siteUrl . '/product-category/' . rawurlencode((string) $category->slug),
            ];
            $position = 3;
        }

        $items[] = [
            '@type' => 'ListItem',
            'position' => $position,
            'name' => (string) $product->name,
            'item' => $url,
        ];

        return [
            '@type' => 'BreadcrumbList',
            '@id' => $url . '#breadcrumb',
            'itemListElement' => $items,
        ];
    }

    /**
     * Stock status exactly as the customer sees it.
     *
     * The product page renders its stock through StorefrontStock::reported(),
     * and this asks the same function. An earlier copy of the expression
     * inverted two of its branches, so the structured data contradicted the page:
     *
     *   can_purchasable = NO   page showed "In stock (100)", schema said OutOfStock
     *   show_stock_out = ENABLE (the column default)
     *                          page showed "Stock out",      schema said InStock
     *
     * Google flags that as a mismatched-availability error and Merchant Center
     * disapproves the item, so the two must be derived from one expression.
     * Since 2026-10-31 that expression also follows the "stock cannot be zero"
     * switch: while it is off, the page sells a product past its stock.
     */
    public static function isInStock(Product $product): bool
    {
        return StorefrontStock::reported((int) $product->stock_items_sum_quantity, (int) $product->can_purchasable,
            (int) $product->show_stock_out) > 0;
    }

    /**
     * Every block of a description as plain paragraphs - the meta
     * description, the question-and-answer block and the product facts the
     * SEO import wrote. plainText() keeps only the first, which is right for a
     * <meta> tag; a catalogue feed or a crawler reading the page wants all of
     * it, since that is exactly what an AI assistant quotes from.
     *
     * @return array<int,string>
     */
    public static function paragraphs(?string $value): array
    {
        $html = preg_replace('/<\s*(br|\/p|\/li|\/h[1-6]|\/div|\/tr)\s*\/?>/i', "\n", (string) $value);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', ' ', $text);

        return array_values(array_filter(array_map(
            fn ($line) => trim(preg_replace('/[ \t\x{A0}]+/u', ' ', $line)),
            preg_split('/\R/u', $text)
        ), fn ($line) => $line !== ''));
    }

    public static function plainText(?string $value): string
    {
        $normalized = preg_replace(
            '/<\/p>\s*<p>\s*(?:<br\s*\/?>|&nbsp;|\s)*\s*<\/p>\s*<p>/i',
            "</p>\n\n<p>",
            trim((string) $value)
        );
        $firstBlock = preg_split('/\R\s*\R/', $normalized)[0] ?? '';

        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($firstBlock), ENT_QUOTES | ENT_HTML5)));
    }
}
