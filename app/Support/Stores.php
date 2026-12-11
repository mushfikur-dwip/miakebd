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
 * the same two shops; this is the one place their facts live.
 *
 * EACH OUTLET IS TIED TO ITS GOOGLE LISTING (owner's share links, 2026-11-23).
 * Measured that day: wherever an assistant or Google ranked a Rangpur shop
 * above Suglow it was reading the shops' Google Business listings - rating,
 * review count, hours - and the website gave it nothing that said "this
 * site and that listing are the same shop". So the listing's own ids live
 * here and everything is derived from them: the pin's coordinates, the
 * place link in the Store markup (`hasMap`), the live map on /stores, the
 * directions link and the review link. `feature` is the listing's id as
 * Google Maps writes it ("0x<cell>:0x<cid>"), `cid` its second half in
 * decimal, `place_id` the same pair in the Places form.
 *
 * Opening hours are the owner's own answer (2026-11-23): RAMC Tuesday to
 * Sunday 10:00-22:00 and closed on Monday, Prime every day 10:00-23:00.
 * Change them here when the shops change them; nothing else states them.
 */
class Stores
{
    private const CACHE_MINUTES = 30;
    private const BRANDS_KEY = 'suglow_origin_brands:v2';

    /** Monday first, as schema.org and the "Tuesday to Sunday" wording both count. */
    public const WEEK = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    /**
     * Every outlet, keyed by id, in the order they are listed everywhere.
     *
     * @return array<string,array{id: string, name: string, short: string, street: string, street_bn: string, landmark: string, locality: string, region: string, postal_code: string, country: string, latitude: ?float, longitude: ?float, hours: array<int,array{days: string[], opens: string, closes: string}>, hours_text: string, hours_bn: string, maps_url: string, place_url: string, embed_url: string, directions_url: string, review_url: string, url: string, description: string}>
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
                'street_bn'   => 'আরএএমসি শপিং কমপ্লেক্স, লেভেল ১, শপ নং ৫২',
                'landmark'    => 'Level 1 of the RAMC Shopping Complex, Rangpur City',
                'latitude'    => 25.7623722,
                'longitude'   => 89.2308821,
                'google'      => [
                    'feature'  => '0x39e3316ad26caa0f:0x9c0ce4a99018831e',
                    'cid'      => '11244613786555417374',
                    'place_id' => 'ChIJD6ps0mox4zkRHoMYkKnkDJw',
                    'share'    => 'https://maps.app.goo.gl/ncvBDqJCiZWCJb7J8',
                ],
                'hours'       => [
                    ['days' => ['Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'], 'opens' => '10:00', 'closes' => '22:00'],
                ],
                'hours_bn'    => 'মঙ্গলবার থেকে রবিবার সকাল ১০টা – রাত ১০টা, সোমবার বন্ধ',
                'description' => "Suglow's cosmetics shop on Level 1 of the RAMC Shopping Complex, Rangpur: authentic Korean skincare, makeup, hair care, fragrance and baby care, imported directly. Cash and online payment accepted.",
            ],
            'prime' => [
                'id'          => 'prime',
                'name'        => 'Suglow — Prime Medical College Gate Outlet',
                'short'       => 'Prime Medical College Gate',
                'street'      => 'Prime Medical College Gate, Badarganj Road',
                'street_bn'   => 'প্রাইম মেডিকেল কলেজ গেট, বদরগঞ্জ রোড',
                'landmark'    => 'At the gate of Prime Medical College on Badarganj Road, Rangpur City',
                'latitude'    => 25.7442186,
                'longitude'   => 89.2230048,
                'google'      => [
                    'feature'  => '0x39e333006708eb85:0x6cbb0d9b1400b196',
                    'cid'      => '7834870936447791510',
                    'place_id' => 'ChIJhesIZwAz4zkRlrEAFJsNu2w',
                    'share'    => 'https://maps.app.goo.gl/emHbzJryL8esYD6M7',
                ],
                'hours'       => [
                    ['days' => self::WEEK, 'opens' => '10:00', 'closes' => '23:00'],
                ],
                'hours_bn'    => 'প্রতিদিন সকাল ১০টা – রাত ১১টা',
                'description' => "Suglow's cosmetics shop at the Prime Medical College gate on Badarganj Road, Rangpur: authentic Korean skincare, makeup, hair care, fragrance and baby care, imported directly. Cash and online payment accepted.",
            ],
        ];

        foreach ($stores as $id => $store) {
            $google = $store['google'];

            $stores[$id] += [
                'locality'       => 'Rangpur',
                'region'         => 'Rangpur Division',
                'postal_code'    => '5400',
                'country'        => 'BD',
                'hours_text'     => self::hoursText($store['hours']),
                // What a shopper taps: the owner's own share link, which a
                // phone opens in the Google Maps app on the listing itself.
                'maps_url'       => $google['share'],
                // The same listing as an address that names it (the markup's
                // `hasMap`): a short link says nothing until it is followed.
                'place_url'      => 'https://www.google.com/maps?cid=' . $google['cid'],
                'embed_url'      => self::embedUrl($google['feature'], $store['latitude'], $store['longitude']),
                'directions_url' => 'https://www.google.com/maps/dir/?api=1&destination='
                    . rawurlencode('Suglow, ' . $store['street'] . ', Rangpur') . '&destination_place_id=' . $google['place_id'],
                'review_url'     => 'https://search.google.com/local/writereview?placeid=' . $google['place_id'],
                'url'            => $siteUrl . '/stores#' . $id,
            ];
            unset($stores[$id]['google']);
        }

        return $stores;
    }

    /**
     * "Tuesday to Sunday, 10:00 AM – 10:00 PM; closed on Monday" or
     * "Every day, 10:00 AM – 11:00 PM" - the sentence the page, the FAQ and
     * llms.txt print, built from the same rows the markup carries.
     *
     * @param  array<int,array{days: string[], opens: string, closes: string}>  $hours
     */
    public static function hoursText(array $hours): string
    {
        if ($hours === []) {
            return '';
        }

        $open  = [];
        $parts = [];
        foreach ($hours as $row) {
            $days    = array_values(array_intersect(self::WEEK, $row['days']));
            $open    = array_merge($open, $days);
            $parts[] = self::daysText($days) . ', ' . self::clock($row['opens']) . ' – ' . self::clock($row['closes']);
        }

        $closed = array_values(array_diff(self::WEEK, $open));
        $text   = implode('; ', $parts);

        return $closed === [] ? $text : $text . '; closed on ' . self::joinDays($closed);
    }

    /**
     * The opening hours as schema.org wants them, one node per row.
     *
     * @param  array<int,array{days: string[], opens: string, closes: string}>  $hours
     * @return array<int,array<string,mixed>>
     */
    public static function openingHoursSpecification(array $hours): array
    {
        return array_map(fn (array $row) => [
            '@type'     => 'OpeningHoursSpecification',
            'dayOfWeek' => array_values(array_intersect(self::WEEK, $row['days'])),
            'opens'     => $row['opens'],
            'closes'    => $row['closes'],
        ], $hours);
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

    /**
     * The address Google's own "Share → Embed a map" gives for a listing: it
     * needs no API key, and in a frame wide enough (seen at 780px; a frame
     * of 340px gets the area map and an "Open in Maps" button only) it
     * draws the listing's card - name, address, rating - and its pin.
     * `!1s` is the listing, `!2d` and `!3d` where the map is centred, `!1d`
     * how far out it is zoomed; the tail is the one Google writes, kept
     * whole because the card was only seen drawn with it.
     */
    private static function embedUrl(string $feature, float $latitude, float $longitude): string
    {
        return 'https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d1800!2d' . $longitude . '!3d' . $latitude
            . '!2m3!1f0!2f0!3f0!3m2!1i1024!2i768!4f13.1!3m3!1m2!1s' . rawurlencode($feature)
            . '!2sSuglow!5e0!3m2!1sen!2sbd!4v1763900000000!5m2!1sen!2sbd';
    }

    /**
     * "Every day", "Tuesday to Sunday", "Friday", "Monday and Thursday" -
     * and "Saturday to Thursday" for a run that goes round the weekend,
     * which is how a Bangladeshi shop closed on Friday describes its week.
     */
    private static function daysText(array $days): string
    {
        $week  = count(self::WEEK);
        $count = count($days);

        if ($count === $week) {
            return 'Every day';
        }

        if ($count > 2) {
            foreach ($days as $first) {
                $start = array_search($first, self::WEEK, true);
                $run   = array_map(fn (int $step) => self::WEEK[($start + $step) % $week], range(0, $count - 1));

                if (array_diff($days, $run) === []) {
                    return $run[0] . ' to ' . $run[$count - 1];
                }
            }
        }

        return self::joinDays($days);
    }

    /** "Monday", "Monday and Friday", "Monday, Thursday and Friday". */
    private static function joinDays(array $days): string
    {
        $last = array_pop($days);

        return $days === [] ? (string) $last : implode(', ', $days) . ' and ' . $last;
    }

    /** "22:00" -> "10:00 PM". */
    private static function clock(string $time): string
    {
        $parsed = \DateTimeImmutable::createFromFormat('!H:i', $time);

        return $parsed ? $parsed->format('g:i A') : $time;
    }
}
