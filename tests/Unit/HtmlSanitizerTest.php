<?php

namespace Tests\Unit;

use App\Support\HtmlSanitizer;
use PHPUnit\Framework\TestCase;

class HtmlSanitizerTest extends TestCase
{
    public function test_formatting_the_editor_writes_is_kept(): void
    {
        $html = '<h2 class="ql-align-center">Serum</h2><p>Use <strong>twice</strong> a day. <a href="https://suglow.com/page" target="_blank">More</a></p><ul><li>Vitamin C</li></ul><img src="/storage/1/serum.webp" alt="Serum" width="300">';

        $clean = HtmlSanitizer::clean($html);

        $this->assertStringContainsString('<h2 class="ql-align-center">Serum</h2>', $clean);
        $this->assertStringContainsString('<strong>twice</strong>', $clean);
        $this->assertStringContainsString('<li>Vitamin C</li>', $clean);
        $this->assertStringContainsString('<img src="/storage/1/serum.webp" alt="Serum" width="300">', $clean);
        $this->assertStringContainsString('rel="noopener noreferrer"', $clean, 'a new-tab link gets rel=noopener');
    }

    public function test_scripts_handlers_and_script_urls_go(): void
    {
        $html = '<p onmouseover="steal()">Hi<script>fetch("/x")</script></p>'
            . '<img src="x" onerror="alert(1)">'
            . '<a href="javascript:alert(1)">bad</a>'
            . '<a href=" JaVa&#x09;ScRiPt:alert(1)">bad2</a>'
            . '<style>body{display:none}</style>'
            . '<iframe src="https://evil.example/x"></iframe>'
            . '<object data="x.swf"></object><embed src="x.swf"><form action="/steal"><input name="pw"></form>'
            . '<div style="background:url(javascript:alert(1))">s</div>'
            . '<!-- comment -->';

        $clean = HtmlSanitizer::clean($html);

        $this->assertStringNotContainsString('<script', $clean);
        $this->assertStringNotContainsString('onmouseover', $clean);
        $this->assertStringNotContainsString('onerror', $clean);
        $this->assertStringNotContainsString('javascript', strtolower($clean));
        $this->assertStringNotContainsString('<style', $clean);
        $this->assertStringNotContainsString('<iframe', $clean);
        $this->assertStringNotContainsString('<object', $clean);
        $this->assertStringNotContainsString('<embed', $clean);
        $this->assertStringNotContainsString('<form', $clean);
        $this->assertStringNotContainsString('<input', $clean);
        $this->assertStringNotContainsString('url(', $clean);
        $this->assertStringNotContainsString('<!--', $clean);
        $this->assertStringContainsString('<p>Hi</p>', $clean);
        $this->assertStringContainsString('<div>s</div>', $clean);
        // The link stays as text without its address.
        $this->assertStringContainsString('<a>bad</a>', $clean);
    }

    public function test_video_embeds_from_the_players_the_editor_uses_stay(): void
    {
        $yt = '<iframe src="https://www.youtube.com/embed/abc123" allowfullscreen frameborder="0"></iframe>';

        $this->assertStringContainsString('<iframe src="https://www.youtube.com/embed/abc123"', HtmlSanitizer::clean($yt));
        $this->assertStringNotContainsString('<iframe', HtmlSanitizer::clean('<iframe src="http://www.youtube.com/embed/abc123"></iframe>'), 'plain http is not an embed');
        $this->assertStringNotContainsString('<iframe', HtmlSanitizer::clean('<iframe src="https://www.youtube.com.evil.example/embed/abc"></iframe>'));
    }

    public function test_unknown_tags_are_unwrapped_and_bangla_text_survives(): void
    {
        $clean = HtmlSanitizer::clean('<p>ত্বকের <custom-tag>যত্ন</custom-tag> নিন &amp; হাসুন</p>');

        $this->assertSame('<p>ত্বকের যত্ন নিন &amp; হাসুন</p>', $clean);
    }

    public function test_plain_text_and_nulls_pass_through(): void
    {
        $this->assertNull(HtmlSanitizer::clean(null));
        $this->assertSame('', HtmlSanitizer::clean(''));
        $this->assertSame('5 < 7 and 9 > 2', HtmlSanitizer::clean('5 < 7 and 9 > 2'));
        $this->assertSame("Line one\nLine two", HtmlSanitizer::clean("Line one\nLine two"));
    }

    public function test_data_images_are_kept_for_pictures_only(): void
    {
        $png = 'data:image/png;base64,iVBORw0KGgo=';

        $this->assertStringContainsString('src="' . $png . '"', HtmlSanitizer::clean('<img src="' . $png . '">'));
        $this->assertStringNotContainsString('data:', HtmlSanitizer::clean('<a href="data:text/html;base64,PHNjcmlwdD4=">x</a>'));
        $this->assertStringNotContainsString('data:', HtmlSanitizer::clean('<img src="data:image/svg+xml;base64,PHN2Zz4=">'));
    }
}
