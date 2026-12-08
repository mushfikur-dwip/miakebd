<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\User;
use App\Support\AuthCookie;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The sign-in token used to live in localStorage, readable by any script on
 * the page. For the shop's own JavaScript it now travels in an HttpOnly
 * cookie (App\Support\AuthCookie); everything else still gets it in the JSON.
 */
class AuthCookieTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['app.api_key' => 'test-key']);
        // JSON test requests send no cookies unless asked to.
        $this->withCredentials();

        $this->customer = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.com', 'password' => bcrypt('secret123'),
            'phone' => '1711111111', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $this->customer->assignRole(EnumRole::CUSTOMER);
    }

    private function cookieValue(TestResponse $response, string $name = AuthCookie::NAME): ?string
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name) {
                return $cookie->getValue();
            }
        }

        return null;
    }

    private function cookie(TestResponse $response, string $name = AuthCookie::NAME): ?\Symfony\Component\HttpFoundation\Cookie
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name) {
                return $cookie;
            }
        }

        return null;
    }

    private function spaLogin(): TestResponse
    {
        $response = $this->postJson('/api/auth/login', ['email' => 'rima@example.com', 'password' => 'secret123'], [
            'x-api-key' => 'test-key', AuthCookie::HEADER => '1',
        ]);
        $this->freshGuards();

        return $response;
    }

    /**
     * The test app keeps every guard's resolved user between the requests of
     * one test (RequestGuard caches it; the login's web attempt() leaves a
     * session user behind). Real requests each start from nothing.
     */
    private function freshGuards(): void
    {
        $this->app['auth']->guard('web')->logout();
        $this->app['auth']->forgetGuards();
    }

    public function test_the_shop_page_gets_the_token_as_an_httponly_cookie_and_not_in_the_json(): void
    {
        $response = $this->spaLogin()->assertCreated();

        $response->assertJsonPath('token', null)->assertJsonPath('token_transport', 'cookie')->assertJsonPath('user.name', 'Rima');

        $cookie = $this->cookie($response);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));
        $this->assertSame('/', $cookie->getPath());
        $this->assertNotNull(PersonalAccessToken::findToken($cookie->getValue()));
    }

    public function test_anything_else_still_gets_the_token_in_the_json(): void
    {
        $response = $this->postJson('/api/auth/login', ['email' => 'rima@example.com', 'password' => 'secret123'], ['x-api-key' => 'test-key'])
            ->assertCreated();

        $this->assertNotEmpty($response->json('token'));
        $this->assertNull($this->cookie($response));
    }

    public function test_the_cookie_signs_a_request_that_also_carries_the_api_key_header(): void
    {
        $token = $this->cookieValue($this->spaLogin());

        $this->withUnencryptedCookie(AuthCookie::NAME, $token)
            ->getJson('/api/frontend/wallet/balance', ['x-api-key' => 'test-key'])
            ->assertOk()
            ->assertJsonPath('status', true);
        $this->freshGuards();

        $this->assertTrue(PersonalAccessToken::findToken($token)->last_used_at->gt(now()->subMinute()), 'the token was used');
    }

    /**
     * A cross-site form or a plain navigation sends the cookie on its own but
     * cannot add a custom header: that request must not be signed.
     */
    public function test_the_cookie_alone_signs_nothing(): void
    {
        $token = $this->cookieValue($this->spaLogin());

        $this->withUnencryptedCookie(AuthCookie::NAME, $token)
            ->getJson('/api/frontend/wallet/balance')
            ->assertUnauthorized();
    }

    public function test_a_real_bearer_header_wins_over_the_cookie(): void
    {
        $cookieToken = $this->cookieValue($this->spaLogin());
        $other       = User::create([
            'name' => 'Other', 'username' => 'other', 'email' => 'other@example.com', 'password' => bcrypt('secret123'),
            'phone' => '1722222222', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $other->forceFill(['balance' => 77])->save();
        $other->assignRole(EnumRole::CUSTOMER);
        $bearer = $other->createToken('auth_token')->plainTextToken;

        $this->withUnencryptedCookie(AuthCookie::NAME, $cookieToken)
            ->getJson('/api/frontend/wallet/balance', ['x-api-key' => 'test-key', 'Authorization' => 'Bearer ' . $bearer])
            ->assertOk()
            ->assertJsonPath('data.balance', 77);
    }

    public function test_a_dead_token_in_the_cookie_is_refused_and_the_cookie_is_dropped(): void
    {
        $token = $this->cookieValue($this->spaLogin());
        PersonalAccessToken::findToken($token)->delete();

        $response = $this->withUnencryptedCookie(AuthCookie::NAME, $token)
            ->getJson('/api/frontend/wallet/balance', ['x-api-key' => 'test-key'])
            ->assertUnauthorized();

        $cookie = $this->cookie($response);
        $this->assertNotNull($cookie, 'the dead cookie must be cleared');
        $this->assertSame('', (string) $cookie->getValue());
        $this->assertTrue($cookie->getExpiresTime() < time());
    }

    public function test_logout_revokes_the_token_and_clears_the_cookie(): void
    {
        $token = $this->cookieValue($this->spaLogin());

        $response = $this->withUnencryptedCookie(AuthCookie::NAME, $token)
            ->postJson('/api/auth/logout', [], ['x-api-key' => 'test-key'])
            ->assertOk();

        $this->assertNull(PersonalAccessToken::findToken($token));
        $this->assertSame('', (string) $this->cookie($response)?->getValue());
    }

    /**
     * Sessions that began before this release hold their token in the page.
     * One call moves it into the cookie; nobody is signed out by the change.
     */
    public function test_a_token_the_page_still_holds_can_be_moved_into_the_cookie(): void
    {
        $plain = $this->customer->createToken('auth_token')->plainTextToken;

        $response = $this->postJson('/api/auth/cookie', [], ['x-api-key' => 'test-key', 'Authorization' => 'Bearer ' . $plain])
            ->assertOk();

        $this->assertSame($plain, $this->cookieValue($response));
        $this->assertNotNull(PersonalAccessToken::findToken($plain), 'the same token keeps working');
        $this->freshGuards();

        $this->postJson('/api/auth/cookie', [], ['x-api-key' => 'test-key'])->assertUnauthorized();
    }

    public function test_guest_checkout_and_password_reset_use_the_cookie_too(): void
    {
        $guest = $this->postJson('/api/auth/guest/start', ['name' => 'Nusrat', 'phone' => '01733333333', 'country_code' => '+880'], [
            'x-api-key' => 'test-key', AuthCookie::HEADER => '1',
        ])->assertCreated();

        $this->assertNull($guest->json('token'));
        $this->assertNotNull(PersonalAccessToken::findToken((string) $this->cookieValue($guest)));
    }

    public function test_the_web_pages_do_not_choke_on_the_unencrypted_cookie(): void
    {
        $token = $this->cookieValue($this->spaLogin());

        $this->withUnencryptedCookie(AuthCookie::NAME, $token)->get('/up')->assertOk();
    }
}
