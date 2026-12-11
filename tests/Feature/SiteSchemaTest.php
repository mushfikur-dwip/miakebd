<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * The facts the site states about itself must agree with each other and with
 * the shop: search engines and AI answer engines cross-check them.
 */
class SiteSchemaTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private function product(array $attributes = []): Product
    {
        $n = ++$this->sequence;

        return Product::create($attributes + [
            'name'             => 'Product ' . $n,
            'slug'             => 'product-' . $n,
            'sku'              => 'SKU' . $n,
            'status'           => Status::ACTIVE,
            'can_purchasable'  => Ask::YES,
            'buying_price'     => 800,
            'selling_price'    => 1220,
            'variation_price'  => 1220,
            'product_brand_id' => ProductBrand::defaultId(),
        ]);
    }

    private function homepageNode(string $type): array
    {
        $html = $this->get('/')->assertOk()->getContent();
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $scripts);

        foreach ($scripts[1] as $json) {
            foreach (json_decode($json, true)['@graph'] ?? [] as $node) {
                if (in_array($type, (array) $node['@type'], true)) {
                    return $node;
                }
            }
        }

        $this->fail("No {$type} node on the homepage");
    }

    /**
     * sameAs is how Google and AI engines tie the shop's Facebook page and
     * YouTube channel to the same business entity as the website.
     */
    public function test_the_organization_links_its_social_profiles(): void
    {
        Settings::group('social_media')->set([
            'social_media_facebook'  => 'https://www.facebook.com/suglow',
            'social_media_instagram' => null,
            'social_media_twitter'   => '',
            'social_media_youtube'   => 'https://www.youtube.com/@suglow01',
        ]);

        $this->assertSame(
            ['https://www.facebook.com/suglow', 'https://www.youtube.com/@suglow01'],
            $this->homepageNode('Organization')['sameAs'] ?? null
        );
    }

    public function test_no_social_profiles_means_no_same_as(): void
    {
        Settings::group('social_media')->set(['social_media_facebook' => 'not a url']);

        $this->assertArrayNotHasKey('sameAs', $this->homepageNode('Organization'));
    }

    /**
     * Owner-confirmed 2026-10-19. The FAQ answer must also read the same in
     * the visible homepage copy: Google ignores FAQ markup that is not on the page.
     */
    public function test_it_names_every_country_suglow_imports_from(): void
    {
        $countries = 'South Korea, Japan, Malaysia, Thailand and Indonesia';

        $this->assertStringContainsString("Products imported directly from {$countries}.", $this->homepageNode('Organization')['description']);

        $faq    = collect($this->homepageNode('FAQPage')['mainEntity'])->firstWhere('name', 'Where does Suglow import its cosmetics from?');
        $answer = "Suglow imports cosmetics and skincare products directly from {$countries}, operating its own warehouse in Kuala Lumpur.";
        $this->assertStringStartsWith($answer, $faq['acceptedAnswer']['text']);

        preg_match('/<div id="prerender"(.*?)(?=<div id="app-end")/s', explode('<body>', $this->get('/')->getContent())[1] ?? '', $match);
        $visible = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($match[1] ?? ''), ENT_QUOTES | ENT_HTML5));

        $this->assertStringContainsString($answer, $visible);
        $this->assertStringContainsString("We import our products directly from {$countries}, and operate our own warehouse in Kuala Lumpur.", $visible);
    }

    public function test_the_faq_counts_the_products_actually_on_sale(): void
    {
        $this->product();
        $this->product();
        $this->product();
        $this->product(['status' => Status::INACTIVE]);
        $this->product(['pos_only' => Ask::YES]);
        Cache::forget('seo:product-count');

        $faq = collect($this->homepageNode('FAQPage')['mainEntity'])->firstWhere('name', 'What products does Suglow sell?');

        $this->assertStringContainsString('Suglow stocks 3 products across', $faq['acceptedAnswer']['text']);
    }

    /** The homepage Store node whose @id ends in the given anchor. */
    private function storeNode(string $anchor): array
    {
        $html = $this->get('/')->assertOk()->getContent();
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $scripts);

        foreach ($scripts[1] as $json) {
            foreach (json_decode($json, true)['@graph'] ?? [] as $node) {
                if (in_array('Store', (array) ($node['@type'] ?? []), true) && str_ends_with($node['@id'], '#store-' . $anchor)) {
                    return $node;
                }
            }
        }

        $this->fail("No store node for {$anchor}");
    }

    private function visibleHomepage(): string
    {
        preg_match('/<div id="prerender"(.*?)(?=<div id="app-end")/s', explode('<body>', $this->get('/')->getContent())[1] ?? '', $match);

        return preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($match[1] ?? ''), ENT_QUOTES | ENT_HTML5));
    }

    /**
     * Local data Google Maps and the answer engines cross-check: each
     * outlet's own Google listing (by its id) with that listing's pin, the
     * postcode, and the opening hours the owner gave on 2026-11-23 - never
     * the "open 24 hours" a mall shop cannot be.
     */
    public function test_the_store_nodes_carry_the_google_listing_and_the_owners_hours(): void
    {
        config(['app.url' => 'https://suglow.com']);

        $prime = $this->storeNode('prime');
        $this->assertSame(['@type' => 'GeoCoordinates', 'latitude' => 25.7442186, 'longitude' => 89.2230048], $prime['geo']);
        $this->assertSame('https://www.google.com/maps?cid=7834870936447791510', $prime['hasMap']);
        $this->assertSame('Prime Medical College Gate, Badarganj Road', $prime['address']['streetAddress']);
        $this->assertSame('5400', $prime['address']['postalCode']);
        $this->assertSame('https://suglow.com/stores#prime', $prime['url']);
        $this->assertSame(['10:00', '23:00'], [$prime['openingHoursSpecification'][0]['opens'], $prime['openingHoursSpecification'][0]['closes']]);
        $this->assertCount(7, $prime['openingHoursSpecification'][0]['dayOfWeek']);

        $ramc = $this->storeNode('ramc');
        $this->assertSame('Shop No. 52, Level 1, RAMC Shopping Complex', $ramc['address']['streetAddress']);
        $this->assertSame('Rangpur', $ramc['address']['addressLocality']);
        $this->assertSame('https://www.google.com/maps?cid=11244613786555417374', $ramc['hasMap']);
        $this->assertSame(['@type' => 'GeoCoordinates', 'latitude' => 25.7623722, 'longitude' => 89.2308821], $ramc['geo']);
        $this->assertSame(['10:00', '22:00'], [$ramc['openingHoursSpecification'][0]['opens'], $ramc['openingHoursSpecification'][0]['closes']]);
        $this->assertNotContains('Monday', $ramc['openingHoursSpecification'][0]['dayOfWeek'], 'the RAMC shop is closed on Monday');

        foreach ([$prime, $ramc] as $store) {
            foreach ($store['openingHoursSpecification'] as $hours) {
                $this->assertNotSame(['00:00', '23:59'], [$hours['opens'], $hours['closes']], 'no shop is declared open round the clock');
            }
        }
    }

    public function test_the_organization_states_what_it_knows_and_where_it_is(): void
    {
        config(['app.url' => 'https://suglow.com']);

        $organization = $this->homepageNode('Organization');

        $this->assertContains('Korean skincare', $organization['knowsAbout']);
        $this->assertContains(['@type' => 'Country', 'name' => 'Bangladesh'], $organization['areaServed']);
        $this->assertContains(['@type' => 'City', 'name' => 'Rangpur', 'containedInPlace' => ['@type' => 'Country', 'name' => 'Bangladesh']], $organization['areaServed']);
        $this->assertSame([['@id' => 'https://suglow.com/#store-ramc'], ['@id' => 'https://suglow.com/#store-prime']], $organization['location']);
    }

    /**
     * The two questions people actually ask an assistant, answered in the
     * markup and, word for word, on the page. With no Korean brand in the
     * catalogue the answer still reads cleanly (no dangling "such as").
     */
    public function test_the_homepage_answers_the_rangpur_and_why_suglow_questions(): void
    {
        Cache::flush();
        $faqs    = collect($this->homepageNode('FAQPage')['mainEntity']);
        $visible = $this->visibleHomepage();

        $rangpur = $faqs->firstWhere('name', 'Where can I buy authentic Korean cosmetics in Rangpur?');
        $this->assertNotNull($rangpur);
        $this->assertStringStartsWith("At Suglow's two outlets in Rangpur City", $rangpur['acceptedAnswer']['text']);
        $this->assertStringContainsString('RAMC Shopping Complex', $rangpur['acceptedAnswer']['text']);
        $this->assertStringContainsString('imported directly from South Korea', $rangpur['acceptedAnswer']['text']);
        $this->assertStringNotContainsString('such as', $rangpur['acceptedAnswer']['text']);
        $this->assertStringContainsString($rangpur['acceptedAnswer']['text'], $visible);

        $why = $faqs->firstWhere('name', 'Why do shoppers choose Suglow for authentic cosmetics in Bangladesh?');
        $this->assertNotNull($why);
        $this->assertStringContainsString('two physical outlets in Rangpur', $why['acceptedAnswer']['text']);
        $this->assertStringContainsString('cash on delivery', $why['acceptedAnswer']['text']);
        $this->assertStringContainsString('7-day returns', $why['acceptedAnswer']['text']);
        $this->assertStringContainsString($why['acceptedAnswer']['text'], $visible);

        // No Japanese product in stock: nothing is claimed about J-beauty.
        $this->assertNull($faqs->firstWhere('name', 'Does Suglow sell Japanese skincare and cosmetics (J-beauty)?'));
    }

    /** With Japanese brands in stock the homepage says so, in the markup, on the page and in the links. */
    public function test_the_homepage_names_japanese_skincare_when_it_is_in_stock(): void
    {
        config(['app.url' => 'https://suglow.com']);
        $skinAqua = ProductBrand::create(['name' => 'Skin Aqua', 'slug' => 'skin-aqua', 'status' => Status::ACTIVE]);
        foreach ([1, 2, 3] as $n) {
            $this->product(['product_brand_id' => $skinAqua->id, 'seo_origin' => 'JP']);
        }
        Cache::flush();

        $faq = collect($this->homepageNode('FAQPage')['mainEntity'])->firstWhere('name', 'Does Suglow sell Japanese skincare and cosmetics (J-beauty)?');
        $this->assertNotNull($faq);
        $this->assertStringContainsString('brands such as Skin Aqua', $faq['acceptedAnswer']['text']);
        $this->assertStringContainsString('imported directly from Japan', $faq['acceptedAnswer']['text']);
        $this->assertStringContainsString('suglow.com/japanese-skincare', $faq['acceptedAnswer']['text']);
        $this->assertStringContainsString($faq['acceptedAnswer']['text'], $this->visibleHomepage());

        $html = $this->get('/')->getContent();
        preg_match('/<div id="prerender"(.*?)(?=<div id="app-end")/s', $html, $block);
        $this->assertStringContainsString('href="https://suglow.com/japanese-skincare"', $block[1]);
        $this->assertStringContainsString('href="https://suglow.com/brand/skin-aqua"', $block[1]);
    }

    public function test_the_rangpur_answer_names_the_korean_brands_in_stock(): void
    {
        $cosrx = ProductBrand::create(['name' => 'Cosrx', 'slug' => 'cosrx', 'status' => Status::ACTIVE]);
        $anua  = ProductBrand::create(['name' => 'ANUA', 'slug' => 'anua', 'status' => Status::ACTIVE]);
        $this->product(['product_brand_id' => $cosrx->id, 'seo_origin' => 'KR']);
        $this->product(['product_brand_id' => $cosrx->id, 'seo_origin' => 'KR']);
        $this->product(['product_brand_id' => $anua->id, 'seo_origin' => 'KR']);
        $this->product(['product_brand_id' => $anua->id]);   // not Korean: never named
        Cache::flush();

        $answer = collect($this->homepageNode('FAQPage')['mainEntity'])
            ->firstWhere('name', 'Where can I buy authentic Korean cosmetics in Rangpur?')['acceptedAnswer']['text'];

        $this->assertStringContainsString('brands such as Cosrx and ANUA', $answer);
        $this->assertStringContainsString($answer, $this->visibleHomepage());
        $this->assertContains(['@type' => 'Brand', 'name' => 'Cosrx'], $this->storeNode('ramc')['brand']);
    }

    public function test_the_homepage_title_and_links_name_korean_skincare_and_the_stores(): void
    {
        config(['app.url' => 'https://suglow.com']);
        $cosrx = ProductBrand::create(['name' => 'Cosrx', 'slug' => 'cosrx', 'status' => Status::ACTIVE]);
        foreach ([1, 2, 3] as $n) {
            $this->product(['product_brand_id' => $cosrx->id, 'seo_origin' => 'KR']);
        }
        Cache::flush();

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Suglow — Authentic Korean &amp; Imported Cosmetics in Bangladesh</title>', $html);
        preg_match('/<meta name="description" content="([^"]*)">/', $html, $description);
        $this->assertStringContainsString('Rangpur', html_entity_decode($description[1] ?? '', ENT_QUOTES | ENT_HTML5));
        $this->assertStringContainsString('Korean & Japanese', html_entity_decode($description[1] ?? '', ENT_QUOTES | ENT_HTML5));
        preg_match('/<div id="prerender"(.*?)(?=<div id="app-end")/s', $html, $block);
        $this->assertStringContainsString('href="https://suglow.com/korean-skincare"', $block[1]);
        $this->assertStringContainsString('href="https://suglow.com/stores"', $block[1]);
        $this->assertStringContainsString('href="https://suglow.com/brand/cosrx"', $block[1]);
    }

    /** The placeholder brand used to appear in link previews as "No Brand". */
    public function test_link_previews_name_real_brands_only(): void
    {
        $category = ProductCategory::create(['name' => 'Moisturizer', 'slug' => 'moisturizer', 'status' => Status::ACTIVE]);
        $real     = ProductBrand::create(['name' => 'CeraVe', 'slug' => 'cerave', 'status' => Status::ACTIVE]);

        $unbranded = $this->product(['product_category_id' => $category->id]);
        $branded   = $this->product(['product_category_id' => $category->id, 'product_brand_id' => $real->id]);

        $this->assertStringNotContainsString('property="product:brand"', $this->get('/product/' . $unbranded->slug)->assertOk()->getContent());
        $this->assertStringContainsString('<meta property="product:brand" content="CeraVe">', $this->get('/product/' . $branded->slug)->getContent());
    }
}
