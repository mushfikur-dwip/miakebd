<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On the admin routes: any change an admin makes clears the storefront's
 * cached catalogue responses, so the shop shows it on the very next request.
 * See CachePublicResponse.
 */
class FlushPublicResponses
{
    /**
     * Attendance requests change nothing a customer can see, and a PIN has to
     * travel in a body - so every sign-in is a POST. Left to the rule below,
     * the whole shop signing in each morning would empty the customers' cache
     * one person at a time. The routes keep this middleware (every admin route
     * must, and a test pins that), so the skip lives here.
     */
    private const SKIP = 'api/admin/attendance/*';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->is(self::SKIP)) {
            return $response;
        }

        if (!in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true) && $response->getStatusCode() < 400) {
            CachePublicResponse::flush();
            // The fashion department's page is remembered on its own
            // (App\Support\FashionPage): a product added to it, or a price
            // changed, must show there on the next request as well.
            \App\Support\FashionPage::forget();
        }

        return $response;
    }
}
