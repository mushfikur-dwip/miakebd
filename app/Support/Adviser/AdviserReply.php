<?php

namespace App\Support\Adviser;

use App\Http\Resources\SimpleProductResource;
use App\Libraries\AppLibrary;
use App\Support\CollectionMetaResolver;
use App\Support\ProductTypes;
use Illuminate\Support\Collection;

/**
 * The adviser's answer as the chat panel reads it (2026-12-05).
 *
 * Products go out as the same cards every listing sends
 * (SimpleProductResource), so the panel adds to the cart with the shop
 * card's own line and stock figure. `mood` tells the mascot which pose to
 * take: "found" when there is at least one product to show, "handover" when
 * there is none and the shopper should be pointed to a person.
 */
final class AdviserReply
{
    public const FOUND    = 'found';
    public const HANDOVER = 'handover';

    /** @param array $result AdviserPicker::routine() */
    public static function routine(array $result): array
    {
        $steps = [];
        $found = false;

        foreach ($result['steps'] as $step) {
            $cards = self::cards($step['products']);
            $found = $found || $cards !== [];

            $steps[] = [
                'step'     => $step['step'],
                'fits'     => $step['fits'],
                'more_url' => self::moreUrl($step['type']),
                'products' => $cards,
            ];
        }

        return [
            'mood'           => $found ? self::FOUND : self::HANDOVER,
            'kind'           => $result['kind'],
            'budget'         => $result['budget'],
            'within_budget'  => $result['within_budget'],
            'total_flat'     => AppLibrary::flatAmountFormat($result['total']),
            'total_currency' => AppLibrary::currencyAmountFormat($result['total']),
            'steps'          => $steps,
        ];
    }

    /** @param array $result AdviserPicker::find() */
    public static function find(array $result): array
    {
        $cards = self::cards($result['products']);

        return [
            'mood'     => $cards !== [] ? self::FOUND : self::HANDOVER,
            'type'     => $result['type'],
            'fits'     => $result['fits'],
            'more_url' => self::moreUrl($result['type']),
            'products' => $cards,
        ];
    }

    /** "Find one product" asked for a type the shop does not have. */
    public static function nothing(): array
    {
        return ['mood' => self::HANDOVER, 'type' => null, 'fits' => true, 'more_url' => null, 'products' => []];
    }

    /**
     * Where the rest of a type is sold: its own page when that page exists,
     * otherwise its category.
     *
     * A type's page exists only when the registry gives it one (`page`:
     * sunscreen and moisturizer are categories instead) AND the shop has
     * enough of it right now (CollectionMetaResolver::MIN_PRODUCTS). Below
     * that /product-type/<slug> is a real 404, and the step most likely to
     * be that thin is the one she has nothing to show for.
     */
    public static function moreUrl(string $type): ?string
    {
        $entry = ProductTypes::type($type);

        if ($entry === null) {
            return null;
        }

        return !empty($entry['page']) && CollectionMetaResolver::isPublished(CollectionMetaResolver::TYPE, $type)
            ? '/product-type/' . $type
            : '/product-category/' . $entry['category'];
    }

    private static function cards(Collection $products): array
    {
        return SimpleProductResource::collection($products)->resolve(request());
    }
}
