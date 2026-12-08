<?php

namespace App\Support;

use Dipokhalder\Settings\Facades\Settings;

/**
 * The shop's social profiles as addresses a crawler can fetch.
 *
 * Admin -> Settings -> Social Media feeds two things: the icons people click
 * (SocialLinksComponent) and the Organization schema's sameAs, which is how
 * Google's Knowledge Graph and the AI answer engines tie the Facebook page -
 * its followers, its recommendations - to the same business as suglow.com.
 *
 * A Facebook *share* link (facebook.com/share/<code>/) works for a person in
 * a browser, which is why it ends up pasted in the admin panel, but it is a
 * redirect, not a page: a crawler fetching it gets HTTP 400 and the page is
 * never connected to the shop. Measured 2026-11-03 on the live site, where
 * the setting was exactly such a link while the page itself
 * (facebook.com/suglow01) had 11K followers and 8 recommendations that no
 * engine could attribute to Suglow.
 */
class SocialProfiles
{
    /** The share link the live install held, and the page it opens (resolved in a browser, 2026-11-03). */
    public const KNOWN_SHARE_LINK = 'https://www.facebook.com/share/1Ng2pYXPBw/';
    public const FACEBOOK_PAGE = 'https://www.facebook.com/suglow01';

    /** The Instagram account the Facebook page's intro names. */
    public const INSTAGRAM = 'https://www.instagram.com/suglow00';

    /** The admin panel's fields, in the order the icons show. */
    private const KEYS = ['social_media_facebook', 'social_media_instagram', 'social_media_twitter', 'social_media_youtube', 'social_media_tiktok'];

    /**
     * Every configured profile a crawler can fetch: absolute http(s) addresses
     * that are not share/redirect links.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        $urls = [];

        foreach (self::KEYS as $key) {
            $value = self::setting($key);

            if (self::isProfile($value)) {
                $urls[] = $value;
            }
        }

        return $urls;
    }

    /** An absolute http(s) address that is a profile, not a share/redirect link. */
    public static function isProfile(string $url): bool
    {
        return preg_match('#^https?://\S+$#i', $url) === 1 && !self::isShareLink($url);
    }

    /**
     * facebook.com/share/..., fb.me/... and l.facebook.com/...: redirects that
     * only resolve for a browser. Nothing a crawler can identify a page by.
     */
    public static function isShareLink(string $url): bool
    {
        return preg_match('#^https?://(www\.|m\.|web\.)?(facebook\.com/share/|facebook\.com/sharer|fb\.me/|l\.facebook\.com/)#i', trim($url)) === 1;
    }

    /**
     * Repair the live install's data, once, from the migration: the known
     * share link becomes the page it opens, and the Instagram account is
     * filled in when the Facebook page is Suglow's and the field is empty.
     * Idempotent, and an address the owner typed is never touched.
     *
     * @return list<string> the setting keys that changed
     */
    public static function repair(): array
    {
        $changed  = [];
        $facebook = self::setting('social_media_facebook');

        if (strcasecmp(rtrim($facebook, '/'), rtrim(self::KNOWN_SHARE_LINK, '/')) === 0) {
            Settings::group('social_media')->set(['social_media_facebook' => self::FACEBOOK_PAGE]);
            $facebook  = self::FACEBOOK_PAGE;
            $changed[] = 'social_media_facebook';
        }

        if ($facebook === self::FACEBOOK_PAGE && self::setting('social_media_instagram') === '') {
            Settings::group('social_media')->set(['social_media_instagram' => self::INSTAGRAM]);
            $changed[] = 'social_media_instagram';
        }

        return $changed;
    }

    /** One get() per key: a reused group handle reads null for the second key. */
    private static function setting(string $key): string
    {
        try {
            return trim((string) Settings::group('social_media')->get($key));
        } catch (\Throwable $e) {
            return '';
        }
    }
}
