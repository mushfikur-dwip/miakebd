<!DOCTYPE html>
{{-- admin-theme: the admin panel keeps its own colours (app.css); the shop
     uses the palette taken from the Suglow logo. DefaultComponent keeps the
     class in step when the app moves between the two. --}}
<html dir="ltr" lang="{{ ($seo['lang'] ?? null) ?: str_replace('_', '-', app()->getLocale()) }}"@if (request()->is('admin', 'admin/*')) class="admin-theme"@endif>

<head>
    <!-- REQUIRED META TAGS -->
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <!-- CUSTOM STYLE -->
    <link rel="stylesheet" href="{{ asset('themes/default/css/custom.css') }}">

    {{--
    ============================================================================
      SEO BLOCK — suglow.com
      ----------------------------------------------------------------------
      WHY THIS EXISTS: Vue's useHead() writes meta tags only AFTER JavaScript
      runs. Google's first crawl pass, and every social/AI crawler — WhatsApp,
      Facebook, GPTBot, ClaudeBot, PerplexityBot — read only the raw HTML the
      server returns. Without this block that raw HTML has nothing usable.

      THREE MODES:
        1. Product page    -> real product title, description, image and price.
        2. Homepage        -> full block + Organization/Store/WebSite/FAQ graph.
        3. Everything else -> safe site-wide fallback, which Vue then overrides
                              client-side with page-specific values.

      DATA SOURCE, IN PRIORITY ORDER:
        1. $seo, passed by RootController::product(). This reads the real
           product_seos record plus live price and stock, so it is preferred
           whenever present.
        2. ProductMetaResolver, if that class is installed. Kept as a fallback
           for routes that render this view without going through the
           controller.
      Both are optional; the page renders correctly with neither.
    ============================================================================
    --}}
    @php
        $isHomepage = request()->is('/');

        // Central constants — change these in ONE place (SiteSchema), so the
        // JSON-LD graph and the noscript block can never disagree.
        $suglowPhone     = \App\Support\SiteSchema::PHONE;
        $suglowPhoneText = \App\Support\SiteSchema::PHONE_TEXT;
        // Config-derived, not url(): article:publisher and the noscript links
        // below must not vary with the host a request happened to arrive on.
        $siteUrl         = rtrim((string) config('app.url'), '/');
        // This page's own address on the canonical host. getPathInfo() leaves
        // out the /public prefix a request can arrive with, so those
        // duplicates point back at the real URL instead of at themselves.
        $currentUrl      = $siteUrl . request()->getPathInfo();

        $companyName = Settings::group('company')->get('company_name') ?: 'Suglow';

        // Social preview card. This must NOT be images/required/theme-favicon-logo.png:
        // that file is the stock ShopKing template mark at 120x120, so sharing a
        // link showed someone else's orange crown logo, and at 120px it is under
        // the ~200x200 floor WhatsApp, Messenger and RCS need before they render
        // a preview image at all. og-suglow.jpg is the real Suglow badge on a
        // 1200x630 canvas — the ratio every one of those clients crops to —
        // kept as a ~58KB JPEG because WhatsApp silently skips heavy images.
        $brandImage  = asset('images/required/og-suglow.jpg');
        $brandImageW = 1200;
        $brandImageH = 630;

        // The admin-uploaded logo, for the JSON-LD entity. Google wants the true
        // brand logo here; $favicon is set from theme_favicon_logo by
        // RootController::shell() and may be null on a fresh install.
        $brandLogo = ($favicon ?? null) ?: $brandImage;

        // Controller-supplied SEO wins. It is built from product_seos, the live
        // selling/variation price and real stock counts.
        $controllerSeo = $seo ?? null;

        // Fallback resolver, only consulted when the controller passed nothing.
        $product = null;
        if (!$controllerSeo && class_exists(\App\Support\ProductMetaResolver::class)) {
            $product = \App\Support\ProductMetaResolver::resolve();
        }

        if ($controllerSeo) {
            // ---- CONTROLLER-RESOLVED PAGE (product or category) ----
            // Category titles already end in "— Suglow"; appending the company
            // name unconditionally produced "... — Suglow | Suglow". The check
            // ignores case: the company name is stored as "SUGLOW", so a
            // case-sensitive match missed "Suglow" and appended it anyway.
            $seoTitle       = mb_stripos($controllerSeo['title'], (string) $companyName) !== false
                ? $controllerSeo['title']
                : $controllerSeo['title'] . ' | ' . $companyName;
            $seoSocialTitle = $seoTitle;
            $seoDescription = $controllerSeo['description'];
            $seoImage       = $controllerSeo['image'] ?: $brandImage;
            $seoType        = $controllerSeo['type'] ?? 'product';
            $seoRobots      = $controllerSeo['robots'] ?? 'index, follow, max-image-preview:large';
            // An explicit null means "no canonical" (404s, private screens),
            // which ?? would silently turn back into this page's URL.
            $seoCanonical   = array_key_exists('canonical', $controllerSeo) ? $controllerSeo['canonical'] : $currentUrl;
            $seoKeywords    = $controllerSeo['keywords'] ?? null;
        } elseif ($product) {
            // ---- PRODUCT PAGE (resolver fallback) ----
            // <title> gets the short form (Google truncates past ~65 chars);
            // og:title gets the longer form because WhatsApp wraps it.
            $seoTitle       = $product['title'];
            $seoSocialTitle = $product['social_title'] ?? $product['title'];
            $seoDescription = $product['description'];
            $seoImage       = $product['image'];
            $seoType        = 'product';
            $seoRobots      = 'index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1';
            $seoCanonical   = $currentUrl;
            $seoKeywords    = null;
        } elseif ($isHomepage) {
            // ---- HOMEPAGE ----
            // "Korean" and "Rangpur" in the title and description: the two
            // words the questions people ask an assistant are built from
            // ("best Korean cosmetics in Rangpur"). The shop is still
            // nationwide (geo.region below stays BD).
            $seoTitle       = 'Suglow — Authentic Korean & Imported Cosmetics in Bangladesh';
            $seoSocialTitle = $seoTitle;
            $seoDescription = "Authentic Korean & Japanese cosmetics in Bangladesh, two outlets in Rangpur. Imported from South Korea, Japan, Malaysia, Thailand & Indonesia. Cash on delivery.";
            $seoImage       = $brandImage;
            $seoType        = 'website';
            $seoRobots      = 'index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1';
            $seoCanonical   = $currentUrl;
            $seoKeywords    = 'cosmetics bangladesh, skincare bangladesh, korean cosmetics bangladesh, korean skincare bangladesh, k-beauty bangladesh, korean beauty products bangladesh, korean makeup bangladesh, authentic korean cosmetics bangladesh, best korean skincare shop in bangladesh, best korean cosmetics shop in bangladesh, korean skincare online bangladesh, japanese cosmetics bangladesh, japanese skincare bangladesh, j-beauty bangladesh, korean cosmetics rangpur, korean skincare rangpur, best korean cosmetics shop in rangpur, cosmetics shop rangpur, best cosmetics shop in rangpur, authentic cosmetics rangpur, buy cosmetics online bd, authentic cosmetics bangladesh, imported cosmetics bd, online cosmetics shop bangladesh, cosmetics home delivery bangladesh, cosmetics dhaka, cosmetics rangpur, original cosmetics bd, malaysia cosmetics bangladesh, thailand cosmetics bd, suglow, skin care product bd, cash on delivery cosmetics';
        } else {
            // ---- EVERY OTHER PAGE ----
            $seoTitle       = $companyName . ' — Authentic Cosmetics & Skincare in Bangladesh';
            $seoSocialTitle = $seoTitle;
            $seoDescription = "Shop authentic cosmetics & skincare at Suglow. Imported from South Korea, Japan, Malaysia, Thailand & Indonesia. Cash on delivery across Bangladesh. Call {$suglowPhoneText}.";
            $seoImage       = $brandImage;
            $seoType        = 'website';
            $seoRobots      = 'index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1';
            $seoCanonical   = $currentUrl;
            $seoKeywords    = null;
        }

        // og:image:width/height let a crawler lay out the card before it has
        // finished downloading the image — WhatsApp in particular will drop the
        // preview rather than wait. Only emitted for the brand card, whose size
        // is known here; a product photo is whatever the admin uploaded, and
        // declaring the wrong size is worse than declaring none.
        $seoImageIsBrand = $seoImage === $brandImage;

        // Commerce facts for the product:* tags Facebook renders beneath a link
        // preview, from whichever source supplied them. The controller path is
        // the live one; the resolver path only covers routes that bypass it.
        $commerce = null;

        if ($controllerSeo && !empty($controllerSeo['commerce']['price'])) {
            $commerce = $controllerSeo['commerce'];
        } elseif ($product && !empty($product['price'])) {
            $commerce = [
                'price'        => $product['price'],
                'currency'     => $product['currency'] ?? 'BDT',
                'availability' => $product['availability'] ?? null,
                'brand'        => $product['brand'] ?? null,
            ];
        }
    @endphp

    <!-- PAGE TITLE -->
    <title>{{ $seoTitle }}</title>

    <!-- SEO META -->
    <meta name="description" content="{{ $seoDescription }}">
    @if ($seoKeywords)
        <meta name="keywords" content="{{ $seoKeywords }}">
    @endif
    {{-- Google reads this one too. A separate googlebot tag used to say
         "index" on every page, contradicting noindex where it was set. --}}
    <meta name="robots" content="{{ $seoRobots }}">
    <meta name="author" content="Suglow">
    @if ($seoCanonical)
        <link rel="canonical" href="{{ $seoCanonical }}">

        {{-- One URL per page, and that URL is English: the shop switches
             language client-side (the x-localization header), so a crawler -
             which sends no such header - is always served this English HTML,
             right down to <html lang="en"> and the pre-mount facts.
             hreflang="bn" and "bn-BD" therefore pointed at an English page.
             One URL cannot be both en and bn: Google reads that as an invalid
             cluster and discards the annotations altogether, so the self-
             referencing en and x-default went with them. They come back the
             day real Bangla URLs exist (/bn/..., seo-ai-4 step 2).
             Only on pages with a canonical: a noindex screen must not
             advertise alternates.
             A page written in Bangla (the blog articles) says so: its own
             language, never "en" on Bangla text. --}}
        <link rel="alternate" hreflang="{{ ($controllerSeo['lang'] ?? null) ?: 'en' }}" href="{{ $seoCanonical }}">
        <link rel="alternate" hreflang="x-default" href="{{ $seoCanonical }}">
    @endif

    {{-- geo.region is BD (whole country), NOT BD-55 (Rangpur division).
         Suglow delivers nationwide; restricting the geo signal to Rangpur would
         tell Google this is a Rangpur-only business and suppress the site in
         Dhaka, Chittagong and Sylhet searches. The two physical outlets are
         still declared in the Store schema below, where local data belongs. --}}
    <meta name="geo.region" content="BD">
    <meta name="geo.placename" content="Bangladesh">
    <meta name="theme-color" content="#ffffff">

    @php
        // Only the controller path measures its image. Every other branch falls
        // back to the brand card, whose size is the constant above.
        $seoImageW = ($controllerSeo && $seoImage !== $brandImage) ? ($controllerSeo['image_width'] ?? null) : null;
        $seoImageH = ($controllerSeo && $seoImage !== $brandImage) ? ($controllerSeo['image_height'] ?? null) : null;
    @endphp

    {{-- ============ OPEN GRAPH — WhatsApp & Facebook link previews ============
         og:image MUST be an absolute https URL that returns the image directly.
         WhatsApp will not follow redirects and ignores relative paths.
         Recommended size 1200x630; WhatsApp needs at least 300x200 to show a
         large preview instead of a small thumbnail. --}}
    <meta property="og:type" content="{{ $seoType }}">
    <meta property="og:title" content="{{ $seoSocialTitle }}">
    <meta property="og:description" content="{{ $seoDescription }}">
    <meta property="og:image" content="{{ $seoImage }}">
    <meta property="og:image:secure_url" content="{{ $seoImage }}">
    {{-- WhatsApp will not download an image to find out how big it is before
         laying out the card, so a preview with no declared size renders as
         title and description with no picture. The brand card's size is a
         constant here; a product photo's is measured off the generated file by
         MediaUrl::dimensions(), so what is declared is always the real size. --}}
    @if ($seoImageIsBrand)
        <meta property="og:image:type" content="image/jpeg">
        <meta property="og:image:width" content="{{ $brandImageW }}">
        <meta property="og:image:height" content="{{ $brandImageH }}">
    @elseif (!empty($seoImageW) && !empty($seoImageH))
        <meta property="og:image:width" content="{{ $seoImageW }}">
        <meta property="og:image:height" content="{{ $seoImageH }}">
    @endif
    <meta property="og:image:alt" content="{{ $product['name'] ?? ($controllerSeo['title'] ?? 'Suglow — authentic cosmetics and skincare in Bangladesh') }}">
    @if ($seoCanonical)
        <meta property="og:url" content="{{ $seoCanonical }}">
    @endif
    <meta property="og:site_name" content="Suglow">
    <meta property="og:locale" content="en_US">
    <meta property="og:locale:alternate" content="bn_BD">

    {{-- article:* is what makes a blog post render as a dated article in a
         Facebook/LinkedIn preview rather than an undated page. Only emitted
         when the controller resolved a real post. --}}
    @if (!empty($controllerSeo['article']))
        @if (!empty($controllerSeo['article']['published_time']))
            <meta property="article:published_time" content="{{ $controllerSeo['article']['published_time'] }}">
        @endif
        @if (!empty($controllerSeo['article']['modified_time']))
            <meta property="article:modified_time" content="{{ $controllerSeo['article']['modified_time'] }}">
        @endif
        @if (!empty($controllerSeo['article']['section']))
            <meta property="article:section" content="{{ $controllerSeo['article']['section'] }}">
        @endif
        <meta property="article:author" content="{{ $controllerSeo['article']['author'] ?? 'Suglow' }}">
        <meta property="article:publisher" content="{{ $siteUrl }}/">
    @endif

    @if ($commerce)
        {{-- Facebook shows price directly under the product preview --}}
        <meta property="product:price:amount" content="{{ $commerce['price'] }}">
        <meta property="product:price:currency" content="{{ $commerce['currency'] ?? 'BDT' }}">
        <meta property="product:availability" content="{{ ($commerce['availability'] ?? null) === 'https://schema.org/InStock' ? 'in stock' : 'out of stock' }}">
        @if (!empty($commerce['brand']))
            <meta property="product:brand" content="{{ $commerce['brand'] }}">
        @endif
    @endif

    <!-- TWITTER CARD -->
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{{ $seoTitle }}">
    <meta name="twitter:description" content="{{ $seoDescription }}">
    <meta name="twitter:image" content="{{ $seoImage }}">

    {{-- Product structured data. $structuredData comes from SeoSchema::product(),
         which reads live price, real stock status and only emits an
         aggregateRating when genuine reviews exist. --}}
    @isset($structuredData)
        <script type="application/ld+json">{!! json_encode($structuredData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
    @endisset

    {{-- ============ SITE-WIDE STRUCTURED DATA ============
         Emitted on EVERY page, not just the homepage: the WebSite entity
         carries the SearchAction (sitelinks search box) and the Organization
         entity establishes the brand — both keyed by stable @ids, so Google
         merges them with the richer homepage declaration rather than seeing
         duplicates. On the homepage SiteSchema::graph() additionally returns
         the two physical Store entities and the FAQPage graph.

         Built in App\Support\SiteSchema with json_encode() so no apostrophe
         can break the JSON, and the HEX flags make it impossible to escape
         the <script> block. --}}
    <script type="application/ld+json">{!! json_encode(\App\Support\SiteSchema::graph($isHomepage, $brandImage, $brandLogo), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
    {{-- ==================== END SEO BLOCK ==================== --}}

    <!-- FAV ICON -->
    <link rel="icon" href="{{ $favicon }}">

    {{-- The header logo is the first thing a visitor sees, and until now the
         browser only learned its URL after the bundle had parsed and the
         settings had arrived. Starting it here overlaps the download with the
         JavaScript. --}}
    @if (!blank($bootSetting['theme_logo'] ?? null))
        <link rel="preload" as="image" href="{{ $bootSetting['theme_logo'] }}" fetchpriority="high">
    @endif

    {{-- The page's largest picture - the first hero slide, a product's first
         photo. The app asks for it only after the bundle has run and its own
         API request has answered (~3s in on a 4G phone); named here, it
         downloads alongside the bundle instead. Same URLs the app renders, so
         nothing is fetched twice. See RootController.

         Default priority on purpose: measured on a throttled 4G phone,
         fetchpriority="high" made the 60 KB product photo compete with the
         bundle and delayed the first paint by 0.5s; at the default the
         largest paint still came ~1s (product) to ~1.8s (home) sooner. --}}
    @foreach ($preloadImages ?? [] as $preload)
        <link rel="preload" as="image" href="{{ $preload['href'] }}"@if (!blank($preload['media'] ?? null)) media="{{ $preload['media'] }}"@endif>
    @endforeach

    {{-- The shop's settings, handed to the SPA in the page itself. Without this
         the app boots, then waits for GET /api/frontend/setting before it can
         draw the header, logo, currency or menus - an extra round trip on the
         first visit, when nothing is cached. The store falls back to fetching
         the endpoint if this is missing or empty. HEX flags for the same reason
         the structured data above uses them: this sits inside a <script>. --}}
    <script>window.__BOOT_SETTING__ = {!! json_encode($bootSetting ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!};</script>

    {{-- API answers the page's first screen needs (the hero slides on the home
         page, the product on a product page), keyed by the URL the app
         requests them under, so the app draws them without another round
         trip. Used once, by a guest in English only - see
         resources/js/services/bootApi.js and RootController::bootAnswer().
         Same HEX flags as above. --}}
    @if (!empty($bootApi))
        <script>window.__BOOT_API__ = {!! json_encode(['locale' => 'en', 'responses' => $bootApi], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!};</script>
    @endif

    {{-- ==================== PIXEL START ====================
         When the two pixel scripts below are fetched: on the visitor's first
         touch, key or mouse movement, or ten seconds after the page has
         loaded - never while it is loading. A visitor from an ad
         (?fbclid= / ?ttclid= in the address) gets them straight after the
         load, as everyone used to: the pixel reads the click id from the
         address of the page it starts on. PIXELS_WAIT_FOR_VISITOR=false puts
         everyone back on that timing. The rule and the reasons are in
         partials/pixel-start.blade.php (run as it stands by
         tests/js/pixelStart.test.js); each snippet hands window.__pixelStart
         the function that inserts its script. Printed only when at least one
         of the two base codes is, and never on /rate/* (see below). --}}
    @if ((($metaPixel['render_base'] ?? false) || ($tiktokPixel['render_base'] ?? false)) && !request()->is('rate/*'))
        <script>window.__pixelStart = (@include('partials.pixel-start'))(window, document, {{ config('services.pixels.wait_for_visitor', true) ? 'true' : 'false' }});</script>
    @endif
    {{-- ==================== END PIXEL START ==================== --}}

    {{-- ==================== META PIXEL ====================
         Meta's base code, with one change: fbevents.js is not fetched here
         but when window.__pixelStart (above) says so - once the page has
         loaded and the visitor is there - not while the page is still
         drawing or starting up. `fbq` exists from this line on and queues
         every call - the init and PageView below included - so nothing is
         lost; the script replays the queue when it arrives. What this buys is
         that a 100 KB third-party script never competes with the product
         photos and the app for the first paint, nor with the visitor's first
         taps, which is what Google's real-user speed measurements (and so
         rankings) are taken from.

         Initialised exactly once. Customer matching is done by the
         Conversions API on the server (hashed there), not by calling
         fbq('init') a second time, which Meta flags as a duplicate pixel.
         No <noscript> image: the shop cannot be used without JavaScript, and
         an <img> inside <head> is invalid HTML that ends the head early for
         any parser that does not run scripts.

         The rest of the funnel - PageView on later screens, ViewContent,
         AddToCart, InitiateCheckout, Purchase - is fired from
         resources/js/services/pixelService.js. Nothing is printed when the id
         is unknown, and `render_base` is false when the snippet is already
         pasted in Admin -> Analytics, so the pixel is never initialised twice
         (which would double every number).

         Nothing is printed on /rate/{order}/{token} either, and neither is the
         TikTok pixel, __LANDING_EVENTS__ or anything pasted in
         Admin -> Analytics (head, body and footer below): the token in that
         URL lets anyone holding it rate the order, and a tracker sends the
         page's URL to its platform. App\Support\LandingEvents reports nothing
         there. --}}
    @if (!blank($metaPixel['id'] ?? null) && !request()->is('rate/*'))
        <script>window.__BOOT_PIXEL__ = {!! json_encode([
            'id'         => $metaPixel['id'],
            'currency'   => $metaPixel['currency'] ?? 'BDT',
            'content_id' => $metaPixel['content_id'] ?? 'id',
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!};</script>

        @if ($metaPixel['render_base'])
            <script>
                !function(f,b,e,v,n,t,s)
                {if(f.fbq)return;n=f.fbq=function(){n.callMethod?
                n.callMethod.apply(n,arguments):n.queue.push(arguments)};
                if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';
                n.queue=[];var d=0,l=function(){if(d)return;d=1;
                t=b.createElement(e);t.async=!0;
                t.src=v;s=b.getElementsByTagName(e)[0];
                s.parentNode.insertBefore(t,s)};
                (f.__pixelStart||function(g){g()})(l)
                }(window, document,'script',
                'https://connect.facebook.net/en_US/fbevents.js');
                @if (!config('services.meta_pixel.auto_events'))
                {{-- Meta's own switch for the taps it would otherwise listen
                     to by itself (config/services.php, auto_events). It is
                     obeyed only when it comes ahead of the init. --}}
                fbq('set', 'autoConfig', false, "{{ $metaPixel['id'] }}");
                @endif
                fbq('init', "{{ $metaPixel['id'] }}");
                @if (!blank($landingEvents['page_view'] ?? null))
                {{-- The server reports this PageView too, for visitors who leave
                     before the script arrives; one id, so Meta keeps one. --}}
                fbq('track', 'PageView', {}, {eventID: "{{ $landingEvents['page_view'] }}"});
                @else
                fbq('track', 'PageView');
                @endif
            </script>
        @endif
    @endif
    {{-- ==================== END META PIXEL ==================== --}}

    {{-- The landing product's ViewContent id: the server reports it for this
         visit (App\Support\LandingEvents), and pixelService sends the
         browser's copy under the same id instead of mirroring it again. --}}
    @if (!empty($landingEvents['view_content']) && !request()->is('rate/*'))
        <script>window.__LANDING_EVENTS__ = {!! json_encode(['view_content' => $landingEvents['view_content']], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!};</script>
    @endif

    {{-- ==================== TIKTOK PIXEL ====================
         TikTok's base code with the same one change as Meta's above: events.js
         is fetched when window.__pixelStart says so - once the page has
         loaded and the visitor is there - not while it is still drawing.
         ttq.load() registers the pixel at once and `ttq` queues every call
         until the script arrives.

         ttq.page() counts the landing screen only. TikTok's pixel counts the
         later screens of a single-page app by itself (it watches the URL), so
         pixelService never sends it a page view - that would count every
         screen twice. The rest of the funnel is sent from pixelService,
         beside Meta's. Nothing is printed when no id is set (TIKTOK_PIXEL_ID),
         or when the snippet is already pasted in Admin -> Analytics, or on
         /rate/* (see the Meta pixel above). See App\Support\TikTokPixel. --}}
    @if (($tiktokPixel['render_base'] ?? false) && !request()->is('rate/*'))
        <script>
            !function (w, d, t) {
              w.TiktokAnalyticsObject=t;var ttq=w[t]=w[t]||[];ttq.methods=["page","track","identify","instances","debug","on","off","once","ready","alias","group","enableCookie","disableCookie","holdConsent","revokeConsent","grantConsent"],ttq.setAndDefer=function(t,e){t[e]=function(){t.push([e].concat(Array.prototype.slice.call(arguments,0)))}};for(var i=0;i<ttq.methods.length;i++)ttq.setAndDefer(ttq,ttq.methods[i]);ttq.instance=function(t){for(
              var e=ttq._i[t]||[],n=0;n<ttq.methods.length;n++)ttq.setAndDefer(e,ttq.methods[n]);return e},ttq.load=function(e,n){var r="https://analytics.tiktok.com/i18n/pixel/events.js",o=n&&n.partner;ttq._i=ttq._i||{},ttq._i[e]=[],ttq._i[e]._u=r,ttq._t=ttq._t||{},ttq._t[e]=+new Date,ttq._o=ttq._o||{},ttq._o[e]=n||{};
              var u=r+"?sdkid="+e+"&lib="+t,f=0,l=function(){if(f)return;f=1;var s=d.createElement("script");s.type="text/javascript",s.async=!0,s.src=u;var x=d.getElementsByTagName("script")[0];x.parentNode.insertBefore(s,x)};
              (w.__pixelStart||function(g){g()})(l)};
              ttq.load("{{ $tiktokPixel['id'] }}");
              ttq.page();
            }(window, document, 'ttq');
        </script>
    @endif
    {{-- ==================== END TIKTOK PIXEL ==================== --}}

    @vite(['resources/css/app.css', 'resources/js/app.js'])

    {{-- The page's own chunk (the product page's), fetched with the bundle
         rather than after it has run. After @vite so the bundle keeps its
         place in the queue. See App\Support\ViteAssets::chunkPreloads(). --}}
    @foreach ($modulePreloads ?? [] as $href)
        <link rel="modulepreload" href="{{ $href }}">
    @endforeach

    @if (!blank($analytics) && !request()->is('rate/*'))
        @foreach ($analytics as $analytic)
            @if (!blank($analytic->analyticSections))
                @foreach ($analytic->analyticSections as $section)
                    @if ($section->section == \App\Enums\AnalyticSection::HEAD)
                        {!! \App\Support\MetaPixel::snippetHtml((string) $section->data, $metaPixel ?? [], $landingEvents['page_view'] ?? null) !!}
                    @endif
                @endforeach
            @endif
        @endforeach
    @endif
</head>

<body>
    {{-- "Confirming your order..." - the second half of the screen the
         payment step raises when Confirm Order is pressed (OrderPlacingComponent,
         and the .ob styles in app.css; keep the three in step). Paying is a
         server redirect, so the customer lands back on the order page with a
         full page load; painting this before the app has loaded means they
         never see a blank page between the tap and "Order placed!".

         Built by script, and only on that landing: decided in the browser so a
         cached copy of this page can never show it to anyone else, and kept
         out of the markup so crawlers reading the raw HTML of every page do
         not find the words in it. The app takes it down
         (resources/js/services/orderBridge.js); the timer is the backstop for
         when the app never gets that far. --}}
    <script>
        (function () {
            if (!/^\/account\/order-details\/\d+\/?$/.test(location.pathname)
                || !/[?&]status=success(&|$)/.test(location.search)) {
                return;
            }

            var bn = false;
            try {
                var state = JSON.parse(localStorage.getItem('vuex') || '{}').globalState;
                bn = !!(state && state.lists && state.lists.language_code === 'bn');
            } catch (e) {}

            var bridge = document.createElement('div');
            bridge.id = 'order-bridge';
            bridge.className = 'ob ob--static';
            bridge.setAttribute('role', 'status');
            bridge.setAttribute('aria-live', 'polite');
            bridge.innerHTML = '<div class="ob-card">'
                + '<span class="ob-badge" aria-hidden="true"><span class="ob-pulse"></span>'
                + '<svg class="ob-spin" viewBox="0 0 76 76"><circle cx="38" cy="38" r="36"/></svg>'
                + '<span class="ob-core"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">'
                + '<path d="M5.5 8h13l-1.1 12H6.6L5.5 8Z"/><path d="M9 8V7a3 3 0 0 1 6 0v1"/></svg></span></span>'
                + '<b class="ob-title"></b><span class="ob-text"></span></div>';
            bridge.querySelector('.ob-title').textContent = bn ? 'আপনার অর্ডার নিশ্চিত করা হচ্ছে…' : 'Confirming your order…';
            bridge.querySelector('.ob-text').textContent = bn ? 'অনুগ্রহ করে পেজটি বন্ধ করবেন না' : "Please don't close this page";
            document.body.appendChild(bridge);

            setTimeout(function () {
                if (bridge.parentNode && !bridge.dataset.leaving) {
                    bridge.dataset.leaving = '1';
                    bridge.classList.add('ob-leaving');
                    setTimeout(function () { bridge.remove(); }, 260);
                }
            }, 10000);
        })();
    </script>

    @if (!blank($analytics) && !request()->is('rate/*'))
        @foreach ($analytics as $analytic)
            @if (!blank($analytic->analyticSections))
                @foreach ($analytic->analyticSections as $section)
                    @if ($section->section == \App\Enums\AnalyticSection::BODY)
                        {!! \App\Support\MetaPixel::snippetHtml((string) $section->data, $metaPixel ?? [], $landingEvents['page_view'] ?? null) !!}
                    @endif
                @endforeach
            @endif
        @endforeach
    @endif

    {{-- Crawler-visible content, as real HTML inside the app container.
         It used to sit in <noscript>, which Readability-style extractors (and
         the answer engines built on them) drop, so a product page read by an
         AI agent was a name and a price. Now every crawler reads it, and a
         visitor sees the page's own text for the moment before the bundle
         runs: Vue 3's mount() empties #app before it renders, so nothing
         shows twice. The #app-end marker lets tests cut the block out. --}}
    <style>
        #prerender { max-width: 760px; margin: 0 auto; padding: 24px; line-height: 1.6; color: #2b2b2b; }
        #prerender h1 { font-size: 1.5rem; font-weight: 700; margin: 1.25rem 0 .75rem; }
        #prerender h2 { font-size: 1.2rem; font-weight: 700; margin: 1.5rem 0 .5rem; }
        #prerender h3 { font-size: 1rem; font-weight: 600; margin: 1rem 0 .25rem; }
        #prerender p { margin: 0 0 .75rem; }
        #prerender ul { list-style: disc; padding-left: 1.5rem; margin: 0 0 .75rem; }
        #prerender a { text-decoration: underline; }
        #prerender img { max-width: 100%; height: auto; }
    </style>
    <div id="app">
        <div id="prerender">
            @if ($product)
                <h1>{{ $product['name'] }}</h1>
                @if ($product['image'])
                    <img src="{{ $product['image'] }}" alt="{{ $product['name'] }}" width="600" height="600" style="max-width:100%;height:auto">
                @endif
                <p>{{ $product['description'] }}</p>
                @if ($product['price'])
                    <p><strong>Price: BDT {{ $product['price'] }}</strong></p>
                @endif
                <p>Available at Suglow with cash on delivery across Bangladesh.
                   Call <a href="tel:{{ $suglowPhone }}">{{ $suglowPhoneText }}</a> — open 24/7.</p>
            @elseif (!empty($productPage))
                {{-- The product as the app shows it: what an AI assistant or a
                     crawler that does not run JavaScript reads, quotes and
                     links to. Built by RootController::productFacts() from the
                     same data as the page, the JSON-LD and the feed. --}}
                <p><a href="{{ $siteUrl }}/">Home</a>
                    @if ($productPage['category_url'])
                        › <a href="{{ $productPage['category_url'] }}">{{ $productPage['category'] }}</a>
                    @endif
                    › {{ $productPage['name'] }}</p>
                <h1>{{ $productPage['name'] }}</h1>
                @if ($productPage['image'])
                    <img src="{{ $productPage['image'] }}" alt="{{ $productPage['name'] }}" width="600" height="600" style="max-width:100%;height:auto">
                @endif
                <p><strong>Price in Bangladesh: ৳{{ number_format($productPage['price'], 0) }}</strong>
                    @if ($productPage['regular_price'])
                        <del>৳{{ number_format($productPage['regular_price'], 0) }}</del>
                    @endif
                    — {{ $productPage['in_stock'] ? 'In stock' : 'Out of stock' }}</p>
                {{-- The fact table, the about block and the questions: the same
                     ProductSeoContent array the app renders and the markup states. --}}
                <ul>
                    @foreach ($productPage['facts'] ?? [] as $fact)
                        <li>{{ $fact['key'] }}:
                            @if (!empty($fact['url']))
                                <a href="{{ $fact['url'] }}">{{ $fact['value'] }}</a>
                            @else
                                {{ $fact['value'] }}
                            @endif
                        </li>
                    @endforeach
                </ul>
                <h2>About {{ $productPage['name'] }}</h2>
                @foreach ($productPage['paragraphs'] as $paragraph)
                    <p>{{ $paragraph }}</p>
                @endforeach
                @if (!empty($productPage['faqs']))
                    <h2>Frequently asked questions</h2>
                    @foreach ($productPage['faqs'] as $faq)
                        <h3>{{ $faq['question'] }}</h3>
                        <p>{{ $faq['answer'] }}</p>
                    @endforeach
                @endif
                @if (!empty($productPage['related']))
                    <h2>More {{ $productPage['category'] ?: 'products' }} at Suglow</h2>
                    <ul>
                        @foreach ($productPage['related'] as $relatedProduct)
                            <li><a href="{{ $relatedProduct['url'] }}">{{ $relatedProduct['name'] }}</a></li>
                        @endforeach
                    </ul>
                @endif
                <p>Order online or call <a href="tel:{{ $suglowPhone }}">{{ $suglowPhoneText }}</a> — open 24/7.</p>
            @elseif (!empty($blogPost))
                {{-- The full article, for crawlers that do not run JS. Rendered
                     as markup rather than stripped text so headings, lists and
                     internal links survive — those are the structure Google
                     reads an article by.

                     {!! !!} is deliberate: this is admin-authored content from
                     the editor, the same trust level as the CMS page bodies and
                     analytics blocks already rendered raw in this file. --}}
                <h1>{{ $blogPost['name'] }}</h1>
                @if (!empty($blogPost['article']['published_time']))
                    <p><time datetime="{{ $blogPost['article']['published_time'] }}">{{ \Illuminate\Support\Carbon::parse($blogPost['article']['published_time'])->format('d M, Y') }}</time>
                       @if (!empty($blogPost['article']['author'])) — {{ $blogPost['article']['author'] }} @endif
                    </p>
                @endif
                @if (!empty($blogPost['image']))
                    <img src="{{ $blogPost['image'] }}" alt="{{ $blogPost['name'] }}" width="1200" height="630" style="max-width:100%;height:auto">
                @endif
                @include('partials.blog-videos', ['videos' => $blogPost['videos'] ?? []])
                {!! $blogPost['body'] !!}
                <p><a href="{{ $siteUrl }}/blog">More articles on the Suglow blog</a> ·
                   <a href="{{ $siteUrl }}/product">Shop authentic cosmetics</a></p>
            @elseif (!empty($blogCategory))
                <h1>{{ $blogCategory['name'] }}</h1>
                <p>{{ $blogCategory['description'] }}</p>
                @if (!empty($blogCategory['posts']))
                    <ul>
                        @foreach ($blogCategory['posts'] as $blogCategoryPost)
                            <li><a href="{{ $blogCategoryPost['url'] }}">{{ $blogCategoryPost['name'] }}</a></li>
                        @endforeach
                    </ul>
                @endif
                <p><a href="{{ $siteUrl }}/blog">All Suglow blog articles</a></p>
            @elseif (!empty($brandPage))
                {{-- A brand's products as plain links, with prices - what an AI
                     assistant quotes for "CeraVe price in Bangladesh". --}}
                <p><a href="{{ $siteUrl }}/">Home</a> › <a href="{{ $siteUrl }}/product">All products</a> › {{ $brandPage['name'] }}</p>
                <h1>{{ $brandPage['name'] }} Price in Bangladesh</h1>
                <p>{{ $brandPage['description'] }}</p>
                @if (!empty($brandPage['products']))
                    <h2>{{ $brandPage['name'] }} products at Suglow</h2>
                    <ul>
                        @foreach ($brandPage['products'] as $brandProduct)
                            <li><a href="{{ $brandProduct['url'] }}">{{ $brandProduct['name'] }}</a>
                                @if ($brandProduct['price'] > 0) — ৳{{ number_format($brandProduct['price'], 0) }} @endif</li>
                        @endforeach
                    </ul>
                @endif
                @include('partials.collection-seo', ['content' => $brandPage['content'] ?? null])
                <p>100% authentic {{ $brandPage['name'] }}, sold by Suglow. Cash on delivery across Bangladesh.
                   Call <a href="tel:{{ $suglowPhone }}">{{ $suglowPhoneText }}</a> — open 24/7.</p>
            @elseif (!empty($listingPage))
                <h1>All Products — Authentic Cosmetics &amp; Skincare in Bangladesh</h1>
                <p>{{ $controllerSeo['description'] ?? '' }}</p>
                <h2>Shop by category</h2>
                @include('partials.category-links')
                @if (!empty($listingPage['brands']))
                    <h2>Shop by brand</h2>
                    <ul>
                        @foreach ($listingPage['brands'] as $listingBrand)
                            <li><a href="{{ $listingBrand['url'] }}">{{ $listingBrand['name'] }}</a></li>
                        @endforeach
                    </ul>
                @endif
                <p>Call <a href="tel:{{ $suglowPhone }}">{{ $suglowPhoneText }}</a> — open 24/7.</p>
            @elseif (!empty($collection['name']))
                {{-- A product-type or concern page (CollectionMetaResolver):
                     its products as plain links, then the same intro, brand
                     links and questions the shop page shows. --}}
                <p><a href="{{ $siteUrl }}/">Home</a> › <a href="{{ $siteUrl }}/product">All products</a>
                    @foreach ($collection['parents'] ?? [] as $parentCategory)
                        › <a href="{{ $parentCategory['url'] }}">{{ $parentCategory['name'] }}</a>
                    @endforeach
                    › {{ $collection['name'] }}</p>
                <h1>{{ $collection['heading'] }}</h1>
                <p>{{ $collection['description'] }}</p>
                @if (!empty($collection['products']))
                    <h2>{{ $collection['name'] }} products at Suglow</h2>
                    <ul>
                        @foreach ($collection['products'] as $collectionProduct)
                            <li><a href="{{ $collectionProduct['url'] }}">{{ $collectionProduct['name'] }}</a>
                                @if ($collectionProduct['price'] > 0) — ৳{{ number_format($collectionProduct['price'], 0) }} @endif</li>
                        @endforeach
                    </ul>
                @endif
                @if (!empty($collection['pairs']))
                    {{-- The /best/{type}-for-{concern} pages this type or
                         concern has: the question an answer engine is asked
                         ("best sunscreen for oily skin"), one click away. --}}
                    <h2>Best {{ $collection['name'] }} products by purpose</h2>
                    <ul>
                        @foreach ($collection['pairs'] as $collectionPair)
                            <li><a href="{{ $collectionPair['url'] }}">{{ $collectionPair['name'] }}</a> ({{ $collectionPair['count'] }})</li>
                        @endforeach
                    </ul>
                @endif
                @include('partials.collection-seo', ['content' => $collection['content'] ?? null])
                <p><a href="{{ $siteUrl }}/product">All products</a> ·
                   Call <a href="tel:{{ $suglowPhone }}">{{ $suglowPhoneText }}</a> — open 24/7.</p>
            @elseif (!empty($category['name']))
                {{-- A category's products as plain links: the SPA draws its
                     listing with JavaScript, so without these a crawler that
                     does not run it could not reach the products at all. --}}
                <p><a href="{{ $siteUrl }}/">Home</a>
                    @foreach ($category['parents'] ?? [] as $parentCategory)
                        › <a href="{{ $parentCategory['url'] }}">{{ $parentCategory['name'] }}</a>
                    @endforeach
                    › {{ $category['name'] }}</p>
                {{-- A fashion department ("Women's Fashion") is not asked for
                     by price; its meta carries its own heading. --}}
                <h1>{{ $category['h1'] ?? $category['name'] . ' Price in Bangladesh' }}</h1>
                <p>{{ $category['description'] }}</p>
                @if (!empty($category['products']))
                    <h2>{{ $category['name'] }} products at Suglow</h2>
                    <ul>
                        @foreach ($category['products'] as $categoryProduct)
                            {{-- With the price, like the brand and concern rows
                                 above: that is what an AI answer quotes for a
                                 "skin care price in Bangladesh" question. ?? 0
                                 because a meta row cached before this release
                                 carries no price. --}}
                            <li><a href="{{ $categoryProduct['url'] }}">{{ $categoryProduct['name'] }}</a>
                                @if (($categoryProduct['price'] ?? 0) > 0) — ৳{{ number_format($categoryProduct['price'], 0) }} @endif</li>
                        @endforeach
                    </ul>
                @endif
                @include('partials.collection-seo', ['content' => $category['content'] ?? null])
                <p><a href="{{ $siteUrl }}/product">All products</a> ·
                   Call <a href="tel:{{ $suglowPhone }}">{{ $suglowPhoneText }}</a> — open 24/7.</p>
            @elseif (!empty($fashionPage))
                {{-- The fashion department's front page (App\Support\FashionPage):
                     its departments, every category under them and the newest
                     products as plain links, and the questions - the app draws
                     the same page with JavaScript a crawler may never run. --}}
                <p><a href="{{ $siteUrl }}/">Home</a> › {{ $fashionPage['name'] }}</p>
                <h1>{{ $fashionPage['heading'] }}</h1>
                @foreach ($fashionPage['intro'] as $fashionParagraph)
                    <p>{{ $fashionParagraph }}</p>
                @endforeach
                @foreach ($fashionPage['departments'] as $fashionDepartment)
                    <h2><a href="{{ $fashionDepartment['url'] }}">{{ $fashionDepartment['name'] }}</a></h2>
                    @if (!empty($fashionDepartment['categories']))
                        <ul>
                            @foreach ($fashionDepartment['categories'] as $fashionCategory)
                                <li><a href="{{ $fashionCategory['url'] }}">{{ $fashionCategory['name'] }}</a>@if ($fashionCategory['count'] > 0) ({{ $fashionCategory['count'] }})@endif</li>
                            @endforeach
                        </ul>
                    @endif
                @endforeach
                @if (!empty($fashionPage['products']))
                    <h2>New arrivals in {{ mb_strtolower($fashionPage['name']) }}</h2>
                    <ul>
                        @foreach ($fashionPage['products'] as $fashionProduct)
                            <li><a href="{{ $fashionProduct['url'] }}">{{ $fashionProduct['name'] }}</a>
                                @if (($fashionProduct['price'] ?? 0) > 0) — ৳{{ number_format($fashionProduct['price'], 0) }} @endif</li>
                        @endforeach
                    </ul>
                @endif
                @if (!empty($fashionPage['faqs']))
                    <h2>Frequently asked questions</h2>
                    @foreach ($fashionPage['faqs'] as $fashionFaq)
                        <h3>{{ $fashionFaq['question'] }}</h3>
                        <p>{{ $fashionFaq['answer'] }}</p>
                    @endforeach
                @endif
                <p><a href="{{ $siteUrl }}/product">All products</a> ·
                   Call <a href="tel:{{ $suglowPhone }}">{{ $suglowPhoneText }}</a> — open 24/7.</p>
            @elseif (!empty($storesPage))
                {{-- The Rangpur store page (App\Support\StoresPage): both
                     outlets, the Korean brands in stock and the questions, as
                     real HTML for crawlers and assistants. --}}
                <p><a href="{{ $siteUrl }}/">Home</a> › Stores in Rangpur</p>
                <h1>{{ $storesPage['heading'] }}</h1>
                @foreach ($storesPage['intro'] as $storesParagraph)
                    <p>{{ $storesParagraph }}</p>
                @endforeach
                @foreach ($storesPage['stores'] as $storeItem)
                    <h2 id="{{ $storeItem['id'] }}">{{ $storeItem['name'] }}</h2>
                    <p>{{ $storeItem['street'] }}, {{ $storeItem['locality'] }} {{ $storeItem['postal_code'] }}, Bangladesh<br>
                       {{ $storeItem['landmark'] }}<br>
                       @if (!empty($storeItem['hours_text']))
                           Opening hours: {{ $storeItem['hours_text'] }}<br>
                       @endif
                       Phone: <a href="tel:{{ $storeItem['phone'] }}">{{ $storeItem['phone_text'] }}</a> ·
                       <a href="{{ $storeItem['place_url'] }}">Open in Google Maps</a> ·
                       <a href="{{ $storeItem['directions_url'] }}">Get directions</a> ·
                       <a href="{{ $storeItem['review_url'] }}" rel="nofollow">Review this store on Google</a></p>
                @endforeach
                @if (!empty($storesPage['brands']))
                    <h2>{{ $storesPage['brands_heading'] }}</h2>
                    <ul>
                        @foreach ($storesPage['brands'] as $storeBrand)
                            <li><a href="{{ $storeBrand['url'] }}">{{ $storeBrand['name'] }}</a> ({{ $storeBrand['count'] }})</li>
                        @endforeach
                    </ul>
                @endif
                @if (!empty($storesPage['korean_url']))
                    <p><a href="{{ $storesPage['korean_url'] }}">Every Korean skincare and cosmetics product at Suglow, with current prices</a></p>
                @endif
                @if (!empty($storesPage['japanese_brands']))
                    <h2>{{ $storesPage['japanese_heading'] }}</h2>
                    <ul>
                        @foreach ($storesPage['japanese_brands'] as $storeJapaneseBrand)
                            <li><a href="{{ $storeJapaneseBrand['url'] }}">{{ $storeJapaneseBrand['name'] }}</a> ({{ $storeJapaneseBrand['count'] }})</li>
                        @endforeach
                    </ul>
                @endif
                @if (!empty($storesPage['japanese_url']))
                    <p><a href="{{ $storesPage['japanese_url'] }}">Every Japanese skincare and cosmetics product at Suglow, with current prices</a></p>
                @endif
                @if (!empty($storesPage['categories']))
                    <h2>What you will find in store</h2>
                    <ul>
                        @foreach ($storesPage['categories'] as $storeCategory)
                            <li><a href="{{ $storeCategory['url'] }}">{{ $storeCategory['name'] }}</a></li>
                        @endforeach
                    </ul>
                @endif
                <h2>Frequently asked questions</h2>
                @foreach ($storesPage['faqs'] as $storeFaq)
                    <h3>{{ $storeFaq['question'] }}</h3>
                    <p>{{ $storeFaq['answer'] }}</p>
                @endforeach
                @if (!empty($storesPage['bangla']))
                    {{-- The same answers in Bangla (StoresPage::bangla). --}}
                    <section lang="bn">
                        <h2>{{ $storesPage['bangla']['heading'] }}</h2>
                        <p>{{ $storesPage['bangla']['intro'] }}</p>
                        @foreach ($storesPage['bangla']['faqs'] as $storeBanglaFaq)
                            <h3>{{ $storeBanglaFaq['question'] }}</h3>
                            <p>{{ $storeBanglaFaq['answer'] }}</p>
                        @endforeach
                    </section>
                @endif
                <p><a href="{{ $siteUrl }}/product">Shop online</a> ·
                   Call <a href="tel:{{ $suglowPhone }}">{{ $suglowPhoneText }}</a> — open 24/7.</p>
            @elseif (!empty($cmsPage))
                {{-- About / Support / Legal as written in the page editor. Raw
                     on purpose: admin-authored, the same trust level as the
                     blog bodies above. --}}
                <p><a href="{{ $siteUrl }}/">Home</a> › {{ $cmsPage['name'] }}</p>
                <h1>{{ $cmsPage['name'] }}</h1>
                {!! $cmsPage['body'] !!}
                @include('partials.policy-links')
                <p><a href="{{ $siteUrl }}/product">Shop authentic cosmetics</a> ·
                   Call <a href="tel:{{ $suglowPhone }}">{{ $suglowPhoneText }}</a> — open 24/7.</p>
            @elseif (!empty($notFound))
                {{-- A dead link should still lead somewhere. --}}
                <h1>Page not found</h1>
                <p>This page is not on Suglow any more. These are good places to continue:</p>
                <ul>
                    <li><a href="{{ $siteUrl }}/">Home</a></li>
                    <li><a href="{{ $siteUrl }}/product">All products</a></li>
                    <li><a href="{{ $siteUrl }}/offers">Offers</a></li>
                </ul>
            @elseif ($controllerSeo)
                <h1>{{ $controllerSeo['title'] }}</h1>
                @if (!empty($controllerSeo['image']))
                    <img src="{{ $controllerSeo['image'] }}" alt="{{ $controllerSeo['title'] }}" width="600" height="600" style="max-width:100%;height:auto">
                @endif
                <p>{{ $controllerSeo['description'] }}</p>
                <p>Available at Suglow with cash on delivery across Bangladesh.
                   Call <a href="tel:{{ $suglowPhone }}">{{ $suglowPhoneText }}</a> — open 24/7.</p>
            @else
                <h1>Suglow — Authentic Korean &amp; Imported Cosmetics in Bangladesh</h1>
                <p>
                    Suglow is one of Bangladesh's largest authentic cosmetics and skincare retailers.
                    We import our products directly from South Korea, Japan, Malaysia, Thailand and
                    Indonesia, and operate our own warehouse in Kuala Lumpur. Orders are delivered
                    nationwide across Bangladesh with cash on delivery available, and shoppers in
                    Rangpur can buy in person at <a href="{{ $siteUrl }}/stores">our two Rangpur outlets</a>.
                </p>

                <h2>Product categories</h2>
                @include('partials.category-links')

                {{-- The Korean and Japanese ranges: each page (once published)
                     and its brand pages, so "Korean cosmetics", "K-beauty",
                     "Japanese skincare" and "Rangpur" meet on the homepage a
                     crawler reads. See App\Support\BrandOrigins. --}}
                @foreach (\App\Support\BrandOrigins::pages() as $homeOriginSlug => $homeOrigin)
                    @php($homeOriginBrands = \App\Support\Stores::originBrands($homeOrigin['code'], 12))
                    @php($homeOriginPublished = \App\Support\CollectionMetaResolver::isPublished(\App\Support\CollectionMetaResolver::ORIGIN, $homeOriginSlug))
                    @if ($homeOriginPublished || !empty($homeOriginBrands))
                        <h2>{{ $homeOrigin['adjective'] }} skincare and cosmetics ({{ $homeOrigin['short'] }}) at Suglow</h2>
                        @if ($homeOriginPublished)
                            <p><a href="{{ $siteUrl }}/{{ $homeOriginSlug }}">Every {{ $homeOrigin['adjective'] }} skincare and cosmetics product at Suglow, with current prices</a>
                               — imported directly from {{ $homeOrigin['country'] }}, in stock at our Rangpur outlets and delivered anywhere in Bangladesh.</p>
                        @else
                            <p>{{ $homeOrigin['adjective'] }} skincare and cosmetics imported directly from {{ $homeOrigin['country'] }}, in stock at our Rangpur outlets and delivered anywhere in Bangladesh.</p>
                        @endif
                        @if (!empty($homeOriginBrands))
                            <ul>
                                @foreach ($homeOriginBrands as $homeOriginBrand)
                                    <li><a href="{{ $homeOriginBrand['url'] }}">{{ $homeOriginBrand['name'] }}</a> ({{ $homeOriginBrand['count'] }})</li>
                                @endforeach
                            </ul>
                        @endif
                    @endif
                @endforeach

                @php($fallbackBrands = \App\Support\BrandMetaResolver::all())
                @if (!empty($fallbackBrands))
                    <h2>Brands at Suglow</h2>
                    <ul>
                        @foreach ($fallbackBrands as $fallbackBrand)
                            <li><a href="{{ $fallbackBrand['url'] }}">{{ $fallbackBrand['name'] }}</a></li>
                        @endforeach
                    </ul>
                @endif

                {{-- The same questions and answers the FAQPage markup carries,
                     from the one list in SiteSchema, word for word. --}}
                <h2>Frequently asked questions</h2>
                @foreach (\App\Support\SiteSchema::homepageFaqs() as $homeFaq)
                    <h3>{{ $homeFaq['question'] }}</h3>
                    <p>{{ $homeFaq['answer'] }}</p>
                @endforeach

                <h2>Our outlets in Rangpur</h2>
                @foreach (\App\Support\Stores::all() as $homeStore)
                    <p><strong>{{ $homeStore['short'] }}:</strong> {{ $homeStore['street'] }}, {{ $homeStore['locality'] }} {{ $homeStore['postal_code'] }}
                       — <a href="{{ $homeStore['maps_url'] }}">map</a></p>
                @endforeach
                <p><a href="{{ $siteUrl }}/stores">Our Rangpur stores: addresses, directions and the Korean brands in stock</a></p>
                @include('partials.policy-links')
            @endif

        </div>
    </div>
    <div id="app-end"></div>

    @if (!blank($analytics) && !request()->is('rate/*'))
        @foreach ($analytics as $analytic)
            @if (!blank($analytic->analyticSections))
                @foreach ($analytic->analyticSections as $section)
                    @if ($section->section == \App\Enums\AnalyticSection::FOOTER)
                        {!! \App\Support\MetaPixel::snippetHtml((string) $section->data, $metaPixel ?? [], $landingEvents['page_view'] ?? null) !!}
                    @endif
                @endforeach
            @endif
        @endforeach
    @endif

    <script>
        const APP_URL = "{{ env('VITE_HOST') }}";
        const APP_DEMO = "{{ env('VITE_DEMO') }}";
        const APP_KEY = "{{ env('VITE_API_KEY') }}";
    </script>

    <script src="{{ asset('themes/default/js/modal.js') }}"></script>
    <script src="{{ asset('themes/default/js/customScript.js') }}"></script>
    <script src="{{ asset('themes/default/js/tabs.js') }}"></script>

</body>

</html>
