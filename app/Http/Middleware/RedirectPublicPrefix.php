<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * /public/anything -> /anything, permanently.
 *
 * The web root's .htaccess rewrites every request into /public/ and does not
 * normalise a trailing slash, so a link copied with one - from Facebook,
 * WhatsApp or a directory listing - 301s to
 * https://suglow.com/public/product/..., which answers 200. Every storefront
 * page therefore exists twice: once at its real address and once under
 * /public/, where it canonicalises back to a third URL. Crawl budget is spent
 * on the mirror, and /public/ URLs can surface in the index with the shop's
 * own content.
 *
 * Decided deliberately NOT to fix in .htaccess (one wrong character there
 * takes the whole shop down) and NOT with a robots.txt Disallow (that would
 * stop Google ever seeing the redirect). This answers in PHP instead.
 *
 * The visible URL is read from REQUEST_URI, not from $request->path():
 * Symfony strips the /public base path off the path when SCRIPT_NAME is
 * /public/index.php, which is exactly the case on this host, so path() shows
 * no prefix at all even though the browser's address bar does.
 *
 * A redirect loop is impossible: the target can never start with /public/
 * again, because every leading /public segment is removed before it is built.
 */
class RedirectPublicPrefix
{
    private const PREFIX = '/public';

    public function handle(Request $request, Closure $next): Response
    {
        if (!in_array($request->method(), ['GET', 'HEAD'], true)) {
            return $next($request);
        }

        $uri  = (string) $request->server('REQUEST_URI', '');
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?: '');

        if (!self::isPrefixed($path)) {
            return $next($request);
        }

        while (self::isPrefixed($path)) {
            $path = substr($path, strlen(self::PREFIX));
        }

        $query  = (string) (parse_url($uri, PHP_URL_QUERY) ?: '');
        $target = ($path === '' ? '/' : $path) . ($query === '' ? '' : '?' . $query);

        // The configured site address, for the same reason the canonical uses
        // it: the one host this shop is indexed under.
        $site = rtrim((string) config('app.url'), '/') ?: $request->getSchemeAndHttpHost();

        return redirect()->to($site . $target, 301);
    }

    private static function isPrefixed(string $path): bool
    {
        return $path === self::PREFIX || str_starts_with($path, self::PREFIX . '/');
    }
}
