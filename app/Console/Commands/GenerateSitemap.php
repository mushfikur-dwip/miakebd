<?php

namespace App\Console\Commands;

use App\Enums\Status;
use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\BlogTag;
use App\Models\Page;
use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use XMLWriter;

class GenerateSitemap extends Command
{
    protected $signature = 'sitemap:generate {--path= : Output directory (defaults to PUBLIC_WEB_PATH or public_path())}';

    protected $description = 'Generate the public XML sitemap from active storefront records';

    public function handle(): int
    {
        $directory = $this->option('path') ?: env('PUBLIC_WEB_PATH', public_path());

        if (! is_dir($directory) || ! is_writable($directory)) {
            $this->error("Sitemap directory is missing or not writable: {$directory}");

            return self::FAILURE;
        }

        $baseUrl = rtrim((string) config('app.url'), '/');
        $path = rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'sitemap.xml';
        $temporaryPath = $path.'.tmp';
        $writer = new XMLWriter;

        if (! $writer->openURI($temporaryPath)) {
            $this->error("Unable to open sitemap for writing: {$temporaryPath}");

            return self::FAILURE;
        }

        $writer->startDocument('1.0', 'UTF-8');
        $writer->setIndent(true);
        $writer->startElement('urlset');
        $writer->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        // Google's image extension: product photos are how cosmetics get found
        // in Google Images, and listing them here gets them crawled with the page.
        $writer->writeAttribute('xmlns:image', 'http://www.google.com/schemas/sitemap-image/1.1');

        $count = 0;
        // The real high-water mark of the catalogue, not the time of this
        // run. Restamping 42 unchanged pages every night is how a site
        // teaches Google to ignore its lastmod altogether - which would waste
        // the accurate per-product dates on the other 1,689 URLs.
        $catalogue = \App\Support\SeoSchema::highWaterMark($this->storefrontProducts()) ?: now();
        $this->writeUrl($writer, "{$baseUrl}/", $catalogue, 'daily', '1.0');
        $this->writeUrl($writer, "{$baseUrl}/product", $catalogue, 'daily', '0.8');
        $count += 2;

        $this->storefrontProducts()
            ->select(['id', 'slug', 'updated_at'])
            ->with('media')
            ->orderBy('id')
            ->chunkById(500, function ($products) use ($writer, $baseUrl, &$count): void {
                foreach ($products as $product) {
                    $this->writeUrl(
                        $writer,
                        "{$baseUrl}/product/".rawurlencode($product->slug),
                        $product->updated_at,
                        'weekly',
                        '0.9',
                        $this->productImages($product, $baseUrl)
                    );
                    $count++;
                }
            });

        // Clean category URLs. /product?category={slug} 301s here, so only the
        // canonical path is ever advertised. Only categories with something on
        // the website: an empty one is served noindex, and "all-product" is a
        // 301 to /product - listing either contradicted the page itself.
        foreach (\App\Support\CategoryMetaResolver::all() as $category) {
            $this->writeUrl($writer, $category['url'], $category['updated_at'] ?? now(), 'weekly', '0.8');
            $count++;
        }

        // Brand pages ("CeraVe price in Bangladesh"). Only brands with products
        // on the website - an empty brand page is served as noindex, so
        // advertising it here would contradict the page itself.
        foreach (\App\Support\BrandMetaResolver::all() as $brand) {
            $this->writeUrl($writer, $brand['url'], $brand['updated_at'] ?? now(), 'weekly', '0.8');
            $count++;
        }

        // Product-type and concern pages: only the published ones (enough
        // products, not a category's topic). See CollectionMetaResolver.
        // PAIR is /best/{type}-for-{concern}, published on the same rule.
        foreach ([\App\Support\CollectionMetaResolver::ORIGIN, \App\Support\CollectionMetaResolver::TYPE,
            \App\Support\CollectionMetaResolver::CONCERN, \App\Support\CollectionMetaResolver::PAIR] as $kind) {
            foreach (\App\Support\CollectionMetaResolver::all($kind) as $page) {
                // The resolver's own high-water mark - the same date the
                // page's CollectionPage markup states as dateModified.
                $this->writeUrl($writer, $page['url'], $page['updated_at'] ?? $catalogue, 'weekly', '0.8');
                $count++;
            }
        }

        // The fashion department's front page (App\Support\FashionPage), once
        // it sells something - an empty one is noindex. The same date its
        // CollectionPage markup states.
        $fashion = \App\Support\FashionPage::build();
        if ($fashion !== null && $fashion['count'] > 0) {
            $this->writeUrl($writer, $fashion['url'], $fashion['updated_at'] ?? $catalogue, 'daily', '0.9');
            $count++;
        }

        // The Rangpur store page: always there (App\Support\StoresPage). Its
        // text lists the brands in stock, so the catalogue's date is the best
        // one it has - as it is for the two hubs that list products.
        $this->writeUrl($writer, "{$baseUrl}/stores", $catalogue, 'weekly', '0.8');
        $this->writeUrl($writer, "{$baseUrl}/offers", $this->offersUpdatedAt() ?: $catalogue, 'daily', '0.7');
        $this->writeUrl($writer, "{$baseUrl}/most-popular", $catalogue, 'daily', '0.7');
        // The brand directory, which links all 118 brand pages, and the flash
        // sale: both indexable (RootController::brands/flashSale) and neither
        // was ever advertised, so they depended on client-rendered links.
        $this->writeUrl($writer, "{$baseUrl}/brands", $catalogue, 'weekly', '0.8');
        $this->writeUrl($writer, "{$baseUrl}/flash-sale", $catalogue, 'daily', '0.7');
        $count += 5;

        Page::query()
            ->select(['id', 'slug', 'updated_at', 'status'])
            ->where('status', Status::ACTIVE)
            ->whereNotNull('slug')
            ->where('slug', '<>', '')
            ->orderBy('id')
            ->chunkById(200, function ($pages) use ($writer, $baseUrl, &$count): void {
                foreach ($pages as $page) {
                    $this->writeUrl(
                        $writer,
                        "{$baseUrl}/page/".rawurlencode($page->slug),
                        $page->updated_at,
                        'monthly',
                        '0.6'
                    );
                    $count++;
                }
            });

        // Blog. The index changes as often as posts are added; articles are
        // advertised at 0.7 — below products, since they earn traffic rather
        // than revenue directly, but above CMS pages.
        $this->writeUrl($writer, "{$baseUrl}/blog", BlogPost::query()->published()->max('updated_at')
            ? \Illuminate\Support\Carbon::parse(BlogPost::query()->published()->max('updated_at'))
            : $catalogue, 'daily', '0.8');
        $count++;

        BlogCategory::query()
            ->select(['id', 'slug', 'updated_at'])
            ->where('status', Status::ACTIVE)
            ->whereNotNull('slug')
            ->where('slug', '<>', '')
            ->orderBy('id')
            ->chunkById(200, function ($categories) use ($writer, $baseUrl, &$count): void {
                foreach ($categories as $category) {
                    $this->writeUrl(
                        $writer,
                        "{$baseUrl}/blog/category/".rawurlencode($category->slug),
                        $category->updated_at,
                        'weekly',
                        '0.7'
                    );
                    $count++;
                }
            });

        // Concern landing pages. Only those with published posts behind them —
        // BlogMetaResolver 404s an empty concern, so listing one would send
        // Google to a dead URL.
        BlogTag::query()
            ->where('status', Status::ACTIVE)
            ->whereNotNull('slug')
            ->where('slug', '<>', '')
            ->whereHas('posts', fn($query) => $query->published())
            ->orderBy('id')
            ->chunkById(200, function ($tags) use ($writer, $baseUrl, &$count): void {
                foreach ($tags as $tag) {
                    $this->writeUrl(
                        $writer,
                        "{$baseUrl}/blog/tag/".rawurlencode($tag->slug),
                        $tag->updated_at,
                        'weekly',
                        '0.7'
                    );
                    $count++;
                }
            });

        // published() rather than a bare status check: a draft or a post dated
        // for next week must not be advertised, or Google crawls a 404.
        BlogPost::query()
            ->published()
            ->select(['id', 'slug', 'updated_at'])
            ->whereNotNull('slug')
            ->where('slug', '<>', '')
            ->orderBy('id')
            ->chunkById(500, function ($posts) use ($writer, $baseUrl, &$count): void {
                foreach ($posts as $post) {
                    $this->writeUrl(
                        $writer,
                        "{$baseUrl}/blog/".rawurlencode($post->slug),
                        $post->updated_at,
                        'monthly',
                        '0.7'
                    );
                    $count++;
                }
            });

        $writer->endElement();
        $writer->endDocument();
        $writer->flush();

        File::move($temporaryPath, $path);
        $this->info("Generated {$count} URLs at {$path}");

        return self::SUCCESS;
    }

    /** Active, on the website, with a slug: the products every page is built from. */
    private function storefrontProducts(): \Illuminate\Database\Eloquent\Builder
    {
        return Product::query()
            ->where('status', Status::ACTIVE)
            ->storefront()
            ->whereNotNull('slug')
            ->where('slug', '<>', '');
    }

    /** When an offer on the /offers page last changed. */
    private function offersUpdatedAt(): ?\Illuminate\Support\Carbon
    {
        $now = now();

        return \App\Support\SeoSchema::highWaterMark(
            $this->storefrontProducts()
                ->where('offer_start_date', '<=', $now)
                ->where('offer_end_date', '>=', $now)
        );
    }

    private function writeUrl(
        XMLWriter $writer,
        string $location,
        mixed $lastModified,
        string $changeFrequency,
        string $priority,
        array $images = []
    ): void {
        $writer->startElement('url');
        $writer->writeElement('loc', $location);

        if ($lastModified) {
            $writer->writeElement('lastmod', $lastModified->toAtomString());
        }

        $writer->writeElement('changefreq', $changeFrequency);
        $writer->writeElement('priority', $priority);

        foreach ($images as $image) {
            $writer->startElement('image:image');
            $writer->writeElement('image:loc', $image);
            $writer->endElement();
        }

        $writer->endElement();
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
    private function productImages(Product $product, string $baseUrl): array
    {
        try {
            $urls = $product->previews ?: [$product->cover];
        } catch (\Throwable $e) {
            return [];
        }

        $urls = array_filter(
            $urls,
            fn ($url) => is_string($url) && $url !== '' && !str_contains($url, '/images/default/')
        );

        return array_slice(array_values(array_map(
            fn (string $url) => str_starts_with($url, '/') ? $baseUrl . $url : $url,
            $urls
        )), 0, 10);
    }
}
