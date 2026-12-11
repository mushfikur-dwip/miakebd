<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Response headers the site was serving none of.
 *
 * Deliberately no Content-Security-Policy here. A useful one has to enumerate
 * every script, style and frame source the storefront and the payment gateways
 * actually use, and getting that wrong takes checkout down rather than making
 * it safer. It is worth doing, but it needs to be built from observed traffic,
 * not guessed at during a stock release.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Stops a browser second-guessing Content-Type. An uploaded file that
        // the server labels as an image is then never executed as script even
        // if its bytes look like HTML.
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        // Clickjacking: without this the admin panel can be framed by another
        // site and an admin tricked into clicking controls they cannot see.
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');

        // Full URLs - including any order or token in a query string - were
        // being sent as the Referer to every third party the pages link out to.
        // A response that already chose its own policy keeps it: a till
        // receipt (PosReceiptController) sends "no-referrer", which is
        // stricter, and must not be loosened here.
        if (!$response->headers->has('Referrer-Policy')) {
            $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        }

        $response->headers->set('X-Permitted-Cross-Domain-Policies', 'none');

        // API answers are read by a search engine while it renders a page
        // (robots.txt allows /api/frontend/ for exactly that - until
        // 2026-12-03 it did not, and Google rendered every article as the
        // app's "404 Page Not Found!"). They are data for the page, never a
        // result of their own: without this a JSON address could be listed
        // in Google beside the page it belongs to.
        if ($request->is('api/*')) {
            $response->headers->set('X-Robots-Tag', 'noindex');
        }

        // The part of a Content-Security-Policy that cannot break anything:
        // no plugins (<object>/<embed>), no <base href> rewriting where
        // relative links go, and framing only by this site (X-Frame-Options
        // in CSP terms, for browsers that read the newer header). Script and
        // style sources are deliberately not listed - see the class comment.
        //
        // Added to, never over, a policy a response already carries: served
        // uploads come with "sandbox" (PublicStorageFile), which must stay.
        $baseline = "object-src 'none'; base-uri 'self'; frame-ancestors 'self'";
        $existing = trim((string) $response->headers->get('Content-Security-Policy'));
        if ($existing === '') {
            $response->headers->set('Content-Security-Policy', $baseline);
        } elseif (!str_contains($existing, 'object-src')) {
            $response->headers->set('Content-Security-Policy', rtrim($existing, '; ') . '; ' . $baseline);
        }

        // Nothing on the site uses the camera, microphone or location, so no
        // script running here - an analytics snippet, a compromised package -
        // may ask a shopper for them. Payment is left at the browser default:
        // a card gateway's iframe may need it.
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        // PHP adds "X-Powered-By: PHP/8.x.y" to every response - a free exact
        // version for anyone matching it against published PHP CVEs.
        if (!headers_sent()) {
            header_remove('X-Powered-By');
        }
        $response->headers->remove('X-Powered-By');

        // Only on connections that are already HTTPS. Sent over plain HTTP the
        // header is ignored anyway, and asserting it from a non-secure request
        // is how a site locks itself out of its own HTTP fallback.
        //
        // One year, subdomains included, no preload - preload is a one-way
        // door that belongs to whoever owns the domain, not to this file.
        if ($request->secure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }
}
