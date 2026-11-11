<?php

namespace Tests\Feature;

use App\Enums\AnalyticSection;
use App\Enums\Status;
use App\Models\Analytic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * When the Meta and TikTok pixel scripts are fetched (2026-11-12).
 *
 * Both used to start as soon as the page had loaded. On the home page they
 * were two thirds of the time a phone could not answer a tap while the page
 * was starting, and the only error in the browser's console. They now wait for
 * the visitor's first touch, key or mouse movement, or ten seconds
 * (resources/views/partials/pixel-start.blade.php; the waiting itself is
 * tested in tests/js/pixelStart.test.js, which runs that same file). These
 * tests hold the page to printing that helper, once, where the two snippets
 * can reach it, and to the snippets using it.
 */
class PixelStartTest extends TestCase
{
    use RefreshDatabase;

    private const META = '1234567890123456';
    private const TIKTOK = 'DAS4C9RC77U88MSO82I0';
    private const PHONE = 'Mozilla/5.0 (Linux; Android 13; SM-A145F) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36';

    private function squash(string $text): string
    {
        return trim(preg_replace('/\s+/', ' ', $text));
    }

    /** The helper as its file holds it: everything but the Blade comment. */
    private function helper(): string
    {
        return $this->squash(preg_replace('/\{\{--.*?--\}\}/s', '', file_get_contents(resource_path('views/partials/pixel-start.blade.php'))));
    }

    private function home(): string
    {
        return $this->squash($this->get('/')->assertOk()->getContent());
    }

    public function test_the_page_prints_the_helper_once_ahead_of_both_pixels(): void
    {
        config(['services.meta_pixel.id' => self::META, 'services.tiktok_pixel.id' => self::TIKTOK]);

        $html = $this->home();

        $this->assertSame(1, substr_count($html, 'window.__pixelStart ='));
        // Word for word the file the JavaScript tests run, told to wait.
        $this->assertMatchesRegularExpression(
            '/window\.__pixelStart = \( ?' . preg_quote($this->helper(), '/') . ' ?\)\(window, document, true\);/',
            $html
        );

        $helper = strpos($html, 'window.__pixelStart =');
        $this->assertLessThan(strpos($html, 'connect.facebook.net'), $helper, 'before the Meta snippet');
        $this->assertLessThan(strpos($html, 'TiktokAnalyticsObject'), $helper, 'before the TikTok snippet');
    }

    public function test_either_pixel_alone_brings_the_helper(): void
    {
        config(['services.meta_pixel.id' => self::META]);
        $this->assertSame(1, substr_count($this->home(), 'window.__pixelStart ='), 'Meta alone');

        config(['services.meta_pixel.id' => null, 'services.tiktok_pixel.id' => self::TIKTOK]);
        $this->assertSame(1, substr_count($this->home(), 'window.__pixelStart ='), 'TikTok alone');
    }

    public function test_a_page_without_a_pixel_of_ours_prints_no_helper(): void
    {
        $this->assertStringNotContainsString('__pixelStart', $this->home(), 'no pixel at all');

        // Pasted into Admin -> Analytics: those snippets load themselves, and
        // the shell prints neither its own copy nor the helper.
        config(['services.meta_pixel.id' => self::META, 'services.tiktok_pixel.id' => self::TIKTOK]);
        $analytic = Analytic::create(['name' => 'Pixels', 'status' => Status::ACTIVE]);
        $analytic->analyticSections()->create([
            'name'    => 'head',
            'section' => AnalyticSection::HEAD,
            'data'    => "<script>fbq('init', '" . self::META . "');ttq.load('" . self::TIKTOK . "');ttq.page();</script>",
        ]);

        $this->assertStringNotContainsString('__pixelStart', $this->home(), 'both pasted in Analytics');
    }

    /** No tracker of any kind on /rate/{order}/{token} - nor what would start one. */
    public function test_the_rate_page_prints_no_helper(): void
    {
        config(['services.meta_pixel.id' => self::META, 'services.tiktok_pixel.id' => self::TIKTOK]);

        $rate = $this->withHeaders(['User-Agent' => self::PHONE])->get('/rate/1/' . str_repeat('a1', 16))->assertOk()->getContent();

        $this->assertStringNotContainsString('__pixelStart', $rate);
    }

    /**
     * PIXELS_WAIT_FOR_VISITOR=false in .env puts both pixels back on the old
     * timing (with the load) without a release, should an ad account ever
     * need it.
     */
    public function test_waiting_for_the_visitor_can_be_switched_off(): void
    {
        config(['services.meta_pixel.id' => self::META, 'services.pixels.wait_for_visitor' => false]);

        $html = $this->home();

        $this->assertStringContainsString(')(window, document, false);', $html);
        $this->assertStringNotContainsString(')(window, document, true);', $html);
    }

    public function test_the_switches_read_what_env_holds(): void
    {
        $services = file_get_contents(config_path('services.php'));

        $this->assertStringContainsString("env('PIXELS_WAIT_FOR_VISITOR', true)", $services);
        $this->assertStringContainsString("env('META_PIXEL_AUTO_EVENTS', false)", $services);
        $this->assertTrue(config('services.pixels.wait_for_visitor'), 'waits unless told otherwise');
        $this->assertFalse(config('services.meta_pixel.auto_events'), 'Meta listens to no taps unless told otherwise');
    }
}
