<?php

namespace App\Http\Middleware;

use App\Support\AuthCookie;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the HttpOnly auth cookie sign an API request - see App\Support\AuthCookie.
 *
 * Sanctum reads the Authorization header, so the cookie is copied into that
 * header here, before the auth middleware runs, and only when:
 *
 * - no Authorization header came with the request (a real bearer token always
 *   wins, so the mobile app and scripts are untouched), and
 * - the request carries the x-api-key header the shop's JavaScript sends on
 *   every call. A cross-site <form> cannot add a custom header, and a
 *   cross-origin fetch that tries is stopped at the CORS preflight - so a
 *   cookie the browser attached on its own never signs anything.
 *
 * A 401 answered to a cookie-signed request means that token is dead
 * (revoked, idle-expired, account deactivated), so the cookie is dropped on
 * the way out. Otherwise every later request would carry the dead token too,
 * be refused too, and the public response cache would treat the visitor as
 * signed in and skip them.
 */
class AuthTokenFromCookie
{
    public function handle(Request $request, Closure $next): Response
    {
        $fromCookie = false;
        $token      = AuthCookie::fromRequest($request);

        if ($token !== null && blank($request->headers->get('Authorization')) && $request->headers->has('x-api-key')) {
            $request->headers->set('Authorization', 'Bearer ' . $token);
            $fromCookie = true;
        }

        $response = $next($request);

        if ($fromCookie && $response->getStatusCode() === 401) {
            AuthCookie::clear($response, $request);
        }

        return $response;
    }
}
