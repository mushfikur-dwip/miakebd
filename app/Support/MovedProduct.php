<?php

namespace App\Support;

use App\Models\SlugRedirect;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Where a product went when its name, and so its address, was corrected.
 *
 * A product's address is made from its name ("jonhson-blossoms-baby-soap"),
 * so fixing a misspelt name moves the page. Google results, Facebook posts,
 * ads and carts saved in a visitor's browser still point at the old address;
 * without this they met a 404. The old address now answers with a 301 to the
 * new one (slug_redirects, type "product"), the same way renamed brands and
 * categories already did.
 *
 * Both entry points are the routes' "missing" handlers: they only run when no
 * product has the slug that was asked for, and they hand back the original
 * 404 when the slug was never a product's.
 */
final class MovedProduct
{
    /** The storefront page: /product/{old} -> /product/{new}. */
    public static function page(Request $request, ModelNotFoundException $missing): RedirectResponse
    {
        return redirect()->to(url('/product/' . self::target($request, $missing)), 301);
    }

    /** The product API the storefront reads, for a slug a browser kept (a saved cart). */
    public static function api(Request $request, ModelNotFoundException $missing): RedirectResponse
    {
        $query = $request->getQueryString();

        return redirect()->to(
            url('/api/frontend/product/show/' . self::target($request, $missing)) . ($query ? '?' . $query : ''),
            301
        );
    }

    private static function target(Request $request, ModelNotFoundException $missing): string
    {
        $slug = (string) $request->route('product');
        $to   = $slug !== '' ? SlugRedirect::target(SlugRedirect::PRODUCT, $slug) : null;

        if ($to === null || $to === '' || $to === $slug) {
            throw $missing;
        }

        return $to;
    }
}
