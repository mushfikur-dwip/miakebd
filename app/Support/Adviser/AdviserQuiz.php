<?php

namespace App\Support\Adviser;

use App\Support\ProductTypes;

/**
 * What the storefront adviser's quiz can be asked, and how an answer is read
 * (2026-12-05).
 *
 * The answers travel as query parameters on a public endpoint that is cached
 * and shared, so nothing here ever fails: an unknown or malformed value is
 * read as "no preference". Only the exact vocabulary below gets through.
 */
final class AdviserQuiz
{
    /**
     * A routine's steps, in the order they are used, each with its share of
     * the shopper's budget. A step's product types come from the registry
     * (ProductTypes::stepTypes). The shares are a judgement about where the
     * money matters: the treatment (serum, toner) does the most work on a
     * concern and costs the most here; a face wash is rinsed off.
     */
    public const ROUTINES = [
        'skin' => ['cleanser' => 0.20, 'treatment' => 0.35, 'moisturizer' => 0.25, 'sunscreen' => 0.20],
        'hair' => ['shampoo' => 0.40, 'conditioner' => 0.30, 'hair-oil' => 0.30],
    ];

    /**
     * What a skin type asks for, as registry concerns and how strongly.
     * Combination skin wants both ends at half weight. "Not sure" wants
     * nothing in particular.
     */
    public const SKIN_WEIGHTS = [
        'oily'        => ['oil-control' => 1.0],
        'dry'         => ['hydration' => 1.0],
        'sensitive'   => ['soothing' => 1.0],
        'combination' => ['oil-control' => 0.5, 'hydration' => 0.5],
        'unsure'      => [],
    ];

    /** Taka, for the whole routine or the one product. No budget is null. */
    public const BUDGETS = [1000, 2500, 5000];

    public const HAIR_CONCERNS = ['hair-fall', 'dandruff'];

    public const MAX_CONCERNS = 2;

    public static function kind(mixed $value): string
    {
        return self::word($value) === 'hair' ? 'hair' : 'skin';
    }

    public static function skin(mixed $value): string
    {
        $skin = self::word($value);

        return isset(self::SKIN_WEIGHTS[$skin]) ? $skin : 'unsure';
    }

    /**
     * Up to two concerns, in the order chosen (the first weighs more), from
     * a dot-separated list. A hair routine takes hair concerns only and a
     * skin routine never takes those; with no kind (finding one product,
     * which may be a shampoo or a serum) any known concern counts.
     *
     * @return array<int,string>
     */
    public static function concerns(mixed $dotted, ?string $kind): array
    {
        if (!is_string($dotted)) {
            return [];
        }

        $known = array_keys(ProductTypes::concerns());
        $kept  = [];

        foreach (explode('.', strtolower($dotted)) as $slug) {
            $slug = trim($slug);
            $hair = in_array($slug, self::HAIR_CONCERNS, true);

            if (!in_array($slug, $known, true) || in_array($slug, $kept, true)) {
                continue;
            }
            if ($kind !== null && $hair !== ($kind === 'hair')) {
                continue;
            }

            $kept[] = $slug;

            if (count($kept) === self::MAX_CONCERNS) {
                break;
            }
        }

        return $kept;
    }

    public static function budget(mixed $value): ?int
    {
        if (!is_scalar($value) || !is_numeric($value)) {
            return null;
        }

        $budget = (int) $value;

        return in_array($budget, self::BUDGETS, true) ? $budget : null;
    }

    /** A product type from the registry, or null. */
    public static function type(mixed $value): ?string
    {
        $type = self::word($value);

        return $type !== '' && ProductTypes::type($type) !== null ? $type : null;
    }

    private static function word(mixed $value): string
    {
        return is_string($value) ? strtolower(trim($value)) : '';
    }
}
