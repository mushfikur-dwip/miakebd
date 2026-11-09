<?php

namespace Tests\Feature;

use App\Enums\Status;
use App\Models\MenuSection;
use App\Models\Page;
use App\Support\TrustPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * About us, Legal and Support are the pages answer engines read to decide
 * whether a shop is real: who runs it, how to reach it, what the terms are.
 *
 * On 2026-11-03 all three were live and empty (14-18 words each: the title
 * and the footer line), while every shop ChatGPT, Perplexity and Google AI
 * Mode ranked above Suglow published exactly that. TrustPages writes the
 * content from the facts the rest of the site already states, and only
 * into pages that are blank, so a page the owner wrote in Admin -> Pages
 * is never overwritten.
 */
class TrustPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://suglow.com']);
    }

    private function page(string $slug, ?string $body, ?string $title = null): Page
    {
        return Page::create([
            'title'           => $title ?? ucfirst(str_replace('-', ' ', $slug)),
            'slug'            => $slug,
            'description'     => $body,
            'menu_section_id' => MenuSection::firstOrCreate(['name' => 'Footer'])->id,
            'status'          => Status::ACTIVE,
        ]);
    }

    /** The page as a reader (or a crawler) sees it: tags gone, whitespace collapsed. */
    private function text(?string $html): string
    {
        return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5));
    }

    private function body(string $slug): string
    {
        return $this->text(Page::query()->where('slug', $slug)->value('description'));
    }

    public function test_blank_trust_pages_receive_the_shop_facts(): void
    {
        $this->page('about-us', '');
        $this->page('legal', '<p><br></p>');
        $this->page('support', null);

        $this->assertSame(['about-us', 'legal', 'support'], TrustPages::fillBlank());

        $about = $this->body('about-us');
        $this->assertStringContainsString('Shop No. 52, Level 1, RAMC Shopping Complex', $about);
        $this->assertStringContainsString('Prime Medical College Gate, Badarganj Road', $about);
        $this->assertStringContainsString('South Korea, Japan, Malaysia, Thailand and Indonesia', $about);
        $this->assertStringContainsString('Kuala Lumpur', $about);
        $this->assertStringContainsString('01709786330', $about);
        $this->assertStringContainsString('রংপুর', $about, 'the Bangla section names Rangpur');

        $legal = $this->body('legal');
        $this->assertStringContainsString('7 days', $legal);
        $this->assertStringContainsString('cash on delivery', strtolower($legal));
        $this->assertStringContainsString('Bangladeshi Taka', $legal);

        $support = $this->body('support');
        $this->assertStringContainsString('01709786330', $support);
        $this->assertStringContainsString('1 to 3 days', $support);
        $this->assertStringContainsString('href="https://suglow.com/stores"', (string) Page::query()->where('slug', 'support')->value('description'));
    }

    public function test_a_page_the_owner_wrote_is_left_alone(): void
    {
        $this->page('about-us', '<p>Our own story.</p>');

        $this->assertSame([], TrustPages::fillBlank());
        $this->assertSame('<p>Our own story.</p>', Page::query()->where('slug', 'about-us')->value('description'));
    }

    public function test_a_missing_page_is_not_invented(): void
    {
        $this->page('support', '');

        $this->assertSame(['support'], TrustPages::fillBlank());
        $this->assertSame(1, Page::query()->count());
    }

    public function test_filling_twice_changes_nothing_the_second_time(): void
    {
        $this->page('about-us', '');
        TrustPages::fillBlank();
        $first = Page::query()->where('slug', 'about-us')->value('description');

        $this->assertSame([], TrustPages::fillBlank());
        $this->assertSame($first, Page::query()->where('slug', 'about-us')->value('description'));
    }

    public function test_the_filled_about_page_reaches_crawlers_with_its_own_description(): void
    {
        $this->page('about-us', '', 'About us');
        TrustPages::fillBlank();

        $html = $this->get('/page/about-us')->assertOk()->getContent();

        preg_match('/<meta name="description" content="([^"]*)">/', $html, $description);
        $this->assertStringContainsString('Rangpur', html_entity_decode($description[1] ?? '', ENT_QUOTES | ENT_HTML5));

        preg_match('/<div id="prerender"(.*?)(?=<div id="app-end")/s', explode('<body>', $html)[1] ?? '', $block);
        $this->assertStringContainsString('Prime Medical College Gate', $this->text($block[1] ?? ''));
        $this->assertStringContainsString('href="https://suglow.com/stores"', $block[1] ?? '');
    }

    public function test_the_migration_fills_the_blank_pages(): void
    {
        $this->page('legal', '');
        $this->page('about-us', '<p>Our own story.</p>');

        $migration = include base_path('database/migrations/2026_11_03_000002_fill_blank_trust_pages.php');
        $migration->up();

        $this->assertStringContainsString('7 days', $this->body('legal'));
        $this->assertSame('Our own story.', $this->body('about-us'));
    }

    /**
     * What the live pages actually held on 2026-11-03: the page's own title
     * typed into the editor (About us as a centred heading, Legal and Support
     * as a paragraph) and nothing else. The first migration rightly refused to
     * overwrite "content", but a body that only repeats the title says nothing.
     */
    public function test_a_body_that_only_repeats_the_title_counts_as_blank(): void
    {
        $this->page('about-us', '<h1 class="ql-align-center">About us</h1><p class="ql-align-center"><br></p><p><br></p>', 'About us');
        $this->page('legal', '<p>Legal</p>', 'Legal');
        $this->page('support', '<p>Support</p>', 'Support');

        $this->assertSame(['about-us', 'legal', 'support'], TrustPages::fillBlank());

        $this->assertStringContainsString('Prime Medical College Gate', $this->body('about-us'));
        $this->assertStringContainsString('7 days', $this->body('legal'));
        $this->assertStringContainsString('01709786330', $this->body('support'));
    }

    public function test_a_body_with_any_other_words_is_kept(): void
    {
        $this->page('about-us', '<h1>About us</h1><p>We opened in 2021.</p>', 'About us');

        $this->assertSame([], TrustPages::fillBlank());
        $this->assertSame('<h1>About us</h1><p>We opened in 2021.</p>', Page::query()->where('slug', 'about-us')->value('description'));
    }

    public function test_the_follow_up_migration_fills_title_only_pages(): void
    {
        $this->page('legal', '<p>Legal</p>', 'Legal');

        $migration = include base_path('database/migrations/2026_11_03_000003_fill_title_only_trust_pages.php');
        $migration->up();

        $this->assertStringContainsString('7 days', $this->body('legal'));
    }
}
