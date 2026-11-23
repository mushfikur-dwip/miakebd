<?php

namespace App\Console\Commands;

use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Support\CategoryMetaResolver;
use App\Support\CollectionMetaResolver;
use App\Support\Fashion;
use App\Support\HubSchema;
use App\Support\ProductMetaResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Puts the jewellery and hair accessories that were filed under cosmetics
 * into Fashion > Jewellery.
 *
 * Owner, 2026-11-23: "make new category" -> Jewellery under Fashion, and
 * after seeing the list, "Yes, move all 22" jewellery items and "Move them
 * into Jewellery too" for the 18 hair clips and bands. A scan of the live
 * storefront that day (1,589 products) found them in Personal Care (33),
 * Accessories (5) and Hair Care (2); each was checked by name and is listed
 * below. Look-alikes that are not jewellery stay where they are: nail
 * clippers, key rings, ID card holders, combs, bags, a lip liner called
 * "Bobby Brown".
 *
 * Run after `php artisan fashion:setup`, which creates the Jewellery
 * category. Each listed product moves only if it still carries the word it
 * was checked by (a renamed or re-used row is left alone); products already
 * in Jewellery or a category under it are left alone. Other names that look
 * like jewellery - hidden and POS-only products the public scan could not
 * see, or products added since - are printed for the owner, never moved.
 * Safe to run twice.
 */
class MoveJewelleryProducts extends Command
{
    protected $signature = 'products:jewellery
                            {--dry-run : Print what would move and write nothing}';

    protected $description = 'Move the checked jewellery and hair accessories into Fashion > Jewellery';

    public const CATEGORY_SLUG = 'jewellery';

    /**
     * Checked on 2026-11-23: product id => a word its name must still hold.
     *
     * @var array<int,string>
     */
    public const PRODUCTS = [
        // Jewellery (22)
        2267 => 'jhumka',    // Earring Jhumka Premium (Accessories)
        2268 => 'jhumka',    // Jhumka Earring Premium (Accessories)
        2269 => 'earring',   // Earring Mid Pro (Accessories)
        2565 => 'bangle',    // Bangle (Glass) 2pcs (Accessories)
        2682 => 'churi',     // TikTok Churi (Accessories)
        2522 => 'ring',      // Small Ring (Personal Care)
        2523 => 'ring',      // Premium Ring (Personal Care)
        2550 => 'churi',     // Kacher Churi 12pcs (Personal Care)
        2556 => 'churi',     // Reshmi Churi (Personal Care)
        2557 => 'churi',     // Dulhan Churi Pcs (Personal Care)
        2558 => 'churi',     // Reshmi Churi Regular (Personal Care)
        2561 => 'jhumka',    // Top Jhumka (Personal Care)
        2562 => 'jhumka',    // Metal Jhumka (Personal Care)
        2563 => 'churi',     // Golden Churi 2pcs Regular (Personal Care)
        2564 => 'churi',     // Golden Churi 2pcs Premium (Personal Care)
        2644 => 'jhumka',    // Golden Earring Jhumka Big (Personal Care)
        2645 => 'jhumka',    // Golden Earring Jhumka Small (Personal Care)
        2646 => 'jhumka',    // Metal Earring Jhumka (Personal Care)
        2647 => 'jhumka',    // Metal Earring Jhumka Pro (Personal Care)
        2648 => 'earring',   // Premium Golden Earring (Personal Care)
        2661 => 'nose pin',  // Nose Pin (Personal Care)
        2677 => 'payel',     // Payel Silver Metal (Personal Care)
        // Hair clips and bands (18)
        2517 => 'hair band', // Hair Band (Personal Care)
        2534 => 'hair band', // Hair Bands (Personal Care)
        2535 => 'clip',      // Hair Clips Set (Personal Care)
        2536 => 'pin',       // Bobby Pin Or Hair Pin (Personal Care)
        2537 => 'clip',      // Baby Butterfly Hair Clips Set (Personal Care)
        2541 => 'hair band', // Hair Band Pcs (Personal Care)
        2542 => 'kakra',     // Kakra Or Claw Clip Premium (Personal Care)
        2543 => 'kakra',     // Kakra Or Claw Clip Normal (Personal Care)
        2544 => 'kakra',     // Kakra Or Claw Clip Regular (Personal Care)
        2545 => 'clip',      // Flower Hair Clip (Personal Care)
        2546 => 'clip',      // Tic Tac Clips S (Personal Care)
        2548 => 'clip',      // Mini Hair Clip (Personal Care)
        2549 => 'kakra',     // Kakra Black Color (Personal Care)
        2551 => 'kakra',     // Baby Kakra (Personal Care)
        2559 => 'clip',      // Mini Hair Claw Clips Jar (Personal Care)
        2676 => 'pin',       // Bobby Pin or Hair Clips Collection (Personal Care)
        2680 => 'clip',      // Clips Jora Made in China (Hair Care)
        2681 => 'clip',      // Cute Hair Clips for Girl (Hair Care)
    ];

    /** Words that make a name look like jewellery or a hair accessory (the look-at-these list only). */
    private const LOOKS_JEWELLERY = '/\b(jewel\w*|jewelry|ornaments?|gohona|churi|chudi|bangles?|bracelets?|jhumkas?|earrings?|ear ?rings?|ear ?cuffs?|studs?|rings?|angti|necklaces?|neckless|lockets?|pendants?|anklets?|payel|payal|nupur|nose ?pins?|nakful|tikli|tikka|brooch(es)?|chokers?|hair ?clips?|claw ?clips?|clips?|kakra|hair ?bands?|head ?bands?|scrunchies?|hair ?ties?|bobby ?pins?|hair ?pins?)\b|চুড়ি|ঝুমকা|কানের দুল|আংটি|নাকফুল|পায়েল|নূপুর|গহনা|কাকড়া/iu';

    /** Names that carry one of those words but are not jewellery (seen on the live shop). */
    private const NOT_JEWELLERY = '/key ?(ring|holder|chain)|keyring|nail ?clippers?|bobby brown|ring ?light|o-?ring|spring|string|brightening|whitening/iu';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $jewellery = ProductCategory::query()->where('slug', self::CATEGORY_SLUG)->first();
        if ($jewellery === null) {
            $this->error('No category with the slug "' . self::CATEGORY_SLUG . '" - run `php artisan fashion:setup` first. Nothing changed.');

            return self::FAILURE;
        }

        // Jewellery and anything under it: a product in a sub-category the
        // owner adds later (Earrings, Churi) is already where it belongs.
        $jewelleryIds = $jewellery->descendantsAndSelf()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $names        = ProductCategory::query()->pluck('name', 'id');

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
            if (in_array((int) $product->product_category_id, $jewelleryIds, true)) {
                $rows[] = [$id, mb_strimwidth((string) $product->name, 0, 60, '…'), $from, 'already in Jewellery'];
                continue;
            }
            if (mb_stripos((string) $product->name, $word) === false) {
                $rows[] = [$id, mb_strimwidth((string) $product->name, 0, 60, '…'), $from, "name no longer has \"{$word}\" - skipped"];
                continue;
            }
            $moves[] = $product;
            $rows[]  = [$id, mb_strimwidth((string) $product->name, 0, 60, '…'), $from, ($dryRun ? 'would move' : 'moved') . ' to ' . $jewellery->name];
        }

        $this->table(['Id', 'Product', 'Was in', 'Result'], $rows);

        if ($moves !== [] && !$dryRun) {
            DB::transaction(function () use ($moves, $jewellery) {
                Product::query()
                    ->whereIn('id', array_map(fn (Product $product) => $product->id, $moves))
                    ->update(['product_category_id' => $jewellery->id]);
            });
            $this->forgetCaches($moves, $jewellery);
        }

        $this->reportLookalikes($jewelleryIds, $names->all());

        $this->info(($dryRun ? 'Dry run - nothing was written. ' : '') . count($moves) . ' product(s) ' . ($dryRun ? 'would move' : 'moved') . ' to ' . $jewellery->name . '.');

        return self::SUCCESS;
    }

    /** Whether a product name reads like jewellery or a hair accessory (used for the look-at-these list only). */
    public static function looksLikeJewellery(string $name): bool
    {
        return preg_match(self::LOOKS_JEWELLERY, $name) === 1 && preg_match(self::NOT_JEWELLERY, $name) !== 1;
    }

    /**
     * Products outside Jewellery whose name looks like jewellery and that are
     * not on the checked list: printed, never moved. Fashion's other
     * departments are skipped too - a bangle filed under Women's Fashion is
     * the owner's choice.
     *
     * @param  array<int,int>  $jewelleryIds
     * @param  array<int,string>  $names
     */
    private function reportLookalikes(array $jewelleryIds, array $names): void
    {
        $skip  = array_values(array_unique(array_merge($jewelleryIds, Fashion::tree()['ids'])));
        $found = [];
        Product::query()
            ->where(fn ($query) => $query->whereNull('product_category_id')->orWhereNotIn('product_category_id', $skip))
            ->whereNotIn('id', array_keys(self::PRODUCTS))
            ->select(['id', 'name', 'product_category_id'])
            ->orderBy('id')
            ->chunk(500, function ($products) use (&$found, $names) {
                foreach ($products as $product) {
                    if (self::looksLikeJewellery((string) $product->name)) {
                        $found[] = [$product->id, mb_strimwidth((string) $product->name, 0, 70, '…'), $names[$product->product_category_id] ?? 'no category'];
                    }
                }
            });

        if ($found === []) {
            $this->line('No other product outside Fashion looks like jewellery or a hair accessory.');

            return;
        }

        $this->warn(count($found) . ' other product(s) look like jewellery or hair accessories but were NOT moved (not on the checked list). Check them in the admin:');
        $this->table(['Id', 'Product', 'Is in'], $found);
    }

    /**
     * The moved products' pages name their category (breadcrumb, structured
     * data, the "Category" fact, the fashion wording), and the category
     * pages, the /fashion page, collection pages, hubs, listing API and
     * search index cache what they list.
     *
     * @param  array<int,Product>  $moved
     */
    private function forgetCaches(array $moved, ProductCategory $jewellery): void
    {
        foreach ($moved as $product) {
            if (filled($product->slug)) {
                rescue(fn () => ProductMetaResolver::forget((string) $product->slug), null, false);
            }
        }

        rescue(function () use ($moved, $jewellery) {
            $categoryIds = array_unique(array_merge(
                [$jewellery->id],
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

        // The /fashion page lists the department's products and counts.
        rescue(fn () => Fashion::forget(), null, false);

        CachePublicResponse::flush();
    }
}
