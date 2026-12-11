<?php

namespace App\Console\Commands;

use App\Enums\Status;
use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\BlogTag;
use App\Models\Page;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Support\BrandMetaResolver;
use App\Support\CategoryMetaResolver;
use App\Support\CollectionMetaResolver;
use App\Support\FashionPage;
use App\Support\SeoSchema;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use XMLWriter;

/**
 * public/sitemap.xml and the section files it lists.
 *
 * sitemap.xml is a sitemap INDEX (SITEMAP-2026-11-19): the page addresses are
 * in sitemap-pages.xml, sitemap-products.xml, sitemap-collections.xml and
 * sitemap-blog.xml. Search Console then reports, per section, how many of
 * the submitted pages Google has indexed - the one number that says whether
 * the products, the brand/category pages or the blog are the ones being
 * left out. A section past MAX_URLS continues in sitemap-products-2.xml and
 * so on (Google reads at most 50,000 a file). The address submitted to Search
 * Console and named in robots.txt stays https://suglow.com/sitemap.xml.
 *
 * `--if-changed` (every fifteen minutes, routes/console.php) rebuilds only
 * when a few COUNT/MAX queries say the catalogue, the blog or the pages
 * changed, or a new day began - so a new product is in the sitemap within a
 * quarter of an hour instead of the next 02:00, and an admin save does no
 * extra work at all.
 */
class GenerateSitemap extends Command
{
    protected $signature = 'sitemap:generate
                            {--path= : Output directory (defaults to PUBLIC_WEB_PATH or public_path())}
                            {--if-changed : Rebuild only when products, categories, brands, pages or blog posts changed since the last build, or a new day began}';

    protected $description = 'Generate the public XML sitemap index and its section files from active storefront records';

    /** Held while files are being written, so two runs never interleave. */
    public const LOCK = 'sitemap:generate';

    /** Google's limit is 50,000 URLs (and 50 MB) a file; this leaves room. */
    private const MAX_URLS = 45000;

    private const SITEMAP_NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';
    private const IMAGE_NS = 'http://www.google.com/schemas/sitemap-image/1.1';

    private string $directory;
    private string $baseUrl;
    private string $token;
    private int $maxUrls;

    private string $section = '';
    private int $part = 0;
    private ?XMLWriter $writer = null;
    private int $inFile = 0;
    private ?Carbon $fileLastModified = null;

    /** @var array<string, array{temporary: string, lastmod: ?Carbon}> finished files, by name */
    private array $files = [];

    /** @var array<string, true> */
    private array $seen = [];

    public function handle(): int
    {
        $directory = $this->option('path') ?: env('PUBLIC_WEB_PATH', public_path());

        if (! is_dir($directory) || ! is_writable($directory)) {
            $this->error("Sitemap directory is missing or not writable: {$directory}");

            return self::FAILURE;
        }

        $this->directory = rtrim($directory, '/' . DIRECTORY_SEPARATOR);
        $lock = Cache::lock(self::LOCK, 600);

        if (! $lock->get()) {
            $this->info('Another sitemap build is running; leaving it to finish.');

            return self::SUCCESS;
        }

        try {
            // Read BEFORE the build: a product saved while the files are
            // being written then still counts as a change at the next check.
            $fingerprint = $this->fingerprint();
            $key = 'sitemap:fingerprint:' . md5($this->directory);

            if ($this->option('if-changed') && $fingerprint !== null
                && is_file($this->directory . DIRECTORY_SEPARATOR . 'sitemap.xml')
                && Cache::get($key) === $fingerprint) {
                $this->info('Sitemap is up to date.');

                return self::SUCCESS;
            }

            $count = $this->build();

            if ($fingerprint !== null) {
                Cache::forever($key, $fingerprint);
            }
        } finally {
            $lock->release();
        }

        $this->info("Generated {$count} URLs in " . count($this->files) . " file(s), indexed at {$this->directory}" . DIRECTORY_SEPARATOR . 'sitemap.xml');

        return self::SUCCESS;
    }

    /**
     * Everything a sitemap entry is built from, in a few aggregate queries:
     * how many of each thing is live and when the newest one changed. Any
     * edit, addition, removal or switch-off moves one of these. The date is
     * in it because some pages change by the clock alone - an offer ending,
     * the nightly seo:generate deciding a product-type page now has enough
     * products - so the first check of each day rebuilds regardless.
     *
     * null when the database could not be asked: then the sitemap is built.
     */
    private function fingerprint(): ?string
    {
        try {
            return sha1(json_encode([
                'day'             => now()->toDateString(),
                'products'        => $this->stamp($this->storefrontProducts()),
                'photos'          => $this->stamp(
                    DB::table('media')->where('model_type', (new Product)->getMorphClass()),
                    'id'
                ),
                'categories'      => $this->stamp(ProductCategory::query()->where('status', Status::ACTIVE)),
                'brands'          => $this->stamp(ProductBrand::query()->where('status', Status::ACTIVE)),
                'pages'           => $this->stamp(Page::query()->where('status', Status::ACTIVE)),
                'posts'           => $this->stamp(BlogPost::query()->published()),
                'blog_categories' => $this->stamp(BlogCategory::query()->where('status', Status::ACTIVE)),
                'blog_tags'       => $this->stamp(BlogTag::query()->where('status', Status::ACTIVE)),
            ]));
        } catch (\Throwable $e) {
            Log::warning('sitemap:generate could not read what changed, building anyway: ' . $e->getMessage());

            return null;
        }
    }

    /** "how many@newest" for one query: two indexed aggregates. */
    private function stamp(Builder|\Illuminate\Database\Query\Builder $query, string $column = 'updated_at'): string
    {
        $qualified = $query instanceof Builder ? $query->getModel()->qualifyColumn($column) : $column;

        return (clone $query)->count() . '@' . (clone $query)->max($qualified);
    }

    private function build(): int
    {
        $this->baseUrl = rtrim((string) config('app.url'), '/');
        $this->token = bin2hex(random_bytes(4));
        $this->maxUrls = max(1, (int) config('sitemap.max_urls', self::MAX_URLS));
        $this->files = [];
        $this->seen = [];

        try {
            // The real high-water mark of the catalogue, not the time of this
            // run. Restamping unchanged pages every night is how a site teaches
            // Google to ignore its lastmod altogether - which would waste the
            // accurate per-product dates on the other 1,600 URLs.
            $catalogue = SeoSchema::highWaterMark($this->storefrontProducts()) ?: now();

            $this->section('pages');
            $this->pages($catalogue);
            $this->section('products');
            $this->products();
            $this->section('collections');
            $this->collections($catalogue);
            $this->section('blog');
            $this->blog($catalogue);
            $this->closeFile();

            $index = $this->writeIndex();
        } catch (\Throwable $e) {
            $this->closeFile();
            foreach ($this->files as $file) {
                File::delete($file['temporary']);
            }
            throw $e;
        }

        // The section files first and the index last, so the index never
        // names a file that is not there yet.
        foreach ($this->files as $name => $file) {
            File::move($file['temporary'], $this->path($name));
        }
        File::move($index, $this->path('sitemap.xml'));
        $this->removeStaleFiles();

        return count($this->seen);
    }

    // --- sections --------------------------------------------------------

    /** The home page, the shop-wide hubs and the CMS pages. */
    private function pages(Carbon $catalogue): void
    {
        $this->url('/', $catalogue, 'daily', '1.0');
        $this->url('/product', $catalogue, 'daily', '0.8');

        // The fashion department's front page (App\Support\FashionPage), once
        // it sells something - an empty one is noindex. The same date its
        // CollectionPage markup states.
        $fashion = FashionPage::build();
        if ($fashion !== null && $fashion['count'] > 0) {
            $this->url($fashion['url'], $fashion['updated_at'] ?? $catalogue, 'daily', '0.9');
        }

        // The Rangpur store page: always there (App\Support\StoresPage). Its
        // text lists the brands in stock, so the catalogue's date is the best
        // one it has - as it is for the hubs that list products.
        $this->url('/stores', $catalogue, 'weekly', '0.8');
        $this->url('/offers', $this->offersUpdatedAt() ?: $catalogue, 'daily', '0.7');
        $this->url('/most-popular', $catalogue, 'daily', '0.7');
        // The brand directory, which links every brand page, and the flash
        // sale: both indexable (RootController::brands/flashSale).
        $this->url('/brands', $catalogue, 'weekly', '0.8');
        $this->url('/flash-sale', $catalogue, 'daily', '0.7');

        Page::query()
            ->select(['id', 'slug', 'updated_at', 'status'])
            ->where('status', Status::ACTIVE)
            ->whereNotNull('slug')
            ->where('slug', '<>', '')
            ->orderBy('id')
            ->chunkById(200, function ($pages): void {
                foreach ($pages as $page) {
                    $this->url('/page/' . rawurlencode($page->slug), $page->updated_at, 'monthly', '0.6');
                }
            });
    }

    private function products(): void
    {
        $this->storefrontProducts()
            ->select(['id', 'slug', 'updated_at'])
            ->with('media')
            ->orderBy('id')
            ->chunkById(500, function ($products): void {
                foreach ($products as $product) {
                    $this->url(
                        '/product/' . rawurlencode($product->slug),
                        $product->updated_at,
                        'weekly',
                        '0.9',
                        $this->productImages($product)
                    );
                }
            });
    }

    /** Category, brand, product-type, concern, "best for" and origin pages. */
    private function collections(Carbon $catalogue): void
    {
        // Clean category URLs. /product?category={slug} 301s here, so only the
        // canonical path is ever advertised. Only categories with something on
        // the website: an empty one is served noindex, and "all-product" is a
        // 301 to /product - listing either contradicted the page itself.
        // Dated like the page dates itself: by its newest product.
        foreach (CategoryMetaResolver::all() as $category) {
            $this->url(
                $category['url'],
                CategoryMetaResolver::lastModified($category['slug']) ?? $category['updated_at'] ?? $catalogue,
                'weekly',
                '0.8'
            );
        }

        // Brand pages ("CeraVe price in Bangladesh"). Only brands with products
        // on the website - an empty brand page is served as noindex.
        $brandDates = BrandMetaResolver::lastModifiedBySlug();
        foreach (BrandMetaResolver::all() as $brand) {
            $this->url($brand['url'], $brandDates[$brand['slug']] ?? $brand['updated_at'] ?? $catalogue, 'weekly', '0.8');
        }

        // Product-type and concern pages: only the published ones (enough
        // products, not a category's topic). See CollectionMetaResolver.
        // PAIR is /best/{type}-for-{concern}, published on the same rule.
        foreach ([CollectionMetaResolver::ORIGIN, CollectionMetaResolver::TYPE,
            CollectionMetaResolver::CONCERN, CollectionMetaResolver::PAIR] as $kind) {
            foreach (CollectionMetaResolver::all($kind) as $page) {
                // The resolver's own high-water mark - the same date the
                // page's CollectionPage markup states as dateModified.
                $this->url($page['url'], $page['updated_at'] ?? $catalogue, 'weekly', '0.8');
            }
        }
    }

    private function blog(Carbon $catalogue): void
    {
        // The index changes as often as posts are added; articles are
        // advertised at 0.7 - below products, since they earn traffic rather
        // than revenue directly, but above CMS pages.
        $newestPost = BlogPost::query()->published()->max('updated_at');
        $this->url('/blog', $newestPost ? Carbon::parse($newestPost) : $catalogue, 'daily', '0.8');

        // Only categories with a published post behind them: an empty topic
        // page is thin, the same rule the concern pages below follow.
        BlogCategory::query()
            ->select(['id', 'slug', 'updated_at'])
            ->where('status', Status::ACTIVE)
            ->whereNotNull('slug')
            ->where('slug', '<>', '')
            ->whereHas('posts', fn ($query) => $query->published())
            ->orderBy('id')
            ->chunkById(200, function ($categories): void {
                foreach ($categories as $category) {
                    $this->url('/blog/category/' . rawurlencode($category->slug), $category->updated_at, 'weekly', '0.7');
                }
            });

        // Concern landing pages. Only those with published posts behind them -
        // BlogMetaResolver 404s an empty concern, so listing one would send
        // Google to a dead URL.
        BlogTag::query()
            ->where('status', Status::ACTIVE)
            ->whereNotNull('slug')
            ->where('slug', '<>', '')
            ->whereHas('posts', fn ($query) => $query->published())
            ->orderBy('id')
            ->chunkById(200, function ($tags): void {
                foreach ($tags as $tag) {
                    $this->url('/blog/tag/' . rawurlencode($tag->slug), $tag->updated_at, 'weekly', '0.7');
                }
            });

        // published() rather than a bare status check: a draft or a post dated
        // for next week must not be advertised, or Google crawls a 404. And
        // not a post the admin marked noindex: the page says so itself
        // (BlogMetaResolver prints the post's own robots value).
        BlogPost::query()
            ->published()
            ->select(['id', 'slug', 'updated_at', 'robots'])
            ->with('media')
            ->whereNotNull('slug')
            ->where('slug', '<>', '')
            ->orderBy('id')
            ->chunkById(500, function ($posts): void {
                foreach ($posts as $post) {
                    if (str_contains(strtolower((string) $post->robots), 'noindex')) {
                        continue;
                    }
                    $this->url('/blog/' . rawurlencode($post->slug), $post->updated_at, 'monthly', '0.7', $this->postImages($post));
                }
            });
    }

    // --- writing ---------------------------------------------------------

    private function section(string $name): void
    {
        $this->closeFile();
        $this->section = $name;
        $this->part = 0;
    }

    /** One <url>. A path is anchored to the site; an address listed already is skipped. */
    private function url(string $location, mixed $lastModified, string $changeFrequency, string $priority, array $images = []): void
    {
        if (str_starts_with($location, '/')) {
            $location = $this->baseUrl . ($location === '/' ? '/' : $location);
        }

        if (isset($this->seen[$location])) {
            return;
        }
        $this->seen[$location] = true;

        if ($this->writer === null || $this->inFile >= $this->maxUrls) {
            $this->closeFile();
            $this->openFile();
        }

        $date = $this->date($lastModified);
        $writer = $this->writer;
        $writer->startElement('url');
        $writer->writeElement('loc', $location);

        if ($date) {
            $writer->writeElement('lastmod', $date->toAtomString());
            if ($this->fileLastModified === null || $date->greaterThan($this->fileLastModified)) {
                $this->fileLastModified = $date;
            }
        }

        $writer->writeElement('changefreq', $changeFrequency);
        $writer->writeElement('priority', $priority);

        foreach ($images as $image) {
            $writer->startElement('image:image');
            $writer->writeElement('image:loc', $image);
            $writer->endElement();
        }

        $writer->endElement();
        $this->inFile++;
    }

    private function openFile(): void
    {
        $this->part++;
        $name = 'sitemap-' . $this->section . ($this->part > 1 ? '-' . $this->part : '') . '.xml';
        $temporary = $this->path($name) . '.tmp-' . $this->token;

        $writer = new XMLWriter;
        if (! $writer->openURI($temporary)) {
            throw new \RuntimeException("Unable to open sitemap for writing: {$temporary}");
        }

        $writer->startDocument('1.0', 'UTF-8');
        $writer->setIndent(true);
        $writer->startElement('urlset');
        $writer->writeAttribute('xmlns', self::SITEMAP_NS);
        // Google's image extension: product photos are how cosmetics get found
        // in Google Images, and listing them here gets them crawled with the page.
        $writer->writeAttribute('xmlns:image', self::IMAGE_NS);

        $this->writer = $writer;
        $this->inFile = 0;
        $this->fileLastModified = null;
        $this->files[$name] = ['temporary' => $temporary, 'lastmod' => null];
    }

    private function closeFile(): void
    {
        if ($this->writer === null) {
            return;
        }

        $this->writer->endElement();
        $this->writer->endDocument();
        $this->writer->flush();
        $this->writer = null;

        $this->files[array_key_last($this->files)]['lastmod'] = $this->fileLastModified;
    }

    /** @return string the temporary path of the finished index */
    private function writeIndex(): string
    {
        $temporary = $this->path('sitemap.xml') . '.tmp-' . $this->token;
        $writer = new XMLWriter;

        if (! $writer->openURI($temporary)) {
            throw new \RuntimeException("Unable to open sitemap for writing: {$temporary}");
        }

        $writer->startDocument('1.0', 'UTF-8');
        $writer->setIndent(true);
        $writer->startElement('sitemapindex');
        $writer->writeAttribute('xmlns', self::SITEMAP_NS);

        foreach ($this->files as $name => $file) {
            $writer->startElement('sitemap');
            $writer->writeElement('loc', $this->baseUrl . '/' . $name);
            // The newest page in the file: Google can skip re-reading a
            // section file nothing in has changed.
            if ($file['lastmod']) {
                $writer->writeElement('lastmod', $file['lastmod']->toAtomString());
            }
            $writer->endElement();
        }

        $writer->endElement();
        $writer->endDocument();
        $writer->flush();

        return $temporary;
    }

    /**
     * Section files this build did not write (sitemap-products-3.xml after
     * the catalogue shrank) and temporary files a crashed run left behind.
     * Only names this command makes; nothing else in the web root is touched.
     */
    private function removeStaleFiles(): void
    {
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . 'sitemap*') ?: [] as $path) {
            $name = basename($path);
            $ours = preg_match('/^sitemap-[a-z]+(-\d+)?\.xml$/', $name)
                || preg_match('/^sitemap(-[a-z]+(-\d+)?)?\.xml\.tmp-[0-9a-f]+$/', $name);

            if ($ours && $name !== 'sitemap.xml' && ! isset($this->files[$name]) && is_file($path)) {
                File::delete($path);
            }
        }
    }

    private function path(string $name): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . $name;
    }

    private function date(mixed $value): ?Carbon
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }

        if (is_string($value) && $value !== '') {
            try {
                return Carbon::parse($value);
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    // --- data ------------------------------------------------------------

    /** Active, on the website, with a slug: the products every page is built from. */
    private function storefrontProducts(): Builder
    {
        return Product::query()
            ->where('status', Status::ACTIVE)
            ->storefront()
            ->whereNotNull('slug')
            ->where('slug', '<>', '');
    }

    /** When an offer on the /offers page last changed. */
    private function offersUpdatedAt(): ?Carbon
    {
        $now = now();

        return SeoSchema::highWaterMark(
            $this->storefrontProducts()
                ->where('offer_start_date', '<=', $now)
                ->where('offer_end_date', '>=', $now)
        );
    }

    /**
     * The product's own photos, as the JSON-LD lists them. The stock "no
     * image" placeholder is not a photo of anything, so it is never listed.
     * Google reads up to 1,000 per page; ten is plenty for a product. A
     * sitemap needs absolute URLs, so a disk configured with a relative
     * /storage URL is anchored to the site.
     *
     * @return list<string>
     */
    private function productImages(Product $product): array
    {
        try {
            $urls = $product->previews ?: [$product->cover];
        } catch (\Throwable $e) {
            return [];
        }

        return $this->absoluteImages($urls, 10);
    }

    /**
     * A post's cover photo, for Google Images and Discover. BlogPost::cover
     * is already percent-encoded (a cover named with a space broke link
     * previews); a post without one lists none rather than the brand card.
     *
     * @return list<string>
     */
    private function postImages(BlogPost $post): array
    {
        try {
            return $this->absoluteImages([$post->cover], 1);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** @return list<string> */
    private function absoluteImages(array $urls, int $limit): array
    {
        $urls = array_filter(
            $urls,
            fn ($url) => is_string($url) && $url !== '' && ! str_contains($url, '/images/default/')
        );

        return array_slice(array_values(array_map(
            fn (string $url) => str_starts_with($url, '/') ? $this->baseUrl . $url : $url,
            $urls
        )), 0, $limit);
    }
}
