<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Short-lived shared copies of the storefront's public catalogue responses.
 *
 * Every page load asks the API for the same menus, sliders, settings, category
 * tree and product lists - about twenty requests on the home page - and each
 * one opened a MySQL connection. When an ad sends a burst of visitors those
 * connections are what the host starts refusing ("[2002] Operation not
 * permitted", shown to shoppers as random "A database error occurred"). The
 * answers are the same for every anonymous visitor, so the first request
 * builds one and the rest, for a minute or two, are read from the cache
 * without touching the database at all.
 *
 * By default only anonymous requests share a copy: a signed-in customer's
 * product lists carry their own wishlist flags, so a request with a bearer
 * token goes straight through and is never stored. Routes whose answer is the
 * same for everyone - menus, categories, languages - say so with a second
 * argument, `cache.public:300,shared`, and then signed-in visitors read the
 * same copy. Without that, each of their page loads opened some twenty MySQL
 * connections at once, enough on its own to reach the host's limit. Anything
 * that embeds products must never be marked shared (PublicResponseCacheTest
 * checks the routes).
 *
 * Anything an admin changes clears every copy at once (FlushPublicResponses on
 * the admin routes bumps the version in the key), so a new price or banner is
 * live on the next request rather than when the copy expires. What is left to
 * the timer is stock sold through checkout, which is re-checked when the order
 * is placed anyway.
 */
class CachePublicResponse
{
    public const VERSION_KEY = 'public-api:version';

    public function handle(Request $request, Closure $next, int $seconds = 120, string $scope = 'anonymous'): Response
    {
        if (!$this->cacheable($request, $scope === 'shared')) {
            return $next($request);
        }

        $key = $this->key($request);

        try {
            $hit = Cache::get($key);
        } catch (\Throwable $e) {
            $hit = null;
        }

        if (is_array($hit) && isset($hit['body'])) {
            return response($hit['body'], 200, [
                'Content-Type' => $hit['type'] ?? 'application/json',
                'X-Cache'      => 'HIT',
            ]);
        }

        $response = $next($request);

        if ($response->getStatusCode() === 200 && !$response->headers->has('Set-Cookie')) {
            try {
                Cache::put($key, [
                    'body' => $response->getContent(),
                    'type' => $response->headers->get('Content-Type', 'application/json'),
                ], $seconds);
            } catch (\Throwable $e) {
                // A full disk or a broken cache must never cost the shopper
                // their page: this response is still perfectly good.
            }

            $response->headers->set('X-Cache', 'MISS');
        }

        return $response;
    }

    /** Clears every stored copy, by moving every key to a new version. */
    public static function flush(): void
    {
        try {
            Cache::forever(self::VERSION_KEY, (int) Cache::get(self::VERSION_KEY, 1) + 1);
        } catch (\Throwable $e) {
            // Nothing to do: the copies still expire on their own.
        }
    }

    /**
     * The copies held right now for anonymous GETs of these request URIs
     * ("/api/frontend/slider?..."): [uri => the body, exactly as it was sent].
     *
     * For the home page, which hands the answers for its sections over with
     * the HTML (App\Support\HomeBootApi) and must say what the API is saying
     * at that moment - so it reads the API's own copies instead of building
     * answers of its own, which could differ and would cost the page the
     * queries this cache exists to save. Two reads however many URIs: the
     * version, then every slot in one go.
     *
     * A browser that has not chosen a language sends no x-localization and one
     * that has sends it, so the same answer can be filed under either: the
     * first of $localizations with a copy wins. Never throws - a cache that is
     * down holds nothing.
     *
     * @param  string[] $uris
     * @param  string[] $localizations
     * @return array<string, string>
     */
    public static function held(array $uris, array $localizations = ['']): array
    {
        $slots = [];

        try {
            $version = (int) Cache::get(self::VERSION_KEY, 1);

            foreach ($uris as $uri) {
                foreach ($localizations as $localization) {
                    $slots[self::slot($version, 'GET', $uri, '', $localization)] = $uri;
                }
            }

            $stored = $slots === [] ? [] : Cache::many(array_keys($slots));
        } catch (\Throwable $e) {
            return [];
        }

        $held = [];
        foreach ($slots as $slot => $uri) {
            $hit = $stored[$slot] ?? null;

            if (!isset($held[$uri]) && is_array($hit) && is_string($hit['body'] ?? null)) {
                $held[$uri] = $hit['body'];
            }
        }

        return $held;
    }

    private function cacheable(Request $request, bool $sameForEveryone): bool
    {
        // POST only for the listing endpoints that read with it
        // (category-wise-products); the route decides which those are.
        if (!in_array($request->method(), ['GET', 'HEAD', 'POST'], true)) {
            return false;
        }

        return $sameForEveryone || blank($request->bearerToken());
    }

    private function key(Request $request): string
    {
        return self::slot(
            (int) Cache::get(self::VERSION_KEY, 1),
            $request->method(),
            $request->getRequestUri(),
            (string) $request->getContent(),
            (string) $request->header('x-localization', ''),
        );
    }

    /**
     * The one recipe for a copy's name. handle() files under it and held()
     * looks under it, so the two can never come to disagree.
     */
    private static function slot(int $version, string $method, string $uri, string $content, string $localization): string
    {
        return 'public-api:' . $version . ':' . sha1(implode('|', [
            $method,
            $uri,
            $content,
            $localization,
            app()->getLocale(),
        ]));
    }
}
