<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Http\Requests\PushNotificationRequest;
use App\Http\Requests\ThemeRequest;
use App\Logging\RedactSecrets;
use App\Models\Order;
use App\Models\User;
use App\Support\FacebookVideoLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The small, cheap guards from the 2026-10-22 security pass, pinned so they
 * cannot quietly go away: the CSP baseline, source maps off, raw SQL always
 * bound, the Facebook resolver fetching Facebook only, upload rules, log
 * redaction wired into the channels, and 404 on another customer's order.
 */
class SecurityBaselineTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_response_carries_the_csp_baseline(): void
    {
        $response = $this->get('/up')->assertOk();

        $this->assertSame("object-src 'none'; base-uri 'self'; frame-ancestors 'self'", $response->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('SAMEORIGIN', $response->headers->get('X-Frame-Options'));
    }

    public function test_the_build_ships_no_source_maps(): void
    {
        $this->assertMatchesRegularExpression('/sourcemap:\s*false/', File::get(base_path('vite.config.js')));
        $this->assertSame([], glob(public_path('build/assets/*.map')) ?: []);
    }

    /**
     * Every raw SQL string in app/ must be a constant with "?" bindings. A
     * variable interpolated into one is an injection waiting for an input.
     */
    public function test_raw_sql_never_interpolates_a_variable(): void
    {
        $pattern = '/\b(whereRaw|selectRaw|orderByRaw|havingRaw|groupByRaw|DB::raw|DB::statement|DB::select|DB::unprepared)\(\s*'
            . '(?:"(?:[^"\\\\]|\\\\.)*(?:\{\$|\$[a-zA-Z_])|\'(?:[^\'\\\\]|\\\\.)*\'\s*\.\s*\$|"(?:[^"\\\\]|\\\\.)*"\s*\.\s*\$|\$[a-zA-Z_]\w*\s*\.|\$[a-zA-Z_]\w*\s*\))/';

        $offenders = [];
        foreach (File::allFiles(app_path()) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            if (preg_match_all($pattern, $file->getContents(), $matches)) {
                $offenders[] = $file->getRelativePathname() . ': ' . implode(' | ', $matches[0]);
            }
        }

        $this->assertSame([], $offenders);
    }

    public function test_the_facebook_resolver_fetches_facebook_only(): void
    {
        Http::fake([
            'www.facebook.com/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
            '*'                  => Http::response('should never be asked', 200),
        ]);

        $this->assertNull(FacebookVideoLink::resolve('https://169.254.169.254/latest/meta-data/'));
        $this->assertNull(FacebookVideoLink::resolve('http://localhost/admin'));
        $this->assertNull(FacebookVideoLink::resolve('https://www.facebook.com/share/r/abc/'));

        Http::assertSentCount(1);
        Http::assertSent(fn(Request $request) => str_starts_with($request->url(), 'https://www.facebook.com/share/r/abc/'));

        $this->assertTrue(FacebookVideoLink::isFacebookUrl('https://m.facebook.com/reel/1/'));
        $this->assertTrue(FacebookVideoLink::isFacebookUrl('https://fb.watch/abc/'));
        $this->assertFalse(FacebookVideoLink::isFacebookUrl('https://facebook.com.evil.example/'));
        $this->assertFalse(FacebookVideoLink::isFacebookUrl('https://user@www.facebook.com/'));
        $this->assertFalse(FacebookVideoLink::isFacebookUrl('http://www.facebook.com/reel/1/'));
    }

    public function test_logo_and_notification_uploads_must_be_real_images(): void
    {
        foreach ((new ThemeRequest())->rules() as $field => $rules) {
            $this->assertContains('image', $rules, $field);
            $this->assertContains('max:2048', $rules, $field);
        }

        $image = (new PushNotificationRequest())->rules()['image'];
        $this->assertContains('image', $image);
        $this->assertContains('nullable', $image);
    }

    public function test_log_channels_redact_secrets(): void
    {
        $path = storage_path('logs/redact-test-' . uniqid() . '.log');

        try {
            config(['logging.channels.redact_test' => ['driver' => 'single', 'path' => $path, 'tap' => [RedactSecrets::class]]]);
            Log::channel('redact_test')->info('Checkout', ['password' => 'hunter2', 'order_id' => 12]);

            $line = File::get($path);
            $this->assertStringNotContainsString('hunter2', $line);
            $this->assertStringContainsString('[redacted]', $line);
            $this->assertStringContainsString('"order_id":12', $line);
        } finally {
            File::delete($path);
        }

        $this->assertContains(RedactSecrets::class, config('logging.channels.single.tap', []));
        $this->assertContains(RedactSecrets::class, config('logging.channels.daily.tap', []));
    }

    public function test_another_customers_order_is_a_404_not_an_empty_page(): void
    {
        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $users = [];
        foreach (['rima', 'nusrat'] as $slug) {
            $users[$slug] = User::create([
                'name' => $slug, 'username' => $slug, 'email' => $slug . '@example.com', 'password' => bcrypt('secret123'),
                'phone' => '17' . random_int(10000000, 99999999), 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
            ]);
            $users[$slug]->assignRole(EnumRole::CUSTOMER);
        }

        $order = Order::create([
            'user_id' => $users['rima']->id, 'subtotal' => 500, 'total' => 500, 'order_type' => OrderType::DELIVERY,
            'status' => OrderStatus::PENDING, 'payment_status' => PaymentStatus::UNPAID, 'order_datetime' => now(),
            'source' => 5, 'active' => Ask::YES, 'payment_method' => 1,
        ]);

        Sanctum::actingAs($users['nusrat']);
        $this->getJson('/api/frontend/order/show/' . $order->id)->assertNotFound();
        $this->postJson('/api/frontend/order/change-status/' . $order->id, ['status' => OrderStatus::CANCELED])->assertNotFound();
        $this->assertSame(OrderStatus::PENDING, (int) $order->fresh()->status);

        Sanctum::actingAs($users['rima']);
        $this->getJson('/api/frontend/order/show/' . $order->id)->assertOk()->assertJsonPath('data.id', $order->id);
    }
}
