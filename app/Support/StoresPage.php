<?php

namespace App\Support;

use App\Enums\Status;
use App\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * /stores - the page that answers "cosmetics shop in Rangpur".
 *
 * WHY THIS EXISTS: the shop has two outlets in Rangpur and nothing on the
 * web said so in the words people use. Asked for the best Korean cosmetics
 * shop in Rangpur, search engines and AI assistants returned a competitor
 * with one showroom and Dhaka shops that merely deliver here; a search for
 * Suglow itself found "no indication of a physical Rangpur store". This
 * page states the two addresses, the map links, the phone, the Korean
 * brands actually in stock and the questions themselves, from one array
 * that feeds the crawler block, the JSON-LD and the app's screen.
 *
 * Facts only: the registry's addresses, live counts and brands, and the
 * claims the rest of the site already makes. Nothing about competitors.
 */
class StoresPage
{
    private const CACHE_KEY = 'suglow_stores_page:v1';
    private const CACHE_MINUTES = 30;

    /**
     * @return array{title: string, description: string, url: string, heading: string, intro: string[], stores: array, brands: array, brands_heading: string, korean_url: ?string, korean_count: int, categories: array, faqs: array}
     */
    public static function build(): array
    {
        try {
            return Cache::remember(self::CACHE_KEY, now()->addMinutes(self::CACHE_MINUTES), fn () => self::compose());
        } catch (\Throwable $e) {
            Log::warning('StoresPage cache failed: ' . $e->getMessage());

            return self::compose();
        }
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** WebPage + BreadcrumbList + the two Store nodes (same @ids as the homepage) + FAQPage. */
    public static function structuredData(array $page): array
    {
        $siteUrl    = rtrim((string) config('app.url'), '/');
        $url        = $page['url'];
        $brandImage = $siteUrl . '/images/required/og-suglow.jpg';

        $graph = [
            [
                '@type'       => 'WebPage',
                '@id'         => $url . '#webpage',
                'url'         => $url,
                'name'        => $page['title'],
                'description' => $page['description'],
                'inLanguage'  => 'en',
                'isPartOf'    => ['@id' => $siteUrl . '/#website'],
                'about'       => ['@id' => $siteUrl . '/#organization'],
                'breadcrumb'  => ['@id' => $url . '#breadcrumb'],
                'mainEntity'  => ['@id' => $url . '#stores'],
            ],
            [
                '@type'           => 'BreadcrumbList',
                '@id'             => $url . '#breadcrumb',
                'itemListElement' => [
                    ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => $siteUrl . '/'],
                    ['@type' => 'ListItem', 'position' => 2, 'name' => 'Stores in Rangpur', 'item' => $url],
                ],
            ],
            [
                '@type'           => 'ItemList',
                '@id'             => $url . '#stores',
                'name'            => $page['heading'],
                'numberOfItems'   => count($page['stores']),
                'itemListElement' => array_values(array_map(
                    fn (array $store, int $index) => [
                        '@type'    => 'ListItem',
                        'position' => $index + 1,
                        'item'     => SiteSchema::storeNode($store, $siteUrl, $brandImage),
                    ],
                    $page['stores'],
                    array_keys($page['stores'])
                )),
            ],
        ];

        if ($faq = CollectionSeo::faqNode($url, $page['faqs'])) {
            $graph[] = $faq;
        }

        return ['@context' => 'https://schema.org', '@graph' => $graph];
    }

    private static function compose(): array
    {
        $siteUrl    = rtrim((string) config('app.url'), '/');
        $stores     = array_values(array_map(
            fn (array $store) => $store + ['phone' => SiteSchema::PHONE, 'phone_text' => SiteSchema::PHONE_TEXT],
            Stores::all()
        ));
        $brands      = Stores::koreanBrands(8);
        $count       = self::koreanCount();
        $koreanUrl   = CollectionMetaResolver::isPublished(CollectionMetaResolver::ORIGIN, 'korean-skincare') ? $siteUrl . '/korean-skincare' : null;
        // Japanese (J-beauty) stock: named only while there is some.
        $japanese    = Stores::originBrands('JP', 8);
        $japaneseUrl = $japanese !== [] && CollectionMetaResolver::isPublished(CollectionMetaResolver::ORIGIN, 'japanese-skincare') ? $siteUrl . '/japanese-skincare' : null;
        $categories = array_map(fn (array $category) => ['name' => $category['name'], 'url' => $category['url']], CategoryMetaResolver::all());
        $outlets    = Stores::sentence();
        $phrase     = Stores::koreanBrandPhrase();
        $sources    = CollectionSeo::SOURCES;
        $phone      = SiteSchema::PHONE_TEXT;
        $returns    = ProductSeoContent::RETURN_DAYS;

        // "3 authentic Korean skincare and cosmetics products from brands such
        // as COSRX and Anua" - or, before seo:generate has run, no figure.
        $stock = ($count > 0 ? "{$count} authentic Korean skincare and cosmetics products" : 'authentic Korean skincare and cosmetics') . $phrase;

        $faqs = [
            [
                'question' => 'Which is the best place to buy Korean cosmetics in Rangpur?',
                'answer'   => "Suglow's two outlets in Rangpur City — {$outlets} — stock {$stock}, every item imported directly from South Korea. "
                    . 'Visit either store, or order the same products at suglow.com with cash on delivery anywhere in Bangladesh.',
            ],
            [
                'question' => 'Where can I buy authentic cosmetics in Rangpur?',
                'answer'   => "At Suglow: {$outlets}, both in Rangpur City. Suglow imports its cosmetics, skincare, makeup, hair care and fragrance directly from {$sources}, so everything on the shelf is original.",
            ],
        ];

        if ($brands !== []) {
            $faqs[] = [
                'question' => 'Which Korean brands do the Suglow stores in Rangpur stock?',
                'answer'   => CollectionSeo::listNames($brands)
                    . ($koreanUrl ? ', with every Korean product and its current price listed at suglow.com/korean-skincare.' : '.'),
            ];
        }

        if ($japanese !== []) {
            $faqs[] = [
                'question' => 'Do the Suglow stores in Rangpur sell Japanese skincare?',
                'answer'   => 'Yes. Both outlets stock Japanese skincare and cosmetics from brands such as ' . CollectionSeo::listNames(array_slice($japanese, 0, 5)) . ', imported directly from Japan'
                    . ($japaneseUrl ? '; every Japanese product with its current price is listed at suglow.com/japanese-skincare.' : '.'),
            ];
        }

        $rate = SeoSchema::shippingRate();
        $faqs[] = [
            'question' => 'Can I order online instead of visiting a store?',
            'answer'   => 'Yes. Everything in the Rangpur stores is on suglow.com, delivered anywhere in Bangladesh in 1 to 3 days with cash on delivery'
                . ($rate > 0 ? '; the delivery charge is ' . CollectionSeo::money($rate) . '.' : '.'),
        ];
        $faqs[] = [
            'question' => 'How do I know the products at Suglow are original?',
            'answer'   => "Suglow imports directly from the source countries — {$sources} — through its own warehouse in Kuala Lumpur, and every product comes with a {$returns}-day return policy. "
                . "Call {$phone} (24/7, Bengali and English) with any question about a product.",
        ];
        $faqs[] = [
            'question' => 'How do I find the Suglow stores in Rangpur?',
            'answer'   => 'The RAMC outlet is Shop No. 52 on Level 1 of the RAMC Shopping Complex; the Prime outlet is at the Prime Medical College gate on Badarganj Road. '
                . "Both are in Rangpur City; the map links on this page open each one in Google Maps, and {$phone} answers 24/7.",
        ];

        $intro = [
            "Looking for authentic Korean cosmetics in Rangpur? Suglow runs two outlets in Rangpur City — {$outlets} — stocking {$stock}, "
                . "plus makeup, hair care, fragrance, baby care and personal care imported directly from {$sources}.",
            "Suglow is one of Bangladesh's largest authentic cosmetics retailers, importing directly through its own warehouse in Kuala Lumpur. "
                . "Shoppers anywhere else in Bangladesh get the same products from suglow.com, delivered in 1 to 3 days with cash on delivery, and every product comes with a {$returns}-day return policy.",
        ];
        if ($japanese !== []) {
            $intro[] = 'Japanese skincare and cosmetics (J-beauty) are in stock too: ' . CollectionSeo::listNames(array_slice($japanese, 0, 5)) . ', imported directly from Japan.';
        }

        return [
            'title'          => 'Suglow Stores in Rangpur — Authentic Korean & Imported Cosmetics',
            'description'    => SeoSchema::limit(
                "Suglow's two cosmetics shops in Rangpur — RAMC Shopping Complex (Level 1) and Prime Medical College Gate — with authentic Korean skincare, makeup, hair care and fragrance.",
                158
            ),
            'url'            => $siteUrl . '/stores',
            'heading'           => 'Suglow stores in Rangpur',
            'intro'             => $intro,
            'stores'            => $stores,
            'brands'            => $brands,
            'brands_heading'    => 'Korean skincare brands in our Rangpur stores',
            'korean_url'        => $koreanUrl,
            'korean_count'      => $count,
            'japanese_brands'   => $japanese,
            'japanese_heading'  => 'Japanese skincare brands in our Rangpur stores',
            'japanese_url'      => $japaneseUrl,
            'categories'     => $categories,
            'faqs'           => $faqs,
        ];
    }

    /** Korean products on the website, for the figure in the answers. */
    private static function koreanCount(): int
    {
        try {
            return Product::query()->where('status', Status::ACTIVE)->storefront()->where('seo_origin', 'KR')->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
