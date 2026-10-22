<?php

use Laravel\Sanctum\Sanctum;

return [

    /*
    |--------------------------------------------------------------------------
    | Stateful Domains
    |--------------------------------------------------------------------------
    |
    | Requests from the following domains / hosts will receive stateful API
    | authentication cookies. Typically, these should include your local
    | and production domains which access your API via a frontend SPA.
    |
    */

    'stateful' => explode(',', env('SANCTUM_STATEFUL_DOMAINS', sprintf(
        '%s%s',
        'localhost,localhost:3000,127.0.0.1,127.0.0.1:8000,::1',
        Sanctum::currentApplicationUrlWithPort()
    ))),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Guards
    |--------------------------------------------------------------------------
    |
    | This array contains the authentication guards that will be checked when
    | Sanctum is trying to authenticate a request. If none of these guards
    | are able to authenticate the request, Sanctum will use the bearer
    | token that's present on an incoming request for authentication.
    |
    */

    'guard' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Expiration Minutes
    |--------------------------------------------------------------------------
    |
    | This value controls the number of minutes until an issued token will be
    | considered expired. If this value is null, personal access tokens do
    | not expire. This won't tweak the lifetime of first-party sessions.
    |
    */

    // Left at null so this release changes nothing: setting a lifetime
    // immediately invalidates every token older than it, which signs out the
    // whole customer base at once. That is a decision to make deliberately,
    // not a side effect of a stock deploy. Put SANCTUM_TOKEN_EXPIRATION in
    // .env when you are ready - 43200 is thirty days - and every token
    // currently in the wild stops working from that moment.
    'expiration' => env('SANCTUM_TOKEN_EXPIRATION'),

    /*
    |--------------------------------------------------------------------------
    | Idle Expiration Minutes
    |--------------------------------------------------------------------------
    |
    | A token that has not been used for this long is refused and deleted
    | (App\Support\TokenIdle). Unlike 'expiration' this never signs out
    | anyone who is actually using the site: a customer who comes back within
    | 90 days, or a staff member who works within 14, keeps their session. A
    | token copied out of a lost phone stops working on its own. 0 turns a
    | limit off.
    |
    */

    'idle' => [
        'staff'    => (int) env('SANCTUM_STAFF_IDLE_MINUTES', 14 * 24 * 60),
        'customer' => (int) env('SANCTUM_CUSTOMER_IDLE_MINUTES', 90 * 24 * 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Sanctum Middleware
    |--------------------------------------------------------------------------
    |
    | When authenticating your first-party SPA with Sanctum you may need to
    | customize some of the middleware Sanctum uses while processing the
    | request. You may change the middleware listed below as required.
    |
    */

    'middleware' => [
        'verify_csrf_token' => App\Http\Middleware\VerifyCsrfToken::class,
        'encrypt_cookies' => App\Http\Middleware\EncryptCookies::class,
    ],

];
