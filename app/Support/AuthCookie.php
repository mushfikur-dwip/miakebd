<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * The sign-in token, kept where page scripts cannot read it.
 *
 * The storefront used to keep its Sanctum token in localStorage (the Vuex
 * `auth` state is persisted there), so any script that ran on the page - a
 * compromised analytics snippet, a stored XSS in a product description, a
 * browser extension - could read it and act as the customer or admin from
 * anywhere, for as long as the token lived. Now the token travels in an
 * HttpOnly cookie that only the server can read; the page keeps the user's
 * name and permissions for drawing screens, nothing that signs a request.
 *
 * Transport is chosen per request by the caller, not by the server: the shop's
 * own JavaScript sends X-Token-Cookie: 1 and gets the cookie (and no token in
 * the JSON). Anything else - the mobile app, a script - gets the token in the
 * JSON exactly as before, so nothing already built against the API changes.
 *
 * Cross-site request forgery: a cookie is sent by the browser on its own, so
 * the cookie alone must never sign a request. AuthTokenFromCookie only honours
 * it when the request also carries the x-api-key header, which a cross-site
 * form cannot set and a cross-origin script is stopped from setting by CORS.
 * SameSite=Lax is the second lock on the same door.
 */
class AuthCookie
{
    public const NAME   = 'suglow_auth';
    public const HEADER = 'X-Token-Cookie';
    public const DAYS   = 90;

    /** The shop's own JavaScript asked for the cookie instead of the JSON token. */
    public static function wanted(Request $request): bool
    {
        return (string) $request->headers->get(self::HEADER) === '1';
    }

    /**
     * Moves the token from the JSON into the cookie when the caller asked for
     * that; leaves the response alone otherwise.
     */
    public static function issue(JsonResponse $response, Request $request, string $plainTextToken): JsonResponse
    {
        if (!self::wanted($request)) {
            return $response;
        }

        $response->headers->setCookie(self::make($request, $plainTextToken));

        $data = $response->getData(true);
        if (is_array($data)) {
            if (array_key_exists('token', $data)) {
                $data['token'] = null;
            }
            $data['token_transport'] = 'cookie';
            $response->setData($data);
        }

        return $response;
    }

    public static function make(Request $request, string $token): Cookie
    {
        return Cookie::create(
            self::NAME,
            $token,
            now()->addDays(self::DAYS),
            '/',
            null,
            self::secure($request),
            true,
            false,
            Cookie::SAMESITE_LAX
        );
    }

    public static function forget(Request $request): Cookie
    {
        return Cookie::create(
            self::NAME,
            '',
            now()->subYear(),
            '/',
            null,
            self::secure($request),
            true,
            false,
            Cookie::SAMESITE_LAX
        );
    }

    /** Tells the browser to drop the cookie - on logout, deactivation, a dead token. */
    public static function clear(Response $response, Request $request): Response
    {
        $response->headers->setCookie(self::forget($request));

        return $response;
    }

    /** The token this request presented in the cookie, when it did. */
    public static function fromRequest(Request $request): ?string
    {
        $token = $request->cookies->get(self::NAME);

        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * HTTPS only, anywhere but local development.
     *
     * This used to be $request->secure() || config('session.secure') - and
     * SESSION_SECURE_COOKIE is unset on the server, while no proxy is trusted
     * (so X-Forwarded-Proto is ignored and $request->secure() shows only the
     * scheme PHP itself sees). A 90-day token cookie handed out without the
     * flag can be lifted off any later plain-HTTP request to the domain, so
     * the flag no longer depends on either. The env value still decides when
     * it is set, either way; local keeps the old behaviour so the browser
     * harness and dev over http still sign in.
     */
    private static function secure(Request $request): bool
    {
        $configured = config('session.secure');

        // An empty SESSION_SECURE_COOKIE= line reads as '', not null: a key
        // added to the .env and never filled in is not a decision.
        if ($configured !== null && $configured !== '') {
            return (bool) $configured;
        }

        return $request->secure() || !app()->environment('local');
    }
}
