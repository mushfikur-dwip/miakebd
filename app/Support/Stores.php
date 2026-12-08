<?php

namespace App\Support;

use App\Enums\Status;
use App\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Suglow's physical outlets, as the public should read them.
 *
 * WHY A REGISTRY AND NOT THE `outlets` TABLE: the table's rows are POS
 * branches ("Rangpur RMC, Rangpur"), typed for the till, and a branch the
 * staff add for stock-keeping would become a public store overnight. The
 * homepage schema, llms.txt, the collection FAQs and /stores all describe
 * the same two shops; this is the one place their facts live. The
 * coordinates for Prime are the ones the owner recorded on its outlet row.
 *
 * No opening hours on purpose: the owner has not supplied them, and a mall
 * shop declared "open 24 hours" contradicts Google's own data for the
 * building and reads as spam. Add `hours` here when they are known.
 */
class Stores
{
    private const CACHE_MINUTES = 30;
    private const BRANDS_KEY = 'suglow_origin_brands:v2';

    /**
     * Every outlet, keyed by id, in the order they are listed everywhere.
     *
     * @return array<string,array{id: string, name: string, short: string, street: string, landmark: string, locality: string, region: string, postal_code: string, country: string, latitude: ?float, longitude: ?float, maps_url: string, url: string, description: string}>
     */
    public static function all(): array
    {
        $siteUrl = rtrim((string) config('app.url'), '/');

        $stores = [
            'ramc' => [
                'id'          => 'ramc',
                'name'        => 'Suglow — RAMC Shopping Complex Outlet',
                'short'       => 'RAMC Shopping Complex',
                'street'      => 'Shop No. 52, Level 1, RAMC Shopping Complex',
                'landmark'    => 'Level 1 of the RAMC Shopping Complex, Rangpur City',
                'latitude'    => null,
                'longitude'   => null,
                'maps_query'  => 'Suglow, RAMC Shopping Complex, Rangpur',
                'description' => "Suglow's cosmetics shop on Level 1 of the RAMC Shopping Complex, Rangpur: authentic Korean skincare, makeup, hair care, fragrance and baby care, imported directly. Cash and online payment accepted.",
            ],
            'prime' => [
                'id'          => 'prime',
                'name'        => 'Suglow — Prime Medical College Gate Outlet',
                'short'       => 'Prime Medical College Gate',
                'street'      => 'Prime Medical College Gate, Badarganj Road',
                'landmark'    => 'At the gate of Prime Medical College on Badarganj Road, Rangpur City',
                'latitude'    => 25.7466,
                'longitude'   => 89.2265,
                'maps_query'  => 'Suglow, Prime Medical College Gate, Badarganj Road, Rangpur',
                'description' => "Suglow's cosmetics shop at the Prime Medical College gate on Badarganj Road, Rangpur: authentic Korean skincare, makeup, hair care, fragrance and baby care, imported directly. Cash and online payment accepted.",
            ],
        ];

        foreach ($stores as $id => $store) {
            $stores[$id] += [
                'locality'    => 'Rangpur',
                'region'      => 'Rangpur Division',
                'postal_code' => '5400',
                'country'     => 'BD',
                'maps_url'    => 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($store['maps_query']),
                'url'         => $siteUrl . '/stores#' . $id,
            ];
            unset($stores[$id]['maps_query']);
        }

        return $stores;
    }

    /** "Shop No. 52, Level 1, RAMC Shopping Complex, and Prime Medical College Gate, Badarganj Road" */
    public static function sentence(): string
    {
        $streets = array_column(self::all(), 'street');
        $last    = array_pop($streets);

        return $streets === [] ? (string) $last : implode(', ', $streets) . ', and ' . $last;
    }

    /**
     * The brands of one country with products on the website, biggest first
     * (products.seo_origin): what the Rangpur answers name, and the Store
     * nodes' `brand` list.
     *
     * @param  string  $code  a BrandOrigins country code ("KR", "JP")
     * @return array<int,array{name: string, url: string, count: int}>
     */
    public static function originBrands(string $code, int $limit = 8): array
    {
        try {
            $brands = Cache::remember(self::BRANDS_KEY . ':' . $code, now()->addMinutes(self::CACHE_MINUTES), fn () => CategoryMetaResolver::brandsOf(
                Product::query()->where('status', Status::ACTIVE)->storefront()->where('seo_origin', $code)
            ));
        } catch (\Throwable $e) {
            Log::warning('Stores::originBrands failed: ' . $e->getMessage());

            return [];
        }

        return array_slice($brands, 0, $limit);
    }

    /** " from brands such as COSRX, Anua and Beauty of Joseon", or "" when no brand of that country is in stock. */
    public static function originBrandPhrase(string $code, int $limit = 5): string
    {
        $brands = self::originBrands($code, $limit);

        return $brands === [] ? '' : ' from brands such as ' . CollectionSeo::listNames($brands);
    }

    /** @return array<int,array{name: string, url: string, count: int}> the Korean brands in stock */
    public static function koreanBrands(int $limit = 8): array
    {
        return self::originBrands('KR', $limit);
    }

    public static function koreanBrandPhrase(int $limit = 5): string
    {
        return self::originBrandPhrase('KR', $limit);
    }

    /** After seo:generate rewrites the origin column, the brand lists may have changed. */
    public static function forget(): void
    {
        foreach (array_keys(BrandOrigins::COUNTRIES) as $code) {
            Cache::forget(self::BRANDS_KEY . ':' . $code);
        }
    }
}
