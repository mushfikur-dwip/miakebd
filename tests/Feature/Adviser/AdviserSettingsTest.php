<?php

namespace Tests\Feature\Adviser;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Currency;
use App\Models\User;
use App\Support\Adviser\AdviserSettings;
use App\Support\Adviser\Waiter;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The adviser's switch, name and greeting (Admin -> AI Helper, 2026-12-05),
 * and the staff-only request-ceiling probe.
 *
 * The mascot ships switched off: a store that deploys this and never opens
 * the page must look exactly as it did. Her name is the owner's to choose,
 * so it lives in settings and nowhere in the code but as a starting value.
 */
class AdviserSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const KEYS = ['adviser_status', 'adviser_name_bn', 'adviser_name_en', 'adviser_greeting_bn', 'adviser_greeting_en'];

    protected function setUp(): void
    {
        parent::setUp();

        $currencyId = Currency::create([
            'name' => 'Taka', 'symbol' => '৳', 'code' => 'BDT', 'is_cryptocurrency' => Ask::NO,
        ])->id;

        // Every group the storefront settings read (as CookiePopupSettingTest).
        // The adviser group is left out on purpose: a store that never saved it.
        foreach ([
            'company' => ['company_name', 'company_email', 'company_calling_code', 'company_phone', 'company_country_code', 'company_address'],
            'site' => ['site_date_format', 'site_time_format', 'site_default_timezone', 'site_default_language', 'site_android_app_link', 'site_ios_app_link', 'site_copyright', 'site_digit_after_decimal_point', 'site_phone_verification', 'site_email_verification', 'site_language_switch', 'site_online_payment_gateway', 'site_cash_on_delivery'],
            'shipping_setup' => ['shipping_setup_method', 'shipping_setup_flat_rate_wise_cost', 'shipping_setup_area_wise_default_cost'],
            'otp' => ['otp_type', 'otp_digit_limit', 'otp_expire_time'],
            'social_media' => ['social_media_facebook', 'social_media_instagram', 'social_media_twitter', 'social_media_youtube'],
            'notification' => ['notification_fcm_api_key', 'notification_fcm_auth_domain', 'notification_fcm_project_id', 'notification_fcm_storage_bucket', 'notification_fcm_messaging_sender_id', 'notification_fcm_app_id', 'notification_fcm_measurement_id', 'notification_fcm_public_vapid_key'],
            'cookies' => ['cookies_details_page_id', 'cookies_summary'],
        ] as $group => $keys) {
            Settings::group($group)->set(array_fill_keys($keys, null));
        }
        Settings::group('site')->set([
            'site_default_currency' => $currencyId,
            'site_default_currency_symbol' => '৳',
            'site_currency_position' => 5,
        ]);
        Settings::group('theme')->set(['theme_logo' => '', 'theme_footer_logo' => '', 'theme_favicon_logo' => '']);
    }

    private function staff(string $permission = 'settings'): void
    {
        Permission::findOrCreate('settings', 'sanctum');
        Permission::findOrCreate($permission, 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::create([
            'name' => 'Owner', 'username' => 'owner-' . $permission, 'email' => $permission . '@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $user->givePermissionTo($permission);
        Sanctum::actingAs($user);
    }

    private function valid(array $over = []): array
    {
        return $over + [
            'adviser_status'      => Activity::ENABLE,
            'adviser_name_bn'     => 'মীরা',
            'adviser_name_en'     => 'Mira',
            'adviser_greeting_bn' => 'আমি মীরা। কী খুঁজছেন?',
            'adviser_greeting_en' => 'I am Mira. What are you looking for?',
        ];
    }

    /** The Waiter the probe would sleep through, recording instead. */
    private function fakeWaiter(): object
    {
        $waiter = new class extends Waiter {
            public array $waited = [];

            public function wait(int $seconds): void
            {
                $this->waited[] = $seconds;
            }
        };
        $this->app->instance(Waiter::class, $waiter);

        return $waiter;
    }

    public function test_an_install_that_never_saved_the_group_is_off(): void
    {
        $this->assertDatabaseMissing('settings', ['key' => 'adviser_status']);

        $settings = AdviserSettings::forStorefront([]);

        $this->assertSame(self::KEYS, array_keys($settings));
        $this->assertSame(Activity::DISABLE, $settings['adviser_status']);
        $this->assertSame('আভা', $settings['adviser_name_bn']);
        $this->assertSame('Abha', $settings['adviser_name_en']);
        $this->assertNotSame('', $settings['adviser_greeting_bn']);
        $this->assertNotSame('', $settings['adviser_greeting_en']);

        $this->getJson('/api/frontend/setting')->assertOk()
            ->assertJsonPath('data.adviser_status', Activity::DISABLE)
            ->assertJsonPath('data.adviser_name_en', 'Abha');
    }

    public function test_null_and_blank_values_fall_back_to_the_starting_ones(): void
    {
        $this->assertSame(AdviserSettings::forStorefront([]), AdviserSettings::forStorefront(array_fill_keys(self::KEYS, null)));

        $settings = AdviserSettings::forStorefront(['adviser_status' => '5', 'adviser_name_en' => '   ', 'adviser_name_bn' => 'মীরা']);

        // Settings come back from the table as strings.
        $this->assertSame(Activity::ENABLE, $settings['adviser_status']);
        $this->assertSame('Abha', $settings['adviser_name_en']);
        $this->assertSame('মীরা', $settings['adviser_name_bn']);

        $this->assertSame(Activity::DISABLE, AdviserSettings::forStorefront(['adviser_status' => 'yes'])['adviser_status']);
    }

    public function test_she_is_never_introduced_as_a_doctor(): void
    {
        foreach (AdviserSettings::DEFAULTS as $value) {
            $this->assertDoesNotMatchRegularExpression('/\bdoctor\b|dermatologist|ডাক্তার|ডক্টর/iu', (string) $value);
        }
        $this->assertStringContainsString('AI', AdviserSettings::DEFAULTS['adviser_greeting_en']);
        $this->assertStringContainsString('AI', AdviserSettings::DEFAULTS['adviser_greeting_bn']);
    }

    public function test_reading_twice_in_one_request_is_safe(): void
    {
        Settings::group('adviser')->set($this->valid());

        $first  = AdviserSettings::all();
        $second = AdviserSettings::all();

        $this->assertSame($first, $second);
        $this->assertSame('Mira', $second['adviser_name_en']);
        $this->assertSame(Activity::ENABLE, AdviserSettings::status($second));
    }

    public function test_staff_with_settings_read_the_switch_and_the_figures(): void
    {
        $this->staff();
        $this->postJson('/api/frontend/adviser/event', ['event' => 'panel_opened'])->assertNoContent();

        $this->getJson('/api/admin/adviser')->assertOk()
            ->assertJsonPath('data.settings.adviser_status', Activity::DISABLE)
            ->assertJsonPath('data.settings.adviser_name_bn', 'আভা')
            ->assertJsonPath('data.figures.today.panel_opened', 1)
            ->assertJsonPath('data.figures.last_30.buy_now', 0);
    }

    public function test_saving_reaches_the_storefront(): void
    {
        $this->staff();
        // A visit caches the settings answer first.
        $this->getJson('/api/frontend/setting')->assertOk()->assertJsonPath('data.adviser_status', Activity::DISABLE);

        $this->putJson('/api/admin/adviser', $this->valid())->assertOk()
            ->assertJsonPath('data.settings.adviser_status', Activity::ENABLE)
            ->assertJsonPath('data.settings.adviser_name_en', 'Mira')
            ->assertJsonStructure(['data' => ['settings', 'figures' => ['today', 'last_7', 'last_30']]]);

        $this->getJson('/api/frontend/setting')->assertOk()
            ->assertJsonPath('data.adviser_status', Activity::ENABLE)
            ->assertJsonPath('data.adviser_name_bn', 'মীরা')
            ->assertJsonPath('data.adviser_greeting_en', 'I am Mira. What are you looking for?');

        $html = $this->get('/')->assertOk()->getContent();
        preg_match('/window\.__BOOT_SETTING__ = (.*?);<\/script>/s', $html, $matches);
        $this->assertSame(Activity::ENABLE, json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR)['adviser_status']);
    }

    public function test_switching_off_keeps_her_name(): void
    {
        $this->staff();
        $this->putJson('/api/admin/adviser', $this->valid())->assertOk();
        $this->patchJson('/api/admin/adviser', $this->valid(['adviser_status' => Activity::DISABLE]))->assertOk()
            ->assertJsonPath('data.settings.adviser_status', Activity::DISABLE)
            ->assertJsonPath('data.settings.adviser_name_en', 'Mira');
    }

    public function test_staff_without_settings_are_refused(): void
    {
        $this->staff('products');

        $this->getJson('/api/admin/adviser')->assertForbidden();
        $this->putJson('/api/admin/adviser', $this->valid())->assertForbidden();
        $this->getJson('/api/admin/adviser/probe?seconds=1')->assertForbidden();

        $this->assertDatabaseMissing('settings', ['key' => 'adviser_status']);
    }

    public function test_a_long_name_an_empty_greeting_or_an_odd_status_is_refused(): void
    {
        $this->staff();

        $this->putJson('/api/admin/adviser', $this->valid(['adviser_name_en' => str_repeat('a', 31)]))
            ->assertStatus(422)->assertJsonValidationErrors('adviser_name_en');
        $this->putJson('/api/admin/adviser', $this->valid(['adviser_greeting_bn' => '']))
            ->assertStatus(422)->assertJsonValidationErrors('adviser_greeting_bn');
        $this->putJson('/api/admin/adviser', $this->valid(['adviser_greeting_en' => str_repeat('a', 201)]))
            ->assertStatus(422)->assertJsonValidationErrors('adviser_greeting_en');
        $this->putJson('/api/admin/adviser', $this->valid(['adviser_status' => 7]))
            ->assertStatus(422)->assertJsonValidationErrors('adviser_status');
    }

    public function test_the_probe_waits_what_was_asked_and_never_more_than_40_seconds(): void
    {
        $this->staff();
        $waiter = $this->fakeWaiter();

        $this->getJson('/api/admin/adviser/probe?seconds=30')->assertOk()->assertJsonPath('data.asked', 30);
        $this->getJson('/api/admin/adviser/probe?seconds=999')->assertOk()->assertJsonPath('data.asked', 40);
        $this->getJson('/api/admin/adviser/probe?seconds=-3')->assertOk()->assertJsonPath('data.asked', 0);
        $this->getJson('/api/admin/adviser/probe?seconds=abc')->assertOk()->assertJsonPath('data.asked', 0);

        $this->assertSame([30, 40, 0, 0], $waiter->waited);
        $this->assertIsInt($this->getJson('/api/admin/adviser/probe')->assertOk()->json('data.waited_ms'));
    }
}
