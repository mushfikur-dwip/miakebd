<?php

namespace App\Support;

/**
 * The thanas (upazilas and metropolitan police stations) of each district,
 * read from public/data/bd-thanas.json - the same file the order forms list
 * them from, so the server and the forms can never disagree.
 *
 * A thana is stored in the address's `city` column, which nothing used before:
 * the order page, the shop's Telegram message and the Steadfast parcel all
 * print it between the address and the district already.
 */
class Thanas
{
    private static ?array $all = null;

    /**
     * The district's thanas by the English name they are saved under, A-Z;
     * empty for a district not in the list. The file keeps each one as
     * [English name, Bangla name]; the Bangla name is only for the forms.
     *
     * @return list<string>
     */
    public static function of(?string $district): array
    {
        return array_map(
            fn($thana) => (string) (is_array($thana) ? ($thana[0] ?? '') : $thana),
            self::all()[(string) $district] ?? []
        );
    }

    /**
     * Is this a thana of that district? A district the list does not know
     * (an address outside Bangladesh) accepts anything.
     */
    public static function valid(?string $district, ?string $thana): bool
    {
        $thanas = self::of($district);

        return $thanas === [] || in_array((string) $thana, $thanas, true);
    }

    private static function all(): array
    {
        if (self::$all === null) {
            $file      = public_path('data/bd-thanas.json');
            $decoded   = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            self::$all = is_array($decoded) ? $decoded : [];
        }

        return self::$all;
    }
}
