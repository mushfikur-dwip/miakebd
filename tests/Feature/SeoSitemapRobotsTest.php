<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\ReadsSitemap;
use Tests\TestCase;

/**
 * What the sitemap says a page was last changed, and what robots.txt lets a
 * crawler spend its budget on.
 */
class SeoSitemapRobotsTest extends TestCase
{
    use RefreshDatabase;
    use ReadsSitemap;

    private ?string $dir = null;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://suglow.com']);
        Cache::flush();
        // Dates are compared to the second: a test that crossed a second
        // boundary between saving a product and asserting its date failed.
        $this->freezeTime();
    }

    private function product(string $slug, array $attributes = []): Product
    {
        $n = ++$this->sequence;

        return Product::create($attributes + [
            'name'            => 'Product ' . $n,
            'slug'            => $slug,
            'sku'             => 'SKU' . $n,
            'status'          => Status::ACTIVE,
            'can_purchasable' => Ask::YES,
            'buying_price'    => 800,
            'selling_price'   => 1220,
            'variation_price' => 1220,
        ]);
    }

    /** @return array<string,?string> lastmod keyed by page URL */
    private function generate(): array
    {
        Cache::flush();
        // The same directory each time, as on the server.
        $this->dir = $this->generateSitemapInto([], $this->dir);

        return array_map(fn (array $entry) => $entry['lastmod'], $this->sitemapEntries($this->dir));
    }

    public function test_the_brand_directory_and_the_flash_sale_are_listed(): void
    {
        $urls = $this->generate();

        $this->assertArrayHasKey('https://suglow.com/brands', $urls);
        $this->assertArrayHasKey('https://suglow.com/flash-sale', $urls);
    }

    public function test_a_hub_is_dated_by_its_products_not_by_the_run(): void
    {
        $this->product('older')->forceFill(['updated_at' => now()->subDays(9)])->saveQuietly();
        $this->product('newest')->forceFill(['updated_at' => now()->subDays(2)])->saveQuietly();

        $urls = $this->generate();

        $expected = now()->subDays(2)->toAtomString();
        foreach (['/', '/product', '/most-popular', '/stores', '/brands'] as $path) {
            $this->assertSame($expected, $urls['https://suglow.com' . rtrim($path, '/') . ($path === '/' ? '/' : '')] ?? null, $path);
        }
    }

    public function test_nothing_is_restamped_by_a_second_run(): void
    {
        $this->product('serum-1')->forceFill(['updated_at' => now()->subDays(4)])->saveQuietly();
        $this->product('serum-2')->update(['seo_type' => 'serum']);
        $this->product('serum-3')->update(['seo_type' => 'serum']);
        $this->product('serum-4')->update(['seo_type' => 'serum']);

        $first = $this->generate();
        $this->travel(2)->days();
        $second = $this->generate();

        $this->assertSame($first, $second, 'an unchanged page keeps the date it had');
        $this->assertNotNull($first['https://suglow.com/product-type/serum'] ?? null);
    }

    /**
     * A product-type page is dated by ITS products. It states that date
     * itself (CollectionPage dateModified), so the sitemap must not advertise
     * a different one - a page whose lastmod moves every time any other
     * product in the shop is edited teaches Google to ignore the field.
     */
    public function test_a_collection_page_is_dated_by_its_own_products(): void
    {
        foreach (range(1, 3) as $n) {
            $this->product('serum-' . $n, ['seo_type' => 'serum'])
                ->forceFill(['updated_at' => now()->subDays(10)])->saveQuietly();
        }
        // Something else edited today: the catalogue's own high-water mark.
        $this->product('lipstick');

        $urls = $this->generate();

        $this->assertSame(
            now()->subDays(10)->toAtomString(),
            $urls['https://suglow.com/product-type/serum'] ?? null
        );
    }

    /**
     * A brand page states its newest product's date (BrandMetaResolver,
     * CollectionPage dateModified). The sitemap used the brand ROW's date,
     * which on the live site was 2026-08-01 for brands whose products changed
     * in November - telling Google the page had not changed in months.
     */
    public function test_a_brand_page_is_dated_by_its_newest_product_not_the_brand_row(): void
    {
        $brand = ProductBrand::create(['name' => 'CeraVe', 'slug' => 'cerave', 'status' => Status::ACTIVE]);
        $brand->forceFill(['updated_at' => now()->subDays(60)])->saveQuietly();
        $this->product('cream', ['product_brand_id' => $brand->id])
            ->forceFill(['updated_at' => now()->subDays(20)])->saveQuietly();
        $this->product('cleanser', ['product_brand_id' => $brand->id])
            ->forceFill(['updated_at' => now()->subDays(5)])->saveQuietly();
        // Another brand's product, edited today, must not move this page.
        $this->product('lipstick');

        $urls = $this->generate();

        $this->assertSame(now()->subDays(5)->toAtomString(), $urls['https://suglow.com/brand/cerave'] ?? null);
    }

    /** The same for a category, whose page lists its subcategories' products too. */
    public function test_a_category_page_is_dated_by_its_newest_product_including_subcategories(): void
    {
        $skin = ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $sun = ProductCategory::create(['name' => 'Sunscreen', 'slug' => 'sunscreen', 'status' => Status::ACTIVE, 'parent_id' => $skin->id]);
        foreach ([$skin, $sun] as $category) {
            $category->forceFill(['updated_at' => now()->subDays(90)])->saveQuietly();
        }
        $this->product('toner', ['product_category_id' => $skin->id])
            ->forceFill(['updated_at' => now()->subDays(30)])->saveQuietly();
        $this->product('spf-50', ['product_category_id' => $sun->id])
            ->forceFill(['updated_at' => now()->subDays(4)])->saveQuietly();

        $urls = $this->generate();

        $this->assertSame(now()->subDays(4)->toAtomString(), $urls['https://suglow.com/product-category/skin-care'] ?? null);
        $this->assertSame(now()->subDays(4)->toAtomString(), $urls['https://suglow.com/product-category/sunscreen'] ?? null);
    }

    // --- seo-tech-9: robots.txt ------------------------------------------

    /** @return array<string,list<string>> the rule lines of each User-agent group */
    private function agentGroups(): array
    {
        $groups = [];
        $current = null;

        foreach (array_map('trim', file(public_path('robots.txt'))) as $line) {
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (preg_match('/^User-agent:\s*(.+)$/i', $line, $match)) {
                $current = $match[1];
                $groups[$current] = [];
                continue;
            }
            if ($current !== null) {
                $groups[$current][] = $line;
            }
        }

        return $groups;
    }

    public function test_every_crawler_group_blocks_the_same_parameter_urls(): void
    {
        $groups = $this->agentGroups();

        $this->assertGreaterThanOrEqual(16, count($groups));

        foreach ($groups as $agent => $rules) {
            foreach (['Disallow: /*?*sort=', 'Disallow: /*?*per_page=', 'Disallow: /*?*filter='] as $rule) {
                $this->assertContains($rule, $rules, $agent . ' must carry "' . $rule . '"');
            }
        }
    }

    public function test_the_pages_the_sitemap_advertises_stay_crawlable(): void
    {
        $disallowed = [];
        foreach ($this->agentGroups() as $rules) {
            foreach ($rules as $rule) {
                if (preg_match('/^Disallow:\s*(.+)$/i', $rule, $match)) {
                    $disallowed[] = trim($match[1]);
                }
            }
        }

        foreach (array_keys($this->generate()) as $url) {
            $path = parse_url($url, PHP_URL_PATH) ?: '/';
            foreach (array_unique($disallowed) as $rule) {
                // Only the literal prefixes matter here: every pattern rule
                // in the file needs a "?" in the URL, and no sitemap URL has
                // a query string.
                if (!str_contains($rule, '*') && str_starts_with($path, $rule)) {
                    $this->fail($url . ' is advertised in the sitemap but blocked by "' . $rule . '"');
                }
            }
        }
    }
}
