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
     * Admin routes that write but change nothing a customer can ever see, so
     * flushing the storefront cache for them is pure waste. The routes keep
     * this middleware regardless (every admin route must, and a test pins
     * that), so each skip lives here instead:
     * - attendance: a PIN has to travel in a body, so every sign-in is a
     *   POST. Left to the rule below, the whole shop signing in each
     *   morning would empty the customers' cache one person at a time.
     * - incomplete-orders: a PATCH here only sets a staff note/status on a
     *   call list of abandoned checkouts - nothing a customer sees changes.
     */
    private const SKIP = [
        'api/admin/attendance/*',
        'api/admin/incomplete-orders/*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->is(...self::SKIP)) {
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
