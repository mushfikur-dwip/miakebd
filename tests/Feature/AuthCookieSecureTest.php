<?php

namespace Tests\Feature;

use App\Support\AuthCookie;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * The 90-day sign-in cookie must never travel over plain HTTP.
 *
 * Its Secure flag used to come from $request->secure() or
 * SESSION_SECURE_COOKIE - an env value that was only ever written down as a
 * recommendation and is still unset - and no proxy is trusted, so
 * $request->secure() reflects nothing but the scheme PHP itself sees. If
 * anything ever reaches PHP over http (a CDN terminating TLS, a hit before
 * the redirect), the token was handed out without the flag and a later
 * plain-HTTP request would carry it in clear for 90 days.
 *
 * It is now Secure anywhere but local development, and the env value can
 * still force it either way.
 */
class AuthCookieSecureTest extends TestCase
{
    private function overPlainHttp(): Request
    {
        return Request::create('http://suglow.com/api/auth/login', 'POST');
    }

    private function asEnvironment(string $environment): void
    {
        $this->app->instance('env', $environment);
    }

    public function test_the_token_cookie_is_secure_in_production_even_over_http(): void
    {
        $this->asEnvironment('production');
        config(['session.secure' => null]);

        $this->assertTrue(AuthCookie::make($this->overPlainHttp(), 'plain-text-token')->isSecure());
        $this->assertTrue(AuthCookie::forget($this->overPlainHttp())->isSecure(), 'logout must clear the same cookie');
    }

    public function test_local_development_still_gets_a_cookie_over_http(): void
    {
        $this->asEnvironment('local');
        config(['session.secure' => null]);

        $this->assertFalse(AuthCookie::make($this->overPlainHttp(), 'plain-text-token')->isSecure());
    }

    /**
     * `SESSION_SECURE_COOKIE=` with nothing after it reads as an empty string,
     * not null - a line someone adds to the .env without filling it in. That
     * is not a decision to hand the token out in clear.
     */
    public function test_an_empty_env_line_is_not_read_as_a_no(): void
    {
        $this->asEnvironment('production');
        config(['session.secure' => '']);

        $this->assertTrue(AuthCookie::make($this->overPlainHttp(), 'plain-text-token')->isSecure());
    }

    public function test_the_env_value_still_decides_when_it_is_set(): void
    {
        $this->asEnvironment('production');
        config(['session.secure' => false]);
        $this->assertFalse(AuthCookie::make($this->overPlainHttp(), 'plain-text-token')->isSecure());

        $this->asEnvironment('local');
        config(['session.secure' => true]);
        $this->assertTrue(AuthCookie::make($this->overPlainHttp(), 'plain-text-token')->isSecure());
    }
}
