<?php

namespace App\Support;

use App\Enums\ShippingMethod;
use App\Enums\Status;
use App\Models\OrderArea;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * What delivery really costs, in words, for every page that states it.
 *
 * Since 2026-11-15 the checkout charges by area - ৳50 in Rangpur Sadar, ৳70
 * in the rest of Rangpur district, ৳95 in Dhaka and ৳130 everywhere else -
 * while the product questions, the delivery page, the legal and support
 * pages and /stores all went on saying "৳130 anywhere in Bangladesh,
 * including Dhaka and Rangpur". That reads the flat-rate setting, which the
 * checkout no longer uses. A shopper in Rangpur was told a price nearly
 * three times the one charged, and Google asks that generated text be
 * checked against the facts before it is published.
 *
 * This reads the same settings and the same order_areas rows the checkout
 * does (OrderTotals::deliveryCharge), so the two cannot disagree.
 */
class DeliveryCharges
{
    private const KEY = 'suglow_delivery_charges:v1';
    private const CACHE_MINUTES = 30;
    /** More places than this and a sentence listing them stops being readable. */
    private const MAX_PLACES = 5;

    /**
     * "৳130 anywhere in Bangladesh", or "৳50 in Rangpur Sadar, ৳70 in the
     * rest of Rangpur district, ৳95 in Dhaka district and ৳130 everywhere
     * else in Bangladesh". Follows "The delivery charge is" / "Delivery costs".
     */
    public static function phrase(): string
    {
        $charges = self::all();

        if ($charges['places'] === []) {
            return CollectionSeo::money($charges['default']) . ' anywhere in Bangladesh';
        }

        if (count($charges['places']) > self::MAX_PLACES) {
            return 'from ' . CollectionSeo::money($charges['min']) . ' to ' . CollectionSeo::money($charges['max'])
                . ', depending on where in Bangladesh the order goes';
        }

        $parts = array_map(
            fn (array $place) => CollectionSeo::money($place['cost']) . ' in ' . $place['name'],
            $charges['places']
        );
        $parts[] = CollectionSeo::money($charges['default']) . ' everywhere else in Bangladesh';

        return self::join($parts);
    }

    /**
     * @return array{default: float, min: float, max: float, places: list<array{name: string, cost: float}>}
     */
    public static function all(): array
    {
        try {
            return Cache::remember(self::KEY, now()->addMinutes(self::CACHE_MINUTES), fn () => self::read());
        } catch (\Throwable $e) {
            Log::warning('DeliveryCharges failed: ' . $e->getMessage());

            return self::flat(SeoSchema::shippingRate());
        }
    }

    public static function forget(): void
    {
        Cache::forget(self::KEY);
    }

    private static function read(): array
    {
        // A fresh group() for every read: the settings package forgets the
        // group after each get().
        $setting = fn (string $key) => Settings::group('shipping_setup')->get($key);

        if ((int) $setting('shipping_setup_method') !== ShippingMethod::AREA_WISE) {
            return self::flat(SeoSchema::shippingRate());
        }

        $default = (float) $setting('shipping_setup_area_wise_default_cost');
        $areas   = OrderArea::query()->where('status', Status::ACTIVE)->orderBy('id')->get(['state', 'city', 'shipping_cost']);

        // Which districts also have an area for some of their thanas: their
        // district-wide area is then "the rest of" the district.
        $named = [];
        foreach ($areas as $area) {
            if (OrderTotals::areaThanas($area->city) !== [] && filled($area->state)) {
                $named[(string) $area->state] = true;
            }
        }

        $places = [];
        foreach ($areas as $area) {
            $district = trim((string) $area->state);
            $thanas   = OrderTotals::areaThanas($area->city);

            if ($district === '') {
                continue;
            }

            $places[] = [
                'name' => $thanas !== []
                    ? self::join($thanas)
                    : (isset($named[$district]) ? "the rest of {$district} district" : "{$district} district"),
                'cost' => (float) $area->shipping_cost,
            ];
        }

        // Cheapest first, the order a shopper reads a price list in.
        usort($places, fn (array $a, array $b) => $a['cost'] <=> $b['cost']);

        $costs = array_merge(array_column($places, 'cost'), [$default]);

        return ['default' => $default, 'min' => (float) min($costs), 'max' => (float) max($costs), 'places' => $places];
    }

    /** "a", "a and b", "a, b and c". */
    private static function join(array $words): string
    {
        $words = array_values($words);
        $last  = array_pop($words);

        return $words === [] ? (string) $last : implode(', ', $words) . ' and ' . $last;
    }

    private static function flat(float $rate): array
    {
        return ['default' => $rate, 'min' => $rate, 'max' => $rate, 'places' => []];
    }
}
