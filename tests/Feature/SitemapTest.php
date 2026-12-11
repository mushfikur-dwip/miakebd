<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\Product;
use App\Models\ProductBrand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\ReadsSitemap;
use Tests\TestCase;

/**
 * public/sitemap.xml: every page worth indexing, and - for Google Images,
 * where cosmetics are searched visually - each product's real photos.
 *
 * Since SITEMAP-2026-11-19 sitemap.xml is an index of section files, so
 * Search Console reports how many products, collection pages, blog posts and
 * shop pages are indexed, each on its own line.
 */
class SitemapTest extends TestCase
{
    use RefreshDatabase;
    use ReadsSitemap;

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

    private function blogPost(string $slug, array $attributes = []): BlogPost
    {
        return BlogPost::create($attributes + [
            'title'        => 'Post ' . $slug,
            'slug'         => $slug,
            'content'      => '<p>Use a gentle cleanser.</p>',
            'published_at' => now()->subDay(),
            'status'       => Status::ACTIVE,
        ]);
    }

    /** @return array<string, list<string>> image URLs keyed by page URL */
    private function generate(): array
    {
        return array_map(fn (array $entry) => $entry['images'], $this->sitemapEntries($this->generateSitemapInto()));
    }

    public function test_most_popular_is_listed(): void
    {
        $this->assertArrayHasKey('https://suglow.com/most-popular', $this->generate());
    }

    public function test_products_list_their_real_photos_only(): void
    {
        Storage::fake('public');

        $this->product('with-photo')->addMedia(UploadedFile::fake()->image('photo.jpg', 800, 800))->toMediaCollection('product');
        $this->product('without-photo');

        $urls = $this->generate();

        $this->assertCount(1, $urls['https://suglow.com/product/with-photo']);
        $this->assertStringNotContainsString('/images/default/', $urls['https://suglow.com/product/with-photo'][0]);
        $this->assertStringStartsWith('http', $urls['https://suglow.com/product/with-photo'][0]);
        $this->assertSame([], $urls['https://suglow.com/product/without-photo']);
    }

    public function test_published_type_and_concern_pages_are_listed_and_thin_ones_are_not(): void
    {
        $this->product('serum-1')->update(['seo_type' => 'serum', 'seo_concerns' => ',acne,']);
        $this->product('serum-2')->update(['seo_type' => 'serum', 'seo_concerns' => ',acne,']);
        $this->product('serum-3')->update(['seo_type' => 'serum', 'seo_concerns' => ',acne,']);
        $this->product('toner-1')->update(['seo_type' => 'toner']);
        $this->product('toner-2')->update(['seo_type' => 'toner']);

        $urls = $this->generate();

        $this->assertArrayHasKey('https://suglow.com/product-type/serum', $urls);
        $this->assertArrayHasKey('https://suglow.com/concern/acne', $urls);
        $this->assertArrayNotHasKey('https://suglow.com/product-type/toner', $urls, 'two products is a thin page');
    }

    /** The Rangpur store page is always there; an origin page only once it is published. */
    public function test_the_stores_page_and_published_origin_pages_are_listed(): void
    {
        $this->product('korean-1')->update(['seo_origin' => 'KR']);
        $this->product('korean-2')->update(['seo_origin' => 'KR']);
        $this->product('korean-3')->update(['seo_origin' => 'KR']);
        $this->product('japanese-1')->update(['seo_origin' => 'JP']);

        $urls = $this->generate();

        $this->assertArrayHasKey('https://suglow.com/stores', $urls);
        $this->assertArrayHasKey('https://suglow.com/korean-skincare', $urls);
        $this->assertArrayNotHasKey('https://suglow.com/japanese-skincare', $urls, 'one product is a thin page');
    }

    // --- SITEMAP-2026-11-19: an index of section files -------------------

    public function test_sitemap_xml_is_an_index_of_section_files(): void
    {
        $brand = ProductBrand::create(['name' => 'CeraVe', 'slug' => 'cerave', 'status' => Status::ACTIVE]);
        $this->product('cleanser', ['product_brand_id' => $brand->id]);
        $this->blogPost('evening-routine');

        $directory = $this->generateSitemapInto();

        $this->assertSame(
            ['sitemap-pages.xml', 'sitemap-products.xml', 'sitemap-collections.xml', 'sitemap-blog.xml'],
            $this->sitemapFiles($directory)
        );

        $index = simplexml_load_string((string) file_get_contents($directory . '/sitemap.xml'));
        foreach ($index->children(self::SITEMAP_NS)->sitemap as $sitemap) {
            $this->assertStringStartsWith('https://suglow.com/sitemap-', (string) $sitemap->loc, 'an index lists absolute URLs');
            $this->assertFileExists($directory . '/' . basename((string) $sitemap->loc));
        }
    }

    public function test_each_page_is_filed_under_its_own_section(): void
    {
        $brand = ProductBrand::create(['name' => 'CeraVe', 'slug' => 'cerave', 'status' => Status::ACTIVE]);
        $this->product('cleanser', ['product_brand_id' => $brand->id]);
        $this->blogPost('evening-routine');

        $entries = $this->sitemapEntries($this->generateSitemapInto());

        $this->assertSame('sitemap-pages.xml', $entries['https://suglow.com/']['file']);
        $this->assertSame('sitemap-pages.xml', $entries['https://suglow.com/stores']['file']);
        $this->assertSame('sitemap-products.xml', $entries['https://suglow.com/product/cleanser']['file']);
        $this->assertSame('sitemap-collections.xml', $entries['https://suglow.com/brand/cerave']['file']);
        $this->assertSame('sitemap-blog.xml', $entries['https://suglow.com/blog/evening-routine']['file']);
        $this->assertSame('sitemap-blog.xml', $entries['https://suglow.com/blog']['file']);
    }

    /** The index's own lastmod lets Google skip a section file nothing in has changed. */
    public function test_each_index_entry_is_dated_by_the_newest_page_in_its_file(): void
    {
        $this->product('older')->forceFill(['updated_at' => now()->subDays(9)])->saveQuietly();
        $this->product('newest')->forceFill(['updated_at' => now()->subDays(3)])->saveQuietly();

        $directory = $this->generateSitemapInto();

        $dates = [];
        $index = simplexml_load_string((string) file_get_contents($directory . '/sitemap.xml'));
        foreach ($index->children(self::SITEMAP_NS)->sitemap as $sitemap) {
            $dates[basename((string) $sitemap->loc)] = (string) $sitemap->lastmod;
        }

        $this->assertSame(now()->subDays(3)->toAtomString(), $dates['sitemap-products.xml']);
    }

    /** A section that outgrows one file is continued in -2, -3... (Google reads at most 50,000 URLs a file). */
    public function test_a_large_section_is_split_across_files(): void
    {
        config(['sitemap.max_urls' => 2]);
        foreach (range(1, 5) as $n) {
            $this->product('product-' . $n);
        }

        $directory = $this->generateSitemapInto();
        $files = $this->sitemapFiles($directory);

        $this->assertContains('sitemap-products.xml', $files);
        $this->assertContains('sitemap-products-2.xml', $files);
        $this->assertContains('sitemap-products-3.xml', $files);

        $entries = $this->sitemapEntries($directory);
        foreach (range(1, 5) as $n) {
            $this->assertArrayHasKey('https://suglow.com/product/product-' . $n, $entries);
        }
        foreach (array_count_values(array_column($entries, 'file')) as $file => $count) {
            $this->assertLessThanOrEqual(2, $count, $file . ' holds more URLs than allowed');
        }
    }

    /** A file no longer listed is deleted; nothing else in the web root is touched. */
    public function test_a_section_file_no_longer_needed_is_removed(): void
    {
        config(['sitemap.max_urls' => 2]);
        foreach (range(1, 5) as $n) {
            $this->product('product-' . $n);
        }
        $directory = $this->generateSitemapInto();
        File::put($directory . '/robots.txt', 'User-agent: *');
        $this->assertFileExists($directory . '/sitemap-products-3.xml');

        config(['sitemap.max_urls' => 45000]);
        $this->generateSitemapInto([], $directory);

        $this->assertFileDoesNotExist($directory . '/sitemap-products-2.xml');
        $this->assertFileDoesNotExist($directory . '/sitemap-products-3.xml');
        $this->assertFileExists($directory . '/sitemap-products.xml');
        $this->assertFileExists($directory . '/robots.txt');
    }

    public function test_addresses_are_absolute_and_percent_encoded(): void
    {
        $this->product('ক্রিম-১০০');

        $text = $this->sitemapText($this->generateSitemapInto());

        $this->assertStringContainsString('<loc>https://suglow.com/product/' . rawurlencode('ক্রিম-১০০') . '</loc>', $text);
        $this->assertSame(0, preg_match('/<loc>(?!https:\/\/suglow\.com\/)/', $text), 'every address is absolute on the canonical host');
        $this->assertSame(0, preg_match('/[^\x00-\x7F]/', $text), 'nothing outside ASCII: a sitemap URL must be escaped');
    }

    /** A run that finds another one writing leaves the files alone instead of interleaving with it. */
    public function test_a_run_while_another_is_writing_changes_nothing(): void
    {
        $this->product('cleanser');
        $lock = Cache::lock('sitemap:generate', 600);
        $this->assertTrue($lock->get());

        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'suglow-sitemap-locked-' . uniqid();
        File::ensureDirectoryExists($directory);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($directory));

        $this->artisan('sitemap:generate', ['--path' => $directory])->assertExitCode(0);
        $lock->release();

        $this->assertFileDoesNotExist($directory . '/sitemap.xml');
    }

    // --- blog ------------------------------------------------------------

    /** An admin's "noindex" on a post is what the page says; the sitemap must not contradict it. */
    public function test_a_post_marked_noindex_is_not_listed(): void
    {
        $this->blogPost('listed');
        $this->blogPost('hidden', ['robots' => 'noindex, follow']);

        $urls = $this->generate();

        $this->assertArrayHasKey('https://suglow.com/blog/listed', $urls);
        $this->assertArrayNotHasKey('https://suglow.com/blog/hidden', $urls);
    }

    public function test_a_blog_category_without_published_posts_is_not_listed(): void
    {
        $routine = BlogCategory::create(['name' => 'Routine', 'slug' => 'routine', 'status' => Status::ACTIVE]);
        BlogCategory::create(['name' => 'Empty', 'slug' => 'empty', 'status' => Status::ACTIVE]);
        $drafts = BlogCategory::create(['name' => 'Drafts', 'slug' => 'drafts', 'status' => Status::ACTIVE]);
        $this->blogPost('evening-routine', ['blog_category_id' => $routine->id]);
        $this->blogPost('next-week', ['blog_category_id' => $drafts->id, 'published_at' => now()->addWeek()]);

        $urls = $this->generate();

        $this->assertArrayHasKey('https://suglow.com/blog/category/routine', $urls);
        $this->assertArrayNotHasKey('https://suglow.com/blog/category/empty', $urls);
        $this->assertArrayNotHasKey('https://suglow.com/blog/category/drafts', $urls, 'a scheduled post does not count yet');
    }

    /** No brand, category or collection page yet: no empty file is listed. */
    public function test_an_empty_section_gets_no_file(): void
    {
        $this->product('cleanser');

        $directory = $this->generateSitemapInto();

        $this->assertNotContains('sitemap-collections.xml', $this->sitemapFiles($directory));
        $this->assertFileDoesNotExist($directory . '/sitemap-collections.xml');
    }

    public function test_a_post_lists_its_cover_photo(): void
    {
        Storage::fake('public');
        $this->blogPost('with-cover')->addMedia(UploadedFile::fake()->image('cover photo.jpg', 1200, 630))->toMediaCollection('blog-post-cover');
        $this->blogPost('without-cover');

        $urls = $this->generate();

        $this->assertCount(1, $urls['https://suglow.com/blog/with-cover']);
        $this->assertStringStartsWith('http', $urls['https://suglow.com/blog/with-cover'][0]);
        $this->assertStringNotContainsString(' ', $urls['https://suglow.com/blog/with-cover'][0]);
        $this->assertSame([], $urls['https://suglow.com/blog/without-cover']);
    }
}
