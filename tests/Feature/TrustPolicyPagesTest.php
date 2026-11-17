<?php

namespace Tests\Feature;

use App\Enums\Status;
use App\Models\MenuSection;
use App\Models\Page;
use App\Support\ProductSeoContent;
use App\Support\TrustPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * seo-ai-9: one short page per policy, with its answers marked up.
 *
 * /page/legal lumps the terms, the returns and the privacy notice into one
 * body, so an engine asked "what is Suglow's return policy" has no single
 * URL to cite. These three pages state one policy each, in the wording the
 * rest of the site already publishes, and carry the same questions and
 * answers as FAQPage data.
 */
class TrustPolicyPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://suglow.com']);
    }

    private function section(): int
    {
        return MenuSection::firstOrCreate(['name' => 'Legal'])->id;
    }

    private function legalPage(): Page
    {
        return Page::create([
            'title'           => 'Legal',
            'slug'            => 'legal',
            'description'     => TrustPages::html('legal'),
            'menu_section_id' => $this->section(),
            'status'          => Status::ACTIVE,
        ]);
    }

    private function text(string $html): string
    {
        return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
    }

    /** @return array<int,array<string,mixed>> every ld+json node on the page */
    private function nodes(string $html): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);

        $nodes = [];

        foreach ($matches[1] as $json) {
            $decoded = json_decode($json, true);
            foreach ($decoded['@graph'] ?? [$decoded] as $node) {
                $nodes[] = $node;
            }
        }

        return $nodes;
    }

    private function node(string $html, string $type): ?array
    {
        foreach ($this->nodes($html) as $node) {
            if (($node['@type'] ?? null) === $type) {
                return $node;
            }
        }

        return null;
    }

    public function test_a_policy_page_that_was_never_published_is_a_real_404(): void
    {
        $this->legalPage();

        $this->get('/page/return-policy')->assertNotFound();
    }

    public function test_the_three_policy_pages_are_published_from_the_sites_own_wording(): void
    {
        $this->legalPage();

        $this->assertSame(
            ['return-policy', 'delivery-charges-and-time', 'authenticity-guarantee'],
            TrustPages::publishGenerated()
        );

        $returns = $this->text((string) Page::query()->where('slug', 'return-policy')->value('description'));
        $this->assertStringContainsString(
            'You can return a product within ' . ProductSeoContent::RETURN_DAYS . ' days of delivery',
            $returns
        );
        $this->assertStringContainsString('Returns are free.', $returns);

        $delivery = $this->text((string) Page::query()->where('slug', 'delivery-charges-and-time')->value('description'));
        $this->assertStringContainsString('delivered in 1 to 3 days anywhere in Bangladesh', $delivery);
        $this->assertStringContainsString('৳130', $delivery, 'the charge comes from the shipping settings');

        $genuine = $this->text((string) Page::query()->where('slug', 'authenticity-guarantee')->value('description'));
        $this->assertStringContainsString('South Korea, Japan, Malaysia, Thailand and Indonesia', $genuine);
        $this->assertStringContainsString("manufacturer's batch code and expiry date", $genuine);
    }

    public function test_the_return_policy_page_marks_its_answers_up_as_a_faq(): void
    {
        $this->legalPage();
        TrustPages::publishGenerated();

        $html = $this->get('/page/return-policy')->assertOk()->getContent();

        $faq = $this->node($html, 'FAQPage');
        $this->assertNotNull($faq, 'the page publishes FAQPage data');
        $this->assertSame('https://suglow.com/page/return-policy#faq', $faq['@id']);

        $questions = collect($faq['mainEntity'])->keyBy('name');
        $this->assertTrue($questions->isNotEmpty());

        foreach ($questions as $name => $question) {
            $this->assertSame('Question', $question['@type']);
            $answer = $question['acceptedAnswer']['text'];
            $this->assertStringContainsString(
                $answer,
                $this->text($html),
                'every marked-up answer is visible on the page: ' . $name
            );
        }

        $page = $this->node($html, 'WebPage');
        $this->assertSame('https://suglow.com/page/return-policy#webpage', $page['@id']);
    }

    /**
     * Every question the page states must reach the markup, on all three
     * pages. visibleFaqs() matches the answer against the rendered body, so a
     * change to the way the body is escaped (an apostrophe, an entity, a
     * sanitiser) would drop answers one by one with nobody noticing: the test
     * above only asks that the answers it DOES publish are visible, which
     * stays true of an empty list.
     */
    public function test_a_generated_policy_page_marks_up_every_question_it_answers(): void
    {
        $this->legalPage();
        TrustPages::publishGenerated();

        foreach (array_keys(TrustPages::GENERATED) as $slug) {
            $expected = array_column(TrustPages::faqs($slug), 'question');
            $this->assertGreaterThanOrEqual(3, count($expected), $slug . ' states its policy as questions');

            $html = $this->get('/page/' . $slug)->assertOk()->getContent();
            $faq  = $this->node($html, 'FAQPage');

            $this->assertNotNull($faq, $slug . ' publishes FAQPage data');
            $this->assertSame(
                $expected,
                array_column($faq['mainEntity'], 'name'),
                $slug . ' marks up every question it answers, in order'
            );
        }
    }

    public function test_a_page_the_admin_wrote_is_never_replaced(): void
    {
        $this->legalPage();
        Page::create([
            'title'           => 'Our returns',
            'slug'            => 'return-policy',
            'description'     => '<p>Call the shop and we sort it out.</p>',
            'menu_section_id' => $this->section(),
            'status'          => Status::ACTIVE,
        ]);

        $written = TrustPages::publishGenerated();

        $this->assertNotContains('return-policy', $written);
        $this->assertSame(
            '<p>Call the shop and we sort it out.</p>',
            Page::query()->where('slug', 'return-policy')->value('description')
        );
    }

    public function test_a_blank_policy_page_is_filled_rather_than_duplicated(): void
    {
        $this->legalPage();
        Page::create([
            'title'           => 'Return Policy',
            'slug'            => 'return-policy',
            'description'     => '<p><br></p>',
            'menu_section_id' => $this->section(),
            'status'          => Status::ACTIVE,
        ]);

        $this->assertContains('return-policy', TrustPages::publishGenerated());
        $this->assertSame(1, Page::query()->where('slug', 'return-policy')->count());
        $this->assertStringContainsString(
            'Returns are free.',
            $this->text((string) Page::query()->where('slug', 'return-policy')->value('description'))
        );
    }

    public function test_the_command_publishes_the_pages_and_says_what_it_wrote(): void
    {
        $this->legalPage();

        $this->artisan('seo:trust-pages')
            ->expectsOutputToContain('return-policy')
            ->assertSuccessful();

        $this->assertSame(3, Page::query()->whereIn('slug', array_keys(TrustPages::GENERATED))->count());
    }

    public function test_the_crawler_html_links_the_policy_pages_from_every_cms_page(): void
    {
        $this->legalPage();
        TrustPages::publishGenerated();

        $html = $this->get('/page/legal')->assertOk()->getContent();

        $this->assertStringContainsString('https://suglow.com/page/return-policy', $html);
        $this->assertStringContainsString('https://suglow.com/page/delivery-charges-and-time', $html);
        $this->assertStringContainsString('https://suglow.com/page/authenticity-guarantee', $html);
    }

    public function test_the_policy_pages_reach_llms_txt_and_the_sitemap(): void
    {
        $this->legalPage();
        TrustPages::publishGenerated();

        $this->artisan('seo:llms')->assertSuccessful();
        $llms = (string) file_get_contents(public_path('llms.txt'));

        $this->assertStringContainsString('https://suglow.com/page/return-policy', $llms);
        $this->assertStringContainsString('https://suglow.com/page/authenticity-guarantee', $llms);

        $this->artisan('sitemap:generate')->assertSuccessful();
        $sitemap = (string) file_get_contents(public_path('sitemap.xml'));

        $this->assertStringContainsString('https://suglow.com/page/delivery-charges-and-time', $sitemap);
    }
}
