<?php

namespace App\Services;

use App\Libraries\AppLibrary;
use App\Models\Campaign;
use App\Models\CampaignProduct;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\User;
use App\Support\ProductMetaResolver;
use App\Support\SpecialPrice;
use Carbon\Carbon;

/**
 * The Price Sheet (2026-11-16): every product in one list with one special
 * price box, for the whole shop or for one chosen campaign.
 *
 * The page saves a box the moment it is left, so save() takes rows and answers
 * row by row. A price that cannot be taken is refused for its own row only -
 * the good prices typed beside it are kept - and each answer carries what is
 * really in force afterwards, so the box can be put right on the screen.
 */
class PriceSheetService
{
    /** A slip of the finger, not a price. */
    private const HIGHEST_PRICE = 9999999;

    /**
     * @param  array         $filters   The validated query (PriceSheetRequest).
     * @param  Campaign|null $campaign  Null for the whole shop.
     */
    public function list(array $filters, ?Campaign $campaign)
    {
        $query = Product::query()
            ->with('media', 'category:id,name')
            ->withCount('variations')
            ->when(filled($filters['search'] ?? null), function ($query) use ($filters) {
                $term = '%' . addcslashes((string) $filters['search'], '%_\\') . '%';

                $query->where(function ($query) use ($term) {
                    $query->where('products.name', 'like', $term)->orWhere('products.sku', 'like', $term);
                });
            })
            ->when(filled($filters['product_category_id'] ?? null), function ($query) use ($filters) {
                $query->whereIn('products.product_category_id', self::categoryAndBelow((int) $filters['product_category_id']));
            })
            ->when(filled($filters['product_brand_id'] ?? null), function ($query) use ($filters) {
                $query->where('products.product_brand_id', (int) $filters['product_brand_id']);
            })
            ->when((int) ($filters['only_special'] ?? 0) === 1, function ($query) use ($campaign) {
                if ($campaign) {
                    $query->whereIn('products.id', CampaignProduct::where('campaign_id', $campaign->id)->select('product_id'));

                    return;
                }

                // A typed price, or a percent offer that has not ended.
                $query->where(function ($query) {
                    $query->whereNotNull('products.special_price')->orWhere(function ($query) {
                        $query->where('products.discount', '>', 0)->where('products.offer_end_date', '>=', now());
                    });
                });
            })
            // By name, so the sheet reads like the price list on paper; the
            // id settles two products with one name (a deleted one's twin).
            ->orderBy('products.name')
            ->orderBy('products.id');

        $rows = (int) ($filters['paginate'] ?? 0) === 1
            ? $query->paginate((int) ($filters['per_page'] ?? 50))
            : $query->get();

        if ($campaign) {
            $products = $rows instanceof \Illuminate\Contracts\Pagination\Paginator ? collect($rows->items()) : $rows;
            $prices   = CampaignProduct::where('campaign_id', $campaign->id)
                ->whereIn('product_id', $products->pluck('id'))
                ->pluck('special_price', 'product_id');

            // Read by PriceSheetRowResource: this row's box is the campaign's.
            $products->each(function (Product $product) use ($prices) {
                $product->setAttribute('sheet_for_campaign', true);
                $product->setAttribute('sheet_campaign_price', $prices[$product->id] ?? null);
            });
        }

        return $rows;
    }

    /** What the page offers to choose from. Campaigns only for someone who may edit them. */
    public function options(?User $user): array
    {
        $categories = ProductCategory::orderBy('name')->get(['id', 'name', 'parent_id']);
        $byId       = $categories->keyBy('id');

        $labelled = $categories->map(function (ProductCategory $category) use ($byId) {
            $names  = [$category->name];
            $seen   = [$category->id];
            $parent = $byId->get($category->parent_id);

            // "Skin Care › Face Wash". $seen stops a category that was made
            // its own ancestor from looping here for ever.
            while ($parent && !in_array($parent->id, $seen, true)) {
                array_unshift($names, $parent->name);
                $seen[] = $parent->id;
                $parent = $byId->get($parent->parent_id);
            }

            return ['id' => $category->id, 'label' => implode(' › ', $names)];
        })->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();

        $campaigns = $user?->checkPermissionTo('campaigns_edit')
            ? Campaign::orderByDesc('starts_at')->get()->map(fn (Campaign $campaign) => [
                'id'      => $campaign->id,
                'name'    => $campaign->name,
                'running' => $campaign->is_running,
                'starts'  => $campaign->starts_at ? AppLibrary::date($campaign->starts_at) : null,
                'ends'    => $campaign->ends_at ? AppLibrary::date($campaign->ends_at) : null,
            ])->all()
            : [];

        return [
            'categories' => $labelled,
            'brands'     => ProductBrand::orderBy('name')->get(['id', 'name'])->map(fn ($brand) => [
                'id' => $brand->id, 'name' => $brand->name,
            ])->all(),
            'campaigns'  => $campaigns,
        ];
    }

    /**
     * Saves the typed boxes.
     *
     * @param  array         $rows      [['product_id' => 1, 'special_price' => '499'], ...]; a blank price empties the box.
     * @param  Campaign|null $campaign  Null for the whole shop.
     * @return array{saved:int, cleared:int, failed:int, rows:array}
     */
    public function save(array $rows, ?Campaign $campaign): array
    {
        $products = Product::withCount('variations')
            ->whereIn('id', array_map(fn ($row) => (int) ($row['product_id'] ?? 0), $rows))
            ->get()
            ->keyBy('id');

        $counts  = ['saved' => 0, 'cleared' => 0, 'failed' => 0];
        $answers = [];

        foreach ($rows as $row) {
            $id      = (int) ($row['product_id'] ?? 0);
            $product = $products->get($id);
            $price   = $this->price($row['special_price'] ?? null);

            $answer = !$product
                ? ['status' => 'error', 'reason' => 'not_found', 'special_price' => '', 'offer' => null]
                : ($campaign ? $this->saveCampaignBox($campaign, $product, $price) : $this->saveShopBox($product, $price));

            if ($answer['status'] === 'error') {
                $counts['failed']++;
            } elseif (isset($counts[$answer['status']])) {
                $counts[$answer['status']]++;
            }

            $answers[] = ['product_id' => $id] + $answer + ['reason' => null];
        }

        return $counts + ['rows' => $answers];
    }

    /**
     * What the whole-shop box holds for a product: the special price in force
     * (or waiting to start) and where it came from. Empty when there is no
     * offer or it has ended.
     *
     * @return array{special_price:string, offer:?array}
     */
    public static function box(Product $product): array
    {
        if ($product->special_price !== null) {
            return [
                'special_price' => AppLibrary::flatAmountFormat($product->special_price),
                'offer'         => [
                    'typed'   => true,
                    'percent' => round((float) $product->discount, 2),
                    'running' => AppLibrary::isBetweenDate($product->offer_start_date, $product->offer_end_date),
                    'starts'  => $product->offer_start_date ? AppLibrary::date($product->offer_start_date) : null,
                    // A typed price lasts until its box is emptied.
                    'ends'    => null,
                ],
            ];
        }

        $percent = (float) $product->discount;

        if ($percent <= 0 || !$product->offer_start_date || !$product->offer_end_date
            || Carbon::parse($product->offer_end_date)->isPast()) {
            return ['special_price' => '', 'offer' => null];
        }

        return [
            'special_price' => AppLibrary::flatAmountFormat(SpecialPrice::priceAt(self::regular($product), $percent)),
            'offer'         => [
                'typed'   => false,
                'percent' => round($percent, 2),
                'running' => AppLibrary::isBetweenDate($product->offer_start_date, $product->offer_end_date),
                'starts'  => AppLibrary::date($product->offer_start_date),
                'ends'    => AppLibrary::date($product->offer_end_date),
            ],
        ];
    }

    /** The price an offer is taken off: the lowest variation when there are variations, as the product list shows it. */
    public static function regular(Product $product): float
    {
        return (int) $product->variations_count > 0
            ? (float) $product->variation_price
            : (float) $product->selling_price;
    }

    private function saveShopBox(Product $product, float|false|null $price): array
    {
        if ($price === null) {
            $hasOffer = $product->special_price !== null || (float) $product->discount > 0
                || $product->offer_start_date || $product->offer_end_date;

            if (!$hasOffer) {
                return ['status' => 'unchanged'] + self::box($product);
            }

            SpecialPrice::clear($product);
            $product->save();
            self::forgetPage($product);

            return ['status' => 'cleared'] + self::box($product);
        }

        $refusal = match (true) {
            $price === false                           => 'not_a_price',
            // One price cannot be right for every size or shade; such a
            // product takes a percent offer on its own page.
            (int) $product->variations_count > 0       => 'variations',
            $price >= (float) $product->selling_price  => 'not_lower',
            default                                    => null,
        };

        if ($refusal) {
            return ['status' => 'error', 'reason' => $refusal] + self::box($product);
        }

        if ($product->special_price !== null && (float) $product->special_price === $price) {
            return ['status' => 'unchanged'] + self::box($product);
        }

        SpecialPrice::put($product, $price);
        $product->save();
        self::forgetPage($product);

        return ['status' => 'saved'] + self::box($product);
    }

    /**
     * The product page's own price - its meta tags and structured data, what
     * Google reads - is remembered for half an hour per product. The shop's
     * API answers are emptied by every admin write (FlushPublicResponses);
     * this is the one copy of a price that would otherwise outlive it.
     */
    private static function forgetPage(Product $product): void
    {
        rescue(fn () => ProductMetaResolver::forget((string) $product->slug), null, false);
    }

    /**
     * A campaign's price for one product: the campaign_products row, exactly
     * as the campaign's own page writes it. Any price above 0 - a campaign
     * price is not measured against the regular price (CampaignProductRequest).
     */
    private function saveCampaignBox(Campaign $campaign, Product $product, float|false|null $price): array
    {
        $existing = CampaignProduct::where('campaign_id', $campaign->id)->where('product_id', $product->id)->first();
        $held     = fn (?CampaignProduct $row) => [
            'special_price' => $row ? AppLibrary::flatAmountFormat($row->special_price) : '',
            'offer'         => null,
        ];

        if ($price === null) {
            if (!$existing) {
                return ['status' => 'unchanged'] + $held(null);
            }

            $existing->delete();

            return ['status' => 'cleared'] + $held(null);
        }

        if ($price === false) {
            return ['status' => 'error', 'reason' => 'not_a_price'] + $held($existing);
        }

        if ($existing && (float) $existing->special_price === $price) {
            return ['status' => 'unchanged'] + $held($existing);
        }

        $saved = CampaignProduct::updateOrCreate(
            ['campaign_id' => $campaign->id, 'product_id' => $product->id],
            ['special_price' => $price]
        );

        return ['status' => 'saved'] + $held($saved);
    }

    /**
     * The typed box as a price: null for an empty box, false for something
     * that is not a price, otherwise the amount to the currency's decimals.
     */
    private function price(mixed $typed): float|false|null
    {
        if ($typed === null || (is_string($typed) && trim($typed) === '')) {
            return null;
        }

        if (!is_numeric($typed)) {
            return false;
        }

        $price = round((float) $typed, (int) env('CURRENCY_DECIMAL_POINT', 2));

        return $price > 0 && $price <= self::HIGHEST_PRICE ? $price : false;
    }

    /**
     * A category with everything filed under it. An unknown id lists nothing.
     * The one-click price change scopes by the same rule (PriceChangeService).
     */
    public static function categoryAndBelow(int $categoryId): array
    {
        $category = ProductCategory::find($categoryId);

        return $category ? $category->descendantsAndSelf->pluck('id')->all() : [0];
    }
}
