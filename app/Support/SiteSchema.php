<?php

namespace App\Support;

use App\Enums\Status;
use App\Models\Product;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Support\Facades\Cache;

/**
 * Site-wide JSON-LD graph for master.blade.php.
 *
 * Emitted on EVERY page: WebSite (with the SearchAction that backs the
 * sitelinks search box) and the Organization entity, both keyed by stable
 * @ids so Google merges them with the richer homepage declaration instead of
 * treating them as duplicates. The homepage additionally gets the two
 * physical Store entities and the FAQPage — those belong to one page, not
 * the whole site.
 *
 * The graph content used to be typed inline in master.blade.php; it lives
 * here now so the blade file stays readable and the phone/address facts have
 * a single source of truth (the noscript block reads the same constants).
 */
class SiteSchema
{
    public const PHONE = '+8801709786330';
    public const PHONE_TEXT = '01709786330';

    /**
     * The shop's social profiles, from Admin -> Settings -> Social Media.
     * sameAs is how Google's Knowledge Graph and AI answer engines tie the
     * Facebook page, YouTube channel and TikTok to the same business as the
     * website - so only addresses a crawler can fetch belong here. A share
     * link is left out; see SocialProfiles.
     *
     * @return list<string>
     */
    public static function sameAs(): array
    {
        return SocialProfiles::all();
    }

    /**
     * "over 1,100 products" - counted, not typed. The FAQ used to say "over 440"
     * long after the catalogue passed a thousand, contradicting the sitemap and
     * llms.txt. Rounded down to the hundred so the wording only changes when
     * the catalogue really moves; cached because every homepage view reads it.
     */
    public static function productCountPhrase(): string
    {
        try {
            $count = (int) Cache::remember('seo:product-count', now()->addHours(6), fn () => Product::query()
                ->where('status', Status::ACTIVE)
                ->storefront()
                ->count());
        } catch (\Throwable $e) {
            $count = 0;
        }

        if ($count < 1) {
            // Unknown (or a fresh install): say nothing that could be wrong.
            return 'hundreds of products';
        }

        return $count < 100
            ? $count . ' products'
            : 'over ' . number_format(intdiv($count, 100) * 100) . ' products';
    }

    /**
     * @param  bool   $full       true on the homepage — adds stores and FAQ.
     * @param  string $brandImage absolute URL of the 1200x630 social card.
     * @param  string $brandLogo  absolute URL of the admin-uploaded logo.
     * @return array<string,mixed>
     */
    public static function graph(bool $full, string $brandImage, string $brandLogo): array
    {
        // config('app.url'), not url(): the same host-pinning trap documented in
        // CategoryMetaResolver::siteUrl() applies to every URL in this graph.
        $siteUrl = rtrim((string) config('app.url'), '/');

        $graph = [
            self::website($siteUrl),
            self::organization($siteUrl, $brandImage, $brandLogo, $full),
        ];

        if ($full) {
            foreach (Stores::all() as $store) {
                $graph[] = self::storeNode($store, $siteUrl, $brandImage);
            }
            $graph[] = self::faq($siteUrl);
        }

        return ['@context' => 'https://schema.org', '@graph' => $graph];
    }

    /**
     * WebSite with a SearchAction. The target is the SPA's real search URL —
     * FrontendNavBarComponent routes a search to /product?name={term}, and the
     * /product server route renders the listing shell for it.
     *
     * @return array<string,mixed>
     */
    private static function website(string $siteUrl): array
    {
        return [
            '@type' => 'WebSite',
            '@id' => $siteUrl . '/#website',
            'url' => $siteUrl . '/',
            'name' => 'Suglow',
            'inLanguage' => 'en',
            'publisher' => ['@id' => $siteUrl . '/#organization'],
            'potentialAction' => [
                '@type' => 'SearchAction',
                'target' => [
                    '@type' => 'EntryPoint',
                    'urlTemplate' => $siteUrl . '/product?name={search_term_string}',
                ],
                'query-input' => 'required name=search_term_string',
            ],
        ];
    }

    /**
     * The business. Non-homepage pages get the slim form (same @id, so it
     * merges with the homepage declaration); the homepage gets every field.
     *
     * @return array<string,mixed>
     */
    private static function organization(string $siteUrl, string $brandImage, string $brandLogo, bool $full): array
    {
        $organization = [
            '@type' => ['Organization', 'OnlineStore'],
            '@id' => $siteUrl . '/#organization',
            'name' => 'Suglow',
            'url' => $siteUrl . '/',
            'logo' => [
                '@type' => 'ImageObject',
                'url' => $brandLogo,
            ],
        ];

        if (!$full) {
            return $organization;
        }

        if ($profiles = self::sameAs()) {
            $organization['sameAs'] = $profiles;
        }

        return $organization + [
            'alternateName' => ['Suglow BD', 'Suglow Bangladesh'],
            'image' => $brandImage,
            'description' => "Bangladesh's largest authentic cosmetics and skincare retailer. Products imported directly from South Korea, Japan, Malaysia, Thailand and Indonesia. Online delivery nationwide across Bangladesh, plus two physical outlets in Rangpur. Customer service available 24/7.",
            'slogan' => 'Authentic cosmetics, delivered anywhere in Bangladesh',
            'telephone' => self::PHONE,
            'currenciesAccepted' => 'BDT',
            'paymentAccepted' => 'Cash on Delivery, Online Payment',
            // The whole country online, and Rangpur in person: the City entry
            // is what ties the business to "in Rangpur" questions.
            'areaServed' => [
                ['@type' => 'Country', 'name' => 'Bangladesh'],
                ['@type' => 'City', 'name' => 'Rangpur', 'containedInPlace' => ['@type' => 'Country', 'name' => 'Bangladesh']],
            ],
            'knowsAbout' => ['Korean skincare', 'K-beauty', 'Japanese skincare', 'Skin care', 'Makeup', 'Hair care', 'Fragrance', 'Sunscreen', 'Baby care'],
            // The two outlets, declared below with these ids.
            'location' => array_map(fn (array $store) => ['@id' => $siteUrl . '/#store-' . $store['id']], array_values(Stores::all())),
            'contactPoint' => [
                '@type' => 'ContactPoint',
                'telephone' => self::PHONE,
                'contactType' => 'customer service',
                'areaServed' => 'BD',
                'availableLanguage' => ['Bengali', 'English'],
                'hoursAvailable' => [
                    '@type' => 'OpeningHoursSpecification',
                    'dayOfWeek' => ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'],
                    'opens' => '00:00',
                    'closes' => '23:59',
                ],
            ],
            'hasOfferCatalog' => [
                '@type' => 'OfferCatalog',
                'name' => 'Cosmetics and Skincare',
                'itemListElement' => [
                    ['@type' => 'OfferCatalog', 'name' => 'Skin Care'],
                    ['@type' => 'OfferCatalog', 'name' => 'Personal Care'],
                    ['@type' => 'OfferCatalog', 'name' => 'Fragrance'],
                    ['@type' => 'OfferCatalog', 'name' => 'Hair Care'],
                    ['@type' => 'OfferCatalog', 'name' => 'Sunscreen'],
                    ['@type' => 'OfferCatalog', 'name' => 'Baby Care'],
                    ['@type' => 'OfferCatalog', 'name' => 'Moisturizer'],
                    ['@type' => 'OfferCatalog', 'name' => "Men's Skin Care"],
                    ['@type' => 'OfferCatalog', 'name' => 'Accessories'],
                ],
            ],
        ];
    }

    /**
     * One physical outlet, from the Stores registry. Emitted on the homepage
     * and on /stores (same @id, so the two declarations merge). Coordinates
     * and a map link where known; no opening hours until the owner supplies
     * them (the old 00:00-23:59 claimed a mall shop open all night).
     *
     * @param  array<string,mixed>  $store  one entry of Stores::all()
     * @return array<string,mixed>
     */
    public static function storeNode(array $store, string $siteUrl, string $brandImage): array
    {
        $node = [
            '@type' => ['Store', 'HealthAndBeautyBusiness'],
            '@id' => $siteUrl . '/#store-' . $store['id'],
            'name' => $store['name'],
            'description' => $store['description'],
            'parentOrganization' => ['@id' => $siteUrl . '/#organization'],
            'url' => $store['url'],
            'image' => $brandImage,
            'telephone' => self::PHONE,
            'currenciesAccepted' => 'BDT',
            'priceRange' => 'BDT 100 - BDT 5000',
            'paymentAccepted' => 'Cash, Cash on Delivery, Online Payment',
            'areaServed' => [
                ['@type' => 'City', 'name' => $store['locality'], 'containedInPlace' => ['@type' => 'Country', 'name' => 'Bangladesh']],
                ['@type' => 'Country', 'name' => 'Bangladesh'],
            ],
            'address' => [
                '@type' => 'PostalAddress',
                'streetAddress' => $store['street'],
                'addressLocality' => $store['locality'],
                'addressRegion' => $store['region'],
                'postalCode' => $store['postal_code'],
                'addressCountry' => $store['country'],
            ],
            // The outlet's own Google listing, by its id - not a search for
            // its name: this is what says the page and the listing (its
            // reviews, its hours) are one shop.
            'hasMap' => $store['place_url'] ?? $store['maps_url'],
        ];

        if ($store['latitude'] !== null && $store['longitude'] !== null) {
            $node['geo'] = ['@type' => 'GeoCoordinates', 'latitude' => $store['latitude'], 'longitude' => $store['longitude']];
        }

        // The hours the owner gave (Stores): the same ones the Google
        // listing shows, so the two never disagree.
        if (!empty($store['hours'])) {
            $node['openingHoursSpecification'] = Stores::openingHoursSpecification($store['hours']);
        }

        // The Korean brands in stock: the brands a shop carries is what
        // "brand" means on a Store, and it is what the Rangpur question asks.
        if ($brands = Stores::koreanBrands()) {
            $node['brand'] = array_map(fn (array $brand) => ['@type' => 'Brand', 'name' => $brand['name']], $brands);
        }

        return $node;
    }

    /**
     * The homepage's questions and answers: one list, read by the FAQPage
     * markup and printed word for word in the visible block, because Google
     * ignores FAQ markup whose text is not on the page.
     *
     * @return array<int,array{question: string, answer: string}>
     */
    public static function homepageFaqs(): array
    {
        $outlets = Stores::sentence();
        $siteUrl = rtrim((string) config('app.url'), '/');

        $faqs = [
            [
                'question' => 'Where does Suglow import its cosmetics from?',
                'answer'   => 'Suglow imports cosmetics and skincare products directly from South Korea, Japan, Malaysia, Thailand and Indonesia, operating its own warehouse in Kuala Lumpur. Direct importing is how Suglow keeps products authentic and prices competitive in Bangladesh.',
            ],
            [
                'question' => 'Where can I buy authentic Korean cosmetics in Rangpur?',
                'answer'   => "At Suglow's two outlets in Rangpur City — {$outlets}. They stock Korean skincare and cosmetics" . Stores::koreanBrandPhrase()
                    . ', every item imported directly from South Korea. Anywhere else in Bangladesh, order at suglow.com with cash on delivery.',
            ],
        ];

        // Japanese (J-beauty) stock is claimed only while there is some.
        if ($japanese = Stores::originBrandPhrase('JP')) {
            $faqs[] = [
                'question' => 'Does Suglow sell Japanese skincare and cosmetics (J-beauty)?',
                'answer'   => "Yes. Suglow stocks Japanese skincare and cosmetics{$japanese}, imported directly from Japan, sold online with cash on delivery across Bangladesh and in both Rangpur outlets."
                    . (CollectionMetaResolver::isPublished(CollectionMetaResolver::ORIGIN, 'japanese-skincare')
                        ? ' Every Japanese product with its current price is listed at suglow.com/japanese-skincare.'
                        : ''),
            ];
        }

        array_push(
            $faqs,
            [
                'question' => 'Does Suglow deliver across all of Bangladesh?',
                'answer'   => 'Yes. Suglow delivers nationwide across Bangladesh, including Dhaka, Chittagong, Rangpur, Sylhet, Khulna, Rajshahi and Barisal. Cash on delivery is available on orders anywhere in the country.',
            ],
            [
                'question' => 'Does Suglow have physical stores?',
                'answer'   => "Yes, Suglow has two outlets in Rangpur City: {$outlets}. Customers anywhere else in Bangladesh can order online at suglow.com.",
            ],
            [
                'question' => 'Is cash on delivery available at Suglow?',
                'answer'   => 'Yes. Suglow accepts cash on delivery on orders across Bangladesh, so customers pay only when the product reaches them. Online payment is also accepted.',
            ],
            [
                'question' => 'Why do shoppers choose Suglow for authentic cosmetics in Bangladesh?',
                'answer'   => "Suglow is one of Bangladesh's largest authentic cosmetics retailers: " . self::productCountPhrase()
                    . ' imported directly from South Korea, Japan, Malaysia, Thailand and Indonesia through its own warehouse in Kuala Lumpur, two physical outlets in Rangpur, delivery anywhere in Bangladesh in 1 to 3 days with cash on delivery, '
                    . ProductSeoContent::RETURN_DAYS . '-day returns, and 24/7 customer service in Bengali and English on ' . self::PHONE_TEXT . '.',
            ],
            [
                'question' => 'How do I contact Suglow?',
                'answer'   => 'Suglow customer service is available 24/7 on ' . self::PHONE_TEXT . '. Support is offered in both Bengali and English.',
            ],
            [
                'question' => 'What products does Suglow sell?',
                'answer'   => 'Suglow stocks ' . self::productCountPhrase() . ' across skin care, personal care, fragrance, hair care, sunscreen, baby care, moisturizers, mens skin care and beauty accessories, from brands including Nivea, Dove, Garnier, Vaseline, CeraVe, Fogg, Lotus, Enchanteur, Bioaqua and Sadoer.',
            ],
        );

        return $faqs;
    }

    /**
     * FAQ for AEO. Every answer is also rendered as visible text in the
     * <noscript> block — Google requires FAQ markup to match content the
     * visitor can actually see.
     *
     * @return array<string,mixed>
     */
    private static function faq(string $siteUrl): array
    {
        return [
            '@type' => 'FAQPage',
            '@id' => $siteUrl . '/#faq',
            'mainEntity' => array_map(fn (array $faq) => [
                '@type' => 'Question',
                'name' => $faq['question'],
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $faq['answer']],
            ], self::homepageFaqs()),
        ];
    }
}
