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

    /**
     * What a stored copy may be keyed on.
     *
     * The key used to hash the whole request URI and body, so ?nonce=<random>
     * in a loop wrote another row of product JSON into the MySQL `cache` table
     * on every request - anonymous, and nothing read those rows again once an
     * admin write bumped the version. Only the parameters below take part in
     * the key, each in a bounded shape; a request carrying anything else (a
     * typed search term, an unknown name, a value out of range) is answered
     * from the database and never stored, which is slower for that one caller
     * and correct for everybody.
     *
     * Whole numbers, with the largest value that still counts as one: page and
     * paging sizes, the status/active flags the lists filter on, and the
     * parent/position ids the menus ask for.
     */
    private const COUNTS = [
        'paginate'     => 1,
        // How many random rows a rail asks for: the home page's flash sale and
        // the product page's related products both send 8.
        'rand'         => 100,
        'active'       => 1,
        'published'    => 1,
        // The footer's featured-categories list (FrontendFooterComponent).
        'is_featured'  => 1,
        'page'         => 10000,
        'per_page'     => 1000,
        'limit'        => 1000,
        'review_limit' => 1000,
        'status'       => 100,
        'position'     => 1000,
        'parent_id'    => 1000000,
        // The adviser quiz's budget in taka (AdviserQuiz::BUDGETS).
        'budget'       => 5000,
    ];

    /** Slugs, sort columns and the collection kinds - a short identifier each. */
    private const TOKENS = [
        'order_column', 'order_type', 'order_by', 'sort_by', 'type', 'tag',
        'category', 'slug', 'brand_slug', 'concern', 'origin', 'kind',
        // The adviser quiz's skin type (AdviserQuiz::SKIN_WEIGHTS).
        'skin',
    ];

    /** The price slider. */
    private const PRICES = ['min_price', 'max_price'];

    /** The listing page's facet ticks, sent as a JSON list of ids. */
    private const LISTS = ['brand', 'variation'];

    /**
     * Client-only flags the server never reads. `vuex=false` rides along with
     * the hero carousels (HomeBannerComponent) and the big promotion strip: it
     * tells the Vuex store not to commit the rows. Without it here the busiest
     * requests on the home page would be answered uncached.
     */
    private const FLAGS = ['vuex'];

    public function handle(Request $request, Closure $next, int $seconds = 120, string $scope = 'anonymous'): Response
    {
        if (!$this->cacheable($request, $scope === 'shared')) {
            return $next($request);
        }

        $key = $this->key($request);

        // A request we cannot key safely: answer it, store nothing.
        if ($key === null) {
            return $next($request);
        }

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

    private function cacheable(Request $request, bool $sameForEveryone): bool
    {
        // POST only for the listing endpoints that read with it
        // (category-wise-products); the route decides which those are.
        if (!in_array($request->method(), ['GET', 'HEAD', 'POST'], true)) {
            return false;
        }

        return $sameForEveryone || blank($request->bearerToken());
    }

    /** Null when this request must not be stored under any key. */
    private function key(Request $request): ?string
    {
        $name = $this->name($request);

        if ($name === null) {
            return null;
        }

        return self::slot(
            (int) Cache::get(self::VERSION_KEY, 1),
            $name,
            (string) $request->header('x-localization', ''),
        );
    }

    /**
     * What the request asks for, in the bounded shape a copy is filed under:
     * the method, the route, its slug or id, and the whitelisted inputs. Null
     * when the request carries anything that must not be stored.
     */
    private function name(Request $request): ?string
    {
        $parameters = $this->routeParameters($request);
        $inputs     = $this->inputs($request);

        if ($parameters === null || $inputs === null) {
            return null;
        }

        return implode('|', [
            $request->method(),
            (string) ($request->route()?->uri() ?? $request->path()),
            $parameters,
            $inputs,
        ]);
    }

    /**
     * The one recipe for a copy's key. handle() files under it and held()
     * looks under it, so the two can never come to disagree.
     */
    private static function slot(int $version, string $name, string $localization): string
    {
        return 'public-api:' . $version . ':' . sha1(implode('|', [$name, $localization, app()->getLocale()]));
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
     * A copy is filed under the route and the whitelisted inputs, not under
     * the raw URI, so each URI is put through the router first - the way its
     * API request went - and named by the same name(). A URI no route
     * answers, or one whose inputs handle() would refuse to store, is simply
     * not held.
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
        try {
            $slots  = self::slotsFor($uris, $localizations);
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

    /**
     * Drops the copies held for anonymous GETs of these request URIs, so the
     * next request builds a fresh one. For the scheduled warm-up
     * (storefront:warm), which keeps the storefront's first-load answers
     * ready: a copy it found still held would otherwise run out a minute
     * later with nobody asking for a new one. Never throws.
     *
     * @param  string[] $uris
     * @param  string[] $localizations
     */
    public static function forget(array $uris, array $localizations = ['']): void
    {
        try {
            $slots = self::slotsFor($uris, $localizations);

            if ($slots !== []) {
                Cache::deleteMultiple(array_keys($slots));
            }
        } catch (\Throwable $e) {
            // The copy simply runs out on its own.
        }
    }

    /**
     * [slot => uri] for anonymous GETs of these request URIs: each URI is put
     * through the router, the way its API request went, and named by the same
     * name() handle() files under. A URI no route answers, or one whose inputs
     * handle() would refuse to store, has no slot.
     *
     * @param  string[] $uris
     * @param  string[] $localizations
     * @return array<string, string>
     */
    private static function slotsFor(array $uris, array $localizations): array
    {
        $slots   = [];
        $version = (int) Cache::get(self::VERSION_KEY, 1);
        $self    = new self();
        $routes  = app('router')->getRoutes();

        foreach ($uris as $uri) {
            try {
                $request = Request::create((string) $uri, 'GET');
                $route   = $routes->match($request);
                $request->setRouteResolver(fn () => $route);

                $name = $self->name($request);
            } catch (\Throwable $e) {
                $name = null;
            }

            if ($name === null) {
                continue;
            }

            foreach ($localizations as $localization) {
                $slots[self::slot($version, $name, (string) $localization)] = $uri;
            }
        }

        return $slots;
    }

    /**
     * The slug or id in the path. Each one names a row - a slug that matches
     * nothing answers 404 and a 404 is never stored - so these are bounded by
     * the catalogue itself.
     */
    private function routeParameters(Request $request): ?string
    {
        $parameters = $request->route()?->originalParameters() ?? [];
        $parts      = [];

        foreach ($parameters as $name => $value) {
            if ($value === null) {
                continue;
            }

            if (!is_scalar($value) || strlen((string) $value) > 200) {
                return null;
            }

            $parts[] = $name . '=' . $value;
        }

        sort($parts);

        return implode('&', $parts);
    }

    /** The query string and, for the listing POST, the body. */
    private function inputs(Request $request): ?string
    {
        $parts = [];

        foreach ($request->all() as $name => $value) {
            // The storefront holds its unused filters as null or an empty
            // array and sends them with the rest; they are no filter at all.
            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            if (!is_scalar($value)) {
                return null;
            }

            $normalised = $this->normalise((string) $name, (string) $value);

            if ($normalised === null) {
                return null;
            }

            $parts[] = $name . '=' . $normalised;
        }

        sort($parts);

        return implode('&', $parts);
    }

    private function normalise(string $name, string $value): ?string
    {
        if (isset(self::COUNTS[$name])) {
            return ctype_digit($value) && (int) $value <= self::COUNTS[$name] ? (string) (int) $value : null;
        }

        if (in_array($name, self::PRICES, true)) {
            return is_numeric($value) && (float) $value >= 0 && (float) $value <= 10000000
                ? (string) (float) $value
                : null;
        }

        if (in_array($name, self::TOKENS, true)) {
            return preg_match('/^[A-Za-z0-9_.\-]{1,120}$/', $value) === 1 ? $value : null;
        }

        if (in_array($name, self::LISTS, true)) {
            return $this->facet($value);
        }

        if (in_array($name, self::FLAGS, true)) {
            return in_array($value, ['0', '1', 'true', 'false'], true) ? $value : null;
        }

        // A typed search term (name, search) and anything else: not stored.
        return null;
    }

    /**
     * The ticked brands ('["3","7"]') or variations ('[{"attribute":1,
     * "option":5}]'), as one sorted string so the same ticks in another order
     * read the same copy. Ids only: nothing else is a tick the page can send.
     */
    private function facet(string $value): ?string
    {
        $decoded = json_decode($value, true);

        if (!is_array($decoded) || count($decoded) > 50) {
            return null;
        }

        $entries = [];

        foreach ($decoded as $entry) {
            if (is_int($entry) || (is_string($entry) && ctype_digit($entry))) {
                $entries[] = (string) (int) $entry;

                continue;
            }

            if (!is_array($entry) || count($entry) > 4) {
                return null;
            }

            $pair = [];

            foreach ($entry as $part => $id) {
                if (!is_string($part) || !preg_match('/^[a-z_]{1,20}$/', $part)) {
                    return null;
                }

                if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                    return null;
                }

                $pair[] = $part . ':' . (int) $id;
            }

            sort($pair);
            $entries[] = implode(',', $pair);
        }

        sort($entries);

        return implode(';', $entries);
    }
}
