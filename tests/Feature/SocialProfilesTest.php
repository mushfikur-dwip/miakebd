<?php

namespace Tests\Feature;

use App\Enums\Status;
use App\Models\User;
use App\Support\SiteSchema;
use App\Support\SocialProfiles;
use Dipokhalder\EnvEditor\EnvEditor;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The links in Admin -> Settings -> Social Media feed the Organization
 * schema's sameAs, which is how answer engines connect the Facebook page's
 * followers and recommendations to suglow.com.
 *
 * A Facebook *share* link (facebook.com/share/<code>/) is a redirect meant
 * for a person in a browser: a crawler fetching it gets HTTP 400, so the
 * page never gets tied to the shop. Measured 2026-11-03: the live setting
 * was exactly such a link, and the Instagram field was empty although the
 * page's intro names the account.
 */
class SocialProfilesTest extends TestCase
{
    use RefreshDatabase;

    private const SHARE_LINK = 'https://www.facebook.com/share/1Ng2pYXPBw/';
    private const PAGE       = 'https://www.facebook.com/suglow01';
    private const INSTAGRAM  = 'https://www.instagram.com/suglow00';
    private const YOUTUBE    = 'https://www.youtube.com/@suglow01';

    protected function setUp(): void
    {
        parent::setUp();

        // Saving settings in the admin panel clears caches and may touch the
        // .env editor; both are mocked so the local files stay untouched.
        $this->mock(EnvEditor::class, function ($mock) {
            $mock->shouldReceive('getValue')->with('DEMO')->andReturn(false);
            $mock->shouldReceive('addData')->with(\Mockery::type('array'))->andReturnNull();
        });
        Artisan::shouldReceive('call')->with('optimize:clear')->andReturn(0);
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

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'social_media_facebook'  => self::PAGE,
            'social_media_youtube'   => self::YOUTUBE,
            'social_media_instagram' => '',
            'social_media_twitter'   => '',
            'social_media_tiktok'    => '',
        ];
    }

    public function test_a_facebook_share_link_is_not_listed_as_a_profile(): void
    {
        Settings::group('social_media')->set([
            'social_media_facebook' => self::SHARE_LINK,
            'social_media_youtube'  => self::YOUTUBE,
        ]);

        $this->assertSame([self::YOUTUBE], SiteSchema::sameAs());
    }

    public function test_a_facebook_page_address_is_a_profile(): void
    {
        Settings::group('social_media')->set(['social_media_facebook' => self::PAGE]);

        $this->assertSame([self::PAGE], SiteSchema::sameAs());
    }

    public function test_the_admin_form_refuses_a_share_link(): void
    {
        $this->staff();

        $this->putJson('/api/admin/setting/social-media', $this->payload(['social_media_facebook' => self::SHARE_LINK]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('social_media_facebook');
    }

    public function test_the_admin_form_accepts_the_page_address(): void
    {
        $this->staff();

        $this->putJson('/api/admin/setting/social-media', $this->payload())->assertOk();

        $this->assertSame(self::PAGE, Settings::group('social_media')->get('social_media_facebook'));
    }

    public function test_repair_turns_the_known_share_link_into_the_page_and_adds_instagram(): void
    {
        Settings::group('social_media')->set([
            'social_media_facebook'  => self::SHARE_LINK,
            'social_media_instagram' => '',
        ]);

        $this->assertSame(['social_media_facebook', 'social_media_instagram'], SocialProfiles::repair());

        $this->assertSame(self::PAGE, Settings::group('social_media')->get('social_media_facebook'));
        $this->assertSame(self::INSTAGRAM, Settings::group('social_media')->get('social_media_instagram'));
        $this->assertSame([self::PAGE, self::INSTAGRAM], SiteSchema::sameAs());
    }

    public function test_repair_leaves_profiles_the_owner_typed_alone(): void
    {
        Settings::group('social_media')->set([
            'social_media_facebook'  => 'https://www.facebook.com/SuglowOfficial',
            'social_media_instagram' => 'https://www.instagram.com/suglow.official',
        ]);

        $this->assertSame([], SocialProfiles::repair());

        $this->assertSame('https://www.facebook.com/SuglowOfficial', Settings::group('social_media')->get('social_media_facebook'));
        $this->assertSame('https://www.instagram.com/suglow.official', Settings::group('social_media')->get('social_media_instagram'));
    }

    public function test_repair_does_not_add_instagram_beside_someone_elses_facebook_page(): void
    {
        Settings::group('social_media')->set([
            'social_media_facebook'  => 'https://www.facebook.com/SuglowOfficial',
            'social_media_instagram' => '',
        ]);

        $this->assertSame([], SocialProfiles::repair());
        $this->assertSame('', (string) Settings::group('social_media')->get('social_media_instagram'));
    }

    public function test_repair_does_nothing_on_an_install_without_social_settings(): void
    {
        $this->assertSame([], SocialProfiles::repair());

        $this->assertDatabaseMissing('settings', ['key' => 'social_media_facebook']);
        $this->assertDatabaseMissing('settings', ['key' => 'social_media_instagram']);
    }

    public function test_the_migration_repairs_the_live_setting(): void
    {
        Settings::group('social_media')->set([
            'social_media_facebook'  => self::SHARE_LINK,
            'social_media_instagram' => null,
        ]);

        $migration = include base_path('database/migrations/2026_11_03_000001_canonical_social_profile_links.php');
        $migration->up();

        $this->assertSame(self::PAGE, Settings::group('social_media')->get('social_media_facebook'));
        $this->assertSame(self::INSTAGRAM, Settings::group('social_media')->get('social_media_instagram'));
    }
}
