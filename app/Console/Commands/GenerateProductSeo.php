<?php

namespace App\Console\Commands;

use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductSeo;
use App\Support\BrandMetaResolver;
use App\Support\BrandOrigins;
use App\Support\CategoryMetaResolver;
use App\Support\CollectionMetaResolver;
use App\Support\ProductMetaResolver;
use App\Support\ProductNameFacts;
use App\Support\ProductSeoText;
use App\Support\ProductTypes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Writes SEO text for every storefront product nobody wrote any for, and the
 * three derived columns (type, concerns, origin) for every storefront product.
 *
 * WHY THIS EXISTS: roughly 800 of the shop's product pages were added after
 * the 2025 SEO import and had nothing but a name and a price. Nothing on
 * them could be ranked or quoted. This fills the gap from the name and the
 * live facts (see App\Support\ProductSeoText) and keeps it filled: it runs
 * daily, refreshes generated rows when their facts change, and never touches
 * a row a person wrote (product_seos.generated_at is null for those; the
 * admin SEO editor and seo:import clear it on every save).
 *
 * The derived columns are written with a plain update so products.updated_at
 * stays put: the sitemap's lastmod and IndexNow read that column, and a
 * daily bump would resubmit the whole catalogue every day.
 */
class GenerateProductSeo extends Command
{
    protected $signature = 'seo:generate
                            {--dry-run : Report what would be written and write nothing}
                            {--limit= : Stop after this many products}
                            {--force : Rewrite generated rows even when the text is unchanged}';

    protected $description = 'Write generated SEO text, type and concerns for products nobody wrote SEO for';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $force  = (bool) $this->option('force');
        $limit  = (int) $this->option('limit') > 0 ? (int) $this->option('limit') : null;

        $brandNames = ProductBrand::query()->where('status', Status::ACTIVE)->storefront()->pluck('name')->all();

        $counts  = ['eligible' => 0, 'created' => 0, 'refreshed' => 0, 'unchanged' => 0, 'kept' => 0, 'typed' => 0, 'concerns' => 0, 'origin' => 0];
        $samples = [];
        $slugs   = [];
        $categorySlugs = [];

        Product::query()
            ->with(['seo', 'brand', 'category', 'variations'])
            ->where('status', Status::ACTIVE)
            ->storefront()
            ->whereNotNull('slug')
            ->where('slug', '<>', '')
            ->orderBy('id')
            ->chunkById(200, function ($products) use ($dryRun, $force, $limit, $brandNames, &$counts, &$samples, &$slugs, &$categorySlugs) {
                foreach ($products as $product) {
                    if ($limit !== null && $counts['eligible'] >= $limit) {
                        return false;
                    }
                    $counts['eligible']++;

                    // The brand's home country fills in the origin when the
                    // name states none, so the text and the column agree.
                    $facts    = BrandOrigins::enrich(ProductNameFacts::parse((string) $product->name, $brandNames), $product->brand?->name);
                    // A fashion item (App\Support\Fashion) has no cosmetic
                    // type or skin concern: left to the name, a "hair clip"
                    // would be filed under hair care and listed on its pages.
                    $fashion  = \App\Support\Fashion::has($product->product_category_id);
                    $type     = $fashion ? null : $facts['type'];
                    $concerns = $fashion ? null : ProductTypes::encodeConcerns(ProductTypes::matchConcernsIn(self::concernHaystack($product, $type)));
                    $origin   = BrandOrigins::codeOf($facts);
                    $touched  = false;

                    if ($type !== null) {
                        $counts['typed']++;
                    }
                    if ($concerns !== null) {
                        $counts['concerns']++;
                    }
                    if ($origin !== null) {
                        $counts['origin']++;
                    }

                    if ($product->seo_type !== $type || $product->seo_concerns !== $concerns || $product->seo_origin !== $origin) {
                        if (!$dryRun) {
                            DB::table('products')->where('id', $product->id)->update(['seo_type' => $type, 'seo_concerns' => $concerns, 'seo_origin' => $origin]);
                        }
                        $touched = true;
                    }

                    $seo = $product->seo;

                    if ($seo !== null && $seo->generated_at === null) {
                        $counts['kept']++;
                    } else {
                        $text       = ProductSeoText::compose($product, $facts);
                        $attributes = [
                            'title'        => $text['title'],
                            'description'  => $text['description'],
                            'meta_keyword' => json_encode($text['keywords'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        ];

                        if ($seo === null) {
                            $counts['created']++;
                            if (count($samples) < 3) {
                                $samples[] = $text;
                            }
                            if (!$dryRun) {
                                ProductSeo::create(['product_id' => $product->id] + $attributes + ['generated_at' => now()]);
                            }
                            $touched = true;
                        } elseif ($force || $seo->only(array_keys($attributes)) != $attributes) {
                            $counts['refreshed']++;
                            if (!$dryRun) {
                                $seo->update($attributes + ['generated_at' => now()]);
                            }
                            $touched = true;
                        } else {
                            $counts['unchanged']++;
                        }
                    }

                    if ($touched) {
                        $slugs[] = (string) $product->slug;
                        if ($product->category?->slug) {
                            $categorySlugs[(string) $product->category->slug] = true;
                        }
                    }
                }
            });

        $this->table(
            ['Eligible', 'Created', 'Refreshed', 'Unchanged', 'Kept (written)', 'Typed', 'With concerns', 'With origin'],
            [[$counts['eligible'], $counts['created'], $counts['refreshed'], $counts['unchanged'], $counts['kept'], $counts['typed'], $counts['concerns'], $counts['origin']]]
        );
        $this->info(sprintf(
            'Eligible %d: created %d, refreshed %d, unchanged %d, kept %d written by hand; typed %d, with concerns %d, with origin %d.',
            $counts['eligible'], $counts['created'], $counts['refreshed'], $counts['unchanged'], $counts['kept'], $counts['typed'], $counts['concerns'], $counts['origin']
        ));

        if ($dryRun) {
            $this->warn('Dry run - nothing was written. Re-run without --dry-run to apply.');
            foreach ($samples as $sample) {
                $this->line('');
                $this->line('<comment>' . $sample['title'] . '</comment>');
                $this->line($sample['description']);
            }

            return self::SUCCESS;
        }

        if ($slugs !== []) {
            foreach (array_unique($slugs) as $slug) {
                ProductMetaResolver::forget($slug);
            }
            foreach (array_keys($categorySlugs) as $slug) {
                CategoryMetaResolver::forget($slug);
            }
            BrandMetaResolver::forget(null);
            CollectionMetaResolver::forgetAll();
            CachePublicResponse::flush();
        }

        return self::SUCCESS;
    }

    /**
     * The text the concern columns are read out of (seo-ai-2): the name, the
     * product's own SEO description, its category and the kind of thing it is.
     *
     * The description counts ONLY when a person wrote it (generated_at null,
     * which is also what the admin editor and seo:import leave behind). A
     * generated description repeats the type's own definition - "a moisturizer
     * that keeps the skin hydrated" - so reading it back would file every
     * moisturizer under Hydration on the second run and churn the whole
     * catalogue, without any product ever having said so.
     */
    private static function concernHaystack(Product $product, ?string $typeSlug): string
    {
        $written = $product->seo !== null && $product->seo->generated_at === null
            ? (string) $product->seo->description
            : '';

        return implode('. ', array_filter([
            (string) $product->name,
            $written,
            (string) $product->category?->name,
            $typeSlug !== null ? (ProductTypes::type($typeSlug)['name'] ?? '') : '',
        ], 'strlen'));
    }
}
