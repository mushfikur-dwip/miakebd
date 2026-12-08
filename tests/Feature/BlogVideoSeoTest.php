<?php

namespace Tests\Feature;

use App\Enums\Status;
use App\Models\BlogPost;
use App\Models\BlogTag;
use App\Support\BlogMetaResolver;
use App\Support\BlogVideoSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BlogVideoSeoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://suglow.com']);
    }

    private function createPost(array $videos = []): BlogPost
    {
        return BlogPost::create([
            'title' => 'A simple evening routine', 'slug' => 'evening-routine',
            'content' => '<h2>Cleanse gently</h2><p>Use a gentle cleanser.</p>',
            'published_at' => now()->subDay(), 'status' => Status::ACTIVE,
            'videos' => $videos,
        ]);
    }

    private function video(array $override = []): array
    {
        return $override + [
            'url' => 'https://www.youtube.com/shorts/M7lc1UVf-VE',
            'aspect_ratio' => 'auto', 'title' => 'How to apply cleanser',
            'description' => 'A short cleansing demonstration.',
            'upload_date' => '2026-01-15',
            'transcript' => "Use gentle pressure.\nধীরে মুখ পরিষ্কার করুন।",
        ];
    }

    public function test_public_html_has_linked_video_schema_and_readable_transcript(): void
    {
        $post = $this->createPost([$this->video()]);
        $html = $this->get('/blog/evening-routine')->assertOk()->getContent();
        preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $html, $scripts);
        $graphs = collect($scripts[1])->flatMap(fn ($json) => json_decode($json, true)['@graph'] ?? []);
        $video = $graphs->firstWhere('@type', 'VideoObject');
        $article = $graphs->firstWhere('@type', 'BlogPosting');
        $this->assertSame($post->url . '#video-1', $video['@id']);
        $this->assertSame([['@id' => $video['@id']]], $article['video']);
        $this->assertSame('2026-01-15', substr($video['uploadDate'], 0, 10));
        $this->assertSame(['https://i.ytimg.com/vi/M7lc1UVf-VE/hqdefault.jpg'], $video['thumbnailUrl']);
        $this->assertSame('https://www.youtube-nocookie.com/embed/M7lc1UVf-VE', $video['embedUrl']);
        $this->assertArrayNotHasKey('contentUrl', $video);
        $this->assertStringContainsString('aspect-ratio:9/16', $html);
        $this->assertStringContainsString('id="video-1"', $html);
        preg_match('~<div id="prerender"(.*?)(?=<div id="app-end")~s', explode('<body>', $html)[1], $fallback);
        $this->assertStringContainsString('ধীরে মুখ পরিষ্কার করুন।', $fallback[1]);
        $this->assertStringContainsString('Use gentle pressure.', $fallback[1]);
        $this->assertStringContainsString('max-video-preview:-1', $html);
        $this->assertSame('Organization', $article['author']['@type']);
    }

    public function test_missing_video_metadata_does_not_invent_upload_date_or_thumbnail(): void
    {
        $post = $this->createPost([
            $this->video(['upload_date' => '']),
            $this->video(['url' => 'https://www.facebook.com/watch/?v=1234567890']),
            $this->video(['title' => '']),
        ]);
        $this->assertSame([], BlogVideoSchema::forPost($post));
        $html = $this->get('/blog/evening-routine')->assertOk()->getContent();
        $this->assertStringNotContainsString('"@type":"VideoObject"', $html);
        $this->assertStringContainsString('https://www.facebook.com/plugins/video.php', $html);
    }

    public function test_video_metadata_is_escaped_in_html_and_jsonld(): void
    {
        $this->createPost([$this->video([
            'description' => 'Less < than & "quoted"',
            'transcript' => '</script><script>alert("unsafe")</script><img src=x onerror=alert(1)>',
        ])]);
        $html = $this->get('/blog/evening-routine')->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert("unsafe")</script>', $html);
        $this->assertStringNotContainsString('<img src=x onerror=', $html);
        $this->assertStringContainsString('Less &lt; than &amp; &quot;quoted&quot;', $html);
    }

    public function test_schema_keeps_video_anchors_when_earlier_video_has_no_metadata(): void
    {
        $post = $this->createPost([$this->video(['title' => '']), $this->video()]);
        $nodes = BlogVideoSchema::forPost($post);
        $this->assertCount(1, $nodes);
        $this->assertSame($post->url . '#video-2', $nodes[0]['@id']);
    }

    public function test_real_author_and_concerns_describe_the_article(): void
    {
        $post = $this->createPost();
        $post->update(['author_name' => 'Ayesha']);
        $tag = BlogTag::create(['name' => 'Dry skin', 'slug' => 'dry-skin', 'status' => Status::ACTIVE]);
        $post->tags()->attach($tag);
        $article = BlogMetaResolver::postStructuredData($post->slug)['@graph'][0];
        $this->assertSame(['@type' => 'Person', 'name' => 'Ayesha'], $article['author']);
        $this->assertSame([['@type' => 'Thing', 'name' => 'Dry skin']], $article['about']);
        $this->assertArrayNotHasKey('video', $article);
    }

    public function test_draft_and_scheduled_videos_stay_private(): void
    {
        $post = $this->createPost([$this->video()]);
        $post->update(['published_at' => now()->addDay()]);
        $this->get('/blog/evening-routine')->assertNotFound();
        $this->assertNull(BlogMetaResolver::postStructuredData($post->slug));
        $post->update(['status' => Status::INACTIVE, 'published_at' => now()->subDay()]);
        BlogMetaResolver::flush();
        $this->get('/blog/evening-routine')->assertNotFound();
    }
}
