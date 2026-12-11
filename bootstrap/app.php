<?php

use App\Http\Middleware\ApiKeyMiddleware;
use App\Http\Middleware\CachePublicResponse;
use App\Http\Middleware\FlushPublicResponses;
use App\Http\Middleware\Idempotent;
use App\Http\Middleware\CaptureMetaClickIds;
use App\Http\Middleware\CaptureTikTokClickId;
use App\Http\Middleware\EnsureBranchAccess;
use App\Http\Middleware\EnsureNotInstalled;
use App\Http\Middleware\EnsureStaff;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\Installed;
use App\Http\Middleware\localization;
use App\Http\Middleware\RunOverdueTasks;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\AuthenticateWithBasicAuth;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Auth\Middleware\RedirectIfAuthenticated;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Illuminate\Http\Middleware\SetCacheHeaders;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Session\Middleware\AuthenticateSession;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withEvents(discover: false)
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Applied to every response, web and API alike. See the class for what
        // each header is for and why there is no CSP yet.
        $middleware->append([
            SecurityHeaders::class,
            // Keeps the Meta outbox, product feed and sitemap going when the
            // server's cron is not running. Works after the response is sent.
            RunOverdueTasks::class,
        ]);
        // Page loads only: saves Meta's ad-click and browser ids as cookies so
        // a sale is still credited to its ad when the pixel script is blocked.
        // QueueLandingEvents reports the landing page's PageView/ViewContent
        // from the server, after the response - see App\Support\LandingEvents.
        $middleware->web(append: [
            // /public/product/x -> /product/x, 301. See the class.
            \App\Http\Middleware\RedirectPublicPrefix::class,
            CaptureMetaClickIds::class,
            CaptureTikTokClickId::class,
            \App\Http\Middleware\QueueLandingEvents::class,
        ]);
        // The sign-in token travels in an HttpOnly cookie for the shop's own
        // JavaScript (App\Support\AuthCookie); this copies it into the
        // Authorization header Sanctum reads, before any route middleware.
        $middleware->api(prepend: [
            \App\Http\Middleware\AuthTokenFromCookie::class,
        ]);
        // Meta's and TikTok's own cookies, read by their pixels in the browser
        // and by the Conversions/Events APIs on the server. Encrypting them
        // would make both see gibberish. They hold ad ids, nothing of ours.
        // The auth cookie is a Sanctum token, itself a random secret that is
        // only ever compared by hash; the web group must not try to decrypt it.
        $middleware->encryptCookies(except: ['_fbc', '_fbp', '_ttp', CaptureTikTokClickId::COOKIE, \App\Support\AuthCookie::NAME]);
        $middleware->validateCsrfTokens(
            except: [
                '/payment/sslcommerz/*',
                '/payment/paytm/*',
                '/payment/cashfree/*',
                '/payment/phonepe/*',
            ]
        );
        $middleware->alias([
            'auth' => Authenticate::class,
            'auth.basic' => AuthenticateWithBasicAuth::class,
            'auth.session' => AuthenticateSession::class,
            'cache.headers' => SetCacheHeaders::class,
            'can' => Authorize::class,
            'guest' => RedirectIfAuthenticated::class,
            'password.confirm' => RequirePassword::class,
            'precognitive' => HandlePrecognitiveRequests::class,
            'permission' => PermissionMiddleware::class,
            'signed' => ValidateSignature::class,
            'throttle' => ThrottleRequests::class,
            'verified' => EnsureEmailIsVerified::class,
            'apiKey' => ApiKeyMiddleware::class,
            'localization' => localization::class,
            'installed' => Installed::class,
            'not-installed' => EnsureNotInstalled::class,
            'active' => EnsureUserIsActive::class,
            'staff' => EnsureStaff::class,
            'branch' => EnsureBranchAccess::class,
            'cache.public' => CachePublicResponse::class,
            'flush.public' => FlushPublicResponses::class,
            'idempotent' => Idempotent::class,

        ]);
    })
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['auth:sanctum']],
    )
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->renderable(function (Throwable $e, Request $request) {
            if ($request->expectsJson()) {
                if ($e instanceof UnauthorizedException) {
                    return response()->json([
                        'success' => false,
                        'message' => 'User does not have the right permissions.',
                    ], 403);
                }

                if ($e instanceof ModelNotFoundException) {
                    return response()->json([
                        'success' => false,
                        'message' => 'No query results for model.',
                    ], 404);
                }

                if ($e instanceof MethodNotAllowedHttpException) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Method not supported for the route.',
                    ], 405);
                }

                if ($e instanceof NotFoundHttpException) {
                    return response()->json([
                        'success' => false,
                        'message' => 'The specified URL cannot be found.',
                    ], 404);
                }

                if ($e instanceof HttpException) {
                    return response()->json([
                        'success' => false,
                        'message' => $e->getMessage() ?: 'HTTP error.',
                    ], $e->getStatusCode());
                }

                if ($e instanceof QueryException) {
                    return response()->json([
                        'success' => false,
                        'message' => 'A database error occurred.',
                        'error' => config('app.debug') ? $e->getMessage() : null,
                    ], 422);
                }
            }
        });

        // A page that does not exist - a removed product, a renamed category,
        // an old link - used to get Laravel's bare "Not Found" page: no header,
        // no search, no way back into the shop. It now gets the storefront's
        // own 404 (still a 404 status, marked noindex). API calls, uploads and
        // file-like probes keep the plain response; any failure while building
        // the page falls back to it too.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->expectsJson()
                || !in_array($request->method(), ['GET', 'HEAD'], true)
                || $request->is('api/*')
                || $request->is('storage/*')
                || \App\Support\StorefrontPaths::looksLikeFile($request->path())) {
                return null;
            }

            try {
                return app(\App\Http\Controllers\Frontend\RootController::class)->notFound();
            } catch (\Throwable $ignored) {
                return null;
            }
        });
    })->create();
