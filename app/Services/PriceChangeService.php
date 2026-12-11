<?php

namespace App\Services;

use App\Enums\Ask;
use App\Libraries\AppLibrary;
use App\Models\PriceChange;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\User;
use App\Support\BrandMetaResolver;
use App\Support\CategoryMetaResolver;
use App\Support\CollectionMetaResolver;
use App\Support\HubSchema;
use App\Support\PriceMath;
use App\Support\ProductMetaResolver;
use App\Support\SpecialPrice;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The one-click price change (2026-11-16): "price of all item can increase in
 * one click and also can decrease one click".
 *
 * plan() works out, for every product in scope, its prices before and after.
 * preview() reports that plan and writes nothing; apply() writes it in one
 * transaction and keeps both sides of every product, which is what undo()
 * restores from - a 10% decrease does not undo a 10% increase.
 *
 * What a change touches: the selling price, the price the storefront sorts by
 * (variation_price) and each variation's price. What it never touches: the
 * buying price, and a campaign's prices. A special price typed in the Price
 * Sheet stays as typed (its percent is worked out again against the new
 * price) unless the owner asks for special prices to move too; one that would
 * no longer be below the regular price is dropped. An offer typed as a
 * percent keeps its percent.
 *
 * Written with the query builder, not through the Product model: one click is
 * some three thousand statements, and the model's saving hook would only
 * repeat what the plan has already worked out.
 */
class PriceChangeService
{
    /** One change at a time: a double click must not raise every price twice. */
    private const LOCK = 'price-change';

    private const REGULAR = ['selling_price', 'variation_price', 'variations'];

    private const OFFER = ['discount', 'special_price', 'offer_start_date', 'offer_end_date', 'add_to_flash_sale'];

    private const NO_OFFER = [
        'discount'          => '0.000000',
        'special_price'     => null,
        'offer_start_date'  => null,
        'offer_end_date'    => null,
        'add_to_flash_sale' => Ask::NO,
    ];

    /** What the change would do. Nothing is written. */
    public function preview(array $input): array
    {
        $plan = $this->plan($input);

        return [
            'changed'    => count($plan['changes']),
            'unchanged'  => $plan['unchanged'],
            'skipped'    => $plan['skipped'],
            'below_cost' => $plan['below_cost'],
            'specials'   => $plan['specials'],
            'samples'    => array_map(fn (array $row) => [
                'name'   => $row['name'],
                'before' => AppLibrary::flatAmountFormat($row['before'][$row['sized'] ? 'variation_price' : 'selling_price']),
                'after'  => AppLibrary::flatAmountFormat($row['after'][$row['sized'] ? 'variation_price' : 'selling_price']),
            ], array_slice($plan['changes'], 0, 5)),
        ];
    }

    /**
     * Makes the change.
     *
     * @throws Exception 422 when another change is being written, or nothing would change.
     */
    public function apply(array $input, ?User $by): PriceChange
    {
        $lock = Cache::lock(self::LOCK, 60);

        if (!$lock->get()) {
            throw new Exception('Another price change is being saved. Wait a moment and try again.', 422);
        }

        try {
            $plan = $this->plan($input);

            if ($plan['changes'] === []) {
                throw new Exception('No price would change.', 422);
            }

            $change = DB::transaction(function () use ($plan, $input, $by) {
                $now    = now();
                $change = PriceChange::create([
                    'user_id'      => $by?->id,
                    'direction'    => $input['direction'],
                    'mode'         => $input['mode'],
                    'amount'       => $input['amount'],
                    'round_to'     => (int) $input['round_to'],
                    'scope'        => $input['scope'],
                    'scope_id'     => $input['scope'] === 'all' ? null : (int) $input['scope_id'],
                    'scope_name'   => $this->scopeName($input),
                    'move_special' => self::truthy($input['move_special'] ?? false),
                    'changed'      => count($plan['changes']),
                    'unchanged'    => $plan['unchanged'],
                    'skipped'      => $plan['skipped'],
                ]);

                $items = [];

                foreach ($plan['changes'] as $row) {
                    $this->write($row['id'], $row['after'], $row['before'], $now);

                    $items[] = [
                        'price_change_id' => $change->id,
                        'product_id'      => $row['id'],
                        'before'          => json_encode($row['before']),
                        'after'           => json_encode($row['after']),
                    ];
                }

                foreach (array_chunk($items, 500) as $chunk) {
                    DB::table('price_change_items')->insert($chunk);
                }

                return $change;
            });
        } finally {
            $lock->release();
        }

        $this->forgetRememberedPrices(array_column($plan['changes'], 'slug'));

        return $this->flagged($change);
    }

    /** The newest changes first, each saying whether it is the one that can be undone. */
    public function history(int $limit = 20): Collection
    {
        $undoable = $this->undoableId();

        return PriceChange::with('user:id,name', 'undoneBy:id,name')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->each(fn (PriceChange $change) => $change->setAttribute('can_undo', $change->id === $undoable));
    }

    /**
     * Puts back the prices a change replaced.
     *
     * Only the newest change that still stands: an older one is undone after
     * it, in order, so each undo starts from the prices it left. A product
     * whose price was edited by hand since is left alone and counted - its
     * new price was somebody's decision. A special price typed since stays,
     * unless it is no longer below the restored price.
     *
     * @throws Exception 422 when it was already undone or a newer change stands.
     */
    public function undo(PriceChange $change, ?User $by): PriceChange
    {
        $lock = Cache::lock(self::LOCK, 60);

        if (!$lock->get()) {
            throw new Exception('Another price change is being saved. Wait a moment and try again.', 422);
        }

        $slugs = [];

        try {
            // Read again now that nobody else can be changing prices: a second
            // click on Undo may have read this change before the first one
            // finished, and would otherwise write "0 put back" over it.
            $change = $change->fresh() ?? $change;

            if ($change->undone_at !== null) {
                throw new Exception('This price change was already undone.', 422);
            }

            if ($change->id !== $this->undoableId()) {
                throw new Exception('Undo the newer price change first.', 422);
            }

            DB::transaction(function () use ($change, $by, &$slugs) {
                $now       = now();
                $restored  = 0;
                $leftAlone = 0;

                $change->items()->chunkById(500, function ($items) use (&$restored, &$leftAlone, &$slugs, $now) {
                    $ids        = $items->pluck('product_id');
                    $products   = DB::table('products')->whereIn('id', $ids)->get()->keyBy('id');
                    $variations = DB::table('product_variations')->whereIn('product_id', $ids)->get(['id', 'product_id', 'price'])->groupBy('product_id');

                    foreach ($items as $item) {
                        $product = $products->get($item->product_id);
                        $current = $product ? $this->snapshot($product, $variations->get($product->id, collect())) : null;

                        if (!$current || !self::same($current, $item->after, self::REGULAR)) {
                            $leftAlone++;

                            continue;
                        }

                        $this->write($product->id, $this->restoredOver($current, $item->before, $item->after), $current, $now);
                        $slugs[] = $product->slug;
                        $restored++;
                    }
                });

                $change->update([
                    'undone_at'  => $now,
                    'undone_by'  => $by?->id,
                    'restored'   => $restored,
                    'left_alone' => $leftAlone,
                ]);
            });
        } finally {
            $lock->release();
        }

        $this->forgetRememberedPrices($slugs);

        return $this->flagged($change->fresh());
    }

    /**
     * Every product in scope with its prices before and after.
     *
     * @return array{changes: array, unchanged: int, skipped: int, below_cost: int, specials: array}
     */
    private function plan(array $input): array
    {
        $moveSpecial = self::truthy($input['move_special'] ?? false);
        $moved       = fn (float $price): ?float => PriceMath::apply(
            $price, $input['direction'], $input['mode'], (float) $input['amount'], (int) $input['round_to']
        );

        // Every product that is not deleted: switched off and POS-only ones
        // too. The till and the website charge the same price.
        $products = DB::table('products')
            ->whereNull('deleted_at')
            ->when($input['scope'] === 'category', function ($query) use ($input) {
                $query->whereIn('product_category_id', PriceSheetService::categoryAndBelow((int) $input['scope_id']));
            })
            ->when($input['scope'] === 'brand', function ($query) use ($input) {
                $query->where('product_brand_id', (int) $input['scope_id']);
            })
            ->orderBy('name')
            ->orderBy('id')
            ->get([
                'id', 'name', 'slug', 'buying_price', 'selling_price', 'variation_price', 'discount', 'special_price',
                'offer_start_date', 'offer_end_date', 'add_to_flash_sale',
            ]);

        $variations = DB::table('product_variations')
            ->whereIn('product_id', $products->pluck('id'))
            ->get(['id', 'product_id', 'price'])
            ->groupBy('product_id');

        $plan = [
            'changes'    => [],
            'unchanged'  => 0,
            'skipped'    => 0,
            'below_cost' => 0,
            'specials'   => ['kept' => 0, 'moved' => 0, 'dropped' => 0],
        ];

        foreach ($products as $product) {
            $sizes  = $variations->get($product->id, collect());
            $before = $this->snapshot($product, $sizes);
            $price  = $moved((float) $product->selling_price);

            // No price yet, or the change would leave nothing to charge.
            if ($price === null) {
                $plan['skipped']++;

                continue;
            }

            $after                    = $before;
            $after['selling_price']   = self::money($price);
            $after['variation_price'] = $after['selling_price'];

            if ($sizes->isNotEmpty()) {
                foreach ($sizes as $size) {
                    $after['variations'][$size->id] = self::money($moved((float) $size->price) ?? (float) $size->price);
                }

                // A product with variations is sorted by its lowest one.
                $after['variation_price'] = self::money(min(array_map('floatval', $after['variations'])));
            }

            $special = null;

            if ($before['special_price'] !== null) {
                $typed = (float) $before['special_price'];
                $next  = $moveSpecial ? ($moved($typed) ?? $typed) : $typed;

                if ($next >= $price) {
                    // Never charged in place of a lower regular price.
                    $after   = self::NO_OFFER + $after;
                    $special = 'dropped';
                } else {
                    $after['special_price'] = self::money($next);
                    $after['discount']      = self::money(SpecialPrice::percent($price, $next));
                    $special                = $next !== $typed ? 'moved' : 'kept';
                }
            }

            if (self::same($after, $before, array_merge(self::REGULAR, self::OFFER))) {
                $plan['unchanged']++;

                continue;
            }

            if ($special) {
                $plan['specials'][$special]++;
            }

            if ((float) $product->buying_price > 0 && $price < (float) $product->buying_price) {
                $plan['below_cost']++;
            }

            $plan['changes'][] = [
                'id'     => (int) $product->id,
                'name'   => $product->name,
                'slug'   => $product->slug,
                'before' => $before,
                'after'  => $after,
                'sized'  => $sizes->isNotEmpty(),
            ];
        }

        return $plan;
    }

    /**
     * The prices undo writes over what the product holds now: the regular
     * prices as they were before the change, and the offer as it was before
     * too - unless the offer was touched since, in which case it stays and
     * only a typed special price is measured against the restored price.
     */
    private function restoredOver(array $current, array $before, array $after): array
    {
        $to = $current;

        foreach (self::REGULAR as $key) {
            $to[$key] = $before[$key] ?? ($key === 'variations' ? [] : null);
        }

        if (self::same($current, $after, self::OFFER)) {
            foreach (self::OFFER as $key) {
                $to[$key] = $before[$key] ?? null;
            }

            return $to;
        }

        if ($current['special_price'] !== null) {
            $special = (float) $current['special_price'];
            $regular = (float) $to['selling_price'];

            if ($special >= $regular) {
                return self::NO_OFFER + $to;
            }

            $to['discount'] = self::money(SpecialPrice::percent($regular, $special));
        }

        return $to;
    }

    private function write(int $productId, array $to, array $from, $now): void
    {
        DB::table('products')->where('id', $productId)->update([
            'selling_price'     => $to['selling_price'],
            'variation_price'   => $to['variation_price'],
            'discount'          => $to['discount'],
            'special_price'     => $to['special_price'],
            'offer_start_date'  => $to['offer_start_date'],
            'offer_end_date'    => $to['offer_end_date'],
            'add_to_flash_sale' => $to['add_to_flash_sale'],
            'updated_at'        => $now,
        ]);

        foreach ($to['variations'] as $id => $price) {
            if (($from['variations'][$id] ?? null) !== $price) {
                DB::table('product_variations')->where('id', $id)->update(['price' => $price, 'updated_at' => $now]);
            }
        }
    }

    /**
     * A product's price fields in one comparable shape: money as six-place
     * strings whatever the database driver handed back, so "is this still
     * what the change wrote?" is a plain comparison.
     */
    private function snapshot(object $product, iterable $variations): array
    {
        $sizes = [];

        foreach ($variations as $variation) {
            $sizes[(int) $variation->id] = self::money($variation->price);
        }

        return [
            'selling_price'     => self::money($product->selling_price),
            'variation_price'   => self::money($product->variation_price),
            'discount'          => self::money($product->discount),
            'special_price'     => $product->special_price === null ? null : self::money($product->special_price),
            'offer_start_date'  => $product->offer_start_date,
            'offer_end_date'    => $product->offer_end_date,
            'add_to_flash_sale' => (int) $product->add_to_flash_sale,
            'variations'        => $sizes,
        ];
    }

    private static function same(array $a, array $b, array $keys): bool
    {
        foreach ($keys as $key) {
            $left  = $a[$key] ?? null;
            $right = $b[$key] ?? null;

            if (is_array($left) || is_array($right)) {
                $left  = (array) $left;
                $right = (array) $right;
                ksort($left);
                ksort($right);
            }

            if ($left !== $right) {
                return false;
            }
        }

        return true;
    }

    private static function money(mixed $value): string
    {
        return number_format((float) $value, 6, '.', '');
    }

    private static function truthy(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * The copies of the old prices that would otherwise outlive the change.
     *
     * The shop's API answers are emptied by the admin write itself
     * (FlushPublicResponses). What is left are the pages' own prices - their
     * meta tags and structured data, what Google reads - each remembered for
     * half an hour: every changed product's page (ProductMetaResolver), and
     * the category, brand, collection and hub pages, whose "from - to" price
     * line and listed offers are built from the same prices. One click moves
     * every price in the shop, so all of them are dropped, as seo:generate
     * does after it rewrites products. After the transaction, never inside
     * it, and never able to fail the change.
     */
    private function forgetRememberedPrices(array $slugs): void
    {
        foreach ($slugs as $slug) {
            rescue(fn () => ProductMetaResolver::forget((string) $slug), null, false);
        }

        rescue(function () {
            foreach (ProductCategory::pluck('slug') as $slug) {
                CategoryMetaResolver::forget((string) $slug);
            }
            foreach (ProductBrand::pluck('slug') as $slug) {
                BrandMetaResolver::forget((string) $slug);
            }
            BrandMetaResolver::forget(null);
            CollectionMetaResolver::forgetAll();
            HubSchema::forget();
        }, null, false);
    }

    /** The newest change that still stands: the only one undo accepts. */
    private function undoableId(): ?int
    {
        $id = PriceChange::whereNull('undone_at')->max('id');

        return $id === null ? null : (int) $id;
    }

    private function flagged(PriceChange $change): PriceChange
    {
        $change->loadMissing('user:id,name', 'undoneBy:id,name');
        $change->setAttribute('can_undo', $change->undone_at === null && $change->id === $this->undoableId());

        return $change;
    }

    private function scopeName(array $input): ?string
    {
        return match ($input['scope']) {
            'category' => ProductCategory::find((int) $input['scope_id'])?->name,
            'brand'    => ProductBrand::find((int) $input['scope_id'])?->name,
            default    => null,
        };
    }
}
