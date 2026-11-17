<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * What the sitemap says a page was last changed, and what robots.txt lets a
 * crawler spend its budget on.
 */
class SeoSitemapRobotsTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://suglow.com']);
        Cache::flush();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sitemap-lastmod-' . uniqid();
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);

        parent::tearDown();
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
        $this->artisan('sitemap:generate', ['--path' => $this->dir])->assertExitCode(0);

        $urls = [];
        foreach (simplexml_load_string(file_get_contents($this->dir . '/sitemap.xml'))->url as $url) {
            $urls[(string) $url->loc] = (string) $url->lastmod ?: null;
        }

        return $urls;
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
