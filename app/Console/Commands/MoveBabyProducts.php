<?php

namespace App\Console\Commands;

use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Support\CategoryMetaResolver;
use App\Support\CollectionMetaResolver;
use App\Support\HubSchema;
use App\Support\ProductMetaResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Puts the baby products that were filed elsewhere into Baby care.
 *
 * Owner, 2026-11-19: "keep all baby product in baby care category". A scan of
 * the live storefront that day (1,565 products) found 71 in Baby care and 11
 * more baby or kids' products in Skin Care and Mask - Aveeno Baby, Johnson's
 * Baby, Sebamed Children's, Hi Papa Kids and Pureen's baby powder - so a
 * parent browsing Baby care never saw them. Those 11 were checked by hand and
 * are listed below. Names that only contain the word ("Baby Kakra" claw clip,
 * "Baby Key Holder", "Baby Butterfly Hair Clips", "Baby Skin Blender" sponge)
 * are not baby products and stay where they are.
 *
 * Each listed product moves only if it still carries the word it was checked
 * by (a renamed or re-used row is left alone). Products already somewhere
 * under Baby care are left alone. Other names that look like baby products -
 * hidden and POS-only products the public scan could not see, or products
 * added since - are printed for the owner to look at, never moved. Safe to
 * run twice.
 */
class MoveBabyProducts extends Command
{
    protected $signature = 'products:baby-care
                            {--dry-run : Print what would move and write nothing}';

    protected $description = 'Move the checked baby products into the Baby care category';

    public const CATEGORY_SLUG = 'baby-care';

    /**
     * Checked on 2026-11-19: product id => a word its name must still hold.
     *
     * @var array<int,string>
     */
    public const PRODUCTS = [
        3693 => 'aveeno',  // Aveeno Baby Soothing Relief Facial Cream 48g (Skin Care)
        3726 => 'aveeno',  // Aveeno Baby Dermexa Cream 100g (Skin Care)
        3727 => 'aveeno',  // Aveeno Baby Daily Moisture Lotion (Skin Care)
        3728 => 'aveeno',  // Aveeno Baby Soothing Relief Moisturizing Cream 100g (Skin Care)
        3729 => 'aveeno',  // Aveeno Baby Daily Moisture Wash and Shampoo (Skin Care)
        3616 => 'johnson', // Johnson's Milk + Rice Baby Bath 200ml (Skin Care)
        3618 => 'johnson', // Johnson's Baby Oil Lite 125ml (Skin Care)
        3725 => 'sebamed', // Sebamed Childrens Shampoo 250ml (Skin Care)
        3423 => 'papa',    // Hi Papa Kids Crystal Sunscreen Spray (Skin Care)
        3463 => 'papa',    // Hi Papa Kids Moisturizing Mask (Mask)
        2762 => 'pureen',  // Pureen Skin Protectant Powder Soothing Comfort 50g (Skin Care) - a baby powder
    ];

    /** Words that make a name look like a baby product. */
    private const LOOKS_BABY = '/\b(baby|babies|kids?|child|children|childrens|infants?|new ?born|toddlers?|diapers?|nappy|nappies|teethers?|pacifiers?|feeders?|feeding bottle)\b|বেবি|শিশু|বাচ্চা/iu';

    /** Names that carry the word but are not baby care (seen on the live shop). */
    private const NOT_BABY = '/hair ?clips?|claw ?clips?|kakra|key ?(holder|ring|chain)|skin blender|beauty tools?|baby ?lips|baby ?bright|baby ?pink/iu';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $babyCare = ProductCategory::query()->where('slug', self::CATEGORY_SLUG)->first();
        if ($babyCare === null) {
            $this->error('No category with the slug "' . self::CATEGORY_SLUG . '" - nothing changed.');

            return self::FAILURE;
        }

        // Baby care and anything under it: a product in a Baby care
        // sub-category is already where it belongs.
        $babyIds = $babyCare->descendantsAndSelf()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $names   = ProductCategory::query()->pluck('name', 'id');

        $listed = Product::query()
            ->whereIn('id', array_keys(self::PRODUCTS))
            ->get(['id', 'name', 'slug', 'product_category_id'])
            ->keyBy('id');

        $moves = [];
        $rows  = [];
        foreach (self::PRODUCTS as $id => $word) {
            $product = $listed->get($id);
            if ($product === null) {
                $rows[] = [$id, '-', '-', 'not found (deleted?) - skipped'];
                continue;
            }
            $from = $names[$product->product_category_id] ?? 'no category';
            if (in_array((int) $product->product_category_id, $babyIds, true)) {
                $rows[] = [$id, mb_strimwidth((string) $product->name, 0, 60, '…'), $from, 'already in Baby care'];
                continue;
            }
            if (mb_stripos((string) $product->name, $word) === false) {
                $rows[] = [$id, mb_strimwidth((string) $product->name, 0, 60, '…'), $from, "name no longer has \"{$word}\" - skipped"];
                continue;
            }
            $moves[] = $product;
            $rows[]  = [$id, mb_strimwidth((string) $product->name, 0, 60, '…'), $from, ($dryRun ? 'would move' : 'moved') . ' to ' . $babyCare->name];
        }

        $this->table(['Id', 'Product', 'Was in', 'Result'], $rows);

        if ($moves !== [] && !$dryRun) {
            DB::transaction(function () use ($moves, $babyCare) {
                Product::query()
                    ->whereIn('id', array_map(fn (Product $product) => $product->id, $moves))
                    ->update(['product_category_id' => $babyCare->id]);
            });
            $this->forgetCaches($moves, $babyCare);
        }

        $this->reportLookalikes($babyIds, $names->all());

        $this->info(($dryRun ? 'Dry run - nothing was written. ' : '') . count($moves) . ' product(s) ' . ($dryRun ? 'would move' : 'moved') . ' to ' . $babyCare->name . '.');

        return self::SUCCESS;
    }

    /** Whether a product name reads like a baby product (used for the look-at-these list only). */
    public static function looksLikeBaby(string $name): bool
    {
        return preg_match(self::LOOKS_BABY, $name) === 1 && preg_match(self::NOT_BABY, $name) !== 1;
    }

    /**
     * Products outside Baby care whose name looks like a baby product and that
     * are not on the checked list: printed, never moved.
     *
     * @param  array<int,int>  $babyIds
     * @param  array<int,string>  $names
     */
    private function reportLookalikes(array $babyIds, array $names): void
    {
        $found = [];
        Product::query()
            ->where(fn ($query) => $query->whereNull('product_category_id')->orWhereNotIn('product_category_id', $babyIds))
            ->whereNotIn('id', array_keys(self::PRODUCTS))
            ->select(['id', 'name', 'product_category_id'])
            ->orderBy('id')
            ->chunk(500, function ($products) use (&$found, $names) {
                foreach ($products as $product) {
                    if (self::looksLikeBaby((string) $product->name)) {
                        $found[] = [$product->id, mb_strimwidth((string) $product->name, 0, 70, '…'), $names[$product->product_category_id] ?? 'no category'];
                    }
                }
            });

        if ($found === []) {
            $this->line('No other product outside Baby care looks like a baby product.');

            return;
        }

        $this->warn(count($found) . ' other product(s) look like baby products but were NOT moved (not on the checked list). Check them in the admin:');
        $this->table(['Id', 'Product', 'Is in'], $found);
    }

    /**
     * The moved products' pages name their category (breadcrumb, structured
     * data, the "Category" fact), and the category pages, collection pages,
     * hubs, listing API and search index cache what they list.
     *
     * @param  array<int,Product>  $moved
     */
    private function forgetCaches(array $moved, ProductCategory $babyCare): void
    {
        foreach ($moved as $product) {
            if (filled($product->slug)) {
                rescue(fn () => ProductMetaResolver::forget((string) $product->slug), null, false);
            }
        }

        rescue(function () use ($moved, $babyCare) {
            $categoryIds = array_unique(array_merge(
                [$babyCare->id],
                array_filter(array_map(fn (Product $product) => $product->product_category_id, $moved))
            ));
            // A product in a sub-category is listed on its parents' pages too.
            foreach (ProductCategory::query()->whereIn('id', $categoryIds)->get() as $category) {
                foreach ($category->ancestorsAndSelf()->pluck('slug') as $slug) {
                    CategoryMetaResolver::forget((string) $slug);
                }
            }
            CollectionMetaResolver::forgetAll();
            HubSchema::forget();
        }, null, false);

        CachePublicResponse::flush();
    }
}
