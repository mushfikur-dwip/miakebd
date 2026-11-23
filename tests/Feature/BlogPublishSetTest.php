<?php

namespace Tests\Feature;

use App\Console\Commands\PublishBlogSet;
use App\Enums\Status;
use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\BlogTag;
use App\Support\BlogMetaResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BlogPublishSetTest extends TestCase
{
    use RefreshDatabase;

    private const REFERENCE_HOSTS = ['pubmed.ncbi.nlm.nih.gov', 'pmc.ncbi.nlm.nih.gov', 'www.ncbi.nlm.nih.gov', 'doi.org',
        'www.aad.org', 'www.bad.org.uk', 'dermnetnz.org', 'www.who.int', 'www.nhs.uk', 'my.clevelandclinic.org',
        'www.mayoclinic.org', 'europepmc.org'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://suglow.com']);
        Storage::fake('public');
    }

    /** The shipped files themselves: every article loads and follows the writing rules. */
    public function test_shipped_article_set_is_valid(): void
    {
        [$taxonomy, $posts] = PublishBlogSet::load(PublishBlogSet::directory());

        $this->assertCount(70, $posts);
        $this->assertCount(1, array_filter($posts, fn ($post) => $post['featured']));
        $slugs = array_column($posts, 'slug');
        $catalogue = ['https://suglow.com/product/', 'https://suglow.com/product-category/', 'https://suglow.com/brand/',
            'https://suglow.com/concern/', 'https://suglow.com/best/', 'https://suglow.com/product-type/',
            'https://suglow.com/korean-skincare', 'https://suglow.com/japanese-skincare', 'https://suglow.com/stores',
            'https://suglow.com/page/', 'https://suglow.com/blog', 'https://suglow.com/offers',
            'https://suglow.com/most-popular', 'https://suglow.com/product'];

        foreach ($posts as $post) {
            $slug = $post['slug'];
            $this->assertMatchesRegularExpression('/\p{Bengali}/u', $post['title'], "{$slug}: title is not Bangla");
            $this->assertLessThanOrEqual(65, mb_strlen($post['meta_title']), "{$slug}: meta_title too long");
            $this->assertLessThanOrEqual(170, mb_strlen($post['meta_description']), "{$slug}: meta_description too long");
            $this->assertNotNull($post['cover'], "{$slug}: cover missing");
            $this->assertLessThan(300 * 1024, filesize($post['cover']), "{$slug}: cover over 300 KB");
            $this->assertStringNotContainsString('<h1', $post['content'], "{$slug}: body must not carry an h1");
            $this->assertGreaterThanOrEqual(4, count(BlogMetaResolver::faqPairs($post['content'])), "{$slug}: FAQ block needs 4+ questions");
            $this->assertStringNotContainsString('ফর্সা', $post['content'], "{$slug}: no fairness claims");

            // Research references are the only links allowed off the shop, and
            // only inside the তথ্যসূত্র list at the end of the article.
            [$body, $references] = array_pad(preg_split('~<h2>তথ্যসূত্র</h2>~u', $post['content'], 2), 2, '');
            preg_match_all('~href="([^"]+)"~', $references, $refs);
            foreach ($refs[1] as $href) {
                $this->assertContains(parse_url($href, PHP_URL_HOST), self::REFERENCE_HOSTS, "{$slug}: reference host not allowed: {$href}");
            }

            preg_match_all('~href="([^"]+)"~', $body, $links);
            $products = 0;
            foreach ($links[1] as $href) {
                $this->assertTrue(collect($catalogue)->contains(fn ($prefix) => str_starts_with($href, $prefix)),
                    "{$slug}: link outside the shop: {$href}");
                if (preg_match('~^https://suglow\.com/blog/([a-z0-9-]+)$~', $href, $m)) {
                    $this->assertContains($m[1], $slugs, "{$slug}: links a missing article {$m[1]}");
                }
                $products += str_starts_with($href, 'https://suglow.com/product/') ? 1 : 0;
            }
            $this->assertGreaterThanOrEqual(3, $products, "{$slug}: suggests fewer than 3 Suglow products");
        }
    }

    public function test_publishes_taxonomy_posts_and_covers_once(): void
    {
        BlogCategory::create(['name' => 'test', 'slug' => 'test', 'description' => 'tests ok', 'status' => Status::ACTIVE]);

        $this->artisan('blog:publish-set')->assertSuccessful();

        $this->assertSame(70, BlogPost::published()->count());
        $this->assertSame(Status::INACTIVE, BlogCategory::where('slug', 'test')->value('status'));
        $this->assertSame(9, BlogCategory::where('status', Status::ACTIVE)->count());
        $this->assertSame(17, BlogTag::count());

        $post = BlogPost::where('slug', 'how-to-use-sunscreen')->firstOrFail();
        $this->assertSame('sun-care', $post->category->slug);
        $this->assertContains('sun-tan', $post->tags->pluck('slug')->all());
        $this->assertTrue($post->hasMedia('blog-post-cover'));
        $this->assertSame(PublishBlogSet::AUTHOR, $post->author_name);

        $featured = BlogPost::published()->orderByDesc('published_at')->first();
        $this->assertTrue($featured->is_featured);

        // A staff edit survives a second run, and nothing is duplicated.
        $post->update(['title' => 'Edited by staff']);
        $this->artisan('blog:publish-set')->assertSuccessful();
        $this->assertSame(70, BlogPost::count());
        $this->assertSame('Edited by staff', $post->fresh()->title);
        $this->assertCount(1, $post->fresh()->getMedia('blog-post-cover'));
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->artisan('blog:publish-set', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(0, BlogPost::count());
        $this->assertSame(0, BlogCategory::count());
    }

    public function test_article_page_carries_faq_structured_data(): void
    {
        $this->artisan('blog:publish-set')->assertSuccessful();

        $html = $this->get('/blog/how-to-use-sunscreen')->assertOk()->getContent();
        preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $html, $scripts);
        $graph = collect($scripts[1])->flatMap(fn ($json) => json_decode($json, true)['@graph'] ?? []);

        $faq = $graph->firstWhere('@type', 'FAQPage');
        $this->assertNotNull($faq);
        $this->assertGreaterThanOrEqual(4, count($faq['mainEntity']));
        $this->assertMatchesRegularExpression('/\p{Bengali}/u', $faq['mainEntity'][0]['name']);
        $this->assertSame('bn', $graph->firstWhere('@type', 'BlogPosting')['inLanguage']);
    }

    public function test_faq_pairs_read_questions_and_answers(): void
    {
        $html = '<p>Intro</p><div class="blog-faq"><h3>প্রশ্ন এক?</h3><p>উত্তর এক।</p><p>আরও।</p>'
            . '<h3>Empty?</h3><h3>প্রশ্ন দুই?</h3><p>উত্তর দুই।</p></div>';

        $this->assertSame([
            ['question' => 'প্রশ্ন এক?', 'answer' => 'উত্তর এক। আরও।'],
            ['question' => 'প্রশ্ন দুই?', 'answer' => 'উত্তর দুই।'],
        ], BlogMetaResolver::faqPairs($html));
        $this->assertSame([], BlogMetaResolver::faqPairs('<h3>No block?</h3><p>none</p>'));
    }
}
