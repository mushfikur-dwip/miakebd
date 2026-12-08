<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Currency;
use App\Models\User;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Settings → Cookies: the On/Off switch for the storefront cookie pop-up.
 *
 * The owner asked on 2026-11-10 for the pop-up to stop showing at once and
 * for a switch to bring it back. The live store has no row for the switch,
 * so a missing value must read as Off: that is what hides the pop-up the
 * moment the release is unzipped, with no migration and nothing to click.
 */
class CookiePopupSettingTest extends TestCase
{
    use RefreshDatabase;

    private const SUMMARY = 'We use cookies to keep your cart, remember your preferences, and understand how you use suglow.com so we can improve your shopping experience.';

    protected function setUp(): void
    {
        parent::setUp();

        $currencyId = Currency::create([
            'name' => 'Taka', 'symbol' => '৳', 'code' => 'BDT', 'is_cryptocurrency' => Ask::NO,
        ])->id;

        // Every group the storefront settings read. The cookies group holds
        // exactly what the live store holds today: the page and the summary.
        foreach ([
            'company' => ['company_name', 'company_email', 'company_calling_code', 'company_phone', 'company_country_code', 'company_address'],
            'site' => ['site_date_format', 'site_time_format', 'site_default_timezone', 'site_default_language', 'site_android_app_link', 'site_ios_app_link', 'site_copyright', 'site_digit_after_decimal_point', 'site_phone_verification', 'site_email_verification', 'site_language_switch', 'site_online_payment_gateway', 'site_cash_on_delivery'],
            'shipping_setup' => ['shipping_setup_method', 'shipping_setup_flat_rate_wise_cost', 'shipping_setup_area_wise_default_cost'],
            'otp' => ['otp_type', 'otp_digit_limit', 'otp_expire_time'],
            'social_media' => ['social_media_facebook', 'social_media_instagram', 'social_media_twitter', 'social_media_youtube'],
            'notification' => ['notification_fcm_api_key', 'notification_fcm_auth_domain', 'notification_fcm_project_id', 'notification_fcm_storage_bucket', 'notification_fcm_messaging_sender_id', 'notification_fcm_app_id', 'notification_fcm_measurement_id', 'notification_fcm_public_vapid_key'],
        ] as $group => $keys) {
            Settings::group($group)->set(array_fill_keys($keys, null));
        }
        Settings::group('site')->set([
            'site_default_currency' => $currencyId,
            'site_default_currency_symbol' => '৳',
            'site_currency_position' => 5,
        ]);
        Settings::group('theme')->set(['theme_logo' => '', 'theme_footer_logo' => '', 'theme_favicon_logo' => '']);
        Settings::group('cookies')->set([
            'cookies_details_page_id' => '3',
            'cookies_summary' => self::SUMMARY,
        ]);
    }

    private function staff(): void
    {
        Permission::findOrCreate('settings', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user = User::create([
            'name' => 'Owner', 'username' => 'owner', 'email' => 'owner@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $user->givePermissionTo('settings');
        Sanctum::actingAs($user);
    }

    /** What the storefront reads, through both doors: the API and the page's inlined settings. */
    private function assertStorefrontStatus(int $expected): void
    {
        $this->getJson('/api/frontend/setting')->assertOk()
            ->assertJsonPath('data.cookies_popup_status', $expected);

        $html = $this->get('/')->assertOk()->getContent();
        preg_match('/window\.__BOOT_SETTING__ = (.*?);<\/script>/s', $html, $matches);
        $this->assertNotEmpty($matches, 'The storefront shell must inline its settings.');
        $boot = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($expected, $boot['cookies_popup_status']);
    }

    private function storedStatus(): mixed
    {
        return Settings::group('cookies')->get('cookies_popup_status');
    }

    public function test_a_store_that_never_saved_the_switch_has_the_pop_up_off(): void
    {
        $this->staff();
        $this->assertDatabaseMissing('settings', ['key' => 'cookies_popup_status']);

        $this->getJson('/api/admin/setting/cookies')->assertOk()
            ->assertJsonPath('data.cookies_popup_status', Activity::DISABLE)
            ->assertJsonPath('data.cookies_summary', self::SUMMARY);
        $this->assertStorefrontStatus(Activity::DISABLE);
    }

    public function test_switching_it_on_reaches_the_storefront_past_the_cached_settings(): void
    {
        $this->staff();
        // A shopper's visit caches the anonymous settings answer first.
        $this->getJson('/api/frontend/setting')->assertOk()
            ->assertJsonPath('data.cookies_popup_status', Activity::DISABLE);

        $this->putJson('/api/admin/setting/cookies', [
            'cookies_popup_status' => Activity::ENABLE,
            'cookies_details_page_id' => 3,
            'cookies_summary' => self::SUMMARY,
        ])->assertOk()->assertJsonPath('data.cookies_popup_status', Activity::ENABLE);

        $this->assertEquals(Activity::ENABLE, $this->storedStatus());
        $this->assertStorefrontStatus(Activity::ENABLE);
    }

    public function test_switching_it_off_saves_without_a_page_or_summary(): void
    {
        $this->staff();
        Settings::group('cookies')->set(['cookies_popup_status' => Activity::ENABLE]);

        $this->putJson('/api/admin/setting/cookies', [
            'cookies_popup_status' => Activity::DISABLE,
            'cookies_details_page_id' => null,
            'cookies_summary' => '',
        ])->assertOk()->assertJsonPath('data.cookies_popup_status', Activity::DISABLE);

        $this->assertEquals(Activity::DISABLE, $this->storedStatus());
        $this->assertStorefrontStatus(Activity::DISABLE);
    }

    public function test_switching_it_on_still_needs_the_page_and_the_summary(): void
    {
        $this->staff();

        $response = $this->putJson('/api/admin/setting/cookies', [
            'cookies_popup_status' => Activity::ENABLE,
            'cookies_details_page_id' => null,
            'cookies_summary' => '',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['cookies_details_page_id', 'cookies_summary'])
            ->assertJsonMissingValidationErrors(['cookies_popup_status']);

        // The owner reads these, so no "when cookies popup status is 5".
        $this->assertSame('Choose the cookies details page before turning the pop-up on.', $response->json('errors.cookies_details_page_id.0'));
        $this->assertSame('Write the cookies summary before turning the pop-up on.', $response->json('errors.cookies_summary.0'));
        $this->assertNull($this->storedStatus());
        $this->assertStorefrontStatus(Activity::DISABLE);
    }

    public function test_the_switch_takes_only_on_or_off(): void
    {
        $this->staff();
        $page = ['cookies_details_page_id' => 3, 'cookies_summary' => self::SUMMARY];

        $this->putJson('/api/admin/setting/cookies', $page)
            ->assertStatus(422)->assertJsonValidationErrors(['cookies_popup_status']);
        $this->putJson('/api/admin/setting/cookies', $page + ['cookies_popup_status' => 1])
            ->assertStatus(422)->assertJsonValidationErrors(['cookies_popup_status']);

        $this->assertNull($this->storedStatus());
    }

    public function test_a_value_stored_as_text_still_reads_as_on(): void
    {
        // Settings come back as strings when they were saved from form data.
        Settings::group('cookies')->set(['cookies_popup_status' => '5']);

        $this->assertStorefrontStatus(Activity::ENABLE);
    }
}
