<?php

namespace Tests\Feature;

use App\Http\Resources\SettingResource;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The pictures on the empty cart, empty wishlist, "nothing here yet", 403 and
 * 404 screens come from the shop settings (SettingResource) and live in
 * public/images/art. They replaced the install's stock art - a grey 367 KB
 * box GIF among it - so a missing file would show a broken image on every one
 * of those screens. Pinned: each address handed out is a file that ships.
 */
class BrandArtTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The real resource also reads the three theme records and their media.
        Settings::group('theme')->set([
            'theme_logo' => '', 'theme_footer_logo' => '', 'theme_favicon_logo' => '',
        ]);
    }

    private function settings(): array
    {
        // Every value the resource reads, left empty: only the fixed picture
        // addresses matter here.
        preg_match_all('/\$this->info\[([\'"])([a-z0-9_]+)\1\]/', file_get_contents(app_path('Http/Resources/SettingResource.php')), $m);

        return (new SettingResource(array_fill_keys(array_unique($m[2]), null)))->toArray(request());
    }

    public function test_the_empty_and_error_screens_use_the_shops_own_art(): void
    {
        $settings = $this->settings();

        foreach ([
            'image_cart'     => '/images/art/empty-cart.webp',
            'image_wishlist' => '/images/art/empty-wishlist.webp',
            'not_found'      => '/images/art/nothing-here.webp',
            'image_403'      => '/images/art/403.webp',
            'image_404'      => '/images/art/404.webp',
        ] as $key => $path) {
            $this->assertStringEndsWith($path, $settings[$key], "$key no longer points at the shop's art");
        }
    }

    public function test_every_picture_the_settings_hand_out_exists(): void
    {
        foreach (['image_cart', 'image_wishlist', 'not_found', 'image_403', 'image_404'] as $key) {
            $path = parse_url($this->settings()[$key], PHP_URL_PATH);

            $this->assertFileExists(public_path(ltrim($path, '/')), "$key points at a file that does not ship");
        }
    }

    /**
     * The six sign-in / sign-up pages share AuthArtComponent (2026-10-24):
     * a Higgsfield photograph per variant. New file names, not auth.webp, so
     * the CDN cannot keep serving the old picture.
     */
    public function test_every_auth_page_shows_the_shared_art_and_its_photos_ship(): void
    {
        $art = file_get_contents(resource_path('js/components/frontend/auth/AuthArtComponent.vue'));

        foreach (['auth-signin.webp', 'auth-signup.webp'] as $file) {
            $this->assertStringContainsString('"' . $file . '"', $art);
            $this->assertFileExists(public_path('images/art/' . $file), "images/art/$file does not ship");
        }

        foreach ([
            'LoginComponent'                => 'signin',
            'ForgotPasswordComponent'       => 'signin',
            'ForgotPasswordVerifyComponent' => 'signin',
            'ResetPasswordComponent'        => 'signin',
            'SignupComponent'               => 'signup',
            'SignupVerifyComponent'         => 'signup',
        ] as $page => $variant) {
            $vue = file_get_contents(resource_path("js/components/frontend/auth/$page.vue"));

            $this->assertStringContainsString('<AuthArtComponent variant="' . $variant . '" />', $vue, "$page lost its art panel");
            $this->assertStringContainsString('components: { AuthArtComponent', $vue, "$page does not register AuthArtComponent");
        }
    }

    /** PaymentComponent's pictures for cash on delivery and the wallet. */
    public function test_the_payment_step_pictures_ship(): void
    {
        $component = file_get_contents(resource_path('js/components/frontend/checkout/payment/PaymentComponent.vue'));

        foreach (['cash-on-delivery-hd.webp', 'wallet-hd.webp'] as $file) {
            $this->assertStringContainsString('/images/payment/' . $file, $component);
            $this->assertFileExists(public_path('images/payment/' . $file), "images/payment/$file does not ship");
        }
    }

    /**
     * The adviser mascot (2026-12-05): eight short clips and eight stills in
     * the chat panel's portrait, one small face on the launcher. The clips
     * are fetched on a phone connection while a shopper is typing, so their
     * size is part of the feature: 60 KB each at most, under 300 KB for all.
     */
    public function test_every_mascot_pose_ships_and_stays_small(): void
    {
        $js    = file_get_contents(resource_path('js/services/adviser/adviserArt.js'));
        $total = 0;

        foreach (['idle', 'hello', 'noting', 'thinking', 'found', 'celebrate', 'handover', 'caring'] as $pose) {
            $this->assertStringContainsString('"' . $pose . '"', $js, "adviserArt.js does not know the $pose clip");

            $file = public_path("images/art/mascot-$pose.mp4");
            $this->assertFileExists($file, "the $pose clip does not ship");
            $this->assertLessThanOrEqual(60 * 1024, filesize($file), "the $pose clip is over 60 KB");
            $total += filesize($file);
        }

        $this->assertLessThan(300 * 1024, $total, 'the eight clips together are over 300 KB');

        foreach (['idle', 'noting', 'thinking', 'found', 'celebrate', 'handover', 'caring', 'oops'] as $pose) {
            $this->assertStringContainsString('"' . $pose . '"', $js, "adviserArt.js does not know the $pose still");

            $file = public_path("images/art/mascot-$pose.webp");
            $this->assertFileExists($file, "the $pose still does not ship");
            $this->assertLessThanOrEqual(40 * 1024, filesize($file), "the $pose still is over 40 KB");
        }

        $this->assertStringContainsString('"mascot-launcher.webp"', $js);
        $this->assertFileExists(public_path('images/art/mascot-launcher.webp'));
        $this->assertLessThanOrEqual(12 * 1024, filesize(public_path('images/art/mascot-launcher.webp')), 'the launcher face is over 12 KB');
    }
}
