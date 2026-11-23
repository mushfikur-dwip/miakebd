<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Http\Requests\ProductCategoryRequest;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\ProductCategoryService;
use App\Support\Fashion;
use App\Support\FashionPage;
use App\Support\FashionTerms;
use App\Support\ProductNameFacts;
use App\Support\ProductSeoText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\ReadsSitemap;
use Tests\TestCase;

/**
 * /fashion: the fashion department's front page - a shop inside the shop -
 * and the rule behind it: everything under the "fashion" category is written
 * about as fashion, never with the cosmetics shop's import and authenticity
 * claims.
 */
class FashionPageTest extends TestCase
{
    use RefreshDatabase;
    use ReadsSitemap;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['app.url' => 'https://suglow.com']);
    }

    private function category(string $name, string $slug, ?ProductCategory $parent = null): ProductCategory
    {
        return ProductCategory::create(['name' => $name, 'slug' => $slug, 'status' => Status::ACTIVE, 'parent_id' => $parent?->id]);
    }

    private function product(ProductCategory $category, string $name, int $price, array $extra = []): Product
    {
        $n = ++$this->sequence;

        return Product::create($extra + [
            'name'                => $name,
            'slug'                => 'item-' . $n,
            'sku'                 => 'SKU' . $n,
            'status'              => Status::ACTIVE,
            'can_purchasable'     => Ask::YES,
            'buying_price'        => (int) ($price / 2),
            'selling_price'       => $price,
            'variation_price'     => $price,
            'product_category_id' => $category->id,
        ]);
    }

    /**
     * Fashion > Women's Fashion (Saree 2), Men's Fashion (Panjabi, empty),
     * Bags (1 filed straight under it), Jewellery (3 filed straight under
     * it) - beside a cosmetics category with one product.
     *
     * @return array<string, ProductCategory>
     */
    private function department(): array
    {
        $this->artisan('fashion:setup')->assertSuccessful();

        $women     = ProductCategory::where('slug', 'womens-fashion')->firstOrFail();
        $men       = ProductCategory::where('slug', 'mens-fashion')->firstOrFail();
        $bags      = ProductCategory::where('slug', 'bags')->firstOrFail();
        $jewellery = ProductCategory::where('slug', 'jewellery')->firstOrFail();
        $saree     = $this->category('Saree', 'saree', $women);
        $panjabi   = $this->category('Panjabi', 'panjabi', $men);
        $skin      = $this->category('Skin Care', 'skin-care');

        $this->product($jewellery, 'Golden Churi 2pcs', 200);
        $this->product($jewellery, 'Metal Jhumka', 150);
        $this->product($jewellery, 'Premium Golden Earring', 70);
        $this->product($saree, 'Cotton Saree Blue', 1200);
        $this->product($saree, 'Silk Saree Red', 4500);
        $this->product($bags, 'Premium Vanity Bag', 600);
        $this->product($skin, 'Hydrating Face Serum 30ml', 1350);

        Fashion::forget();

        return compact('women', 'men', 'bags', 'jewellery', 'saree', 'panjabi', 'skin');
    }

    private function prerender(string $html): string
    {
        preg_match('/<div id="prerender".*?(?=<div id="app-end")/s', $html, $match);

        return html_entity_decode($match[0] ?? '', ENT_QUOTES | ENT_HTML5);
    }

    /** @return array<int,array<string,mixed>> every node of every JSON-LD graph on the page */
    private function graph(string $html): array
    {
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $matches);
        $nodes = [];

        foreach ($matches[1] as $json) {
            $data = json_decode($json, true);
            foreach ($data['@graph'] ?? [$data] as $node) {
                if (is_array($node)) {
                    $nodes[] = $node;
                }
            }
        }

        return $nodes;
    }

    private function node(array $graph, string $type, ?string $id = null): ?array
    {
        foreach ($graph as $node) {
            if (($node['@type'] ?? null) === $type && ($id === null || str_ends_with((string) ($node['@id'] ?? ''), $id))) {
                return $node;
            }
        }

        return null;
    }

    public function test_without_the_fashion_category_the_page_is_a_real_404(): void
    {
        $this->get('/fashion')->assertNotFound();
        $this->getJson('/api/frontend/fashion')->assertNotFound();
        $this->assertFalse(Fashion::exists());
    }

    public function test_setup_creates_the_four_departments_once_and_in_order(): void
    {
        $this->artisan('fashion:setup')->assertSuccessful();
        $this->artisan('fashion:setup')->assertSuccessful();

        $this->assertSame(1, ProductCategory::where('slug', 'fashion')->count());
        $this->assertSame(5, ProductCategory::count());
        $this->assertSame(
            ["Women's Fashion", "Men's Fashion", 'Bags', 'Jewellery'],
            array_column(Fashion::tree()['departments'], 'name')
        );
    }

    public function test_setup_adds_jewellery_to_a_shop_that_already_has_the_first_three(): void
    {
        // The live shop ran fashion:setup on 2026-11-15, before Jewellery existed.
        $root = ProductCategory::create(['name' => 'Fashion', 'slug' => 'fashion', 'status' => Status::ACTIVE]);
        foreach ([["Women's Fashion", 'womens-fashion'], ["Men's Fashion", 'mens-fashion'], ['Bags', 'bags']] as [$name, $slug]) {
            ProductCategory::create(['name' => $name, 'slug' => $slug, 'status' => Status::ACTIVE, 'parent_id' => $root->id]);
        }

        $this->artisan('fashion:setup')
            ->expectsOutputToContain('Creating category: Fashion > Jewellery')
            ->expectsOutputToContain('Done: 1 category created.')
            ->assertSuccessful();

        $jewellery = ProductCategory::where('slug', 'jewellery')->firstOrFail();
        $this->assertSame($root->id, (int) $jewellery->parent_id);
        $this->assertSame(Status::ACTIVE, (int) $jewellery->status);
        $this->assertSame(['Women', 'Men', 'Bags', 'Jewellery'], array_map(
            fn (array $department) => Fashion::shortLabel($department['name']),
            Fashion::tree()['departments']
        ));
    }

    public function test_setup_dry_run_creates_nothing(): void
    {
        $this->artisan('fashion:setup', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(0, ProductCategory::count());
    }

    public function test_the_page_has_its_own_title_heading_and_links(): void
    {
        $this->department();

        $html = $this->get('/fashion')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Fashion for Women &amp; Men in Bangladesh — Shop Online | Suglow</title>', $html);
        $this->assertStringContainsString('<link rel="canonical" href="https://suglow.com/fashion">', $html);
        $this->assertStringContainsString('index, follow', $html);

        $page = $this->prerender($html);

        // Bags is a department, but nobody shops "for Bags".
        $this->assertStringContainsString('<h1>Fashion for Women & Men</h1>', $page);
        $this->assertStringContainsString('Suglow Fashion is the fashion section of Suglow, with 6 items for women and men', $page);
        $this->assertStringContainsString('priced from ৳70 to ৳4,500', $page);

        foreach (['womens-fashion', 'mens-fashion', 'bags', 'jewellery', 'saree', 'panjabi'] as $slug) {
            $this->assertStringContainsString('href="https://suglow.com/product-category/' . $slug . '"', $page);
        }
        $this->assertStringContainsString('Silk Saree Red</a>', $page);
        $this->assertStringContainsString('— ৳4,500', $page);
        $this->assertStringContainsString('Can I return a fashion item if it does not fit?', $page);

        // The cosmetics shop's claims have no place here, and neither has its product.
        $this->assertStringNotContainsStringIgnoringCase('authentic', $page);
        $this->assertStringNotContainsStringIgnoringCase('imported', $page);
        $this->assertStringNotContainsString('Hydrating Face Serum', $page);
    }

    public function test_the_page_carries_collection_category_product_and_faq_markup(): void
    {
        $this->department();

        $graph = $this->graph($this->get('/fashion')->assertOk()->getContent());

        $collection = $this->node($graph, 'CollectionPage', '/fashion#collection');
        $this->assertNotNull($collection);
        $this->assertSame('https://suglow.com/fashion', $collection['url']);

        $trail = $this->node($graph, 'BreadcrumbList', '/fashion#breadcrumb');
        $this->assertSame(['Home', 'Fashion'], array_column($trail['itemListElement'], 'name'));

        // Only pages that sell something: Men's Fashion and Panjabi are empty.
        $categories = $this->node($graph, 'ItemList', '/fashion#categories');
        $this->assertSame(["Women's Fashion", 'Saree', 'Bags', 'Jewellery'], array_column($categories['itemListElement'], 'name'));

        $products = $this->node($graph, 'ItemList', '/fashion#products');
        $this->assertSame(6, $products['numberOfItems']);
        $this->assertSame('Premium Vanity Bag', $products['itemListElement'][0]['name']);
        $this->assertSame('600.00', $products['itemListElement'][0]['item']['offers']['price']);

        $faq = $this->node($graph, 'FAQPage', '/fashion#faq');
        $this->assertContains('What can I buy at Suglow Fashion?', array_column($faq['mainEntity'], 'name'));
    }

    public function test_a_department_with_nothing_to_sell_stays_out_of_the_index(): void
    {
        $this->artisan('fashion:setup')->assertSuccessful();

        $html = $this->get('/fashion')->assertOk()->getContent();

        $this->assertStringContainsString('noindex, follow', $html);
        $this->assertStringContainsString('<h1>Fashion for Women & Men</h1>', $this->prerender($html));

        $this->assertStringNotContainsString('/fashion', $this->sitemapText($this->generateSitemapInto()));
    }

    public function test_the_sitemap_and_llms_txt_list_the_department_once_it_sells(): void
    {
        $this->department();

        $directory = sys_get_temp_dir() . '/suglow-fashion-files-' . uniqid();
        mkdir($directory);

        $this->generateSitemapInto([], $directory);
        $xml = $this->sitemapText($directory);
        $this->assertStringContainsString('<loc>https://suglow.com/fashion</loc>', $xml);
        $this->assertStringContainsString('<loc>https://suglow.com/product-category/jewellery</loc>', $xml);
        // The root's own category address is a redirect, never a listed page.
        $this->assertStringNotContainsString('product-category/fashion<', $xml);

        $this->artisan('seo:llms', ['--path' => $directory])->assertSuccessful();
        $text = (string) file_get_contents($directory . '/llms.txt');
        $this->assertStringContainsString('## Fashion', $text);
        $this->assertStringContainsString('[Fashion for Women & Men](https://suglow.com/fashion)', $text);
        $this->assertStringContainsString('Does Suglow sell fashion as well as cosmetics?', $text);

        // Fashion's pages sit in their own section, not among the cosmetics categories.
        $cosmetics = substr($text, (int) strpos($text, '## Categories'), (int) strpos($text, '## Brands') - (int) strpos($text, '## Categories'));
        $this->assertStringContainsString('Skin Care', $cosmetics);
        $this->assertStringNotContainsString('Jewellery', $cosmetics);

        array_map('unlink', glob($directory . '/*') ?: []);
        @rmdir($directory);
    }

    public function test_the_api_sends_the_departments_and_their_categories(): void
    {
        $this->department();

        $data = $this->getJson('/api/frontend/fashion')->assertOk()->json('data');

        $this->assertSame('Fashion for Women & Men', $data['heading']);
        $this->assertSame(['Women', 'Men', 'Bags', 'Jewellery'], array_column($data['departments'], 'label'));
        $this->assertSame(['women', 'men', null, null], array_column($data['departments'], 'audience'));
        $this->assertSame([2, 0, 1, 3], array_column($data['departments'], 'count'));
        $this->assertSame(['Saree'], array_column($data['departments'][0]['categories'], 'name'));
        $this->assertSame([2], array_column($data['departments'][0]['categories'], 'count'));
        // No picture uploaded: the page draws its own tile, not the grey placeholder.
        $this->assertNull($data['departments'][0]['image']);
        $this->assertNull($data['banner']);
        $this->assertSame(6, $data['count']);
        $this->assertNotEmpty($data['faqs']);
        // The server's own parts stay on the server.
        $this->assertArrayNotHasKey('products', $data);
        $this->assertArrayNotHasKey('robots', $data);
    }

    public function test_the_product_rows_hold_only_fashion(): void
    {
        $categories = $this->department();
        $this->product($categories['saree'], 'Jamdani Saree Offer', 3000, [
            'discount'         => 10,
            'offer_start_date' => now()->subDay(),
            'offer_end_date'   => now()->addDay(),
        ]);

        $data = $this->getJson('/api/frontend/fashion/products')->assertOk()->json('data');

        $this->assertSame('Jamdani Saree Offer', $data['new_arrivals'][0]['name']);
        $this->assertCount(7, $data['new_arrivals']);
        $this->assertNotContains('Hydrating Face Serum 30ml', array_column($data['new_arrivals'], 'name'));
        $this->assertSame(['Jamdani Saree Offer'], array_column($data['offers'], 'name'));
        // Nothing has been ordered yet: no row may call anything a best seller.
        $this->assertSame([], $data['best_sellers']);
        $this->assertArrayHasKey('cover', $data['new_arrivals'][0]);
        $this->assertArrayHasKey('has_variations', $data['new_arrivals'][0]);
    }

    public function test_the_fashion_categorys_own_address_leads_to_the_page(): void
    {
        $this->department();

        $this->get('/product-category/fashion')
            ->assertStatus(301)
            ->assertHeader('Location', 'https://suglow.com/fashion');
    }

    public function test_a_fashion_category_speaks_of_fashion_and_links_the_department(): void
    {
        $this->department();

        $html = $this->get('/product-category/jewellery')->assertOk()->getContent();
        $page = $this->prerender($html);

        $this->assertStringContainsString('<title>Jewellery Price in Bangladesh | Buy Online — Suglow</title>', $html);
        $this->assertStringContainsString('<h1>Jewellery Price in Bangladesh</h1>', $page);
        $this->assertStringContainsString('Suglow Fashion sells 3 Jewellery items in Bangladesh, priced from ৳70 to ৳200', $page);
        $this->assertStringContainsString('Also searched as jewelry, ornaments, gohona and গহনা', $page);
        $this->assertStringContainsString('What is the price of Jewellery in Bangladesh?', $page);
        $this->assertStringContainsString('Can I return Jewellery if it does not fit?', $page);
        $this->assertStringContainsString('<a href="https://suglow.com/fashion">Fashion</a>', $page);

        $this->assertStringNotContainsStringIgnoringCase('authentic', $page);
        $this->assertStringNotContainsStringIgnoringCase('imported', $page);
        $this->assertStringNotContainsStringIgnoringCase('authentic', (string) preg_replace('/<script.*?<\/script>/s', '', substr($html, 0, (int) strpos($html, '</head>'))));

        $trail = $this->node($this->graph($html), 'BreadcrumbList');
        $this->assertSame(
            ['https://suglow.com/', 'https://suglow.com/fashion', 'https://suglow.com/product-category/jewellery'],
            array_column($trail['itemListElement'], 'item')
        );
    }

    public function test_a_department_named_for_its_wearer_is_not_headed_by_price(): void
    {
        $this->department();

        $women = $this->get('/product-category/womens-fashion')->assertOk()->getContent();
        $this->assertStringContainsString('<title>Women&#039;s Fashion in Bangladesh — Shop Online | Suglow</title>', $women);
        $this->assertStringContainsString("<h1>Women's Fashion in Bangladesh</h1>", $this->prerender($women));

        // Bags is named for what it sells, and that is searched by price.
        $bags = $this->get('/product-category/bags')->assertOk()->getContent();
        $this->assertStringContainsString('<title>Bags Price in Bangladesh | Buy Online — Suglow</title>', $bags);
        $this->assertStringContainsString('Also searched as handbag, purse, vanity bag and ব্যাগ', $this->prerender($bags));
    }

    public function test_a_cosmetics_category_keeps_its_own_words(): void
    {
        $this->department();

        $page = $this->prerender($this->get('/product-category/skin-care')->assertOk()->getContent());

        $this->assertStringContainsString('<h1>Skin Care Price in Bangladesh</h1>', $page);
        $this->assertStringContainsString('Are the Skin Care products at Suglow authentic?', $page);
        $this->assertStringNotContainsString('Suglow Fashion', $page);
    }

    public function test_a_fashion_product_page_answers_as_fashion(): void
    {
        $categories = $this->department();
        $churi      = Product::where('name', 'Golden Churi 2pcs')->firstOrFail();

        $page = $this->prerender($this->get('/product/' . $churi->slug)->assertOk()->getContent());

        $this->assertStringContainsString('Can I return Golden Churi 2pcs if it does not fit?', $page);
        $this->assertStringContainsString('href="https://suglow.com/fashion"', $page);
        $this->assertStringNotContainsString('original?', $page);
        $this->assertStringNotContainsStringIgnoringCase('authentic', $page);
        $this->assertStringNotContainsStringIgnoringCase('imported', $page);

        // The cosmetics product beside it is unchanged.
        $serum = Product::where('product_category_id', $categories['skin']->id)->firstOrFail();
        $this->assertStringContainsString(
            'Is Hydrating Face Serum 30ml at Suglow original?',
            $this->prerender($this->get('/product/' . $serum->slug)->assertOk()->getContent())
        );
    }

    public function test_generated_text_for_a_fashion_product_claims_nothing_about_imports(): void
    {
        $this->department();
        $churi = Product::with(['category', 'brand', 'variations'])->where('name', 'Golden Churi 2pcs')->firstOrFail();

        $text = ProductSeoText::compose($churi, ProductNameFacts::parse($churi->name, []));

        $this->assertStringContainsString('It is part of the Jewellery range at Suglow Fashion', $text['description']);
        // Jewellery is a department of its own, not Women's: churi, clips and
        // bands are not said to be for anyone in particular.
        $this->assertStringNotContainsString('for women', $text['description']);
        $this->assertStringContainsString('7-day return policy', $text['description']);
        $this->assertStringNotContainsStringIgnoringCase('authentic', $text['description']);
        $this->assertStringNotContainsStringIgnoringCase('imports', $text['description']);
        $this->assertContains('jewellery price in bangladesh', $text['keywords']);
        $this->assertContains('suglow fashion', $text['keywords']);

        // A saree sits under Women's Fashion, and its text says who it is for.
        $saree = Product::with(['category', 'brand', 'variations'])->where('name', 'Cotton Saree Blue')->firstOrFail();
        $this->assertStringContainsString('for women', ProductSeoText::compose($saree, ProductNameFacts::parse($saree->name, []))['description']);
    }

    public function test_seo_generate_gives_a_fashion_item_no_cosmetic_type(): void
    {
        $categories = $this->department();
        // "Hair" in the name would otherwise file it under a hair-care type.
        $clip = $this->product($categories['jewellery'], 'Flower Hair Clip Serum Pink', 60);

        $this->artisan('seo:generate')->assertSuccessful();

        $clip->refresh();
        $this->assertNull($clip->seo_type);
        $this->assertNull($clip->seo_concerns);
        $this->assertStringContainsString('Suglow Fashion', (string) $clip->seo?->description);
    }

    public function test_a_new_category_shows_on_the_page_at_once(): void
    {
        $categories = $this->department();

        $this->assertSame(['Saree'], array_column(FashionPage::build()['departments'][0]['categories'], 'name'));

        $this->category('Kurti', 'kurti', $categories['women']);

        $this->assertSame(['Saree', 'Kurti'], array_column(FashionPage::build()['departments'][0]['categories'], 'name'));
    }

    public function test_renaming_the_fashion_category_keeps_the_page_open(): void
    {
        $this->department();
        $root = ProductCategory::where('slug', 'fashion')->firstOrFail();

        $request = ProductCategoryRequest::create('/', 'POST', ['name' => 'Fashion & Lifestyle', 'status' => Status::ACTIVE, 'parent_id' => 'NULL']);
        $route   = new \Illuminate\Routing\Route('POST', 'admin/setting/product-category/{productCategory?}', []);
        $route->bind($request);
        $route->setParameter('productCategory', $root);
        $request->setRouteResolver(fn () => $route);
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->validateResolved();

        app(ProductCategoryService::class)->update($request, $root);

        $this->assertSame('fashion', $root->fresh()->slug);
        $this->assertSame('Fashion & Lifestyle', $root->fresh()->name);
        $this->get('/fashion')->assertOk();
    }

    public function test_the_fashion_categorys_banner_is_the_pages_banner(): void
    {
        Storage::fake('public');
        $this->department();

        $service = app(ProductCategoryService::class);
        $root    = ProductCategory::where('slug', 'fashion')->firstOrFail();
        $form    = function (array $data, array $files = []) use ($root): ProductCategoryRequest {
            $request = ProductCategoryRequest::create('/', 'POST', $data + ['name' => 'Fashion', 'status' => Status::ACTIVE, 'parent_id' => 'NULL'], [], $files);
            $route   = new \Illuminate\Routing\Route('POST', 'admin/setting/product-category/{productCategory?}', []);
            $route->bind($request);
            $route->setParameter('productCategory', $root);
            $request->setRouteResolver(fn () => $route);
            $request->setContainer(app())->setRedirector(app('redirect'));
            $request->validateResolved();

            return $request;
        };

        $this->assertNull($root->banner);

        $service->update($form([], ['banner' => UploadedFile::fake()->image('fashion-banner.jpg', 1689, 600)]), $root);

        $root   = $root->fresh();
        $banner = $root->banner;
        $this->assertNotNull($banner);
        $this->assertSame(1, $root->getMedia('product-category-banner')->count());
        // Its own collection: the banner did not become the category's square picture.
        $this->assertSame(0, $root->getMedia('product-category')->count());
        $this->assertSame($banner, FashionPage::build()['banner']);
        $this->assertSame($banner, $this->getJson('/api/frontend/fashion')->assertOk()->json('data.banner'));
        // Named in the page so it downloads alongside the bundle, and as the share picture.
        $this->assertStringContainsString($banner, $this->get('/fashion')->assertOk()->getContent());

        // A second upload replaces the first; "remove" takes it away.
        $service->update($form([], ['banner' => UploadedFile::fake()->image('winter.png', 1689, 600)]), $root);
        $this->assertSame(1, $root->fresh()->getMedia('product-category-banner')->count());

        $service->update($form(['remove_banner' => 1]), $root->fresh());
        $this->assertNull($root->fresh()->banner);
        $this->assertNull(FashionPage::build()['banner']);
    }

    public function test_who_a_category_is_for_is_read_from_its_department(): void
    {
        $categories = $this->department();

        $this->assertSame('women', Fashion::audienceOf($categories['saree']->id));
        $this->assertSame('men', Fashion::audienceOf($categories['panjabi']->id));
        $this->assertNull(Fashion::audienceOf($categories['bags']->id));
        $this->assertNull(Fashion::audienceOf($categories['jewellery']->id), 'hair clips and churi are not only for women');
        $this->assertNull(Fashion::audienceOf($categories['skin']->id));

        $this->assertTrue(Fashion::has($categories['saree']->id));
        $this->assertFalse(Fashion::has($categories['skin']->id));
        $this->assertFalse(Fashion::has(null));

        $this->assertSame('Women', Fashion::shortLabel("Women's Fashion"));
        $this->assertSame('Kids', Fashion::shortLabel('Kids Wear'));
        $this->assertSame('Bags', Fashion::shortLabel('Bags'));
    }

    public function test_the_other_names_of_a_category_are_matched_by_whole_words(): void
    {
        // "ring" inside "earrings" and "key rings" is not a finger ring.
        $this->assertNotContains('finger ring', FashionTerms::for('Earrings')['synonyms']);
        $this->assertContains('jhumka', FashionTerms::for('Earrings')['synonyms']);
        $this->assertSame(['keychain', 'চাবির রিং'], FashionTerms::for('Key Rings')['synonyms']);
        $this->assertContains('finger ring', FashionTerms::for('Rings')['synonyms']);

        // "men" inside "women" is not the men's department.
        $this->assertSame(['ladies fashion', 'মেয়েদের ফ্যাশন'], FashionTerms::for("Women's Fashion")['synonyms']);
        $this->assertSame(['gents fashion', 'ছেলেদের ফ্যাশন'], FashionTerms::for("Men's Fashion")['synonyms']);

        // A name it already carries is not repeated; an unknown one gets nothing.
        $this->assertNotContains('sari', FashionTerms::for('Sari')['synonyms']);
        $this->assertSame(['synonyms' => [], 'keywords' => []], FashionTerms::for('Stationery'));
    }
}
