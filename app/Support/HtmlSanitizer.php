<?php

namespace App\Support;

use DOMComment;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMProcessingInstruction;
use DOMXPath;

/**
 * Rich text an admin saves - a product description, a page, a blog post -
 * is shown to every shopper with v-html, which runs anything in it. The
 * editor only writes formatting, but the API accepts whatever is posted, so
 * one staff account (or one borrowed staff token) could plant a script that
 * runs on every visitor, and on every admin who opens the product. This
 * keeps the formatting and drops the rest, at save time, so what is stored
 * is already safe wherever it is later printed.
 *
 * Allow-list, not deny-list: tags and attributes not named here are removed
 * (unknown tags are unwrapped so their text survives; script/style and
 * friends go with their contents). Links and images keep only http(s),
 * mailto, tel, relative and data:image addresses. Inline styles keep plain
 * colours and alignment but lose url()/expression()/behavior. An <iframe>
 * stays only for the video players the editor itself embeds.
 */
class HtmlSanitizer
{
    private const ALLOWED = [
        'a'          => ['href', 'title', 'target', 'rel', 'class'],
        'abbr'       => ['title'],
        'b'          => [],
        'blockquote' => ['class'],
        'br'         => [],
        'caption'    => [],
        'code'       => ['class'],
        'dd'         => [],
        'del'        => [],
        'div'        => ['class', 'style'],
        'dl'         => [],
        'dt'         => [],
        'em'         => [],
        'figcaption' => ['class'],
        'figure'     => ['class'],
        'h1'         => ['class', 'style'],
        'h2'         => ['class', 'style'],
        'h3'         => ['class', 'style'],
        'h4'         => ['class', 'style'],
        'h5'         => ['class', 'style'],
        'h6'         => ['class', 'style'],
        'hr'         => [],
        'i'          => ['class'],
        'iframe'     => ['src', 'width', 'height', 'allow', 'allowfullscreen', 'frameborder', 'title', 'class', 'loading'],
        'img'        => ['src', 'alt', 'title', 'width', 'height', 'class', 'style', 'loading'],
        'ins'        => [],
        'li'         => ['class', 'style', 'data-list'],
        'mark'       => [],
        'ol'         => ['class', 'style', 'start'],
        'p'          => ['class', 'style'],
        'pre'        => ['class'],
        's'          => [],
        'small'      => [],
        'source'     => ['src', 'type'],
        'span'       => ['class', 'style'],
        'strike'     => [],
        'strong'     => [],
        'sub'        => [],
        'sup'        => [],
        'table'      => ['class', 'style', 'border', 'cellpadding', 'cellspacing', 'width'],
        'tbody'      => [],
        'td'         => ['class', 'style', 'colspan', 'rowspan', 'width'],
        'tfoot'      => [],
        'th'         => ['class', 'style', 'colspan', 'rowspan', 'width'],
        'thead'      => [],
        'tr'         => ['class', 'style'],
        'u'          => [],
        'ul'         => ['class', 'style'],
        'video'      => ['src', 'controls', 'width', 'height', 'poster', 'class', 'preload', 'playsinline', 'muted', 'loop', 'autoplay'],
    ];

    /**
     * Removed together with everything inside them: what is inside is code
     * or markup, not words. Every other tag not in ALLOWED (form, input,
     * embed, link, meta, frame...) is unwrapped instead - the tag goes, its
     * text stays - so a pasted <embed> does not take the rest of the
     * description with it when libxml nests what follows under it.
     */
    private const DROP_WITH_CONTENT = [
        'script', 'style', 'noscript', 'template', 'object', 'applet', 'svg', 'math', 'xml', 'head', 'title',
    ];

    /** Players the editor embeds. Anything else in an <iframe> is dropped. */
    private const EMBED_HOSTS = [
        'www.youtube.com', 'youtube.com', 'www.youtube-nocookie.com', 'youtube-nocookie.com',
        'player.vimeo.com', 'www.facebook.com', 'www.tiktok.com',
    ];

    public static function clean(?string $html): ?string
    {
        if ($html === null) {
            return null;
        }

        // Plain text, no markup to judge. (A lone "<" without a closing ">"
        // cannot open a tag either.)
        if (!preg_match('/<[a-zA-Z!\/?]/', $html)) {
            return $html;
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadHTML(
            '<?xml encoding="utf-8" ?><html><body><div id="suglow-sanitizer-root">' . $html . '</div></body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $loaded ? (new DOMXPath($dom))->query('//div[@id="suglow-sanitizer-root"]')->item(0) : null;
        if (!$root) {
            return strip_tags($html);
        }

        self::walk($root);

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $dom->saveHTML($child);
        }

        return $out;
    }

    private static function walk(DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof DOMComment || $child instanceof DOMProcessingInstruction) {
                $node->removeChild($child);
                continue;
            }

            if (!$child instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($child->tagName);

            if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
                $node->removeChild($child);
                continue;
            }

            if (!isset(self::ALLOWED[$tag])) {
                // Unknown tag: keep what it says, lose the tag.
                self::walk($child);
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);
                continue;
            }

            self::cleanAttributes($child, $tag);

            if ($tag === 'iframe' && !self::embedAllowed($child->getAttribute('src'))) {
                $node->removeChild($child);
                continue;
            }

            self::walk($child);
        }
    }

    private static function cleanAttributes(DOMElement $element, string $tag): void
    {
        $allowed = self::ALLOWED[$tag];

        foreach (iterator_to_array($element->attributes) as $attribute) {
            $name  = strtolower($attribute->name);
            $value = (string) $attribute->value;

            if (str_starts_with($name, 'on') || !in_array($name, $allowed, true)) {
                $element->removeAttribute($attribute->name);
                continue;
            }

            if (in_array($name, ['href', 'src', 'poster'], true) && !self::urlAllowed($value, $tag === 'img' && $name === 'src')) {
                $element->removeAttribute($attribute->name);
                continue;
            }

            if ($name === 'style' && !self::styleAllowed($value)) {
                $element->removeAttribute($attribute->name);
            }
        }

        // A link that opens a new tab must not hand the opener to that tab.
        if ($tag === 'a' && strtolower($element->getAttribute('target')) === '_blank') {
            $element->setAttribute('rel', 'noopener noreferrer');
        }
    }

    private static function urlAllowed(string $url, bool $imageData): bool
    {
        // Control characters and whitespace are how "java\tscript:" gets past
        // a prefix check.
        $probe = strtolower(preg_replace('/[\x00-\x20\x7f]+/', '', $url));

        if ($probe === '') {
            return false;
        }

        if (preg_match('/^[a-z][a-z0-9+.\-]*:/', $probe, $match)) {
            $scheme = rtrim($match[0], ':');

            if (in_array($scheme, ['http', 'https', 'mailto', 'tel'], true)) {
                return true;
            }

            return $imageData && str_starts_with($probe, 'data:image/') && !str_contains($probe, 'svg');
        }

        // Relative, same-site, or an anchor.
        return true;
    }

    private static function styleAllowed(string $style): bool
    {
        return !preg_match('/expression|javascript|url\s*\(|behavior|@import|-moz-binding|\\\\/i', $style);
    }

    private static function embedAllowed(string $src): bool
    {
        if (!self::urlAllowed($src, false)) {
            return false;
        }

        $host = strtolower((string) parse_url(trim($src), PHP_URL_HOST));
        $scheme = strtolower((string) parse_url(trim($src), PHP_URL_SCHEME));

        return $scheme === 'https' && in_array($host, self::EMBED_HOSTS, true);
    }
}
