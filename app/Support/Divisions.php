<?php

namespace App\Support;

/**
 * Which of Bangladesh's eight divisions a district belongs to.
 *
 * For the ad platforms' matching: Meta's "state" field (`st`) is the
 * province, which here is the division, while its city (`ct`) is the
 * district town. The district is what an address stores in `state`; the
 * thana goes in `city` (App\Support\Thanas) and is not a place Meta knows
 * anyone by.
 *
 * Keyed on the 64 district names public/data/bd-thanas.json saves addresses
 * under, plus the older spellings an address from before that list may
 * carry. DivisionsTest checks every district in the file has a division.
 */
final class Divisions
{
    private const DISTRICTS = [
        'Barishal'   => ['Barguna', 'Barishal', 'Barisal', 'Bhola', 'Jhalokati', 'Jhalokathi', 'Patuakhali', 'Pirojpur'],
        'Chattogram' => ['Bandarban', 'Brahmanbaria', 'Chandpur', 'Chattogram', 'Chittagong', "Cox's Bazar", 'Cumilla', 'Comilla', 'Feni', 'Khagrachari', 'Khagrachhari', 'Lakshmipur', 'Laxmipur', 'Noakhali', 'Rangamati'],
        'Dhaka'      => ['Dhaka', 'Faridpur', 'Gazipur', 'Gopalganj', 'Kishoreganj', 'Madaripur', 'Manikganj', 'Munshiganj', 'Narayanganj', 'Narsingdi', 'Rajbari', 'Shariatpur', 'Tangail'],
        'Khulna'     => ['Bagerhat', 'Chuadanga', 'Jashore', 'Jessore', 'Jhenaidah', 'Khulna', 'Kushtia', 'Magura', 'Meherpur', 'Narail', 'Satkhira'],
        'Mymensingh' => ['Jamalpur', 'Mymensingh', 'Netrokona', 'Netrakona', 'Sherpur'],
        'Rajshahi'   => ['Bogura', 'Bogra', 'Joypurhat', 'Naogaon', 'Natore', 'Nawabganj', 'Chapai Nawabganj', 'Chapainawabganj', 'Pabna', 'Rajshahi', 'Sirajgonj', 'Sirajganj'],
        'Rangpur'    => ['Dinajpur', 'Gaibandha', 'Kurigram', 'Lalmonirhat', 'Nilphamari', 'Panchagarh', 'Rangpur', 'Thakurgaon'],
        'Sylhet'     => ['Habiganj', 'Maulvibazar', 'Moulvibazar', 'Sunamganj', 'Sylhet'],
    ];

    /** The division of a district, or null for a name that is not one. */
    public static function of(?string $district): ?string
    {
        $key = self::key($district);

        if ($key === '') {
            return null;
        }

        foreach (self::DISTRICTS as $division => $districts) {
            foreach ($districts as $name) {
                if (self::key($name) === $key) {
                    return $division;
                }
            }
        }

        return null;
    }

    /** "Cox's Bazar", "coxs bazar" and "COXSBAZAR" are one district. */
    private static function key(?string $name): string
    {
        return preg_replace('/[^a-z]/', '', strtolower(trim((string) $name)));
    }
}
