<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * /stores: the page that answers "cosmetics shop in Rangpur" - both outlets
 * with address, map and phone, the Korean brands they stock, and the
 * questions people ask an assistant, in the markup and on the page.
 */
class StoresPageTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['app.url' => 'https://suglow.com']);
    }

    private function koreanCatalogue(): void
    {
        $category = ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $cosrx    = ProductBrand::create(['name' => 'Cosrx', 'slug' => 'cosrx', 'status' => Status::ACTIVE]);
        $anua     = ProductBrand::create(['name' => 'ANUA', 'slug' => 'anua', 'status' => Status::ACTIVE]);

        $skinAqua = ProductBrand::create(['name' => 'Skin Aqua', 'slug' => 'skin-aqua', 'status' => Status::ACTIVE]);

        foreach ([[$cosrx, 'KR'], [$cosrx, 'KR'], [$anua, 'KR'], [$skinAqua, 'JP'], [$skinAqua, 'JP'], [$skinAqua, 'JP']] as [$brand, $origin]) {
            $n = ++$this->sequence;
            Product::create([
                'name'                => "Product {$n}",
                'slug'                => 'product-' . $n,
                'sku'                 => 'SKU' . $n,
                'status'              => Status::ACTIVE,
                'can_purchasable'     => Ask::YES,
                'buying_price'        => 800,
                'selling_price'       => 1220,
                'variation_price'     => 1220,
                'product_category_id' => $category->id,
                'product_brand_id'    => $brand->id,
                'seo_origin'          => $origin,
            ]);
        }
    }

    private function prerender(string $html): string
    {
        preg_match('/<div id="prerender".*?(?=<div id="app-end")/s', $html, $match);

        return $match[0] ?? '';
    }

    private function graph(string $html): array
    {
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $matches);
        $nodes = [];
        foreach ($matches[1] as $json) {
            $nodes = array_merge($nodes, json_decode($json, true)['@graph'] ?? []);
        }

        return $nodes;
    }

    private function node(array $graph, string $type): ?array
    {
        foreach ($graph as $node) {
            if (in_array($type, (array) ($node['@type'] ?? []), true)) {
                return $node;
            }
        }

        return null;
    }

    public function test_the_stores_page_answers_where_to_buy_korean_cosmetics_in_rangpur(): void
    {
        $this->koreanCatalogue();

        $html = $this->get('/stores')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Cosmetics &amp; Korean Skincare Shop in Rangpur — Suglow (2 Outlets)</title>', $html);
        $this->assertStringContainsString('<link rel="canonical" href="https://suglow.com/stores">', $html);
        $this->assertStringContainsString('<meta name="robots" content="index, follow, max-image-preview:large">', $html);

        $block = html_entity_decode($this->prerender($html), ENT_QUOTES | ENT_HTML5);
        $this->assertStringContainsString('<h1>Suglow — cosmetics and Korean skincare shops in Rangpur</h1>', $block);
        $this->assertStringContainsString('Shop No. 52, Level 1, RAMC Shopping Complex', $block);
        $this->assertStringContainsString('Prime Medical College Gate, Badarganj Road', $block);
        $this->assertStringContainsString('href="tel:+8801709786330"', $block);
        // Each outlet's own Google listing, by its id, not a search for its name.
        $this->assertStringContainsString('href="https://www.google.com/maps?cid=11244613786555417374"', $block);
        $this->assertStringContainsString('href="https://www.google.com/maps?cid=7834870936447791510"', $block);
        $this->assertStringNotContainsString('google.com/maps/search/', $block);
        $this->assertStringContainsString('<h3>Which is the best place to buy Korean cosmetics in Rangpur?</h3>', $block);
        $this->assertStringContainsString('3 authentic Korean skincare and cosmetics products from brands such as Cosrx and ANUA', $block);
        $this->assertStringContainsString('href="https://suglow.com/korean-skincare"', $block);
        $this->assertStringContainsString('href="https://suglow.com/brand/cosrx"', $block);
        $this->assertStringContainsString('href="https://suglow.com/product-category/skin-care"', $block);
        // Japanese stock is named too, with its page, once there is any.
        $this->assertStringContainsString('<h2>Japanese skincare brands in our Rangpur stores</h2>', $block);
        $this->assertStringContainsString('href="https://suglow.com/brand/skin-aqua"', $block);
        $this->assertStringContainsString('href="https://suglow.com/japanese-skincare"', $block);
        $this->assertStringContainsString('<h3>Do the Suglow stores in Rangpur sell Japanese skincare?</h3>', $block);
        $this->assertStringContainsString('Japanese skincare and cosmetics from brands such as Skin Aqua, imported directly from Japan', $block);

        $graph = $this->graph($html);
        $this->assertSame('https://suglow.com/stores#webpage', $this->node($graph, 'WebPage')['@id']);
        $this->assertSame(['Home', 'Stores in Rangpur'], array_column($this->node($graph, 'BreadcrumbList')['itemListElement'], 'name'));
        $list = $this->node($graph, 'ItemList');
        $this->assertSame(2, $list['numberOfItems']);
        $this->assertSame(['https://suglow.com/#store-ramc', 'https://suglow.com/#store-prime'], array_column(array_column($list['itemListElement'], 'item'), '@id'));
        $this->assertSame(25.7442186, $list['itemListElement'][1]['item']['geo']['latitude']);
        $questions = array_column($this->node($graph, 'FAQPage')['mainEntity'], 'name');
        $this->assertContains('Which is the best place to buy Korean cosmetics in Rangpur?', $questions);
        $this->assertContains('Which Korean brands do the Suglow stores in Rangpur stock?', $questions);
        $this->assertContains('Can I order online instead of visiting a store?', $questions);
    }

    /**
     * What the answers about a Rangpur shop are built from (measured
     * 2026-11-23): its hours, its Google listing and its reviews. Each outlet
     * states its hours, links its own listing for directions and a review,
     * and the markup carries the same hours and the listing as `hasMap`.
     */
    public function test_each_outlet_states_its_hours_and_its_own_google_listing(): void
    {
        $this->koreanCatalogue();

        $html  = $this->get('/stores')->assertOk()->getContent();
        $block = html_entity_decode($this->prerender($html), ENT_QUOTES | ENT_HTML5);
        $text  = preg_replace('/\s+/', ' ', strip_tags($block));

        $this->assertStringContainsString('Opening hours: Tuesday to Sunday, 10:00 AM – 10:00 PM; closed on Monday', $text);
        $this->assertStringContainsString('Opening hours: Every day, 10:00 AM – 11:00 PM', $text);
        $this->assertStringContainsString('destination_place_id=ChIJD6ps0mox4zkRHoMYkKnkDJw', $block);
        $this->assertStringContainsString('href="https://search.google.com/local/writereview?placeid=ChIJD6ps0mox4zkRHoMYkKnkDJw" rel="nofollow"', $block);
        $this->assertStringContainsString('href="https://search.google.com/local/writereview?placeid=ChIJhesIZwAz4zkRlrEAFJsNu2w" rel="nofollow"', $block);

        $stores = array_column($this->node($this->graph($html), 'ItemList')['itemListElement'], 'item');
        $this->assertSame('https://www.google.com/maps?cid=11244613786555417374', $stores[0]['hasMap']);
        $this->assertSame('https://www.google.com/maps?cid=7834870936447791510', $stores[1]['hasMap']);
        $this->assertSame(['@type' => 'GeoCoordinates', 'latitude' => 25.7623722, 'longitude' => 89.2308821], $stores[0]['geo']);
        $this->assertSame([[
            '@type'     => 'OpeningHoursSpecification',
            'dayOfWeek' => ['Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'],
            'opens'     => '10:00',
            'closes'    => '22:00',
        ]], $stores[0]['openingHoursSpecification']);
        $this->assertSame([[
            '@type'     => 'OpeningHoursSpecification',
            'dayOfWeek' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'],
            'opens'     => '10:00',
            'closes'    => '23:00',
        ]], $stores[1]['openingHoursSpecification']);

        // The app draws the live map from the same listing.
        $data = $this->getJson('/api/frontend/stores')->assertOk()->json('data.stores');
        $this->assertStringStartsWith('https://www.google.com/maps/embed?pb=', $data[0]['embed_url']);
        $this->assertStringContainsString('!1s0x39e3316ad26caa0f%3A0x9c0ce4a99018831e!2sSuglow', $data[0]['embed_url']);
        $this->assertStringContainsString('!2d89.2230048!3d25.7442186', $data[1]['embed_url']);
        $this->assertSame('Every day, 10:00 AM – 11:00 PM', $data[1]['hours_text']);
        $this->assertSame('https://maps.app.goo.gl/ncvBDqJCiZWCJb7J8', $data[0]['maps_url']);
    }

    /**
     * Every question in the markup is printed on the page word for word
     * (Google ignores FAQ markup whose text is not visible), the new ones
     * and the Bangla ones included.
     */
    public function test_the_questions_people_ask_about_rangpur_are_answered_in_english_and_bangla(): void
    {
        $this->koreanCatalogue();

        $html  = $this->get('/stores')->assertOk()->getContent();
        $block = html_entity_decode($this->prerender($html), ENT_QUOTES | ENT_HTML5);
        $text  = preg_replace('/\s+/', ' ', strip_tags($block));
        $faqs  = $this->node($this->graph($html), 'FAQPage')['mainEntity'];
        $names = array_column($faqs, 'name');

        foreach ([
            'Which is the best cosmetics shop in Rangpur?',
            'What are the opening hours of the Suglow shops in Rangpur?',
            'Is there a Korean skincare shop in the RAMC Shopping Complex, Rangpur?',
            'রংপুরে সেরা কসমেটিকস শপ কোনটি?',
            'রংপুরে কোরিয়ান কসমেটিকস ও স্কিনকেয়ার কোথায় পাওয়া যায়?',
            'Suglow-এর শোরুম কখন খোলা থাকে?',
        ] as $question) {
            $this->assertContains($question, $names);
        }

        foreach ($faqs as $faq) {
            $this->assertStringContainsString($faq['name'], $text);
            $this->assertStringContainsString(preg_replace('/\s+/', ' ', $faq['acceptedAnswer']['text']), $text, "the answer to \"{$faq['name']}\" is not on the page as the markup has it");
        }

        $hours = collect($faqs)->firstWhere('name', 'What are the opening hours of the Suglow shops in Rangpur?')['acceptedAnswer']['text'];
        $this->assertStringStartsWith('RAMC Shopping Complex outlet: Tuesday to Sunday, 10:00 AM – 10:00 PM; closed on Monday. Prime Medical College Gate outlet: Every day, 10:00 AM – 11:00 PM.', $hours);

        $bangla = collect($faqs)->firstWhere('name', 'Suglow-এর শোরুম কখন খোলা থাকে?')['acceptedAnswer']['text'];
        $this->assertStringContainsString('আরএএমসি শপিং কমপ্লেক্স, লেভেল ১, শপ নং ৫২: মঙ্গলবার থেকে রবিবার সকাল ১০টা – রাত ১০টা, সোমবার বন্ধ।', $bangla);
        $this->assertStringContainsString('প্রাইম মেডিকেল কলেজ গেট, বদরগঞ্জ রোড: প্রতিদিন সকাল ১০টা – রাত ১১টা।', $bangla);
        $korean = collect($faqs)->firstWhere('name', 'রংপুরে কোরিয়ান কসমেটিকস ও স্কিনকেয়ার কোথায় পাওয়া যায়?')['acceptedAnswer']['text'];
        $this->assertStringContainsString('Cosrx ও ANUA সহ কোরিয়ান ব্র্যান্ডের', $korean);

        $this->assertMatchesRegularExpression('/<section lang="bn">\s*<h2>রংপুরে Suglow-এর কসমেটিকস শপ<\/h2>/', $block);
        $this->assertSame(['en', 'bn'], $this->node($this->graph($html), 'WebPage')['inLanguage']);
        $this->assertSame('রংপুরে Suglow-এর কসমেটিকস শপ', $this->getJson('/api/frontend/stores')->json('data.bangla.heading'));
    }

    /** The sentence is built from the rows the markup carries, whatever the shop's week looks like. */
    public function test_opening_hours_are_worded_from_the_same_rows_as_the_markup(): void
    {
        $this->assertSame('Every day, 10:00 AM – 11:00 PM', \App\Support\Stores::hoursText([
            ['days' => \App\Support\Stores::WEEK, 'opens' => '10:00', 'closes' => '23:00'],
        ]));
        $this->assertSame('Tuesday to Sunday, 10:00 AM – 10:00 PM; closed on Monday', \App\Support\Stores::hoursText([
            ['days' => ['Sunday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'], 'opens' => '10:00', 'closes' => '22:00'],
        ]));
        $this->assertSame('Saturday to Thursday, 9:30 AM – 9:00 PM; Friday, 3:00 PM – 9:00 PM', \App\Support\Stores::hoursText([
            ['days' => ['Saturday', 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday'], 'opens' => '09:30', 'closes' => '21:00'],
            ['days' => ['Friday'], 'opens' => '15:00', 'closes' => '21:00'],
        ]));
        $this->assertSame('Monday and Thursday, 10:00 AM – 6:00 PM; closed on Tuesday, Wednesday, Friday, Saturday and Sunday', \App\Support\Stores::hoursText([
            ['days' => ['Monday', 'Thursday'], 'opens' => '10:00', 'closes' => '18:00'],
        ]));
        $this->assertSame('', \App\Support\Stores::hoursText([]));
    }

    /** Before seo:generate has run (or on a fresh install) the page must still stand. */
    public function test_the_stores_page_renders_with_an_empty_catalogue(): void
    {
        $html  = $this->get('/stores')->assertOk()->getContent();
        $block = $this->prerender($html);

        $this->assertStringContainsString('<h1>Suglow — cosmetics and Korean skincare shops in Rangpur</h1>', $block);
        $this->assertStringNotContainsString('such as', $block);
        $this->assertStringNotContainsString('/brand/', $block);
        $this->assertStringNotContainsString('/korean-skincare', $block, 'no link to a page that is not published');
        $this->assertStringNotContainsString(' 0 ', $block);
        $questions = array_column($this->node($this->graph($html), 'FAQPage')['mainEntity'], 'name');
        $this->assertContains('Which is the best place to buy Korean cosmetics in Rangpur?', $questions);
        $this->assertNotContains('Which Korean brands do the Suglow stores in Rangpur stock?', $questions);
        $this->assertNotContains('Do the Suglow stores in Rangpur sell Japanese skincare?', $questions);
        $this->assertStringNotContainsString('Japanese skincare brands', $block);
    }

    public function test_the_stores_api_gives_the_app_the_same_page(): void
    {
        $this->koreanCatalogue();

        $data = $this->getJson('/api/frontend/stores')->assertOk()->json('data');

        $this->assertSame('Suglow — cosmetics and Korean skincare shops in Rangpur', $data['heading']);
        $this->assertSame('Stores in Rangpur', $data['crumb']);
        $this->assertSame(['ramc', 'prime'], array_column($data['stores'], 'id'));
        $this->assertSame('Shop No. 52, Level 1, RAMC Shopping Complex', $data['stores'][0]['street']);
        $this->assertSame('+8801709786330', $data['stores'][0]['phone']);
        $this->assertSame('https://maps.app.goo.gl/emHbzJryL8esYD6M7', $data['stores'][1]['maps_url']);
        $this->assertSame([['name' => 'Cosrx', 'path' => '/brand/cosrx', 'count' => 2], ['name' => 'ANUA', 'path' => '/brand/anua', 'count' => 1]], $data['brands']);
        $this->assertSame('/korean-skincare', $data['korean_path']);
        $this->assertSame([['name' => 'Skin Aqua', 'path' => '/brand/skin-aqua', 'count' => 3]], $data['japanese_brands']);
        $this->assertSame('/japanese-skincare', $data['japanese_path']);
        $this->assertSame('Japanese skincare brands in our Rangpur stores', $data['japanese_heading']);
        $this->assertSame('/product-category/skin-care', $data['categories'][0]['path']);
        $this->assertNotEmpty($data['faqs']);
        $this->assertSame('Cosmetics & Korean Skincare Shop in Rangpur — Suglow (2 Outlets)', $data['title']);
    }
}
