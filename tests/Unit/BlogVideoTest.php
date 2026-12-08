<?php

namespace Tests\Unit;

use App\Support\BlogVideo;
use PHPUnit\Framework\TestCase;

class BlogVideoTest extends TestCase
{
    public function test_youtube_watch_share_short_live_and_player_links_use_only_the_privacy_player(): void
    {
        foreach ([
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ&feature=shared' => '16:9',
            'https://m.youtube.com/watch?v=dQw4w9WgXcQ' => '16:9',
            'https://youtu.be/dQw4w9WgXcQ?si=tracking' => '16:9',
            'https://www.youtube.com/shorts/dQw4w9WgXcQ' => '9:16',
            'https://youtube.com/live/dQw4w9WgXcQ' => '16:9',
            'https://www.youtube.com/embed/dQw4w9WgXcQ?autoplay=1' => '16:9',
            'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ' => '16:9',
        ] as $url => $ratio) {
            $video = BlogVideo::normalize(['url' => $url]);
            $this->assertSame('youtube', $video['provider'], $url);
            $this->assertSame('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', $video['embed_url']);
            $this->assertSame($ratio, $video['aspect_ratio']);
            $this->assertSame('https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg', $video['thumbnail_url']);
            $this->assertStringNotContainsString('tracking', $video['url']);
        }
    }

    public function test_facebook_watch_page_reel_and_plugin_links_are_rebuilt_safely(): void
    {
        foreach ([
            'https://m.facebook.com/watch/?v=123456789012345&ref=sharing' => '16:9',
            'https://www.facebook.com/video.php?v=123456789012345' => '16:9',
            'https://facebook.com/suglow/videos/123456789012345/' => '16:9',
            'https://facebook.com/suglow/videos/my-tutorial/123456789012345/' => '16:9',
            'https://www.facebook.com/reel/123456789012345/?mibextid=tracking' => '9:16',
            'https://web.facebook.com/reels/123456789012345' => '9:16',
            'https://www.facebook.com/plugins/video.php?href=https%3A%2F%2Fwww.facebook.com%2Freel%2F123456789012345%2F&width=1' => '9:16',
        ] as $url => $ratio) {
            $video = BlogVideo::normalize(['url' => $url]);
            $this->assertSame('facebook', $video['provider'], $url);
            $this->assertSame($ratio, $video['aspect_ratio']);
            $this->assertSame('https://www.facebook.com/plugins/video.php?href=' . rawurlencode($video['url']) . '&show_text=false', $video['embed_url']);
            $this->assertStringNotContainsString('tracking', $video['url']);
        }
    }

    public function test_tiktok_video_and_player_links_support_portrait_and_landscape(): void
    {
        foreach ([
            'https://www.tiktok.com/@suglow.bd/video/7400000000000000000?is_from_webapp=1',
            'https://www.tiktok.com/player/v1/7400000000000000000?autoplay=1',
            'https://www.tiktok.com/embed/v2/7400000000000000000',
        ] as $url) {
            $video = BlogVideo::normalize(['url' => $url]);
            $this->assertSame('tiktok', $video['provider']);
            $this->assertSame('9:16', $video['aspect_ratio']);
            $this->assertSame('https://www.tiktok.com/player/v1/7400000000000000000?autoplay=0&loop=0&rel=0', $video['embed_url']);
            $this->assertSame('16:9', BlogVideo::normalize(['url' => $url, 'aspect_ratio' => '16:9'])['aspect_ratio']);
        }
    }

    public function test_vertical_landscape_square_and_custom_dimensions_survive_normalization(): void
    {
        foreach (['9:16', '16:9', '1:1', '4:3', '1080:1920', '1920:1080', '10000:1000', '1:10'] as $ratio) {
            $video = BlogVideo::normalize(['url' => 'https://youtu.be/dQw4w9WgXcQ', 'aspect_ratio' => $ratio]);
            $this->assertSame($ratio, $video['aspect_ratio']);
        }
        foreach (['0:16', '16:0', '1:100', '100:1', '10001:10000', '-9:16', '1.5:1', '9/16', 'url(javascript:alert(1))', '9:16;position:fixed', [], 9] as $ratio) {
            $this->assertNull(BlogVideo::aspectRatio($ratio));
        }
        $this->assertSame('9:16', BlogVideo::aspectRatio('009 : 016'));
    }

    public function test_untrusted_hosts_credentials_ports_scripts_bad_ids_and_raw_embeds_are_rejected(): void
    {
        foreach ([
            'javascript:alert(1)',
            'data:text/html,<script>alert(1)</script>',
            '//www.youtube.com/watch?v=dQw4w9WgXcQ',
            'http://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'https://youtube.com.evil.com/watch?v=dQw4w9WgXcQ',
            'https://evil.com/youtube.com/watch?v=dQw4w9WgXcQ',
            'https://evil.com@www.youtube.com/watch?v=dQw4w9WgXcQ',
            'https://www.youtube.com@127.0.0.1/watch?v=dQw4w9WgXcQ',
            'https://www.youtube.com:443/watch?v=dQw4w9WgXcQ',
            'https://www.youtube.com\\@evil.com/watch?v=dQw4w9WgXcQ',
            'https://www.youtube.com/watch?v[]=dQw4w9WgXcQ',
            'https://www.youtube.com/watch?v=invalid',
            'https://www.youtube.com/embed/dQw4w9WgXcQ/extra',
            'https://www.youtube.com/playlist?list=PL123',
            'https://www.youtube-nocookie.com/watch?v=dQw4w9WgXcQ',
            'https://www.facebook.com/plugins/video.php?href=https%3A%2F%2F127.0.0.1%2F',
            'https://www.facebook.com/plugins/video.php?href=https%3A%2F%2Fyoutu.be%2FdQw4w9WgXcQ',
            'https://www.facebook.com/reel/123456<script>',
            'https://www.facebook.com/share/r/short/',
            'https://fb.watch/short/',
            'https://vm.tiktok.com/short/',
            'https://vt.tiktok.com/short/',
            'https://www.tiktok.com/@suglow/photo/7400000000000000000',
            '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>',
        ] as $url) {
            $this->assertNull(BlogVideo::normalize(['url' => $url]), $url);
        }
    }

    public function test_metadata_is_plain_text_and_thumbnail_urls_do_not_target_local_networks(): void
    {
        $video = BlogVideo::normalize([
            'url' => 'https://youtu.be/dQw4w9WgXcQ',
            'title' => '<b>Routine</b>',
            'description' => 'Daily skincare',
            'thumbnail_url' => 'https://cdn.suglow.com/tutorial.jpg',
            'upload_date' => '2026-10-20',
            'transcript' => "First cleanse.\nThen moisturize.",
        ]);
        $this->assertSame('Routine', $video['title']);
        $this->assertSame('https://cdn.suglow.com/tutorial.jpg', $video['thumbnail_url']);
        $this->assertSame('2026-10-20', $video['upload_date']);
        $this->assertSame("First cleanse.\nThen moisturize.", $video['transcript']);
        foreach (['https://127.0.0.1/a.jpg', 'https://192.168.1.1/a.jpg', 'https://[::1]/a.jpg', 'https://localhost/a.jpg', 'https://server.local/a.jpg', 'http://cdn.suglow.com/a.jpg', 'https://user:pass@cdn.suglow.com/a.jpg'] as $url) {
            $this->assertFalse(BlogVideo::isPublicImageUrl($url), $url);
        }
        $this->assertSame('', BlogVideo::normalize(['url' => 'https://youtu.be/dQw4w9WgXcQ', 'upload_date' => '2026-02-30'])['upload_date']);
        $this->assertSame([], BlogVideo::normalizeList(null));
        $this->assertCount(1, BlogVideo::normalizeList([null, ['url' => 'javascript:alert(1)'], ['url' => 'https://youtu.be/dQw4w9WgXcQ']]));
    }
}
