<?php

namespace Tests\Feature;

use App\Console\Commands\PublishBlogSet;
use App\Enums\Ask;
use App\Enums\ShippingMethod;
use App\Enums\Status;
use App\Models\BlogPost;
use App\Models\MenuSection;
use App\Models\OrderArea;
use App\Models\Page;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\ProductSeo;
use App\Support\CollectionMetaResolver;
use App\Support\DeliveryCharges;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The site against Google's 2026 updates (release GOOGLE-UPDATE, 2026-12-03).
 *
 * The November 2026 core update and the year's four spam updates marked
 * sites down for pages made by the dozen with little on them, for filler
 * written to hold search phrases, and for generated text nobody checked
 * against the facts. Measured on the live site that day:
 *  - a product page whose meta description ran to 3,379 characters, some
 *    sixty search phrases among them;
 *  - 94 "best X for Y" pages, among them "Best Eyeshadow for Sensitive &
 *    Soothing" and a "best concealer" page listing seven shades of one;
 *  - "delivery costs ৳130 anywhere in Bangladesh, including Dhaka and
 *    Rangpur" on every product page, while the checkout charged ৳95 and ৳50;
 *  - "imported directly from South Korea, Japan ..." on products made in
 *    India and Bangladesh;
 *  - seventy Bangla articles served as lang="en".
 */
class SearchQualityTest extends TestCase
{
    use RefreshDatabase;

    private ProductCategory $category;
    private ProductBrand $brand;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['app.url' => 'https://suglow.com']);
        $this->category = ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $this->brand    = ProductBrand::create(['name' => 'Lotus Herbals', 'slug' => 'lotus-herbals', 'status' => Status::ACTIVE]);
    }

    private function product(string $name, array $attributes = []): Product
    {
        $n = ++$this->sequence;

        return Product::create($attributes + [
            'name'                => $name,
            'slug'                => 'product-' . $n,
            'sku'                 => 'SKU' . $n,
            'status'              => Status::ACTIVE,
            'can_purchasable'     => Ask::YES,
            'buying_price'        => 300,
            'selling_price'       => 475,
            'variation_price'     => 475,
            'product_category_id' => $this->category->id,
            'product_brand_id'    => $this->brand->id,
        ]);
    }

    private function brand(string $name): ProductBrand
    {
        return ProductBrand::create(['name' => $name, 'slug' => strtolower(str_replace(' ', '-', $name)), 'status' => Status::ACTIVE]);
    }

    private function meta(string $html, string $name): string
    {
        preg_match('/<meta (?:name|property)="' . preg_quote($name, '/') . '" content="([^"]*)"/', $html, $match);

        return html_entity_decode($match[1] ?? '', ENT_QUOTES | ENT_HTML5);
    }

    /** @return array<string,mixed> the first node of the type in any JSON-LD graph on the page */
    private function node(string $html, string $type): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);

        foreach ($matches[1] as $json) {
            foreach (json_decode($json, true)['@graph'] ?? [] as $node) {
                if (($node['@type'] ?? null) === $type) {
                    return $node;
                }
            }
        }

        $this->fail("no {$type} markup on the page");
    }

    /** @return array<string,string> question => answer */
    private function answers(string $html): array
    {
        $faq = $this->node($html, 'FAQPage');

        return array_combine(
            array_column($faq['mainEntity'], 'name'),
            array_column(array_column($faq['mainEntity'], 'acceptedAnswer'), 'text')
        );
    }

    private function areaCharges(): void
    {
        Settings::group('shipping_setup')->set([
            'shipping_setup_method'                 => ShippingMethod::AREA_WISE,
            'shipping_setup_flat_rate_wise_cost'    => 130,
            'shipping_setup_area_wise_default_cost' => 130,
        ]);
        OrderArea::create(['country' => 'Bangladesh', 'state' => 'Dhaka', 'shipping_cost' => 95, 'status' => Status::ACTIVE]);
        OrderArea::create(['country' => 'Bangladesh', 'state' => 'Rangpur', 'shipping_cost' => 70, 'status' => Status::ACTIVE]);
        OrderArea::create(['country' => 'Bangladesh', 'state' => 'Rangpur', 'city' => 'Rangpur Sadar', 'shipping_cost' => 50, 'status' => Status::ACTIVE]);
        DeliveryCharges::forget();
    }

    // ---- What Google can render ---------------------------------------------

    /**
     * The shop is a JavaScript app: a rendered page asks /api/frontend/ for
     * its article or its product list. Google's renderer obeys robots.txt
     * for those requests too. With all of /api/ disallowed, the live site's
     * articles rendered as the app's "404 Page Not Found!" (130 words where
     * a browser shows 2,133) and its category and brand pages as "0 Products
     * Found" - measured on 2026-12-03 by loading the pages with the
     * disallowed requests refused.
     */
    public function test_every_crawler_may_fetch_the_storefront_api_the_pages_are_built_from(): void
    {
        $robots = str_replace("\r", '', (string) file_get_contents(public_path('robots.txt')));
        $groups = preg_split('/^(?=User-agent:)/m', $robots);
        array_shift($groups);

        $this->assertGreaterThanOrEqual(16, count($groups));

        foreach ($groups as $group) {
            $name = strtok($group, "\n");
            $this->assertMatchesRegularExpression('/^Disallow: \/api\/$/m', $group, "{$name}: the rest of the API stays closed");
            $this->assertMatchesRegularExpression('/^Allow: \/api\/frontend\/$/m', $group, "{$name}: cannot render a page without the storefront API");
        }
    }

    public function test_an_api_answer_is_data_for_a_page_and_never_a_search_result(): void
    {
        $this->getJson('/api/frontend/blog/categories')->assertOk()->assertHeader('X-Robots-Tag', 'noindex');

        // Pages themselves carry no such header.
        $this->get('/blog')->assertOk()->assertHeaderMissing('X-Robots-Tag');
    }

    // ---- Keyword lists in descriptions ------------------------------------

    /** The live row of /product/lotus-herbals-oil-control-facewash-100g, shortened: its blank lines were lost on import. */
    private function gluedRow(Product $product): void
    {
        ProductSeo::create([
            'product_id'   => $product->id,
            'title'        => 'Lotus Herbals Oil Control Facewash 100g – Price in BD | Suglow',
            'description'  => 'Get Lotus Herbals Oil Control Facewash 100g at the lowest price in BD. 100% authentic face wash, for healthy, glowing skin. Cash on delivery all over BD. '
                . 'What is the price of Lotus Herbals Oil Control Facewash in Bangladesh? Yes — Lotus Herbals Oil Control Facewash is available in Bangladesh from Suglow (suglow.com). '
                . 'Product details — Product: Lotus Herbals Oil Control Facewash 100g · Category: Skin Care · Brand: Lotus '
                . 'Related search keywords — lotus herbals oil control facewash daam, ফেসওয়াশ দাম কত, face wash for oily skin bd, lotus herbals oil control facewash koto taka, valo face wash kon ta',
            'meta_keyword' => '["face wash"]',
        ]);
    }

    public function test_a_row_that_lost_its_blank_lines_publishes_its_description_and_nothing_after_it(): void
    {
        $product = $this->product('Lotus Herbals Oil Control Facewash 100g');
        $this->gluedRow($product);

        $html     = $this->get('/product/' . $product->slug)->assertOk()->getContent();
        $expected = 'Get Lotus Herbals Oil Control Facewash 100g at the lowest price in BD. 100% authentic face wash, for healthy, glowing skin. Cash on delivery all over BD.';

        $this->assertSame($expected, $this->meta($html, 'description'));
        $this->assertSame($expected, $this->meta($html, 'og:description'));
        $this->assertSame($expected, $this->meta($html, 'twitter:description'));
        $this->assertSame($expected, $this->node($html, 'Product')['description']);

        // Nor are the search phrases printed in what the page shows: the
        // About text used to be this whole row.
        preg_match('/<div id="prerender".*?(?=<div id="app-end")/s', $html, $prerender);
        $this->assertStringContainsString('Cash on delivery all over BD.', $prerender[0]);
        $this->assertStringNotContainsString('Related search keywords', $prerender[0]);
        $this->assertStringNotContainsString('koto taka', $prerender[0]);
    }

    public function test_a_long_description_is_cut_at_the_end_of_a_sentence_for_the_search_result(): void
    {
        $first   = 'Lotus Herbals Oil Control Face Wash 100g is a trusted herbal daily wash for oily and combination skin.';
        $second  = 'Its soap-free formula dissolves excess sebum, deep-cleans pores and helps prevent breakouts.';
        $product = $this->product('Lotus Herbals Oil Control Facewash 100g', [
            'description' => "<p>{$first} {$second} It keeps skin fresh, balanced and comfortably matte through hot, humid days in every season of the year.</p>",
        ]);

        $meta = $this->meta($this->get('/product/' . $product->slug)->assertOk()->getContent(), 'description');

        $this->assertSame("{$first} {$second}", $meta);
        $this->assertLessThanOrEqual(200, mb_strlen($meta));
    }

    // ---- "Best X for Y" pages ----------------------------------------------

    /** @param array<string,int> $perBrand brand name => how many products */
    private function stock(string $type, string $concern, array $perBrand): void
    {
        foreach ($perBrand as $name => $count) {
            $brand = ProductBrand::where('name', $name)->first() ?? $this->brand($name);

            for ($i = 1; $i <= $count; $i++) {
                $this->product("{$name} {$type} {$i}", ['seo_type' => $type, 'seo_concerns' => ",{$concern},", 'product_brand_id' => $brand->id]);
            }
        }
    }

    public function test_a_best_page_is_published_for_six_products_from_three_brands(): void
    {
        $this->stock('face-wash', 'acne', ['Cosrx' => 3, 'Anua' => 2, 'Simple' => 1]);

        $this->get('/best/face-wash-for-acne')->assertOk();
        $this->assertSame(['face-wash-for-acne'], array_column(CollectionMetaResolver::all(CollectionMetaResolver::PAIR), 'slug'));
    }

    public function test_seven_shades_of_one_product_are_not_a_best_of_page(): void
    {
        // Eight products, two brands: the live "Best Concealer for Hydration".
        $this->stock('concealer', 'hydration', ['Sheglam' => 7, 'LA Girl' => 1]);

        $this->assertSame([], CollectionMetaResolver::all(CollectionMetaResolver::PAIR));
        // The address Google still holds leads to the concealers.
        $this->get('/best/concealer-for-hydration')->assertRedirect('https://suglow.com/product-type/concealer')->assertStatus(301);
    }

    public function test_five_products_are_not_a_best_of_page(): void
    {
        $this->stock('toner', 'anti-aging', ['Cosrx' => 2, 'Anua' => 2, 'Simple' => 1]);

        $this->assertSame([], CollectionMetaResolver::all(CollectionMetaResolver::PAIR));
        $this->get('/best/toner-for-anti-aging')->assertRedirect('https://suglow.com/product-type/toner');
    }

    public function test_a_combination_nobody_searches_for_has_no_page_however_many_products_match(): void
    {
        $this->stock('eyeshadow', 'soothing', ['Sheglam' => 4, 'Imagic' => 3, 'Technic' => 3]);
        $this->stock('shampoo', 'acne', ['Dove' => 4, 'Sunsilk' => 3, 'Pantene' => 3]);

        $this->assertNull(CollectionMetaResolver::pair('eyeshadow-for-soothing'));
        $this->assertNull(CollectionMetaResolver::pair('shampoo-for-acne'));
        $this->assertNotNull(CollectionMetaResolver::pair('shampoo-for-dandruff'));
        $this->assertSame([], CollectionMetaResolver::all(CollectionMetaResolver::PAIR));

        $this->get('/best/eyeshadow-for-soothing')->assertRedirect('https://suglow.com/product-type/eyeshadow')->assertStatus(301);
        // Neither the type nor the concern is linked to a page that is gone.
        $this->assertStringNotContainsString('/best/', $this->get('/product-type/eyeshadow')->assertOk()->getContent());
    }

    public function test_an_unknown_combination_is_still_a_404(): void
    {
        $this->stock('face-wash', 'acne', ['Cosrx' => 3, 'Anua' => 2, 'Simple' => 1]);

        $this->get('/best/no-such-type-for-acne')->assertNotFound();
        $this->get('/best/face-wash')->assertNotFound();
    }

    // ---- The delivery charge -------------------------------------------------

    public function test_the_delivery_charge_is_stated_as_the_checkout_charges_it(): void
    {
        $this->assertSame('৳130 anywhere in Bangladesh', DeliveryCharges::phrase(), 'one flat charge');

        $this->areaCharges();

        $this->assertSame(
            '৳50 in Rangpur Sadar, ৳70 in the rest of Rangpur district, ৳95 in Dhaka district and ৳130 everywhere else in Bangladesh',
            DeliveryCharges::phrase()
        );
    }

    public function test_the_product_page_quotes_the_charge_for_each_area(): void
    {
        $this->areaCharges();
        $product = $this->product('Lotus Herbals Oil Control Facewash 100g');

        $answer = $this->answers($this->get('/product/' . $product->slug)->assertOk()->getContent())['Can I buy Lotus Herbals Oil Control Facewash 100g with cash on delivery?'];

        $this->assertStringContainsString('Delivery costs ৳50 in Rangpur Sadar, ৳70 in the rest of Rangpur district, ৳95 in Dhaka district and ৳130 everywhere else in Bangladesh, and takes 1 to 3 days.', $answer);
        $this->assertStringNotContainsString('including Dhaka', $answer, 'Dhaka does not pay the default charge');
    }

    public function test_the_policy_pages_get_the_real_charge_and_keep_what_the_owner_wrote(): void
    {
        $this->areaCharges();
        $section = MenuSection::firstOrCreate(['name' => 'Legal'])->id;
        $page    = Page::create([
            'title'           => 'Delivery Charges and Delivery Time',
            'slug'            => 'delivery-charges-and-time',
            'description'     => '<h2>How much is the delivery charge?</h2><p>The delivery charge is ৳130 nationwide. The charge for your own address is shown at checkout.</p><p>We are closed on Eid day.</p>',
            'menu_section_id' => $section,
            'status'          => Status::ACTIVE,
        ]);
        $own = Page::create([
            'title' => 'Legal', 'slug' => 'legal', 'description' => '<p>Our own terms, written by the owner.</p>',
            'menu_section_id' => $section, 'status' => Status::ACTIVE,
        ]);

        $this->artisan('seo:trust-pages')->assertSuccessful();

        $body = $page->fresh()->description;
        $this->assertStringContainsString('The delivery charge is ৳50 in Rangpur Sadar, ৳70 in the rest of Rangpur district, ৳95 in Dhaka district and ৳130 everywhere else in Bangladesh. The charge for your own address', $body);
        $this->assertStringNotContainsString('nationwide', $body);
        $this->assertStringContainsString('<p>We are closed on Eid day.</p>', $body, 'the owner\'s own line is untouched');
        $this->assertSame('<p>Our own terms, written by the owner.</p>', $own->fresh()->description);

        // A second run finds nothing left to correct.
        $this->artisan('seo:trust-pages')->assertSuccessful();
        $this->assertSame($body, $page->fresh()->description);
    }

    // ---- "Is it original?" ----------------------------------------------------

    public function test_only_a_product_from_an_import_country_is_called_imported_from_there(): void
    {
        $indian   = $this->product('Lotus Herbals Oil Control Facewash 100g');
        $question = 'Is Lotus Herbals Oil Control Facewash 100g at Suglow original?';
        $answer   = $this->answers($this->get('/product/' . $indian->slug)->assertOk()->getContent())[$question];

        $this->assertSame(
            'Yes. Suglow sells only 100% authentic products. Its imported ranges come directly from South Korea, Japan, Malaysia, Thailand and Indonesia, through its own warehouse in Kuala Lumpur.',
            $answer
        );

        $korean = $this->product('Lotus Herbals Rice Toner 150ml Made in Korea');
        $answer = $this->answers($this->get('/product/' . $korean->slug)->assertOk()->getContent())['Is Lotus Herbals Rice Toner 150ml Made in Korea at Suglow original?'];

        $this->assertStringContainsString('imported directly from South Korea, Japan, Malaysia, Thailand and Indonesia', $answer);
    }

    public function test_no_question_repeats_the_size_the_name_already_states(): void
    {
        $product   = $this->product('Lotus Herbals Oil Control Facewash 100g');
        $questions = array_keys($this->answers($this->get('/product/' . $product->slug)->assertOk()->getContent()));

        foreach ($questions as $question) {
            $this->assertStringStartsNotWith('What size is', $question);
        }
        $this->assertNotContains('Where is Lotus Herbals Oil Control Facewash 100g made?', $questions, 'no origin known, so no origin question');
    }

    // ---- The blog ---------------------------------------------------------------

    public function test_a_bangla_article_is_served_as_bangla_by_its_own_team(): void
    {
        Storage::fake('public');
        $this->artisan('blog:publish-set')->assertSuccessful();

        $html = $this->get('/blog/how-to-use-sunscreen')->assertOk()->getContent();

        $this->assertStringContainsString('<html dir="ltr" lang="bn"', $html);
        $this->assertStringContainsString('<link rel="alternate" hreflang="bn" href="https://suglow.com/blog/how-to-use-sunscreen">', $html);
        $this->assertStringNotContainsString('hreflang="en"', $html);

        $this->assertSame(
            ['@type' => 'Organization', 'name' => PublishBlogSet::AUTHOR, 'url' => 'https://suglow.com/page/about-us'],
            $this->node($html, 'BlogPosting')['author']
        );

        // The shop's own pages stay English.
        $this->assertStringContainsString('<html dir="ltr" lang="en"', $this->get('/blog')->assertOk()->getContent());
    }

    public function test_the_shipped_articles_carry_none_of_the_spellings_being_corrected(): void
    {
        [, $posts]   = PublishBlogSet::load(PublishBlogSet::directory());
        $corrections = PublishBlogSet::corrections(PublishBlogSet::directory());

        $this->assertNotEmpty($corrections['terms']);

        foreach ($posts as $post) {
            $pairs = array_merge($corrections['articles'][$post['slug']] ?? [], $corrections['terms']);

            foreach (PublishBlogSet::CORRECTED as $field) {
                $this->assertSame(
                    $post[$field],
                    PublishBlogSet::corrected($post[$field], $pairs, $corrections['keep'], $field === 'content'),
                    "{$post['slug']}: {$field} still holds a spelling that corrections.json corrects"
                );
            }
        }
    }

    public function test_published_articles_get_the_spelling_corrections_and_keep_staff_edits(): void
    {
        Storage::fake('public');
        $this->artisan('blog:publish-set')->assertSuccessful();

        // As the article went live on 2026-11-19, plus a line a member of staff added.
        $post = BlogPost::where('slug', 'acne-pimple-treatment-guide')->firstOrFail();
        $this->assertStringContainsString('বেনজয়েল পারক্সাইড', $post->content);
        $old = str_replace('বেনজয়েল পারক্সাইড', 'বেনজয়েল পারঅক্সাইড', $post->content) . '<p>স্টাফের যোগ করা লাইন।</p>'
            . '<h2>তথ্যসূত্র</h2><ol><li>Author (2020). পারঅক্সাইড in a paper title.</li></ol>';
        $post->update(['content' => $old, 'title' => 'হায়ালুরনিক বা হায়ালুরোনিক: কোনটা ঠিক?']);

        $this->artisan('blog:publish-set', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame($old, $post->fresh()->content, 'a dry run changes nothing');

        $this->artisan('blog:publish-set')->assertSuccessful();

        $fresh = $post->fresh();
        [$body, $references] = explode('<h2>তথ্যসূত্র</h2>', $fresh->content);
        $this->assertStringNotContainsString('পারঅক্সাইড', $body);
        $this->assertStringContainsString('বেনজয়েল পারক্সাইড', $body);
        $this->assertStringContainsString('<p>স্টাফের যোগ করা লাইন।</p>', $body, 'what staff wrote stays');
        $this->assertStringContainsString('পারঅক্সাইড in a paper title', $references, 'a reference is quoted as published');
        $this->assertSame('হায়ালুরনিক বা হায়ালুরোনিক: কোনটা ঠিক?', $fresh->title, 'a phrase that names both spellings is kept');

        // The backup puts it back.
        $backups = glob(storage_path('app/blog-corrections/backup-*.json')) ?: [];
        $this->assertNotEmpty($backups);
        $this->artisan('blog:publish-set', ['--revert' => end($backups)])->assertSuccessful();
        $this->assertSame($old, $post->fresh()->content);

        foreach ($backups as $backup) {
            @unlink($backup);
        }
    }
}
