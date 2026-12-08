<?php

namespace App\Support;

use App\Http\Middleware\CaptureTikTokClickId;
use App\Models\Product;
use App\Services\MetaConversionsService;
use App\Services\TikTokEventsService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page a visit lands on, reported to the ad platforms by the server.
 *
 * The browser pixels load after the page has (master.blade.php), and on a slow
 * phone that is 3-5 seconds after the tap on the ad. Someone who leaves before
 * then - a large share of ad clicks - was never counted: no PageView for Meta,
 * no ViewContent for either platform, so they never joined a "visited" or
 * "viewed this product" audience and could not be retargeted.
 *
 * The server sees every one of them. When the page is rendered, plan() picks
 * the event ids and hands them to the page, so the browser's copies (if they
 * ever fire) carry the same ids and each platform keeps one. After the
 * response has gone out, QueueLandingEvents stores the server's copies in the
 * outboxes; the per-minute senders do the rest. Nothing here can slow a page
 * or break one.
 *
 * Meta gets PageView and, on a product page, ViewContent. TikTok gets
 * ViewContent only: its pixel counts page views on its own and cannot share
 * an id with a server copy, so one from here would be counted twice.
 */
class LandingEvents
{
    private const ATTRIBUTE = 'landing-events';

    /**
     * Link previews, search and AI crawlers, uptime monitors and scripts.
     * In-app browsers (Facebook's FBAN/FB_IAB, Instagram, TikTok's
     * BytedanceWebview) are real people and do not match.
     */
    private const NOT_A_PERSON = '/googlebot|adsbot|mediapartners|google-inspectiontool|bingbot|bingpreview|yandex|baidu|duckduckbot|applebot|petalbot|ahrefs|semrush|mj12bot|dotbot|bytespider|gptbot|oai-searchbot|chatgpt|claudebot|claude-web|perplexity|ccbot|amazonbot|facebookexternalhit|facebookcatalog|meta-external|twitterbot|telegrambot|whatsapp|slackbot|discordbot|linkedinbot|skypeuripreview|lighthouse|pagespeed|gtmetrix|headless|phantomjs|puppeteer|playwright|selenium|uptimerobot|pingdom|statuscake|site24x7|crawler|spider|bot\/|bot;|bot\)|curl\/|wget|python|go-http-client|okhttp|java\/|axios|node-fetch|scrapy|libwww|httpclient|symfony/i';

    /**
     * Event ids for the page being rendered, for the browser to reuse - or
     * nothing, when this request will not be reported.
     *
     * @return array{page_view?: string, view_content?: array{id: string, product_id: int}}
     */
    public static function plan(Request $request, ?Product $product = null): array
    {
        try {
            if (!self::isAVisitor($request) || self::isRateLink($request)) {
                return [];
            }

            $metaOn   = app(MetaConversionsService::class)->enabled();
            $tiktokOn = app(TikTokEventsService::class)->enabled();

            $plan = [];

            if ($metaOn) {
                $plan['page_view'] = 'pv-' . Str::uuid();
            }

            if ($product && ($metaOn || $tiktokOn)) {
                $plan['view_content'] = ['id' => 'vc-' . Str::uuid(), 'product_id' => (int) $product->id];
            }

            if ($plan !== []) {
                $request->attributes->set(self::ATTRIBUTE, ['plan' => $plan, 'product' => $product]);
            }

            return $plan;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Stores the server's copies. Called once the response has been sent, and
     * only a page that was actually shown counts - not a 404 or a redirect.
     */
    public static function queue(Request $request, Response $response): void
    {
        $planned = $request->attributes->get(self::ATTRIBUTE);
        $request->attributes->remove(self::ATTRIBUTE);

        if (!is_array($planned) || $response->getStatusCode() !== 200 || self::isRateLink($request)) {
            return;
        }

        try {
            self::adoptCookiesSetNow($request, $response);

            $meta    = app(MetaConversionsService::class);
            $tiktok  = app(TikTokEventsService::class);
            $plan    = $planned['plan'];
            $product = $planned['product'];
            // The shop's own address, whatever host the request came in on.
            $url = rtrim((string) config('app.url'), '/') . $request->getPathInfo();

            if (isset($plan['page_view'])) {
                $meta->queue('PageView', $plan['page_view'], $meta->userData(null, $request), [], $url);
            }

            if (isset($plan['view_content']) && $product instanceof Product) {
                $data = $meta->productData($product);

                $meta->queue('ViewContent', $plan['view_content']['id'], $meta->userData(null, $request), $data, $url);
                $tiktok->queue('ViewContent', $plan['view_content']['id'], $tiktok->userData(null, $request), $tiktok->properties($data), $url);
            }
        } catch (\Throwable $e) {
            // Tracking is never worth a visible error.
        }
    }

    /**
     * A person opening the page - not a crawler, a link preview, a monitor
     * or the browser quietly prefetching a link nobody has tapped yet.
     */
    private static function isAVisitor(Request $request): bool
    {
        if (!$request->isMethod('GET') || $request->expectsJson()) {
            return false;
        }

        $purpose = strtolower($request->headers->get('Sec-Purpose', '') . ' ' . $request->headers->get('Purpose', '') . ' ' . $request->headers->get('X-Moz', ''));
        if (str_contains($purpose, 'prefetch') || str_contains($purpose, 'prerender')) {
            return false;
        }

        $agent = (string) $request->userAgent();

        return str_starts_with($agent, 'Mozilla/5.0') && !preg_match(self::NOT_A_PERSON, $agent);
    }

    /**
     * /rate/{order}/{token}: the token lets anyone holding the link rate that
     * order, so its URL is never sent to Meta or TikTok. master.blade.php
     * prints no pixel there either.
     */
    private static function isRateLink(Request $request): bool
    {
        return $request->is('rate/*');
    }

    /**
     * On the landing hit itself the click id and browser id exist only as the
     * cookies CaptureMetaClickIds and CaptureTikTokClickId are setting on
     * this response - the browser has not sent them back yet. They are what
     * ties this visit to the ad, so they are read from there.
     */
    private static function adoptCookiesSetNow(Request $request, Response $response): void
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if (in_array($cookie->getName(), ['_fbp', '_fbc', CaptureTikTokClickId::COOKIE], true) && !$cookie->isCleared()) {
                $request->cookies->set($cookie->getName(), (string) $cookie->getValue());
            }
        }
    }
}
