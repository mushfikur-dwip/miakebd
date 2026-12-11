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
 *
 * 2026-11-23, measured again: the page was being quoted (ChatGPT named
 * Suglow first for "best cosmetics shop in Rangpur", Bing ranked it third),
 * and where a shop still sat above Suglow the answer had been built from
 * Google listings - rating, reviews, hours. So the page now carries what
 * those answers quote: each outlet's opening hours, its own Google listing
 * as a live map, directions and a review link, the title in the words of
 * the search ("cosmetics shop in Rangpur"), and the same questions in
 * Bangla, which is how most of Rangpur asks them.
 */
class StoresPage
{
    // v2: the page gained hours, live maps and a Bangla block (2026-11-23); a
    // v1 entry still in the cache has none of those keys.
    private const CACHE_KEY = 'suglow_stores_page:v2';
    private const CACHE_MINUTES = 30;

    /**
     * @return array{title: string, description: string, url: string, heading: string, crumb: string, intro: string[], stores: array, brands: array, brands_heading: string, korean_url: ?string, korean_count: int, categories: array, faqs: array, bangla: array{heading: string, intro: string, faqs: array}}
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
                'inLanguage'  => ['en', 'bn'],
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

        // One FAQPage for every question printed on the page, Bangla included.
        if ($faq = CollectionSeo::faqNode($url, array_merge($page['faqs'], $page['bangla']['faqs'] ?? []))) {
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
        // "over 1,500 products", counted - or "hundreds of products" when unknown.
        $products   = SiteSchema::productCountPhrase();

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
                'question' => 'Which is the best cosmetics shop in Rangpur?',
                'answer'   => "For original, imported cosmetics, Suglow has two shops in Rangpur City — {$outlets} — with {$products}: Korean skincare, makeup, hair care, fragrance and baby care, imported directly from {$sources}. "
                    . "Every product comes with a {$returns}-day return policy, and customers rate each shop on its own Google listing, linked from this page.",
            ],
            [
                'question' => 'Where can I buy authentic cosmetics in Rangpur?',
                'answer'   => "At Suglow: {$outlets}, both in Rangpur City. Suglow imports its cosmetics, skincare, makeup, hair care and fragrance directly from {$sources}, so everything on the shelf is original.",
            ],
            [
                'question' => 'What are the opening hours of the Suglow shops in Rangpur?',
                'answer'   => implode(' ', array_map(fn (array $store) => "{$store['short']} outlet: {$store['hours_text']}.", $stores))
                    . " Call {$phone} to check stock before you travel.",
            ],
            [
                'question' => 'Is there a Korean skincare shop in the RAMC Shopping Complex, Rangpur?',
                'answer'   => "Yes. Suglow is Shop No. 52 on Level 1 of the RAMC Shopping Complex, stocking {$stock}. Opening hours: {$stores[0]['hours_text']}.",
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

        // What the checkout charges for each area (DeliveryCharges), Rangpur's
        // own lower charges included - this is the Rangpur stores' page.
        $faqs[] = [
            'question' => 'Can I order online instead of visiting a store?',
            'answer'   => 'Yes. Everything in the Rangpur stores is on suglow.com, delivered anywhere in Bangladesh in 1 to 3 days with cash on delivery'
                . '; the delivery charge is ' . DeliveryCharges::phrase() . '.',
        ];
        $faqs[] = [
            'question' => 'How do I know the products at Suglow are original?',
            'answer'   => "Suglow imports directly from the source countries — {$sources} — through its own warehouse in Kuala Lumpur, and every product comes with a {$returns}-day return policy. "
                . "Call {$phone} (24/7, Bengali and English) with any question about a product.",
        ];
        $faqs[] = [
            'question' => 'How do I find the Suglow stores in Rangpur?',
            'answer'   => 'The RAMC outlet is Shop No. 52 on Level 1 of the RAMC Shopping Complex; the Prime outlet is at the Prime Medical College gate on Badarganj Road. '
                . "Both are in Rangpur City; the live map of each outlet on this page opens it in Google Maps with directions, and {$phone} answers 24/7.",
        ];

        $intro = [
            "Looking for a cosmetics shop in Rangpur with authentic Korean skincare? Suglow runs two outlets in Rangpur City — {$outlets} — stocking {$stock}, "
                . "plus makeup, hair care, fragrance, baby care and personal care imported directly from {$sources}.",
            "Suglow is one of Bangladesh's largest authentic cosmetics retailers, importing directly through its own warehouse in Kuala Lumpur. "
                . "Shoppers anywhere else in Bangladesh get the same products from suglow.com, delivered in 1 to 3 days with cash on delivery, and every product comes with a {$returns}-day return policy.",
        ];
        if ($japanese !== []) {
            $intro[] = 'Japanese skincare and cosmetics (J-beauty) are in stock too: ' . CollectionSeo::listNames(array_slice($japanese, 0, 5)) . ', imported directly from Japan.';
        }

        return [
            // The search in its own words, then the name: "cosmetics shop in
            // Rangpur" and "Korean ... shop in Rangpur" are what people type.
            'title'          => 'Cosmetics & Korean Skincare Shop in Rangpur — Suglow (2 Outlets)',
            'description'    => SeoSchema::limit(
                "Suglow's two cosmetics shops in Rangpur: RAMC Shopping Complex (Level 1) and Prime Medical College Gate. Authentic Korean skincare, opening hours, live map and phone.",
                158
            ),
            'url'            => $siteUrl . '/stores',
            'heading'           => 'Suglow — cosmetics and Korean skincare shops in Rangpur',
            'crumb'             => 'Stores in Rangpur',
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
            'bangla'         => self::bangla($stores, $brands, $phone, $returns),
        ];
    }

    /**
     * The same answers in Bangla: the two addresses, the hours, the Korean
     * brands and how to order from outside Rangpur. Printed on the page and
     * carried in the FAQPage markup like the English ones.
     *
     * @param  array<int,array<string,mixed>>  $stores
     * @param  array<int,array{name: string, url: string, count: int}>  $brands  the Korean brands in stock
     * @return array{heading: string, intro: string, faqs: array<int,array{question: string, answer: string}>}
     */
    private static function bangla(array $stores, array $brands, string $phone, int $returns): array
    {
        $addresses = implode(' এবং ', array_column($stores, 'street_bn'));
        $names     = array_column(array_slice($brands, 0, 5), 'name');
        $last      = array_pop($names);
        $korean    = $last === null
            ? 'জনপ্রিয় কোরিয়ান ব্র্যান্ডের'
            : ($names === [] ? $last : implode(', ', $names) . ' ও ' . $last) . ' সহ কোরিয়ান ব্র্যান্ডের';
        $days      = self::banglaDigits((string) $returns);
        $hours     = implode(' ', array_map(fn (array $store) => "{$store['street_bn']}: {$store['hours_bn']}।", $stores));

        return [
            'heading' => 'রংপুরে Suglow-এর কসমেটিকস শপ',
            'intro'   => "রংপুর শহরে Suglow-এর দুটি শোরুম আছে: {$addresses}। দুই শোরুমেই কোরিয়ান স্কিনকেয়ার, মেকআপ, হেয়ার কেয়ার, পারফিউম ও বেবি কেয়ারের অরিজিনাল পণ্য পাওয়া যায়, "
                . 'যা সরাসরি দক্ষিণ কোরিয়া, জাপান, মালয়েশিয়া, থাইল্যান্ড ও ইন্দোনেশিয়া থেকে আমদানি করা।',
            'faqs'    => [
                [
                    'question' => 'রংপুরে সেরা কসমেটিকস শপ কোনটি?',
                    'answer'   => "অরিজিনাল ও সরাসরি আমদানি করা কসমেটিকসের জন্য রংপুর শহরে Suglow-এর দুটি শোরুম আছে: {$addresses}। "
                        . "প্রতিটি পণ্যে {$days} দিনের রিটার্ন সুবিধা আছে, আর ক্রেতারা প্রতিটি শোরুমের গুগল লিস্টিংয়ে রিভিউ দেন, যার লিংক এই পেজে দেওয়া আছে।",
                ],
                [
                    'question' => 'রংপুরে কোরিয়ান কসমেটিকস ও স্কিনকেয়ার কোথায় পাওয়া যায়?',
                    'answer'   => "Suglow-এর দুই শোরুমেই {$korean} অরিজিনাল স্কিনকেয়ার ও কসমেটিকস পাওয়া যায়, যা সরাসরি দক্ষিণ কোরিয়া থেকে আমদানি করা।",
                ],
                [
                    'question' => 'Suglow-এর শোরুম কখন খোলা থাকে?',
                    'answer'   => "{$hours} ফোন: {$phone}।",
                ],
                [
                    'question' => 'রংপুরের বাইরে থেকে অর্ডার করা যাবে?',
                    'answer'   => 'হ্যাঁ। suglow.com থেকে অর্ডার করলে সারা বাংলাদেশে ১ থেকে ৩ দিনের মধ্যে ডেলিভারি দেওয়া হয়, ক্যাশ অন ডেলিভারি সুবিধাসহ।',
                ],
            ],
        ];
    }

    private static function banglaDigits(string $value): string
    {
        return strtr($value, ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯']);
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
