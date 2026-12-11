<?php

namespace App\Services\Adviser;

use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Support\Adviser\AdviserQuiz;
use App\Support\CardPrice;
use App\Support\Fashion;
use App\Support\ProductTypes;
use App\Support\StorefrontStock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Which products the storefront adviser shows (2026-12-05): a skin or hair
 * routine, or a handful of one product type. No AI: the same question always
 * gets the same answer, worked out from what the catalogue already knows
 * about each product (its type and concerns, its rating, how it sells,
 * whether it has a photo) inside the budget the shopper gave.
 *
 * Two passes, so a request never loads a whole product type as full models:
 * the first reads a few columns of every candidate and ranks them, the second
 * loads only the handful that were chosen, the way a product card needs them.
 *
 * The first pass is the expensive one (every product of a type, with its
 * stock, rating and sales), and what it reads depends only on the type, not
 * on who is asking. So it is remembered for a minute and shared: a thousand
 * different questions about the same shelves cost one scan of each, and the
 * scoring for each shopper is arithmetic over that list.
 *
 * Never recommended: anything the storefront would not sell right now
 * (StorefrontStock::reported), anything in the fashion department (the quiz
 * is about skin and hair), and anything without a price.
 */
class AdviserPicker
{
    /** A routine step shows its pick and two more. */
    private const PER_STEP = 3;

    /** "Find one product" shows six. */
    private const FIND_LIMIT = 6;

    /** ... or the three cheapest, when nothing fits the budget. */
    private const FIND_OVER_BUDGET = 3;

    /** How long one scan of a product type answers everybody. */
    private const SCAN_SECONDS = 60;
    private const SCAN_KEY     = 'adviser:scan:';

    // Score weights. A concern the shopper named decides the pick; the skin
    // type steers it; rating and sales only settle what is left.
    private const FIRST_CONCERN  = 3.0;
    private const SECOND_CONCERN = 2.0;
    private const SKIN_TYPE      = 1.5;
    private const RATING         = 0.6;
    private const POPULARITY     = 0.4;

    /**
     * @param  array<int,string> $concerns registry concern slugs, the first weighs more
     * @return array{kind: string, budget: ?int, total: float, within_budget: bool, steps: array<int,array{step: string, type: string, fits: bool, products: Collection<int,Product>}>}
     */
    public function routine(string $kind, string $skin, array $concerns, ?int $budget): array
    {
        $kind   = isset(AdviserQuiz::ROUTINES[$kind]) ? $kind : 'skin';
        $steps  = [];

        foreach (AdviserQuiz::ROUTINES[$kind] as $step => $share) {
            $types = ProductTypes::stepTypes($step);

            $steps[$step] = [
                'types'  => $types,
                'share'  => $share,
                'rows'   => $this->ranked($types, $concerns, $skin),
                'chosen' => [],
                'fits'   => true,
            ];
        }

        $budget === null ? $this->chooseFreely($steps) : $this->chooseWithin($steps, $budget);

        $total = 0.0;
        foreach ($steps as $step) {
            $total += $step['chosen'][0]['charged'] ?? 0.0;
        }

        $products = $this->load(array_merge(...array_values(array_map(
            fn (array $step) => array_column($step['chosen'], 'id'),
            $steps
        ))));

        $out = [];
        foreach ($steps as $name => $step) {
            $out[] = [
                'step'     => $name,
                // The type of the pick itself: "treatment" is toner or
                // serum, and "see more" must lead to more of what is shown.
                'type'     => $step['chosen'][0]['type'] ?? ($step['types'][0] ?? $name),
                'fits'     => $step['fits'],
                'products' => $this->inOrder($products, array_column($step['chosen'], 'id')),
            ];
        }

        return [
            'kind'          => $kind,
            'budget'        => $budget,
            'total'         => round($total, 2),
            'within_budget' => $budget === null || $total <= $budget,
            'steps'         => $out,
        ];
    }

    /**
     * @param  array<int,string> $concerns
     * @return array{type: string, fits: bool, products: Collection<int,Product>}
     */
    public function find(string $type, array $concerns, ?int $budget): array
    {
        $rows = $this->ranked([$type], $concerns, 'unsure');
        $fits = true;

        if ($budget !== null && $rows !== []) {
            $within = $this->within($rows, $budget);

            if ($within !== []) {
                $rows = $within;
            } else {
                $rows = array_slice($this->cheapestFirst($rows), 0, self::FIND_OVER_BUDGET);
                $fits = false;
            }
        }

        $ids = array_column(array_slice($rows, 0, self::FIND_LIMIT), 'id');

        return [
            'type'     => $type,
            'fits'     => $fits,
            'products' => $this->inOrder($this->load($ids), $ids),
        ];
    }

    /** No budget: every step simply shows its best three. */
    private function chooseFreely(array &$steps): void
    {
        foreach ($steps as &$step) {
            $step['chosen'] = array_slice($step['rows'], 0, self::PER_STEP);
        }
    }

    /**
     * With a budget. Each step first looks inside its own share. A step that
     * finds nothing there may use what the other steps left unspent, in
     * routine order. A step that still has nothing shows its cheapest
     * products and is marked as not fitting, so the panel can say so: the
     * shopper is told the truth rather than shown half a routine.
     */
    private function chooseWithin(array &$steps, int $budget): void
    {
        $spent = 0.0;

        foreach ($steps as &$step) {
            $step['chosen'] = array_slice($this->within($step['rows'], $step['share'] * $budget), 0, self::PER_STEP);
            $spent         += $step['chosen'][0]['charged'] ?? 0.0;
        }
        unset($step);

        foreach ($steps as &$step) {
            if ($step['chosen'] !== [] || $step['rows'] === []) {
                continue;
            }

            $step['chosen'] = array_slice($this->within($step['rows'], $budget - $spent), 0, self::PER_STEP);
            $spent         += $step['chosen'][0]['charged'] ?? 0.0;
        }
        unset($step);

        foreach ($steps as &$step) {
            if ($step['chosen'] !== [] || $step['rows'] === []) {
                continue;
            }

            $step['chosen'] = array_slice($this->cheapestFirst($step['rows']), 0, self::PER_STEP);
            $step['fits']   = false;
        }
    }

    /** Rows at or under a price, keeping their rank. */
    private function within(array $rows, float $cap): array
    {
        return array_values(array_filter($rows, fn (array $row) => $row['charged'] <= $cap));
    }

    private function cheapestFirst(array $rows): array
    {
        // Two products at one price: the lower id first, so the answer does
        // not depend on the order the database happened to return them in.
        usort($rows, fn (array $a, array $b) => [$a['charged'], $a['id']] <=> [$b['charged'], $b['id']]);

        return $rows;
    }

    /**
     * Every product of these types the storefront can sell right now, best
     * first for this shopper, as light rows: id, type, the price a card
     * would charge, the score.
     *
     * @return array<int,array{id: int, type: string, charged: float, score: float, photo: bool}>
     */
    private function ranked(array $types, array $concerns, string $skin): array
    {
        $skinWeights = AdviserQuiz::SKIN_WEIGHTS[$skin] ?? [];
        $rows        = [];

        foreach ($this->candidates($types) as $candidate) {
            $rows[] = [
                'id'      => $candidate['id'],
                'type'    => $candidate['type'],
                'charged' => $candidate['charged'],
                'photo'   => $candidate['photo'],
                'score'   => $this->score($candidate, $concerns, $skinWeights),
            ];
        }

        // A product without a photo comes last whatever it scores: a
        // recommendation the shopper cannot see is not one.
        usort($rows, fn (array $a, array $b) => [$b['photo'], $b['score'], $a['charged'], $a['id']]
            <=> [$a['photo'], $a['score'], $b['charged'], $b['id']]);

        return $rows;
    }

    /**
     * The scan of these types, from the last minute if somebody already
     * asked. Kept under the public cache's version, so anything an admin
     * changes (a price, a product switched off) clears it with the rest of
     * the storefront's cached answers. A cache that cannot be reached is
     * not a reason to fail: the shelf is simply read.
     *
     * @return array<int,array{id: int, type: string, charged: float, photo: bool, concerns: array<int,string>, rating: float, reviews: int, orders: int}>
     */
    private function candidates(array $types): array
    {
        if ($types === []) {
            return [];
        }

        sort($types);
        $key = null;

        try {
            $key = self::SCAN_KEY . (int) Cache::get(CachePublicResponse::VERSION_KEY, 1) . ':' . implode(',', $types);
            $hit = Cache::get($key);

            if (is_array($hit)) {
                return $hit;
            }
        } catch (Throwable) {
            $key = null;
        }

        $rows = $this->scan($types);

        if ($key !== null) {
            try {
                Cache::put($key, $rows, self::SCAN_SECONDS);
            } catch (Throwable) {
                // Nothing to do: the next question reads the shelf again.
            }
        }

        return $rows;
    }

    /**
     * Pass 1 itself: what the storefront can sell of these types right now,
     * with everything the score needs and nothing about who is asking.
     */
    private function scan(array $types): array
    {
        $candidates = Product::storefront()
            ->where('products.status', Status::ACTIVE)
            ->whereIn('products.seo_type', $types)
            ->select(
                'products.id',
                'products.product_category_id',
                'products.selling_price',
                'products.variation_price',
                'products.discount',
                'products.offer_start_date',
                'products.offer_end_date',
                'products.seo_type',
                'products.seo_concerns',
                'products.show_stock_out',
                'products.can_purchasable'
            )
            ->withStockQuantity()
            ->withReviewRating()
            ->withCount([
                'variations',
                // What "most popular" counts (ProductService::mostPopularProducts).
                'orderCountable',
                'media as photo_count' => fn ($query) => $query->where('collection_name', 'product'),
            ])
            ->get();

        $rows = [];

        foreach ($candidates as $product) {
            $stock = StorefrontStock::reported(
                (int) $product->stock_items_sum_quantity,
                (int) $product->can_purchasable,
                (int) $product->show_stock_out
            );

            if ($stock <= 0 || Fashion::has($product->product_category_id)) {
                continue;
            }

            $charged = CardPrice::from(
                (float) $product->selling_price,
                (float) $product->variation_price,
                (int) $product->variations_count > 0,
                (float) $product->discount,
                $product->offer_start_date,
                $product->offer_end_date
            )->charged();

            if ($charged <= 0) {
                continue;
            }

            $reviews = (int) $product->rating_star_count;

            $rows[] = [
                'id'       => (int) $product->id,
                'type'     => (string) $product->seo_type,
                'charged'  => $charged,
                'photo'    => (int) $product->photo_count > 0,
                'concerns' => ProductTypes::decodeConcerns($product->seo_concerns),
                'rating'   => $reviews > 0 ? (float) $product->rating_star / $reviews : 0.0,
                'reviews'  => $reviews,
                'orders'   => (int) $product->order_countable_count,
            ];
        }

        return $rows;
    }

    /** @param array{concerns: array<int,string>, rating: float, reviews: int, orders: int} $candidate */
    private function score(array $candidate, array $concerns, array $skinWeights): float
    {
        $has   = $candidate['concerns'];
        $score = 0.0;

        if (isset($concerns[0]) && in_array($concerns[0], $has, true)) {
            $score += self::FIRST_CONCERN;
        }
        if (isset($concerns[1]) && in_array($concerns[1], $has, true)) {
            $score += self::SECOND_CONCERN;
        }

        foreach ($skinWeights as $concern => $weight) {
            if (in_array($concern, $has, true)) {
                $score += self::SKIN_TYPE * $weight;
            }
        }

        if ($candidate['reviews'] > 0) {
            // Five stars from one review should not beat 4.6 from sixty.
            $score += self::RATING * ($candidate['rating'] / 5) * log10(1 + $candidate['reviews']);
        }

        $score += self::POPULARITY * log10(1 + $candidate['orders']);

        return round($score, 6);
    }

    /**
     * The chosen products as a product card needs them (SimpleProductResource):
     * stock, rating, photo, variations, taxes. The wishlist relation is set
     * to nothing on purpose. The answer is cached and shared by every
     * visitor, and left unset the resource would lazy-load ANY customer's
     * wishlist row for the product.
     *
     * @return Collection<int,Product> keyed by id
     */
    private function load(array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }

        return Product::storefront()
            ->whereIn('products.id', $ids)
            ->select('products.*')
            ->withStockQuantity()
            ->withReviewRating()
            ->with('media', 'variations', 'taxes')
            ->get()
            ->each(fn (Product $product) => $product->setRelation('wishlist', null))
            ->keyBy('id');
    }

    /** @return Collection<int,Product> */
    private function inOrder(Collection $products, array $ids): Collection
    {
        return collect($ids)->map(fn (int $id) => $products->get($id))->filter()->values();
    }
}
