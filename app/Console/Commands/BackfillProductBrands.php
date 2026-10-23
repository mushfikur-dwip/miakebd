<?php

namespace App\Console\Commands;

use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Support\BrandMatcher;
use App\Support\BrandMetaResolver;
use App\Support\ProductMetaResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Populate product_brands and attach each product to its real brand.
 *
 * Google's Merchant listing report asks for a "global identifier (e.g. gtin,
 * brand)". Products with a genuine manufacturer barcode satisfy that through
 * gtin13; the rest need a brand. And a product with no brand is a product no
 * brand page lists, so "cerave price in bangladesh" cannot find it.
 *
 * The brand is read out of the product name by App\Support\BrandMatcher, the
 * same matcher the generated SEO text uses, so the two never disagree: the
 * shop's own brand rows (matched at the start of a name), the matcher's KNOWN
 * list (matched anywhere, except brands that are ordinary words), and its
 * ALIASES ("Cera Ve", "Dot and Key", "POND'S"). A brand row is created only
 * for a KNOWN name, never from an arbitrary word. Suglow is the retailer, NOT
 * the brand, so it is deliberately never used as one.
 *
 * Only products with no brand or the placeholder brand are considered;
 * a product someone filed under a real brand is left exactly there.
 */
class BackfillProductBrands extends Command
{
    protected $signature = 'brands:backfill
                            {--dry-run : Print what would change and write nothing}';

    protected $description = 'Seed real product brands and attach them to products by name';

    private const UNMATCHED_SAMPLE = 30;

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $existing = ProductBrand::query()->where('status', Status::ACTIVE)->storefront()->get(['id', 'name']);
        $byKey    = [];
        foreach ($existing as $brand) {
            $byKey[BrandMatcher::normalise((string) $brand->name)] ??= $brand;
        }
        $candidates = BrandMatcher::candidates($existing->pluck('name')->all());

        // Products with no brand at all, and products filed under the
        // placeholder brand - which since the default-brand migration is where
        // every unbranded product lives, so looking only for NULL found nothing.
        $defaultIds = ProductBrand::query()->where('is_default', true)->pluck('id')->all();
        $products   = Product::query()
            ->where('status', Status::ACTIVE)
            ->where(function ($query) use ($defaultIds) {
                $query->whereNull('product_brand_id');
                if ($defaultIds !== []) {
                    $query->orWhereIn('product_brand_id', $defaultIds);
                }
            })
            ->orderBy('id')
            ->get(['id', 'name', 'slug', 'product_brand_id']);

        $matches   = [];
        $unmatched = [];
        foreach ($products as $product) {
            $brand = BrandMatcher::match((string) $product->name, $candidates);
            if ($brand === null) {
                $unmatched[] = (string) $product->name;
                continue;
            }
            $matches[] = ['id' => $product->id, 'slug' => (string) $product->slug, 'name' => (string) $product->name, 'brand' => $brand];
        }

        $this->info('Products without a real brand : ' . $products->count());
        $this->info('Matched to a brand            : ' . count($matches));
        $this->info('No brand found in the name    : ' . count($unmatched));

        if ($matches !== []) {
            $perBrand = collect($matches)->groupBy('brand')->map(fn ($group, $brand) => [
                $brand,
                isset($byKey[BrandMatcher::normalise($brand)]) ? 'existing' : 'NEW',
                $group->count(),
                mb_strimwidth((string) $group->first()['name'], 0, 60, '…'),
            ])->sortByDesc(2)->values()->all();
            $this->table(['Brand', 'Brand is', 'Products', 'Example product'], $perBrand);
        }

        if ($unmatched !== []) {
            $this->line('No brand found in the name (first ' . self::UNMATCHED_SAMPLE . '); add the brand to BrandMatcher::KNOWN or its ALIASES to attach them:');
            foreach (array_slice($unmatched, 0, self::UNMATCHED_SAMPLE) as $name) {
                $this->line('  - ' . $name);
            }
        }

        if ($matches === []) {
            $this->warn('Nothing matched - no changes.');

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->warn('Dry run - nothing was written. Re-run without --dry-run to apply.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($matches, $byKey) {
            $ids = [];
            foreach (collect($matches)->pluck('brand')->unique() as $brand) {
                $ids[$brand] = $byKey[BrandMatcher::normalise($brand)]->id ?? ProductBrand::firstOrCreate(
                    ['slug' => Str::slug($brand)],
                    ['name' => $brand, 'status' => Status::ACTIVE]
                )->id;
            }
            foreach ($matches as $match) {
                DB::table('products')->where('id', $match['id'])->update(['product_brand_id' => $ids[$match['brand']]]);
            }
        });

        foreach ($matches as $match) {
            if ($match['slug'] !== '') {
                ProductMetaResolver::forget($match['slug']);
            }
        }
        BrandMetaResolver::forget(null);
        CachePublicResponse::flush();

        $this->info('Updated ' . count($matches) . ' products.');

        return self::SUCCESS;
    }
}
