<?php

namespace App\Http\Controllers\Frontend;

use App\Enums\Ask;
use App\Enums\Status;
use App\Http\Controllers\Controller;
use App\Http\Resources\SettingResource;
use App\Http\Requests\PaginateRequest;
use App\Http\Resources\SimpleProductDetailsResource;
use App\Http\Resources\SliderResource;
use App\Models\Analytic;
use App\Models\Campaign;
use App\Models\Product;
use App\Models\ProductSection;
use App\Models\Promotion;
use App\Enums\SliderPosition;
use App\Models\Slider;
use App\Models\SlugRedirect;
use App\Models\ThemeSetting;
use App\Support\BlogMetaResolver;
use App\Support\BrandMetaResolver;
use App\Support\CategoryMetaResolver;
use App\Support\CollectionMetaResolver;
use App\Support\Fashion;
use App\Support\FashionPage;
use App\Support\HubSchema;
use App\Support\LandingEvents;
use App\Support\MediaUrl;
use App\Support\MetaPixel;
use App\Support\PageMetaResolver;
use App\Support\ProductSeoContent;
use App\Support\TikTokPixel;
use App\Support\SeoSchema;
use App\Support\StorefrontPaths;
use App\Support\StoresPage;
use App\Support\ViteAssets;
use App\Services\ProductService;
use App\Services\SettingService;
use App\Services\SliderService;
use Illuminate\Database\Eloquent\Model;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class RootController extends Controller
{
    public function index(): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application
    {
        return $this->shell([
            'preloadImages' => $this->heroPreloads(),
            // The hero slides, so the banner is in the first paint instead of
            // waiting for GET /api/frontend/slider after the bundle. Measured
            // on a throttled 4G phone with Swiper started after that paint
            // (SliderComponent::initHero): largest paint 2.60s -> 2.42s, first
            // paint +0.04s. With Swiper starting inside the render it was a
            // wash, which is why it was not done before.
            //
            // And, for the sections under it, whatever the API is holding a
            // copy of right now - read back, never built a second time (see
            // App\Support\HomeBootApi). The first screen is then drawn in one
            // go instead of a section per round trip.
            'bootApi' => $this->heroBootApi() + app(\App\Support\HomeBootApi::class)->answers(),
        ]);
    }

    /**
     * GET /api/frontend/slider's answer for the hero, keyed by the exact URL
     * SliderComponent asks for. Same service and resource as the API.
     *
     * @return array<string, array>
     */
    private function heroBootApi(): array
    {
        $query = [
            'paginate'     => 0,
            'order_column' => 'id',
            'order_type'   => 'desc',
            'status'       => Status::ACTIVE,
            'position'     => SliderPosition::HERO,
        ];
        $key = 'frontend/slider?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        return $this->bootAnswer($key, 'the hero slides', function () use ($key, $query) {
            $request = PaginateRequest::create('/api/' . $key, 'GET', $query);

            return SliderResource::collection(app(SliderService::class)->list($request))->response($request)->getData(true);
        });
    }

    /**
     * The first hero slide - the home page's largest paint. The app only asks
     * for the slides once its bundle has run, so on a 4G phone the banner
     * started downloading ~3s in and finished at ~4.8s. Named here, it
     * downloads alongside the bundle. Same query and same URLs as the
     * SliderComponent's request, or the browser would fetch two images.
     *
     * @return array<int, array{href: string, media: ?string}>
     */
    private function heroPreloads(): array
    {
        try {
            $slides = Slider::with('media')
                ->where('status', Status::ACTIVE)
                ->where('position', SliderPosition::HERO)
                ->orderByDesc('id')
                ->get();

            $slide = $slides->first();

            if (!$slide) {
                return [];
            }

            // Phone images replace the banners below 640px (the <source> in
            // SliderComponent) only when EVERY hero slide has one - the slides
            // share one shape - so each width preloads only what it shows.
            if ($slides->every(fn (Slider $each) => (bool) $each->mobile_image)) {
                return [
                    ['href' => $slide->mobile_image, 'media' => '(max-width: 639px)'],
                    ['href' => $slide->image, 'media' => '(min-width: 640px)'],
                ];
            }

            return [['href' => $slide->image, 'media' => null]];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Every address without its own web route. Real SPA screens get the shell
     * (private ones marked noindex); anything else is a 404 - with the shop's
     * header and search around it, so a dead link still leads somewhere.
     */
    public function spa(Request $request): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application|\Illuminate\Http\Response
    {
        $path = $request->path() === '/' ? '' : $request->path();

        switch (StorefrontPaths::classify($path)) {
            case StorefrontPaths::INDEX:
                return $this->shell();

            case StorefrontPaths::NOINDEX:
                return $this->shell(['seo' => [
                    'title'       => 'Suglow — Authentic Cosmetics & Skincare in Bangladesh',
                    'description' => 'Shop authentic cosmetics & skincare at Suglow. Imported from South Korea, Japan, Malaysia, Thailand & Indonesia. Cash on delivery across Bangladesh.',
                    'keywords'    => null,
                    // A checkout or account screen has nothing to rank for and
                    // no canonical address worth declaring.
                    'canonical'   => null,
                    'image'       => null,
                    'type'        => 'website',
                    'robots'      => 'noindex, follow',
                ]]);
        }

        abort_if(StorefrontPaths::looksLikeFile($path), 404);

        return $this->notFound();
    }

    /**
     * The storefront's 404: the SPA shell (which renders the "not found"
     * screen with full navigation) under a real 404 status, so search engines
     * drop the address instead of indexing an empty page. Also rendered for
     * a missing product, category, brand or post - see bootstrap/app.php.
     */
    public function notFound(): \Illuminate\Http\Response
    {
        return response($this->shell([
            'seo' => [
                'title'       => 'Page Not Found | Suglow',
                'description' => 'This page is not on Suglow any more. Browse authentic cosmetics and skincare with cash on delivery across Bangladesh.',
                'keywords'    => null,
                'canonical'   => null,
                'image'       => null,
                'type'        => 'website',
                'robots'      => 'noindex, follow',
            ],
            'notFound' => true,
        ]), 404);
    }

    public function product(Product $product): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application
    {
        abort_unless($product->status === Status::ACTIVE, 404);
        // Stocked for the till, not for the website.
        abort_if($product->pos_only == Ask::YES, 404);

        $product = Product::query()
            // reviews.user feeds the Review markup in SeoSchema. Eager-loaded
            // so five reviews do not become five extra queries per page render.
            ->with(['seo.media', 'media', 'category', 'brand', 'variations', 'reviews.user'])
            ->withSum('stockItems', 'quantity')
            ->withReviewRating()
            ->findOrFail($product->id);

        // The written SEO description, or - for the products added since the
        // SEO import, whose only description was their own name - one built
        // from the product's real facts. See SeoSchema::fallbackDescription().
        //
        // Capped for the <meta> and the social preview: a product with a
        // written description and no SEO row gave them its whole first
        // block, and Google shows about 160 characters of it.
        $description = SeoSchema::metaDescription(SeoSchema::description($product));
        // "... Price in Bangladesh" is how shoppers here search for a product,
        // and it is the form the imported SEO titles already take.
        $title = SeoSchema::cleanName($product->seo?->title) ?: SeoSchema::cleanName($product->name) . ' Price in Bangladesh';
        $keywordValues = json_decode((string) $product->seo?->meta_keyword, true);
        if (!is_array($keywordValues)) {
            // Legacy rows stored as a plain comma-separated string.
            $keywordValues = array_values(array_filter(array_map('trim', explode(',', (string) $product->seo?->meta_keyword))));
        }
        $keywords = implode(', ', $keywordValues);
        // Config-derived, not route(): route() builds against whatever host the
        // request arrived on, so a hit on the bare IP, on http rather than
        // https, or on www would emit a canonical pointing at that variant —
        // which is precisely how a page ends up splitting its own ranking.
        $canonical = rtrim((string) config('app.url'), '/') . '/product/' . rawurlencode($product->slug);
        // Decided on the media rows, not on the accessors.
        //
        // This used to read `$product->seo?->cover ?: $product->cover`, and the
        // `?:` never once fell through: ProductSeo::cover returns the generic
        // placeholder when no SEO image was uploaded, and a placeholder path is
        // a non-empty string. So every product that had a product_seos row
        // without its own image - which is nearly all of them - advertised
        // /images/default/seo/cover.png to WhatsApp and Facebook instead of its
        // own photo. The one product anyone had uploaded an SEO image for was
        // also the one product whose link preview worked.
        //
        // Picking the media first means the URL and the dimensions below are
        // taken from the same decision, so the size can never describe a
        // different picture than the one og:image points at.
        $seoMedia     = $product->seo?->getMedia('product-seo')->last();
        $productMedia = $product->getMedia('product')->first();

        $imageMedia = $seoMedia ?: $productMedia;
        // No media row at all: `cover` is the stock placeholder, and sharing a
        // grey "no image" square is worse than sharing the brand card, which
        // master.blade.php falls back to when the image is null (at its real
        // 1200x630, so WhatsApp draws the wide card). The same rule the
        // JSON-LD follows - see SeoSchema::images().
        $image      = $imageMedia ? ($seoMedia ? $product->seo->cover : $product->cover) : null;
        $imageSize  = MediaUrl::dimensions($imageMedia, 'cover');

        // The wide 1200x630 card, when that conversion has really been
        // generated for this photo: at 405x405 WhatsApp and Messenger draw
        // the small square thumbnail instead of the card. Only for the
        // product's own photo - an SEO image lives on ProductSeo, which has
        // no `social` conversion - and only when the file exists, so a photo
        // whose card was never generated keeps today's image and today's
        // measured size.
        if (!$seoMedia && ($socialImage = $product->social_image)) {
            $image     = $socialImage;
            $imageSize = [1200, 630];
        }

        $structuredData = SeoSchema::product($product);

        // Commerce facts for the og/product:* tags Facebook renders under a
        // link preview. Read back out of the schema rather than recomputed, so
        // the price and availability in the preview cannot drift from the
        // price and availability in the JSON-LD.
        $commerce = [
            // A product sold in several sizes has an AggregateOffer instead of
            // one price; the preview shows the cheapest size, as the page does.
            'price' => $structuredData['offers']['price'] ?? $structuredData['offers']['lowPrice'] ?? null,
            'currency' => $structuredData['offers']['priceCurrency'] ?? 'BDT',
            'availability' => $structuredData['offers']['availability'] ?? null,
            // Not the raw name: the placeholder "No Brand" is a brand row too,
            // and it was showing in link previews. Same rule as the JSON-LD.
            'brand' => SeoSchema::brandName($product),
            'sku' => $product->sku,
        ];

        return $this->shell([
            'seo' => compact('title', 'description', 'keywords', 'canonical', 'image')
                + ['image_width' => $imageSize[0] ?? null, 'image_height' => $imageSize[1] ?? null]
                + ['type' => 'product', 'robots' => 'index, follow, max-image-preview:large']
                + ['commerce' => $commerce],
            // productPage() = the Product schema above plus a BreadcrumbList
            // in one @graph. Commerce keeps reading $structuredData so the
            // og/product:* tags still cannot drift from the offers block.
            'structuredData' => SeoSchema::productPage($product),
            'productPage' => $this->productFacts($product, $structuredData),
            // The server's ViewContent for this visit - see LandingEvents.
            'landingProduct' => $product,
            // The page's largest paint is the first gallery photo, which the
            // app only asks for after its bundle and the product request. The
            // same URL ProductDetailsComponent shows at each width: below
            // 640px its phone copy (`phone_images`, a <source> in the
            // gallery), above it the preview (`images`).
            'preloadImages' => $productMedia ? $this->galleryPreloads($product) : [],
            // After the bundle, the gallery still waited for two more trips:
            // the page's own chunk, then GET /api/frontend/product/show. Both
            // now come with the HTML (see resources/js/services/bootApi.js).
            // Measured on a throttled 4G phone, together with the storefront
            // shell drawing before the router (DefaultComponent): largest
            // paint 3.24s -> 3.02s, first paint 2.82s -> 2.50s. Either one
            // alone made one of the two later.
            'bootApi' => $this->productBootApi($product),
            'modulePreloads' => ViteAssets::chunkPreloads('resources/js/components/frontend/product/ProductDetailsComponent.vue'),
        ]);
    }

    /**
     * One preload per width the gallery can show the first photo at, so a
     * phone fetches only its phone copy and a desktop only the preview. A
     * photo without a phone copy yet has one URL for both, as before.
     *
     * @return array<int, array{href: string, media: ?string}>
     */
    private function galleryPreloads(Product $product): array
    {
        $preview = $product->preview;
        $phone   = $product->phonePreviews[0] ?? $preview;

        if ($phone === $preview) {
            return [['href' => $preview, 'media' => null]];
        }

        return [
            ['href' => $phone, 'media' => '(max-width: 639px)'],
            ['href' => $preview, 'media' => '(min-width: 640px)'],
        ];
    }

    /**
     * The answer GET /api/frontend/product/show/{slug} gives the product page,
     * keyed by the exact URL ProductDetailsComponent asks for
     * (frontendProduct/show with slug + review_limit 3), so the app can draw
     * the gallery without that round trip.
     *
     * @return array<string, array>
     */
    private function productBootApi(Product $product): array
    {
        $slug = (string) $product->slug;
        $key  = 'frontend/product/show/' . $slug . '?slug=' . rawurlencode($slug) . '&review_limit=3';

        return $this->bootAnswer($key, 'the product', function () use ($product, $key, $slug) {
            $request = Request::create('/api/' . $key, 'GET', ['slug' => $slug, 'review_limit' => 3]);
            $found   = app(ProductService::class)->showWithRelation($product, $request);

            return $found ? (new SimpleProductDetailsResource($found))->response($request)->getData(true) : null;
        });
    }

    /**
     * One API answer for window.__BOOT_API__ (resources/js/services/bootApi.js).
     *
     * Built as a guest in English: the API's answer for a visitor with no
     * login and no language chosen, which is what an ad click is. The app uses
     * it only for such a visitor, and only once. Any failure here just leaves
     * it out and the app asks the API, as before.
     *
     * @return array<string, array>
     */
    private function bootAnswer(string $key, string $what, callable $build): array
    {
        $locale = app()->getLocale();

        try {
            app()->setLocale('en');
            $answer = $build();

            return is_array($answer) ? [$key => $answer] : [];
        } catch (\Throwable $e) {
            Log::warning('Could not inline ' . $what . ' in the page: ' . $e->getMessage());

            return [];
        } finally {
            app()->setLocale($locale);
        }
    }

    /**
     * What the page says about the product, as plain HTML for readers that
     * never run JavaScript - ChatGPT, Perplexity, Claude and most AI crawlers,
     * and Google before it renders. Until now they saw the product's name and
     * a phone number; the price, brand, description and questions-and-answers
     * existed only inside the Vue app.
     *
     * Everything here is what the app itself shows the customer, so it is the
     * same page described twice, not separate content for robots.
     */
    private function productFacts(Product $product, array $schema): array
    {
        $siteUrl  = rtrim((string) config('app.url'), '/');
        $pricing  = SeoSchema::pricing($product);
        $category = $product->category;

        // About, questions and facts for every product, from live data; the
        // same array the product API and the FAQPage markup are built from.
        $content = ProductSeoContent::build($product);

        // Products from the same category: the links a crawler follows to the
        // rest of the catalogue, since the app's own "related products" row is
        // drawn by JavaScript it never runs.
        $related = [];
        try {
            if ($category) {
                $related = Product::query()
                    ->select(['id', 'name', 'slug'])
                    ->where('product_category_id', $category->id)
                    ->where('id', '<>', $product->id)
                    ->where('status', Status::ACTIVE)
                    ->storefront()
                    ->whereNotNull('slug')
                    ->where('slug', '<>', '')
                    ->latest('id')
                    ->limit(12)
                    ->get()
                    ->map(fn ($item) => [
                        'name' => SeoSchema::cleanName($item->name),
                        'url'  => $siteUrl . '/product/' . rawurlencode($item->slug),
                    ])
                    ->all();
            }
        } catch (\Throwable $e) {
            $related = [];
        }

        return [
            'name'          => SeoSchema::cleanName($product->name),
            'brand'         => SeoSchema::brandName($product),
            'brand_url'     => SeoSchema::brandName($product)
                ? (filled($product->brand->slug) ? BrandMetaResolver::url($product->brand->slug) : $siteUrl . '/product?brand=' . $product->brand->id)
                : null,
            'category'      => SeoSchema::cleanName($category?->name) ?: null,
            'category_url'  => $category?->slug ? $siteUrl . '/product-category/' . rawurlencode($category->slug) : null,
            'price'         => $pricing['current'],
            'regular_price' => $pricing['on_sale'] ? $pricing['regular'] : null,
            'in_stock'      => SeoSchema::isInStock($product),
            'sku'           => $product->sku,
            'gtin'          => ($gtin = SeoSchema::gtinFor($product)) ? (string) reset($gtin) : null,
            'image'         => $schema['image'][0] ?? null,
            'paragraphs'    => $content['about'],
            'about'         => $content['about'],
            'faqs'          => $content['faqs'],
            'facts'         => $content['facts'],
            'related'       => $related,
        ];
    }

    /**
     * /product-category/{slug} — the clean category URL.
     *
     * Vue owns the same path client-side, so this only has to make the raw HTML
     * correct for crawlers. An unknown or inactive slug 404s rather than
     * rendering an empty listing under a real-looking URL.
     */
    public function category(string $slug): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application|\Illuminate\Http\RedirectResponse
    {
        // The fashion department's root has a front page of its own. One
        // address for "fashion", so every menu, tile and breadcrumb that
        // links the category lands there and its ranking is not split in two.
        if (Fashion::isRootSlug($slug) && Fashion::exists()) {
            return redirect()->to(Fashion::url(), 301);
        }

        $meta = CategoryMetaResolver::forSlug($slug);

        // A renamed category (or one whose slug the old "NULL" bug mangled):
        // send search engines and shared links on to the page's new address,
        // passing its ranking along, instead of a dead end.
        if ($meta === null && ($target = SlugRedirect::target(SlugRedirect::PRODUCT_CATEGORY, $slug))) {
            return redirect()->to(
                rtrim((string) config('app.url'), '/') . '/product-category/' . rawurlencode($target),
                301
            );
        }

        abort_if($meta === null, 404);

        return $this->shell([
            'seo' => [
                'title' => $meta['title'],
                'description' => $meta['description'],
                'keywords' => $meta['keywords'],
                'canonical' => $meta['url'],
                'image' => $meta['image'],
                'type' => 'website',
                'robots' => $meta['robots'] ?? 'index, follow, max-image-preview:large',
            ],
            'structuredData' => CategoryMetaResolver::structuredData($meta),
            'category' => $meta,
        ]);
    }

    /** The complete brand directory, also reachable on a direct visit or refresh. */
    public function brands(): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application
    {
        return $this->shell([
            'seo' => [
                'title'       => 'Shop by Brand | Suglow',
                'description' => 'Browse all skincare, makeup and beauty brands at Suglow. Choose a brand to shop its authentic products in Bangladesh.',
                'keywords'    => null,
                'canonical'   => rtrim((string) config('app.url'), '/') . '/brands',
                'image'       => null,
                'type'        => 'website',
                'robots'      => 'index, follow, max-image-preview:large',
            ],
            // A Brand node per brand page: the directory links all 118 of
            // them and used to pass them no entity context.
            'structuredData' => HubSchema::brands(),
        ]);
    }

    /**
     * /brand/{slug} — a brand's own page: "CeraVe price in Bangladesh".
     *
     * Vue renders the listing on the same path; this makes the raw HTML right
     * for crawlers. An unknown, inactive or placeholder brand 404s.
     */
    public function brand(string $slug): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application|\Illuminate\Http\RedirectResponse
    {
        $meta = BrandMetaResolver::forSlug($slug);

        // A renamed brand ("HIMALOYA" corrected to "Himalaya"): the old
        // address passes its ranking on with a 301 instead of a dead end.
        if ($meta === null && ($target = SlugRedirect::target(SlugRedirect::PRODUCT_BRAND, $slug))) {
            return redirect()->to(BrandMetaResolver::url($target), 301);
        }

        abort_if($meta === null, 404);

        return $this->shell([
            'seo' => [
                'title'       => $meta['title'],
                'description' => $meta['description'],
                'keywords'    => $meta['keywords'],
                'canonical'   => $meta['url'],
                'image'       => $meta['image'],
                'type'        => 'website',
                'robots'      => $meta['robots'],
            ],
            'structuredData' => BrandMetaResolver::structuredData($meta),
            'brandPage'      => $meta,
        ]);
    }

    /** /product-type/{slug} — a product type's own page ("serum price in bangladesh"). */
    public function collectionType(string $slug): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application
    {
        return $this->collection(CollectionMetaResolver::TYPE, $slug);
    }

    /** /concern/{slug} — a skin or hair concern's own page ("acne products bangladesh"). */
    public function collectionConcern(string $slug): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application
    {
        return $this->collection(CollectionMetaResolver::CONCERN, $slug);
    }

    /** /best/{type}-for-{concern} — the products that match both ("best sunscreen for oily skin in bangladesh"). */
    public function collectionBest(string $slug): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application|\Illuminate\Http\RedirectResponse
    {
        // A combination that no longer has a page of its own (too little
        // choice, or not a question anyone asks) sends its visitors, and the
        // address Google still holds, to the type's page or the concern's.
        if (CollectionMetaResolver::forSlug(CollectionMetaResolver::PAIR, $slug) === null
            && ($moved = CollectionMetaResolver::pairFallback($slug)) !== null) {
            return redirect()->to($moved, 301);
        }

        return $this->collection(CollectionMetaResolver::PAIR, $slug);
    }

    /** /korean-skincare, /japanese-skincare — every product from one country ("korean skincare price in bangladesh"). */
    public function collectionOrigin(string $originPage): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application
    {
        return $this->collection(CollectionMetaResolver::ORIGIN, $originPage);
    }

    /**
     * Vue renders the listing on the same path; this makes the raw HTML right
     * for crawlers. A page with too few products, or a type whose topic is a
     * category, is a 404 (see CollectionMetaResolver).
     */
    private function collection(string $kind, string $slug): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application
    {
        $meta = CollectionMetaResolver::forSlug($kind, $slug);

        abort_if($meta === null, 404);

        return $this->shell([
            'seo' => [
                'title'       => $meta['title'],
                'description' => $meta['description'],
                'keywords'    => $meta['keywords'],
                'canonical'   => $meta['url'],
                'image'       => $meta['image'],
                'type'        => 'website',
                'robots'      => $meta['robots'],
            ],
            'structuredData' => CollectionMetaResolver::structuredData($meta),
            'collection'     => $meta,
        ]);
    }

    /**
     * /product — every product. Its own title, and links to every brand page
     * for crawlers, which cannot run the SPA listing.
     */
    public function listing(): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application
    {
        $siteUrl = rtrim((string) config('app.url'), '/');

        return $this->shell([
            'seo' => [
                'title'       => 'All Products — Authentic Cosmetics & Skincare Price in Bangladesh | Suglow',
                'description' => 'Browse every authentic cosmetic, skincare, hair care and fragrance product at Suglow. Original imports, cash on delivery across Bangladesh.',
                'keywords'    => null,
                // Query-string variants (?brand=, ?name=, sorting) all
                // canonicalise here, so they never compete with each other.
                'canonical'   => $siteUrl . '/product',
                'image'       => null,
                'type'        => 'website',
                'robots'      => 'index, follow, max-image-preview:large',
            ],
            // CollectionPage + BreadcrumbList + ItemList, like every category
            // page: the all-products hub had no structured data at all.
            'structuredData' => HubSchema::listing(),
            'listingPage' => ['brands' => BrandMetaResolver::all()],
        ]);
    }

    /**
     * /offers — the discounts page.
     */
    public function offers(): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application
    {
        return $this->shell([
            'seo' => [
                'title'       => 'Offers & Discounts on Authentic Cosmetics in Bangladesh | Suglow',
                'description' => 'Current offers and discounts on authentic skincare, makeup and cosmetics at Suglow. Limited-time prices, cash on delivery across Bangladesh.',
                'keywords'    => null,
                'canonical'   => rtrim((string) config('app.url'), '/') . '/offers',
                'image'       => null,
                'type'        => 'website',
                'robots'      => 'index, follow, max-image-preview:large',
            ],
            'structuredData' => HubSchema::offers(),
        ]);
    }

    /**
     * /most-popular — the best sellers. Fell through to the generic title.
     */
    public function mostPopular(): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application
    {
        return $this->shell([
            'seo' => [
                'title'       => 'Most Popular Cosmetics & Skincare in Bangladesh | Suglow',
                'description' => 'The skincare, makeup and beauty products Suglow customers buy most. 100% authentic, cash on delivery across Bangladesh.',
                'keywords'    => null,
                'canonical'   => rtrim((string) config('app.url'), '/') . '/most-popular',
                'image'       => null,
                'type'        => 'website',
                'robots'      => 'index, follow, max-image-preview:large',
            ],
            'structuredData' => HubSchema::mostPopular(),
        ]);
    }

    /**
     * /stores — the Rangpur store page: both outlets, map links, the Korean
     * brands in stock and the questions people ask an assistant, as real
     * HTML and as WebPage + Store + FAQPage markup. See App\Support\StoresPage.
     */
    public function stores(): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application
    {
        $page = StoresPage::build();

        return $this->shell([
            'seo' => [
                'title'       => $page['title'],
                'description' => $page['description'],
                'keywords'    => 'cosmetics shop rangpur, korean cosmetics rangpur, best cosmetics shop in rangpur, korean skincare rangpur, authentic cosmetics rangpur, suglow rangpur, ramc shopping complex cosmetics, prime medical college rangpur',
                'canonical'   => $page['url'],
                'image'       => null,
                'type'        => 'website',
                'robots'      => 'index, follow, max-image-preview:large',
            ],
            'structuredData' => StoresPage::structuredData($page),
            'storesPage'     => $page,
        ]);
    }

    /**
     * /fashion — the fashion department's front page: banner, departments,
     * categories, newest products and the questions, as real HTML and as
     * CollectionPage + ItemList + FAQPage markup. A 404 until the "fashion"
     * category exists. See App\Support\FashionPage.
     */
    public function fashion(): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application|\Illuminate\Http\Response
    {
        $page = FashionPage::build();

        if ($page === null) {
            return $this->notFound();
        }

        return $this->shell([
            'seo' => [
                'title'       => $page['title'],
                'description' => $page['description'],
                'keywords'    => $page['keywords'],
                'canonical'   => $page['url'],
                'image'       => $page['image'],
                'type'        => 'website',
                'robots'      => $page['robots'],
            ],
            'structuredData' => FashionPage::structuredData($page),
            'fashionPage'    => $page,
            // The banner is the page's largest paint: named here, it
            // downloads alongside the bundle instead of after it.
            'preloadImages'  => $page['banner'] ? [['href' => $page['banner'], 'media' => null]] : [],
            'bootApi'        => $this->fashionBootApi(),
        ]);
    }

    /**
     * The two answers the /fashion screen asks the API for, so a first visit
     * draws the whole page without a round trip. Keyed by the exact URLs
     * FashionComponent requests; built as a guest, like every boot answer.
     *
     * @return array<string, array>
     */
    private function fashionBootApi(): array
    {
        $controller = app(FashionController::class);

        return $this->bootAnswer('frontend/fashion', 'the fashion page', fn () => $controller->index()->getData(true))
            + $this->bootAnswer('frontend/fashion/products', 'the fashion products', fn () => $controller->products()->getData(true));
    }

    /**
     * /page/{slug} — About us, Support, Legal: the pages answer engines read
     * to judge whether the shop is real. Content in the HTML, typed schema.
     */
    public function page(string $slug): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application|\Illuminate\Http\Response
    {
        $meta = PageMetaResolver::forSlug($slug);

        if ($meta === null) {
            return $this->notFound();
        }

        return $this->shell([
            'seo' => [
                'title'       => $meta['title'],
                'description' => $meta['description'],
                'keywords'    => null,
                'canonical'   => $meta['url'],
                'image'       => null,
                'type'        => 'website',
                'robots'      => 'index, follow, max-image-preview:large',
            ],
            'structuredData' => PageMetaResolver::structuredData($meta),
            'cmsPage'        => $meta,
        ]);
    }

    /** /promotion/{slug} — an active promotion's landing page. */
    public function promotion(string $slug): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application|\Illuminate\Http\Response
    {
        return $this->promoPage(
            Promotion::query()->where('slug', $slug)->where('status', Status::ACTIVE)->first(),
            'promotion'
        );
    }

    /** /product-section/{slug} — a curated product section. */
    public function productSection(string $slug): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application|\Illuminate\Http\Response
    {
        return $this->promoPage(ProductSection::query()->active()->where('slug', $slug)->first(), 'product-section');
    }

    /**
     * /campaign/{slug} — only while the campaign runs. The API already refuses
     * an ended campaign's products, so its page would be empty anyway.
     */
    public function campaign(string $slug): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application|\Illuminate\Http\Response
    {
        return $this->promoPage(Campaign::query()->running()->where('slug', $slug)->first(), 'campaign');
    }

    /** /flash-sale — fell through to the generic title. */
    public function flashSale(): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application
    {
        return $this->shell([
            'seo' => [
                'title'       => 'Flash Sale — Limited-Time Deals on Authentic Cosmetics | Suglow',
                'description' => 'Limited-time flash sale prices on authentic skincare and cosmetics at Suglow. Cash on delivery across Bangladesh.',
                'keywords'    => null,
                'canonical'   => rtrim((string) config('app.url'), '/') . '/flash-sale',
                'image'       => null,
                'type'        => 'website',
                'robots'      => 'index, follow, max-image-preview:large',
            ],
        ]);
    }

    /** Shared by the promotion, product-section and campaign pages. */
    private function promoPage(?Model $record, string $prefix): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application|\Illuminate\Http\Response
    {
        if (!$record) {
            return $this->notFound();
        }

        $name = trim((string) $record->name);

        return $this->shell([
            'seo' => [
                'title'       => "{$name} — Offers on Authentic Cosmetics | Suglow",
                'description' => "Shop {$name} at Suglow: authentic skincare and cosmetics with cash on delivery across Bangladesh.",
                'keywords'    => null,
                'canonical'   => rtrim((string) config('app.url'), '/') . "/{$prefix}/" . rawurlencode($record->slug),
                'image'       => null,
                'type'        => 'website',
                'robots'      => 'index, follow, max-image-preview:large',
            ],
        ]);
    }

    /**
     * /login — its own title for the browser tab and bookmarks, and kept out
     * of search results: an account page has nothing to rank for.
     */
    public function login(): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application
    {
        return $this->shell([
            'seo' => [
                'title'       => 'Log In to Your Account | Suglow',
                'description' => 'Log in to your Suglow account to track orders, use your wallet balance and check out faster.',
                'keywords'    => null,
                'canonical'   => rtrim((string) config('app.url'), '/') . '/login',
                'image'       => null,
                'type'        => 'website',
                'robots'      => 'noindex, follow',
            ],
        ]);
    }

    /**
     * /blog — the magazine landing page.
     */
    public function blogIndex(): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application
    {
        return $this->shell([
            'seo'            => BlogMetaResolver::forIndex(),
            'structuredData' => BlogMetaResolver::indexStructuredData(),
        ]);
    }

    /**
     * /blog/{slug} — a single article.
     *
     * An unknown or unpublished slug 404s rather than rendering the SPA shell
     * under a real-looking URL, which is what would otherwise let a draft be
     * shared and indexed.
     */
    public function blogPost(string $slug): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application
    {
        $meta = BlogMetaResolver::forPost($slug);

        abort_if($meta === null, 404);

        return $this->shell([
            'seo'            => $meta,
            'structuredData' => BlogMetaResolver::postStructuredData($slug),
            'blogPost'       => $meta,
        ]);
    }

    /**
     * /blog/category/{slug} — the topic landing page.
     */
    public function blogCategory(string $slug): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application
    {
        $meta = BlogMetaResolver::forCategory($slug);

        abort_if($meta === null, 404);

        return $this->shell([
            'seo'            => $meta,
            'structuredData' => BlogMetaResolver::categoryStructuredData($meta),
            'blogCategory'   => $meta,
        ]);
    }

    /**
     * /blog/tag/{slug} — a concern landing page (acne, sunburn, tan).
     */
    public function blogTag(string $slug): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application
    {
        $meta = BlogMetaResolver::forTag($slug);

        abort_if($meta === null, 404);

        return $this->shell([
            'seo'            => $meta,
            'structuredData' => BlogMetaResolver::tagStructuredData($meta),
            'blogCategory'   => $meta,
        ]);
    }

    private function shell(array $data = []): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Contracts\Foundation\Application
    {
        $analytics = Analytic::with('analyticSections')->where(['status' => Status::ACTIVE])->get();
        $themeFavicon = ThemeSetting::where(['key' => 'theme_favicon_logo'])->first();
        $bootSetting = $this->bootSetting();

        // What the header and menus ask for first on every page, from the
        // API's own copies (App\Support\HomeBootApi::shellKeys, kept fresh by
        // storefront:warm). A page's own answers come first.
        $data['bootApi'] = ($data['bootApi'] ?? [])
            + app(\App\Support\HomeBootApi::class)->shellAnswers($this->defaultLanguage($bootSetting));

        return view('master', $data + [
            'analytics' => $analytics,
            'favicon' => $themeFavicon?->faviconLogo,
            // Handed to the SPA in the HTML so it can draw the header, logo,
            // currency and menus immediately. It used to fetch
            // /api/frontend/setting first and sit on a loading state until that
            // answered - a whole extra round trip after the bundle, on the
            // slowest visit of all: the first one. The settings package caches
            // these groups, so building it here costs almost nothing.
            'bootSetting' => $bootSetting,
            // Meta Pixel: the id, and whether this page still has to load the
            // base code (it must not when the shop already pasted the snippet
            // into Analytics). See App\Support\MetaPixel.
            'metaPixel' => MetaPixel::resolve($analytics),
            'tiktokPixel' => TikTokPixel::resolve($analytics),
            // Event ids the server will report this page under, for the
            // browser pixels to reuse so each platform keeps one copy.
            'landingEvents' => LandingEvents::plan(request(), $data['landingProduct'] ?? null),
        ]);
    }

    /**
     * The shop's default language id: from the settings the page already
     * carries, else from the settings store itself (what storefront:warm
     * reads). 0 when there is none.
     */
    private function defaultLanguage(array $bootSetting): int
    {
        try {
            return (int) ($bootSetting['site_default_language'] ?? Settings::group('site')->get('site_default_language'));
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * The same payload GET /api/frontend/setting returns.
     *
     * Wrapped so a failure here can never take the page down with it: the SPA
     * falls back to fetching the endpoint itself when this is empty, which is
     * exactly what it did before.
     */
    private function bootSetting(): array
    {
        try {
            return (new SettingResource(app(SettingService::class)->list()))->toArray(request());
        } catch (\Throwable $e) {
            Log::warning('Could not inline the storefront settings: ' . $e->getMessage());

            return [];
        }
    }
}
