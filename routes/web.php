<?php

use App\Http\Controllers\Frontend\PaymentController;
use App\Http\Controllers\Frontend\PosReceiptController;
use App\Http\Controllers\Frontend\RootController;
use App\Http\Controllers\Installer\InstallerController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

// 'not-installed' 404s the whole wizard once storage/installed exists. Before
// it, the only guard was a redirect sent from the controller's constructor -
// which let the action run anyway (see EnsureNotInstalled).
Route::prefix('install')->name('installer.')->middleware(['web', 'not-installed'])->group(function () {
    Route::get('/', [InstallerController::class, 'index'])->name('index');
    Route::get('/requirement', [InstallerController::class, 'requirement'])->name('requirement');
    Route::get('/permission', [InstallerController::class, 'permission'])->name('permission');
    Route::get('/license', [InstallerController::class, 'license'])->name('license');
    Route::post('/license', [InstallerController::class, 'licenseStore'])->name('licenseStore');
    Route::get('/site', [InstallerController::class, 'site'])->name('site');
    Route::post('/site', [InstallerController::class, 'siteStore'])->name('siteStore');
    Route::get('/database', [InstallerController::class, 'database'])->name('database');
    Route::post('/database', [InstallerController::class, 'databaseStore'])->name('databaseStore');
    Route::get('/final', [InstallerController::class, 'final'])->name('final');
    Route::get('/final-store', [InstallerController::class, 'finalStore'])->name('finalStore');
});

Route::get('/', [RootController::class, 'index'])->middleware(['installed'])->name('home');

// The SPA used to rewrite / to /home, so /home is in shared links and in
// Google's index as a second homepage. Permanent, so it consolidates onto /.
Route::get('/home', function (\Illuminate\Http\Request $request) {
    $query = $request->getQueryString();

    return redirect()->to('/' . ($query ? '?' . $query : ''), 301);
})->middleware(['installed']);
Route::get('/product/{product:slug}', [RootController::class, 'product'])
    ->middleware(['installed'])
    // A product whose name was corrected: its old address answers 301.
    ->missing(fn ($request, $missing) => \App\Support\MovedProduct::page($request, $missing))
    ->name('product.show');

// "All Product" is the root category, so its listing only ever covered its own
// descendants — 336 of the 440 live products, with Baby Care, Fragrance and
// Moisturizer sitting outside the tree. Send it to the unfiltered listing, which
// has no category filter at all.
//
// A 301 rather than a client-side hop alone: this URL is already indexed, and a
// permanent redirect consolidates its ranking onto /product instead of leaving
// Google with a page that contradicts its own name. Declared before the
// {slug} route so the literal path wins.
Route::get('/product-category/all-product', function (\Illuminate\Http\Request $request) {
    // Carry the query string across, same as the ?category= hop below. Dropping
    // it turned a shared "all products, brand=5, sorted by price" link into a
    // bare listing, and because the hop is a 301 the browser caches that loss.
    return redirect()->route('product.listing', $request->query(), 301);
})->middleware(['installed']);

// Clean category URL. Must be declared before the catch-all fallback so the
// server can render category-specific metadata instead of the SPA shell.
Route::get('/product-category/{slug}', [RootController::class, 'category'])
    ->middleware(['installed'])
    ->where('slug', '[A-Za-z0-9\-_.]+')
    ->name('product.category');

// Old query-string category links keep working, and consolidate their ranking
// signals onto the clean path instead of splitting them.
Route::get('/product', function (\Illuminate\Http\Request $request) {
    $slug = $request->query('category');

    if (is_string($slug) && preg_match('/^[A-Za-z0-9\-_.]+$/', $slug)) {
        // Carry the rest of the query string across. Dropping it turned a
        // bookmarked "sunscreen, brand=5, sorted" listing into a bare category
        // page, and because the hop is a 301 the browser caches that loss.
        $carry = $request->except('category');

        return redirect()->route('product.category', ['slug' => $slug] + $carry, 301);
    }

    return app(RootController::class)->listing();
})->middleware(['installed'])->name('product.listing');

// The brand directory is distinct from the all-products listing.
Route::get('/brands', [RootController::class, 'brands'])
    ->middleware(['installed'])
    ->name('brands');

// A brand's own indexable page ("CeraVe price in Bangladesh"). Vue renders the
// same path client-side; this gives crawlers the brand's title, products and
// structured data. Declared before the fallback, like the category route.
Route::get('/brand/{slug}', [RootController::class, 'brand'])
    ->middleware(['installed'])
    ->where('slug', '[A-Za-z0-9\-_.]+')
    ->name('brand.show');

// Product-type and concern landing pages ("serum price in bangladesh"), from
// the derived product columns. See App\Support\CollectionMetaResolver.
Route::get('/product-type/{slug}', [RootController::class, 'collectionType'])
    ->middleware(['installed'])
    ->where('slug', '[A-Za-z0-9\-_.]+')
    ->name('collection.type');

Route::get('/concern/{slug}', [RootController::class, 'collectionConcern'])
    ->middleware(['installed'])
    ->where('slug', '[A-Za-z0-9\-_.]+')
    ->name('collection.concern');

// "best sunscreen for oily skin in bangladesh": the products that match a
// type AND a concern. Published only with enough of them, otherwise a real
// 404. See CollectionMetaResolver::PAIR.
Route::get('/best/{slug}', [RootController::class, 'collectionBest'])
    ->middleware(['installed'])
    ->where('slug', '[A-Za-z0-9\-_.]+')
    ->name('collection.best');

// Origin landing pages ("korean skincare price in bangladesh", "korean
// cosmetics rangpur"): /korean-skincare and /japanese-skincare, from
// products.seo_origin. Top-level addresses, constrained to the slugs
// App\Support\BrandOrigins publishes, so nothing else is swallowed before the
// fallback. See CollectionMetaResolver::ORIGIN.
Route::get('/{originPage}', [RootController::class, 'collectionOrigin'])
    ->middleware(['installed'])
    ->where('originPage', implode('|', array_map('preg_quote', array_keys(\App\Support\BrandOrigins::pages()))))
    ->name('collection.origin');

Route::get('/offers', [RootController::class, 'offers'])
    ->middleware(['installed'])
    ->name('offers');

// The fashion department's front page: its banner, Women and Men, the
// categories under them and the newest fashion products. A real 404 until
// the "fashion" category exists. See App\Support\FashionPage.
Route::get('/fashion', [RootController::class, 'fashion'])
    ->middleware(['installed'])
    ->name('fashion');

// CMS and landing pages: server-rendered titles, descriptions and (for CMS
// pages) content, and a real 404 when the record is missing or switched off.
// Vue renders the same paths client-side.
Route::middleware(['installed'])->where(['slug' => '[A-Za-z0-9\-_.]+'])->group(function () {
    Route::get('/page/{slug}', [RootController::class, 'page'])->name('page.show');
    Route::get('/promotion/{slug}', [RootController::class, 'promotion'])->name('promotion.show');
    Route::get('/product-section/{slug}', [RootController::class, 'productSection'])->name('product-section.show');
    Route::get('/campaign/{slug}', [RootController::class, 'campaign'])->name('campaign.show');
});
Route::get('/flash-sale', [RootController::class, 'flashSale'])
    ->middleware(['installed'])
    ->name('flash-sale');
Route::get('/most-popular', [RootController::class, 'mostPopular'])
    ->middleware(['installed'])
    ->name('most-popular');
// The Rangpur store page ("cosmetics shop in Rangpur"): both outlets with
// address, map and phone, the Korean brands in stock, and the questions.
// See App\Support\StoresPage.
Route::get('/stores', [RootController::class, 'stores'])
    ->middleware(['installed'])
    ->name('stores');
// Not named 'login': the API's unauthenticated redirect already uses that name.
Route::get('/login', [RootController::class, 'login'])
    ->middleware(['installed'])
    ->name('spa.login');
// Blog. Server-rendered metadata for the same reason the product and category
// routes exist: Vue writes the head only after JS runs, and an article that
// serves generic HTML to crawlers cannot rank for what it was written for.
//
// The category route is declared BEFORE /blog/{slug} so "category" is never
// swallowed as a post slug.
Route::prefix('blog')->middleware(['installed'])->group(function () {
    Route::get('/', [RootController::class, 'blogIndex'])->name('blog.index');

    Route::get('/category/{slug}', [RootController::class, 'blogCategory'])
        ->where('slug', '[A-Za-z0-9\-_.]+')
        ->name('blog.category');

    Route::get('/tag/{slug}', [RootController::class, 'blogTag'])
        ->where('slug', '[A-Za-z0-9\-_.]+')
        ->name('blog.tag');

    Route::get('/{slug}', [RootController::class, 'blogPost'])
        ->where('slug', '[A-Za-z0-9\-_.]+')
        ->name('blog.show');
});

Route::prefix('payment')->name('payment.')->middleware(['installed'])->group(function () {
    // Throttled: each of these takes an order id from the URL, and success
    // makes an outbound call to the gateway per request.
    Route::get('/{paymentGateway:slug}/pay/{order}', [PaymentController::class, 'index'])->middleware('throttle:payment-page')->name('index');
    Route::post('/{order}/pay', [PaymentController::class, 'payment'])->middleware('throttle:payment-submit')->name('store');
    Route::match(['get', 'post'], '/{paymentGateway:slug}/{order}/success', [PaymentController::class, 'success'])->middleware('throttle:payment-page')->name('success');
    Route::match(['get', 'post'], '/{paymentGateway:slug}/{order}/fail', [PaymentController::class, 'fail'])->middleware('throttle:payment-page')->name('fail');
    Route::match(['get', 'post'], '/{paymentGateway:slug}/{order}/cancel', [PaymentController::class, 'cancel'])->middleware('throttle:payment-page')->name('cancel');
    // Throttled because the route takes an order id and no credential — the
    // per-order idempotency guard in the controller is the real protection, but
    // this keeps anyone from sweeping the id range at speed.
    Route::get('/successful/{order}', [PaymentController::class, 'successful'])
        ->middleware('throttle:payment-page')
        ->name('successful');
});

// A till sale's receipt, opened from the link in the customer's SMS. The
// address is the key (App\Support\PosReceipt), so this is deliberately NOT a
// page of the shop: the `web` group is left out, which means no session, no
// cookie and none of the ad-click or landing-event middleware - nothing that
// would note or report the address. Everything under /r/ is taken here, so a
// link with a stray character, a wrong one or an expired one gets this page's
// own answer and never falls through to the shop's pages and their pixels.
//
// The link opens a lock, not the receipt: GET shows the lock, and the lock's
// form posts the last four digits of the customer's number back to the same
// address. With the `web` group left out there is no session and so no CSRF
// token to check - and nothing for one to protect: the request rides on no
// cookie, only on the secret in its own address.
Route::get('/r/{token}', [PosReceiptController::class, 'show'])
    ->where('token', '.*')
    ->withoutMiddleware('web')
    ->middleware(['installed', 'throttle:receipt-page'])
    ->name('pos.receipt');

Route::post('/r/{token}', [PosReceiptController::class, 'unlock'])
    ->where('token', '.*')
    ->withoutMiddleware('web')
    ->middleware(['installed', 'throttle:receipt-unlock'])
    ->name('pos.receipt.unlock');

// /storage normally resolves through the public/storage symlink and never
// reaches PHP. On this host it does not work: LiteSpeed does not follow the
// symlink, so every uploaded image 404'd with an HTML body (proving the request
// had fallen through to Laravel) even though `ls -la` showed the link intact and
// the files were sitting in storage/app/public. The zip-based deploys also keep
// deleting the symlink, and `artisan storage:link` cannot recreate it because
// this host disables both symlink() and exec() in PHP.
//
// Serving the bytes here sidesteps all of that. Declared before the fallback so
// it wins over the SPA shell; when a working symlink IS present the web server
// answers first and this route never runs.
// App\Support\PublicStorageFile does the work - path confinement, a media-only
// allow-list and a sandbox header. AppServiceProvider registers the same route
// again after the framework's storage.local; both call the one implementation.
Route::get('/storage/{path}', function (string $path) {
    return \App\Support\PublicStorageFile::respond($path);
})->where('path', '.*');

// IndexNow key file: the engines fetch https://suglow.com/{key}.txt to confirm
// the submissions really come from this site. See App\Support\IndexNow.
Route::get('/{indexNowKey}.txt', function (string $indexNowKey) {
    abort_unless(hash_equals(\App\Support\IndexNow::key(), $indexNowKey), 404);

    return response(\App\Support\IndexNow::key(), 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
})->where('indexNowKey', '[a-f0-9]{32}');

Route::fallback(function (\Illuminate\Http\Request $request) {
    // Don't catch API routes
    if ($request->is('api/*')) {
        abort(404);
    }

    // A till receipt's address in a shape the /r/ route above does not take
    // - "/R/...", "//r/..." - opens nothing, but it may still carry a real
    // secret, and the shop's 404 page below would hand the address to the ad
    // pixels. It gets the receipt page's own "closed" answer, which runs no
    // script at all.
    if (\App\Support\PosReceipt::looksLikeAddress($request->getPathInfo())) {
        return app(PosReceiptController::class)->closed();
    }

    // Real SPA screens get the shell; unknown addresses a 404. See
    // RootController::spa() and App\Support\StorefrontPaths.
    return app(RootController::class)->spa($request);
})->middleware(['installed']);
