<?php

use App\Http\Controllers\Admin\AdministratorAddressController;
use App\Http\Controllers\Admin\AdministratorController;
use App\Http\Controllers\Admin\AnalyticController;
use App\Http\Controllers\Admin\AnalyticSectionController;
use App\Http\Controllers\Admin\BarcodeController;
use App\Http\Controllers\Admin\BenefitController;
use App\Http\Controllers\Admin\BlogCategoryController;
use App\Http\Controllers\Admin\BlogPostController;
use App\Http\Controllers\Admin\BlogTagController;
use App\Http\Controllers\Admin\CampaignController;
use App\Http\Controllers\Admin\CampaignProductController;
use App\Http\Controllers\Admin\CityController;
use App\Http\Controllers\Admin\CompanyController;
use App\Http\Controllers\Admin\CookiesController;
use App\Http\Controllers\Admin\AdviserAiController;
use App\Http\Controllers\Admin\AdviserController;
use App\Http\Controllers\Admin\CountryCodeController;
use App\Http\Controllers\Admin\CountryController;
use App\Http\Controllers\Admin\CouponController;
use App\Http\Controllers\Admin\CreditBalanceReportController;
use App\Http\Controllers\Admin\CurrencyController;
use App\Http\Controllers\Admin\CustomerAddressController;
use App\Http\Controllers\Admin\CustomerController;
use App\Http\Controllers\Admin\CustomerFollowUpController;
use App\Http\Controllers\Admin\DamageController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\EmployeeAddressController;
use App\Http\Controllers\Admin\EmployeeController;
use App\Http\Controllers\Admin\AttendanceController;
use App\Http\Controllers\Admin\IncompleteOrderController;
use App\Http\Controllers\Admin\LanguageController;
use App\Http\Controllers\Admin\LicenseController;
use App\Http\Controllers\Admin\MailController;
use App\Http\Controllers\Admin\MenuSectionController;
use App\Http\Controllers\Admin\MenuTemplateController;
use App\Http\Controllers\Admin\MyOrderDetailsController;
use App\Http\Controllers\Admin\NotificationAlertController;
use App\Http\Controllers\Admin\NotificationController;
use App\Http\Controllers\Admin\OnlineOrderController;
use App\Http\Controllers\Admin\OrderAreaController;
use App\Http\Controllers\Admin\OtpController;
use App\Http\Controllers\Admin\OutletController;
use App\Http\Controllers\Admin\PageController;
use App\Http\Controllers\Admin\PaymentGatewayController;
use App\Http\Controllers\Admin\PermissionController;
use App\Http\Controllers\Admin\PosController;
use App\Http\Controllers\Admin\PosOrderController;
use App\Http\Controllers\Admin\ProductAttributeController;
use App\Http\Controllers\Admin\ProductAttributeOptionController;
use App\Http\Controllers\Admin\ProductBrandController;
use App\Http\Controllers\Admin\ProductCategoryController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\ProductSectionController;
use App\Http\Controllers\Admin\ProductSectionProductController;
use App\Http\Controllers\Admin\ProductSeoController;
use App\Http\Controllers\Admin\ProductsReportController;
use App\Http\Controllers\Admin\ProductVariationController;
use App\Http\Controllers\Admin\ProductVideoController;
use App\Http\Controllers\Admin\PromotionController;
use App\Http\Controllers\Admin\PromotionProductController;
use App\Http\Controllers\Admin\PurchaseController;
use App\Http\Controllers\Admin\PushNotificationController;
use App\Http\Controllers\Admin\ReturnAndRefundController;
use App\Http\Controllers\Admin\ReturnOrderController;
use App\Http\Controllers\Admin\ReturnReasonController;
use App\Http\Controllers\Admin\ReviewController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\SalesReportController;
use App\Http\Controllers\Admin\SearchLogController;
use App\Http\Controllers\Admin\PriceSheetController;
use App\Http\Controllers\Admin\PriceChangeController;
use App\Http\Controllers\Admin\WishlistBoxController;
use App\Http\Controllers\Admin\ShippingSetupController;
use App\Http\Controllers\Admin\SimpleUserController;
use App\Http\Controllers\Admin\SiteController;
use App\Http\Controllers\Admin\SliderController;
use App\Http\Controllers\Admin\SmsCampaignController;
use App\Http\Controllers\Admin\SmsGatewayController;
use App\Http\Controllers\Admin\SocialMediaController;
use App\Http\Controllers\Admin\StateController;
use App\Http\Controllers\Admin\StockController;
use App\Http\Controllers\Admin\SoldBeyondStockController;
use App\Http\Controllers\Admin\StockAdjustmentController;
use App\Http\Controllers\Admin\CashCalculationController;
use App\Http\Controllers\Admin\StoreSalesReportController;
use App\Http\Controllers\Admin\SubscriberController;
use App\Http\Controllers\Admin\SupplierController;
use App\Http\Controllers\Admin\TaxController;
use App\Http\Controllers\Admin\TelegramController;
use App\Http\Controllers\Admin\SteadfastController;
use App\Http\Controllers\Admin\ThemeController;
use App\Http\Controllers\Admin\TimezoneController;
use App\Http\Controllers\Admin\TransactionController;
use App\Http\Controllers\Admin\UnitController;
use App\Http\Controllers\Auth\DeactivateController;
use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\GuestController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RefreshTokenController;
use App\Http\Controllers\Auth\SignupController;
use App\Http\Controllers\Api\CheckoutController;
use App\Http\Controllers\Frontend\AddressController as FrontendAddressController;
use App\Http\Controllers\Frontend\BenefitController as FrontendBenefitController;
use App\Http\Controllers\Frontend\BlogController as FrontendBlogController;
use App\Http\Controllers\Frontend\CampaignController as FrontendCampaignController;
use App\Http\Controllers\Frontend\CheckoutLeadController;
use App\Http\Controllers\Frontend\CookiesController as FrontendCookiesController;
use App\Http\Controllers\Frontend\AdviserController as FrontendAdviserController;
use App\Http\Controllers\Frontend\AdviserChatController as FrontendAdviserChatController;
use App\Http\Controllers\Frontend\CountryCodeController as FrontendCountryCodeController;
use App\Http\Controllers\Frontend\CountryStateCityController as FrontendCountryStateCityController;
use App\Http\Controllers\Frontend\CouponController as FrontendCouponController;
use App\Http\Controllers\Frontend\LanguageController as FrontendLanguageController;
use App\Http\Controllers\Frontend\OrderAreaController as FrontendOrderAreaController;
use App\Http\Controllers\Frontend\OrderController as FrontendOrderController;
use App\Http\Controllers\Frontend\OutletController as FrontendOutletController;
use App\Http\Controllers\Frontend\StoresController as FrontendStoresController;
use App\Http\Controllers\Frontend\FashionController as FrontendFashionController;
use App\Http\Controllers\Frontend\OverviewController;
use App\Http\Controllers\Frontend\PageController as FrontendPageController;
use App\Http\Controllers\Frontend\PaymentGatewayController as FrontendPaymentGatewayController;
use App\Http\Controllers\Frontend\ProductBrandController as FrontendProductBrandController;
use App\Http\Controllers\Frontend\CollectionSeoController as FrontendCollectionSeoController;
use App\Http\Controllers\Frontend\ProductCategoryController as FrontendProductCategoryController;
use App\Http\Controllers\Frontend\ProductController as FrontendProductController;
use App\Http\Controllers\Frontend\ProductReviewController;
use App\Http\Controllers\Frontend\ProductSectionController as FrontendProductSectionController;
use App\Http\Controllers\Frontend\ProductSectionProductController as FrontendProductSectionProductController;
use App\Http\Controllers\Frontend\ProductVariationController as FrontendProductVariationController;
use App\Http\Controllers\Frontend\ProfileController;
use App\Http\Controllers\Frontend\PromotionController as FrontendPromotionController;
use App\Http\Controllers\Frontend\PromotionProductController as FrontendPromotionProductController;
use App\Http\Controllers\Frontend\RateLinkController;
use App\Http\Controllers\Frontend\ReturnAndRefundController as FrontendReturnAndRefundController;
use App\Http\Controllers\Frontend\ReturnReasonController as FrontendReturnReasonController;
use App\Http\Controllers\Frontend\SettingController as FrontendSettingController;
use App\Http\Controllers\Frontend\SliderController as FrontendSliderController;
use App\Http\Controllers\Frontend\SubscriberController as FrontendSubscriberController;
use App\Http\Controllers\Frontend\TokenStoreController;
use App\Http\Controllers\Frontend\TrackingController;
use App\Http\Controllers\Frontend\FrontendWalletController;
use App\Http\Controllers\Frontend\WishlistController as FrontendWishlistController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::match(['get', 'post'], '/login', function () {
    return response()->json(['errors' => 'unauthenticated'], 401);
})->name('login');

// Every numbered throttle in this file names its own bucket - the third
// argument, as in 'throttle:10,1,login'. Without one, Laravel keys the counter
// on the visitor alone (their IP, or their user id once signed in), so every
// unnamed limit on the site shared ONE counter: the tracking calls a shopper
// fires while browsing used up the 10 a minute meant for placing an order, and
// a group limit plus a route limit counted each OTP request twice.
// ThrottleBucketsTest fails on a numbered throttle without a bucket name.

// Throttled: it takes a token and mints another, so an unthrottled endpoint was
// a free oracle for guessing them.
Route::match(['get', 'post'], '/refresh-token', [RefreshTokenController::class, 'refreshToken'])->middleware(['installed', 'throttle:10,1,refresh-token']);

// Steadfast Courier tells the shop each parcel status change here (its
// webhook); checked by the Bearer token shown on Settings -> Steadfast Courier.
Route::post('/steadfast/webhook', \App\Http\Controllers\SteadfastWebhookController::class)->middleware(['installed', 'throttle:240,1,steadfast-webhook']);

Route::prefix('auth')->middleware(['installed', 'apiKey', 'localization'])->namespace('Auth')->group(function () {
    // Throttled against password spraying — nothing in this group was rate
    // limited, and the app registers no global API limiter.
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:10,1,login');
    // The second step of a staff sign-in (App\Support\StaffLoginOtp): the
    // code is six digits and a challenge allows five guesses, so these limits
    // are about not letting one address hammer the cache, not about guessing.
    Route::post('/login/otp', [LoginController::class, 'loginOtp'])->middleware('throttle:10,1,login-otp');
    Route::post('/login/otp/resend', [LoginController::class, 'loginOtpResend'])->middleware('throttle:3,1,login-otp-resend');
    // Moves a token the page still holds into the HttpOnly cookie (one-off,
    // for sessions that began before the cookie existed - AuthCookie).
    Route::post('/cookie', [LoginController::class, 'cookie'])->middleware(['auth:sanctum', 'throttle:10,1,auth-cookie']);

    // The OTP is only otp_digit_limit digits (4 by default) and a code stays
    // usable until it expires, so an unthrottled verify endpoint is a few
    // thousand requests away from any account. send-otp costs a real SMS.
    Route::prefix('forgot-password')->middleware('throttle:15,1,forgot-password')->group(function () {
        Route::post('/', [ForgotPasswordController::class, 'forgotPassword']);
        Route::post('/otp-phone', [ForgotPasswordController::class, 'otpPhone'])->middleware('throttle:5,1,forgot-otp-phone');
        Route::post('/otp-email', [ForgotPasswordController::class, 'otpEmail'])->middleware('throttle:5,1,forgot-otp-email');
        Route::post('/verify-phone', [ForgotPasswordController::class, 'verifyPhone'])->middleware('throttle:6,1,forgot-verify-phone');
        Route::post('/verify-email', [ForgotPasswordController::class, 'verifyEmail'])->middleware('throttle:6,1,forgot-verify-email');
        Route::post('/reset-password', [ForgotPasswordController::class, 'resetPassword'])->middleware('throttle:6,1,forgot-reset');
    });

    Route::prefix('signup')->middleware('throttle:15,1,signup')->group(function () {
        Route::post('/otp-phone', [SignupController::class, 'otpPhone'])->middleware('throttle:5,1,signup-otp-phone');
        Route::post('/otp-email', [SignupController::class, 'otpEmail'])->middleware('throttle:5,1,signup-otp-email');
        Route::post('/verify-phone', [SignupController::class, 'verifyPhone'])->middleware('throttle:6,1,signup-verify-phone');
        Route::post('/verify-email', [SignupController::class, 'verifyEmail'])->middleware('throttle:6,1,signup-verify-email');
        Route::post('/register', [SignupController::class, 'register']);
        Route::post('/login-verify', [SignupController::class, 'signupLoginVerify'])->middleware('throttle:6,1,signup-login-verify');
        // Its own bucket: the reply says whether a number already has an
        // account, and the signup screen needs that wording. 30 a minute is far
        // above a real registration (the form validates a field at a time) and
        // low enough that nobody walks a range of numbers through it.
        Route::post('/register-validation', [SignupController::class, 'validateRegister'])->middleware('throttle:30,1,signup-validate');
    });

    // Guest checkout. The rate limits are deliberate: send-otp costs a real
    // SMS, and claim is brute-forcible.
    Route::prefix('guest')->group(function () {
        Route::post('/start', [GuestController::class, 'start'])
            ->middleware('throttle:guest-start')->name('start');

        Route::post('/send-otp', [GuestController::class, 'sendOtp'])
            ->middleware('throttle:3,1,guest-send-otp')->name('sendOtp');

        Route::post('/claim', [GuestController::class, 'claim'])
            ->middleware('throttle:5,1,guest-claim')->name('claim');
    });

    Route::post('/logout', [LoginController::class, 'logout'])->middleware(['auth:sanctum', 'throttle:60,1,logout']);
    Route::post('/deactivate', [DeactivateController::class, 'deleteAccount'])->middleware(['auth:sanctum', 'throttle:60,1,deactivate']);

    Route::post('/authcheck', function () {
        if (Auth::check()) {
            return response()->json(['status' => true]);
        }

        return response()->json(['status' => false]);
    });
});

/* all routes must be singular word */
Route::prefix('profile')->middleware(['installed', 'apiKey', 'auth:sanctum', 'localization'])->group(function () {
    Route::get('/', [ProfileController::class, 'profile']);
    // The admin sidebar and page permissions as they are now, so a permission
    // given to a role reaches people already signed in (StaffAccessRefreshTest).
    Route::get('/access', [ProfileController::class, 'access']);
    // The writes are throttled: change-password checks the old password, so a
    // borrowed or stolen token could otherwise guess it at full speed and lock
    // the owner out.
    Route::match(['post', 'put', 'patch'], '/', [ProfileController::class, 'update'])->middleware('throttle:10,1,profile-update');
    Route::match(['put', 'patch'], '/change-password', [ProfileController::class, 'changePassword'])->middleware('throttle:5,1,profile-password');
    Route::post('/change-image', [ProfileController::class, 'changeImage'])->middleware('throttle:10,1,profile-image');
});

// 'active' re-checks users.status on every admin request. auth:sanctum alone
// only proves the bearer token resolves to a user — a deactivated or
// role-stripped administrator kept full access until their token was deleted.
// throttle added because there was none. Every controller in here is guarded
// by a permission, but a valid token with the wrong permissions could still be
// used to walk ids at full speed looking for an endpoint that forgot one - and
// several had. 300/minute per user is far above what the POS or any admin
// screen generates, and far below what enumeration needs.
//
// 'staff' because "every controller is guarded by a permission" was not true:
// methods missing from a controller's `only:` list were open to any token, and
// guest checkout hands a token to anyone with a phone number. Customers now stop
// here, whatever a controller forgets. See EnsureStaff.
//
// 'branch' keeps an employee assigned to particular branches (Employees page)
// inside them: any request naming another branch is refused with 403, and
// the services scope their lists the same way. See EnsureBranchAccess.
Route::prefix('admin')->middleware(['auth:sanctum', 'active', 'staff', 'branch', 'throttle:300,1,admin', 'flush.public'])->group(function () {
    Route::prefix('timezone')->group(function () {
        Route::get('/', [TimezoneController::class, 'index']);
    });

    Route::prefix('dashboard')->group(function () {
        Route::get('/total-sales', [DashboardController::class, 'totalSales']);
        Route::get('/total-orders', [DashboardController::class, 'totalOrders']);
        Route::get('/total-customers', [DashboardController::class, 'totalCustomers']);
        Route::get('/total-products', [DashboardController::class, 'totalProducts']);
        Route::get('/order-statistics', [DashboardController::class, 'orderStatistics']);
        Route::get('/sales-summary', [DashboardController::class, 'salesSummary']);
        Route::get('/order-summary', [DashboardController::class, 'orderSummary']);
        Route::get('/customer-states', [DashboardController::class, 'customerStates']);
        Route::get('/top-customers', [DashboardController::class, 'topCustomers']);
        Route::get('/top-products', [DashboardController::class, 'topProducts']);
        Route::get('/branch-sales-summary', [DashboardController::class, 'branchSalesSummary']);
    });

    Route::prefix('setting')->group(function () {
        Route::prefix('company')->group(function () {
            Route::get('/', [CompanyController::class, 'index']);
            Route::match(['put', 'patch'], '/', [CompanyController::class, 'update']);
        });

        Route::prefix('site')->group(function () {
            Route::get('/', [SiteController::class, 'index']);
            Route::match(['put', 'patch'], '/', [SiteController::class, 'update']);
        });

        Route::prefix('theme')->group(function () {
            Route::get('/', [ThemeController::class, 'index']);
            Route::post('/', [ThemeController::class, 'update']);
        });

        Route::prefix('analytic')->group(function () {
            Route::get('/', [AnalyticController::class, 'index']);
            Route::get('/show/{analytic}', [AnalyticController::class, 'show']);
            Route::post('/', [AnalyticController::class, 'store']);
            Route::match(['put', 'patch'], '/{analytic}', [AnalyticController::class, 'update']);
            Route::delete('/{analytic}', [AnalyticController::class, 'destroy']);
        });

        Route::prefix('analytic-section')->group(function () {
            Route::get('/{analytic}', [AnalyticSectionController::class, 'index']);
            Route::post('/{analytic}', [AnalyticSectionController::class, 'store']);
            Route::match(
                ['put', 'patch'],
                '/{analytic}/{analyticSection}',
                [AnalyticSectionController::class, 'update']
            );
            Route::delete('/{analytic}/{analyticSection}', [AnalyticSectionController::class, 'destroy']);
        });

        Route::prefix('mail')->group(function () {
            Route::get('/', [MailController::class, 'index']);
            Route::match(['put', 'patch'], '/', [MailController::class, 'update']);
        });

        Route::prefix('telegram')->group(function () {
            Route::get('/', [TelegramController::class, 'index']);
            Route::match(['put', 'patch'], '/', [TelegramController::class, 'update']);
        });

        // Steadfast Courier: the switch and keys that book a confirmed
        // online order's parcel. The keys go in, never come back out.
        Route::prefix('steadfast')->group(function () {
            Route::get('/', [SteadfastController::class, 'index']);
            Route::match(['put', 'patch'], '/', [SteadfastController::class, 'update']);
            Route::post('/check', [SteadfastController::class, 'check'])->middleware('throttle:20,1,steadfast-check');
        });

        Route::prefix('shipping-setup')->group(function () {
            Route::get('/', [ShippingSetupController::class, 'index']);
            Route::match(['put', 'patch'], '/', [ShippingSetupController::class, 'update']);
        });

        Route::prefix('wallet-setting')->group(function () {
            Route::get('/', [\App\Http\Controllers\Admin\WalletSettingController::class, 'show']);
            Route::match(['put', 'patch'], '/', [\App\Http\Controllers\Admin\WalletSettingController::class, 'update']);
        });

        Route::prefix('order-area')->group(function () {
            Route::get('/', [OrderAreaController::class, 'index']);
            Route::post('/', [OrderAreaController::class, 'store']);
            Route::match(['put', 'patch'], '/{orderArea}', [OrderAreaController::class, 'update']);
            Route::delete('/{orderArea}', [OrderAreaController::class, 'destroy']);
        });

        Route::prefix('currency')->group(function () {
            Route::get('/', [CurrencyController::class, 'index']);
            Route::get('/show/{currency}', [CurrencyController::class, 'show']);
            Route::post('/', [CurrencyController::class, 'store']);
            Route::match(['put', 'patch'], '/{currency}', [CurrencyController::class, 'update']);
            Route::delete('/{currency}', [CurrencyController::class, 'destroy']);
        });

        Route::prefix('tax')->group(function () {
            Route::get('/', [TaxController::class, 'index']);
            Route::get('/show/{tax}', [TaxController::class, 'show']);
            Route::post('/', [TaxController::class, 'store']);
            Route::match(['put', 'patch'], '/{tax}', [TaxController::class, 'update']);
            Route::delete('/{tax}', [TaxController::class, 'destroy']);
        });

        Route::prefix('product-category')->group(function () {
            Route::get('/', [ProductCategoryController::class, 'index']);
            Route::get('/depth-tree', [ProductCategoryController::class, 'depthTree']);
            Route::get('/show/{productCategory}', [ProductCategoryController::class, 'show']);
            Route::post('/', [ProductCategoryController::class, 'store']);
            Route::match(['post', 'put', 'patch'], '/{productCategory}', [ProductCategoryController::class, 'update']);
            Route::delete('/{productCategory}', [ProductCategoryController::class, 'destroy']);
            Route::get('/ancestors-and-self/{productCategory:slug}', [ProductCategoryController::class, 'ancestorsAndSelf']);
            Route::get('/tree', [ProductCategoryController::class, 'tree']);
            Route::get('/export', [ProductCategoryController::class, 'export']);
            Route::get('/download-attachment', [ProductCategoryController::class, 'downloadAttachment']);
            Route::post('/import/file', [ProductCategoryController::class, 'import']);
        });

        Route::prefix('product-brand')->group(function () {
            Route::get('/', [ProductBrandController::class, 'index']);
            Route::get('/show/{productBrand}', [ProductBrandController::class, 'show']);
            Route::post('/', [ProductBrandController::class, 'store']);
            Route::match(['post', 'put', 'patch'], '/{productBrand}', [ProductBrandController::class, 'update']);
            Route::delete('/{productBrand}', [ProductBrandController::class, 'destroy']);
        });

        Route::prefix('supplier')->group(function () {
            Route::get('/', [SupplierController::class, 'index']);
            Route::get('/show/{supplier}', [SupplierController::class, 'show']);
            Route::post('/', [SupplierController::class, 'store']);
            Route::match(['post', 'put',  'patch'], '/{supplier}', [SupplierController::class, 'update']);
            Route::delete('/{supplier}', [SupplierController::class, 'destroy']);
        });

        Route::prefix('otp')->group(function () {
            Route::get('/', [OtpController::class, 'index']);
            Route::match(['put', 'patch'], '/', [OtpController::class, 'update']);
        });

        Route::prefix('social-media')->group(function () {
            Route::get('/', [SocialMediaController::class, 'index']);
            Route::match(['put', 'patch'], '/', [SocialMediaController::class, 'update']);
        });

        Route::prefix('sms-gateway')->group(function () {
            Route::get('/', [SmsGatewayController::class, 'index']);
            Route::match(['put', 'patch'], '/', [SmsGatewayController::class, 'update']);
        });

        Route::prefix('slider')->group(function () {
            Route::get('/', [SliderController::class, 'index']);
            Route::get('/show/{slider}', [SliderController::class, 'show']);
            Route::post('/', [SliderController::class, 'store']);
            Route::match(['post', 'put', 'patch'], '/{slider}', [SliderController::class, 'update']);
            Route::delete('/{slider}', [SliderController::class, 'destroy']);
        });

        Route::prefix('language')->group(function () {
            Route::get('/', [LanguageController::class, 'index']);
            Route::post('/', [LanguageController::class, 'store']);
            Route::get('/show/{language}', [LanguageController::class, 'show']);
            Route::match(['post', 'put', 'patch'], '/update/{language}', [LanguageController::class, 'update']);
            Route::delete('/{language}', [LanguageController::class, 'destroy']);

            Route::get('/file-list/{language:code}', [LanguageController::class, 'fileList']);
            Route::post('/file-text', [LanguageController::class, 'fileText']);
            Route::post('/file-text/store', [LanguageController::class, 'fileTextStore']);
        });

        Route::prefix('cookies')->group(function () {
            Route::get('/', [CookiesController::class, 'index']);
            Route::match(['put', 'patch'], '/', [CookiesController::class, 'update']);
        });

        Route::prefix('page')->group(function () {
            Route::get('/', [PageController::class, 'index']);
            Route::get('/show/{page}', [PageController::class, 'show']);
            Route::post('/', [PageController::class, 'store']);
            Route::match(['post', 'put', 'patch'], '/{page}', [PageController::class, 'update']);
            Route::delete('/{page}', [PageController::class, 'destroy']);
        });

        Route::prefix('license')->group(function () {
            Route::get('/', [LicenseController::class, 'index']);
            Route::match(['put', 'patch'], '/', [LicenseController::class, 'update']);
        });

        Route::prefix('menu-section')->group(function () {
            Route::get('/', [MenuSectionController::class, 'index']);
        });

        Route::prefix('menu-template')->group(function () {
            Route::get('/', [MenuTemplateController::class, 'index']);
            Route::get('/show/{menuTemplate}', [MenuTemplateController::class, 'show']);
            Route::post('/', [MenuTemplateController::class, 'store']);
            Route::match(['put', 'patch'], '/{menuTemplate}', [MenuTemplateController::class, 'update']);
            Route::delete('/{menuTemplate}', [MenuTemplateController::class, 'destroy']);
        });

        Route::prefix('product-attribute')->group(function () {
            Route::get('/', [ProductAttributeController::class, 'index']);
            Route::get('/show/{productAttribute}', [ProductAttributeController::class, 'show']);
            Route::post('/', [ProductAttributeController::class, 'store']);
            Route::match(['put', 'patch'], '/{productAttribute}', [ProductAttributeController::class, 'update']);
            Route::delete('/{productAttribute}', [ProductAttributeController::class, 'destroy']);
        });

        Route::prefix('product-attribute-option')->group(function () {
            Route::get('/{productAttribute}', [ProductAttributeOptionController::class, 'index']);
            Route::get('/{productAttribute}/show/{productAttributeOption}', [ProductAttributeOptionController::class, 'show']);
            Route::post('/{productAttribute}', [ProductAttributeOptionController::class, 'store']);
            Route::match(['put', 'patch'], '/{productAttribute}/{productAttributeOption}', [ProductAttributeOptionController::class, 'update']);
            Route::delete('/{productAttribute}/{productAttributeOption}', [ProductAttributeOptionController::class, 'destroy']);
        });

        Route::prefix('unit')->group(function () {
            Route::get('/', [UnitController::class, 'index']);
            Route::get('/show/{unit}', [UnitController::class, 'show']);
            Route::post('/', [UnitController::class, 'store']);
            Route::match(['put', 'patch'], '/{unit}', [UnitController::class, 'update']);
            Route::delete('/{unit}', [UnitController::class, 'destroy']);
        });

        Route::prefix('barcode')->group(function () {
            Route::get('/', [BarcodeController::class, 'index']);
        });

        Route::prefix('payment-gateway')->group(function () {
            Route::get('/', [PaymentGatewayController::class, 'index']);
            Route::match(['put', 'patch'], '/', [PaymentGatewayController::class, 'update']);
        });

        Route::prefix('notification')->group(function () {
            Route::get('/', [NotificationController::class, 'index']);
            Route::post('/', [NotificationController::class, 'update']);
        });

        Route::prefix('role')->group(function () {
            Route::get('/', [RoleController::class, 'index']);
            Route::post('/', [RoleController::class, 'store']);
            Route::get('/show/{role}', [RoleController::class, 'show']);
            Route::match(['put', 'patch'], '/{role}', [RoleController::class, 'update']);
            Route::delete('/{role}', [RoleController::class, 'destroy']);
        });

        Route::prefix('permission')->group(function () {
            Route::get('/{role}', [PermissionController::class, 'index']);
            Route::match(['put', 'patch'], '/{role}', [PermissionController::class, 'update']);
        });

        Route::prefix('benefit')->group(function () {
            Route::get('/', [BenefitController::class, 'index']);
            Route::get('/show/{benefit}', [BenefitController::class, 'show']);
            Route::post('/', [BenefitController::class, 'store']);
            Route::match(['post', 'put', 'patch'], '/{benefit}', [BenefitController::class, 'update']);
            Route::delete('/{benefit}', [BenefitController::class, 'destroy']);
        });

        Route::prefix('notification-alert')->group(function () {
            Route::get('/', [NotificationAlertController::class, 'index']);
            Route::match(['put', 'patch'], '/', [NotificationAlertController::class, 'update']);
        });

        Route::prefix('return-reason')->group(function () {
            Route::get('/', [ReturnReasonController::class, 'index']);
            Route::get('/show/{returnReason}', [ReturnReasonController::class, 'show']);
            Route::post('/', [ReturnReasonController::class, 'store']);
            Route::match(['put', 'patch'], '/{returnReason}', [ReturnReasonController::class, 'update']);
            Route::delete('/{returnReason}', [ReturnReasonController::class, 'destroy']);
        });

        Route::prefix('outlet')->group(function () {
            Route::get('/', [OutletController::class, 'index']);
            Route::get('/show/{outlet}', [OutletController::class, 'show']);
            Route::post('/', [OutletController::class, 'store']);
            Route::match(['put', 'patch'], '/{outlet}', [OutletController::class, 'update']);
            Route::delete('/{outlet}', [OutletController::class, 'destroy']);
        });

        Route::prefix('mobile-section')->group(function () {
            Route::get('/', [\App\Http\Controllers\Admin\MobileSectionController::class, 'index']);
            Route::post('/button', [\App\Http\Controllers\Admin\MobileSectionController::class, 'storeButton']);
            Route::match(['put', 'patch'], '/button/{id}', [\App\Http\Controllers\Admin\MobileSectionController::class, 'updateButton']);
            Route::delete('/button/{id}', [\App\Http\Controllers\Admin\MobileSectionController::class, 'deleteButton']);
            Route::post('/background', [\App\Http\Controllers\Admin\MobileSectionController::class, 'updateBackground']);
        });
    });

    Route::prefix('product')->group(function () {
        Route::get('/', [ProductController::class, 'index']);
        Route::get('/pos-products', [ProductController::class, 'posProducts']);
        Route::get('/show/{product}', [ProductController::class, 'show']);
        Route::get('/pos-product/{product}', [ProductController::class, 'posProduct']);
        Route::post('/', [ProductController::class, 'store']);
        Route::match(['post', 'put', 'patch'], '/{product}', [ProductController::class, 'update']);
        Route::delete('/{product}', [ProductController::class, 'destroy']);
        Route::post('/upload-image/{product}', [ProductController::class, 'uploadImage']);
        Route::post('/reorder-images/{product}', [ProductController::class, 'reorderImages']);
        Route::get('/delete-image/{product}/{index}', [ProductController::class, 'deleteImage']);
        Route::get('/export', [ProductController::class, 'export']);
        Route::get('/generate-sku', [ProductController::class, 'generateSku']);
        Route::post('/shipping-and-return/{product}', [ProductController::class, 'shippingAndReturn']);
        Route::post('/offer/{product}', [ProductController::class, 'productOffer']);
        Route::post('/clear-offer/{product}', [ProductController::class, 'clearOffer']);
        Route::get('/purchasable-product', [ProductController::class, 'purchasableProducts']);
        Route::get('/simple-product', [ProductController::class, 'simpleProducts']);
        Route::get('/download-attachment', [ProductController::class, 'downloadAttachment']);
        Route::post('/import/file', [ProductController::class, 'import']);
        Route::get('/download-barcode/{product}', [ProductController::class, 'downloadBarcode']);
        Route::get('/barcode-product/{barcode}', [ProductController::class, 'barcodeProduct']);

        Route::prefix('variation')->group(function () {
            Route::get('/{product}', [ProductVariationController::class, 'index']);
            Route::get('/{product}/tree', [ProductVariationController::class, 'tree']);
            Route::get('/{product}/single-tree', [ProductVariationController::class, 'singleTree']);
            Route::get('/{product}/tree-with-selected', [ProductVariationController::class, 'treeWithSelected']);
            Route::post('/{product}/store', [ProductVariationController::class, 'store']);
            Route::match(['post', 'put', 'patch'], '/{product}/update/{productVariation}', [ProductVariationController::class, 'update']);
            Route::delete('/{product}/destroy/{productVariation}', [ProductVariationController::class, 'destroy']);
            Route::get('/{product}/show/{productVariation}', [ProductVariationController::class, 'show']);
            Route::get('/ancestors-and-self/{productVariation}', [ProductVariationController::class, 'ancestorsToString']);
            Route::get('/barcode-variation-product/{productVariation}', [ProductVariationController::class, 'barcodeVariationProduct']);
            Route::get('/download-barcode/{productVariation}', [ProductVariationController::class, 'downloadBarcode']);
        });

        Route::get('/initial-variation/{product}', [ProductVariationController::class, 'initialVariation']);
        Route::get('/children-variation/{productVariation}', [ProductVariationController::class, 'childrenVariation']);
        Route::get('/ancestors-and-self-id/{productVariation}', [ProductVariationController::class, 'ancestorsAndSelfId']);

        Route::prefix('video')->group(function () {
            Route::get('/{product}', [ProductVideoController::class, 'index']);
            Route::post('/{product}', [ProductVideoController::class, 'store']);
            Route::match(['put', 'patch'], '/{product}/{productVideo}', [ProductVideoController::class, 'update']);
            Route::delete('/{product}/{productVideo}', [ProductVideoController::class, 'destroy']);
        });

        Route::prefix('seo')->group(function () {
            Route::get('/{product}', [ProductSeoController::class, 'index']);
            Route::match(['post', 'put', 'patch'], '/{product}/update', [ProductSeoController::class, 'update']);
        });
    });

    Route::prefix('country-code')->group(function () {
        Route::get('/', [CountryCodeController::class, 'index']);
        Route::get('/show/{country}', [CountryCodeController::class, 'show']);
        Route::get('/calling-code/{callingCode}', [CountryCodeController::class, 'callingCode']);
    });

    Route::prefix('country')->group(function () {
        Route::get('/', [CountryController::class, 'index']);
        Route::get('/show/{country}', [CountryController::class, 'show']);
        Route::post('/', [CountryController::class, 'store']);
        Route::delete('/{country}', [CountryController::class, 'destroy']);
        Route::match(['put', 'patch', 'post'], '/{country}', [CountryController::class, 'update']);
    });

    Route::prefix('state')->group(function () {
        Route::get('/', [StateController::class, 'index']);
        Route::get('/simple-lists', [StateController::class, 'simpleLists']);
        Route::get('/show/{state}', [StateController::class, 'show']);
        Route::post('/', [StateController::class, 'store']);
        Route::delete('/{state}', [StateController::class, 'destroy']);
        Route::match(['put', 'patch', 'post'], '/{state}', [StateController::class, 'update']);
        Route::get('/states/{country}', [StateController::class, 'statesByCountry']);
    });

    Route::prefix('city')->group(function () {
        Route::get('/', [CityController::class, 'index']);
        Route::get('/show/{city}', [CityController::class, 'show']);
        Route::post('/', [CityController::class, 'store']);
        Route::delete('/{city}', [CityController::class, 'destroy']);
        Route::match(['put', 'patch', 'post'], '/{city}', [CityController::class, 'update']);
        Route::get('/cities/{state}', [CityController::class, 'citiesByState']);
    });

    Route::prefix('administrator')->group(function () {
        Route::get('/', [AdministratorController::class, 'index']);
        Route::get('/show/{administrator}', [AdministratorController::class, 'show']);
        Route::post('/', [AdministratorController::class, 'store']);
        Route::match(['post', 'put', 'patch'], '/{administrator}', [AdministratorController::class, 'update']);
        Route::delete('/{administrator}', [AdministratorController::class, 'destroy']);
        Route::get('/export', [AdministratorController::class, 'export']);
        Route::post('/change-password/{administrator}', [AdministratorController::class, 'changePassword']);
        Route::post('/change-image/{administrator}', [AdministratorController::class, 'changeImage']);
        Route::get('/my-order/{administrator}', [AdministratorController::class, 'myOrder']);
        Route::get('/address/{administrator}', [AdministratorAddressController::class, 'index']);
        Route::get('/address/show/{administrator}/{address}', [AdministratorAddressController::class, 'show']);
        Route::post('/address/{administrator}', [AdministratorAddressController::class, 'store']);
        Route::match(['put', 'patch'], '/address/{administrator}/{address}', [AdministratorAddressController::class, 'update']);
        Route::delete('/address/{administrator}/{address}', [AdministratorAddressController::class, 'destroy']);
    });

    Route::prefix('customer')->group(function () {
        Route::get('/', [CustomerController::class, 'index']);
        Route::post('/', [CustomerController::class, 'store']);
        Route::get('/show/{customer}', [CustomerController::class, 'show']);
        Route::match(['post', 'put', 'patch'], '/{customer}', [CustomerController::class, 'update']);
        Route::delete('/{customer}', [CustomerController::class, 'destroy']);
        Route::get('/export', [CustomerController::class, 'export']);
        Route::post('/change-password/{customer}', [CustomerController::class, 'changePassword']);
        Route::post('/change-image/{customer}', [CustomerController::class, 'changeImage']);
        Route::get('/my-order/{customer}', [CustomerController::class, 'myOrder']);
        
        // Wallet Management Routes
        Route::get('/wallet/{customer}', [CustomerController::class, 'walletBalance']);
        Route::get('/wallet-transactions/{customer}', [CustomerController::class, 'walletTransactions']);
        Route::post('/wallet-credit/{customer}', [CustomerController::class, 'addCredit']);
        Route::post('/wallet-debit/{customer}', [CustomerController::class, 'deductCredit']);
        
        Route::get('/address/{customer}', [CustomerAddressController::class, 'index']);
        Route::get('/address/show/{customer}/{address}', [CustomerAddressController::class, 'show']);
        Route::post('/address/{customer}', [CustomerAddressController::class, 'store']);
        Route::match(['put', 'patch'], '/address/{customer}/{address}', [CustomerAddressController::class, 'update']);
        Route::delete('/address/{customer}/{address}', [CustomerAddressController::class, 'destroy']);
    });

    // Sits beside `customer`, one level under `admin`, NOT inside the `setting`
    // group further up - that group's prefix would make these
    // /api/admin/setting/customer-message and the page calls
    // /api/admin/customer-message.
    Route::prefix('customer-message')->group(function () {
        Route::get('/', [SmsCampaignController::class, 'index']);
        Route::get('/audience', [SmsCampaignController::class, 'audience']);
        Route::get('/show/{smsCampaign}', [SmsCampaignController::class, 'show']);
        Route::post('/', [SmsCampaignController::class, 'store']);
        Route::post('/test', [SmsCampaignController::class, 'test']);
        Route::post('/{smsCampaign}/batch', [SmsCampaignController::class, 'batch']);
        Route::post('/{smsCampaign}/pause', [SmsCampaignController::class, 'pause']);
    });

    // Sits beside `customer-message` for the same reason: the page calls
    // /api/admin/customer-follow-up, not something nested under `setting`.
    Route::prefix('customer-follow-up')->group(function () {
        Route::get('/', [CustomerFollowUpController::class, 'index']);
        Route::get('/summary', [CustomerFollowUpController::class, 'summary']);
        Route::get('/export', [CustomerFollowUpController::class, 'export']);
        Route::get('/notes/{customer}', [CustomerFollowUpController::class, 'notes']);
        Route::post('/notes/{customer}', [CustomerFollowUpController::class, 'storeNote']);
    });

    // The Incomplete Orders worklist: abandoned checkouts saved by the
    // storefront's autosave (CheckoutLead). Sits beside customer-follow-up
    // for the same reason - the page calls /api/admin/incomplete-orders.
    Route::prefix('incomplete-orders')->group(function () {
        Route::get('/', [IncompleteOrderController::class, 'index']);
        Route::get('/summary', [IncompleteOrderController::class, 'summary']);
        Route::patch('/{lead}', [IncompleteOrderController::class, 'update']);
    });

    // Admin -> AI Helper: the storefront mascot's switch, name, greeting and
    // daily counters (`settings` permission, set in the controller). The
    // probe holds a request open to measure the host's ceiling; it stays
    // until the owner has run it once on the live host.
    Route::prefix('adviser')->group(function () {
        Route::get('/', [AdviserController::class, 'index']);
        Route::match(['put', 'patch'], '/', [AdviserController::class, 'update']);
        Route::get('/probe', [AdviserController::class, 'probe'])->middleware('throttle:6,1,adviser-probe');

        // Her AI (2026-12-06): the Claude API key the owner pastes, the
        // model, the daily cap and the notes that teach her. The key has its
        // own two addresses, so saving the settings can never change it.
        Route::prefix('ai')->group(function () {
            Route::get('/', [AdviserAiController::class, 'index']);
            Route::match(['put', 'patch'], '/', [AdviserAiController::class, 'update']);
            Route::put('/key', [AdviserAiController::class, 'key']);
            Route::delete('/key', [AdviserAiController::class, 'forget']);
            // Asks the API which models the key can use. Spends nothing.
            Route::post('/check', [AdviserAiController::class, 'check'])->middleware('throttle:6,1,adviser-check');
            // Improve her brain: the lessons.
            Route::post('/lessons', [AdviserAiController::class, 'teach']);
            Route::match(['put', 'patch'], '/lessons/{lesson}', [AdviserAiController::class, 'reteach']);
            Route::delete('/lessons/{lesson}', [AdviserAiController::class, 'unteach']);
            // "Ask her": the owner's try-box. Each question costs a little
            // on the owner's key, so it has its own, tighter, limit.
            Route::post('/ask', [AdviserAiController::class, 'ask'])->middleware('throttle:20,1,adviser-ask-staff');
            Route::post('/ask/more', [AdviserAiController::class, 'askMore'])->middleware('throttle:60,1,adviser-ask-staff-more');
            // The chat log.
            Route::get('/chats', [AdviserAiController::class, 'chats']);
            Route::get('/chats/{token}', [AdviserAiController::class, 'chat']);
        });
    });

    Route::prefix('search-log')->group(function () {
        Route::get('/', [SearchLogController::class, 'index']);
        Route::delete('/{searchLog}', [SearchLogController::class, 'destroy']);
    });

    // The Price Sheet: every product with one special price box, for the
    // whole shop or for one campaign. A box is saved the moment it is left,
    // so `special` takes rows and answers row by row.
    Route::prefix('price-sheet')->group(function () {
        Route::get('/', [PriceSheetController::class, 'index']);
        Route::get('/options', [PriceSheetController::class, 'options']);
        Route::post('/special', [PriceSheetController::class, 'special']);

        // "Increase / decrease all prices". The preview is a GET: it writes
        // nothing, and a POST here would empty the storefront's cache each
        // time the dialog recalculated.
        Route::get('/change', [PriceChangeController::class, 'index']);
        Route::get('/change/preview', [PriceChangeController::class, 'preview']);
        Route::post('/change', [PriceChangeController::class, 'store']);
        Route::post('/change/{priceChange}/undo', [PriceChangeController::class, 'undo']);
    });

    // The Wishlist Box: what customers saved on the website, together with
    // the wishes staff note down by hand. The two literal paths sit before
    // the {manualWish} one so neither can be read as an id.
    Route::prefix('wishlist-box')->group(function () {
        Route::get('/', [WishlistBoxController::class, 'index']);
        Route::get('/customers', [WishlistBoxController::class, 'customers']);
        Route::get('/products', [WishlistBoxController::class, 'products']);
        Route::post('/', [WishlistBoxController::class, 'store']);
        Route::delete('/{manualWish}', [WishlistBoxController::class, 'destroy']);
    });

    // The Attendance page, opened from the Employees screen. Everything is a
    // POST except the board, because the PIN has to travel in the body; the
    // sign-in bucket is roomy because on a shared till the whole shop signs in
    // under one account within a few minutes. The lock, not the throttle, is
    // what stops guessing.
    Route::prefix('attendance')->name('admin.attendance.')->group(function () {
        Route::get('/board', [AttendanceController::class, 'board']);
        Route::post('/sign-in', [AttendanceController::class, 'signIn'])->middleware('throttle:120,1,attendance-sign-in');

        Route::prefix('admin')->middleware('throttle:120,1,attendance-admin')->group(function () {
            Route::post('/open', [AttendanceController::class, 'open']);
            Route::post('/month', [AttendanceController::class, 'month']);
            Route::post('/mark', [AttendanceController::class, 'mark']);
            Route::post('/unlock', [AttendanceController::class, 'unlock']);
            Route::post('/employee-pin', [AttendanceController::class, 'employeePin']);
            Route::post('/settings', [AttendanceController::class, 'settings']);
            Route::post('/day', [AttendanceController::class, 'day']);
            Route::post('/device', [AttendanceController::class, 'device']);
            Route::post('/device/remove', [AttendanceController::class, 'deviceRemove']);
            Route::post('/pin', [AttendanceController::class, 'pin']);
            Route::post('/history', [AttendanceController::class, 'history']);
            Route::post('/export', [AttendanceController::class, 'export']);
        });
    });

    Route::prefix('employee')->group(function () {
        Route::get('/', [EmployeeController::class, 'index']);
        Route::post('/', [EmployeeController::class, 'store']);
        Route::get('/show/{employee}', [EmployeeController::class, 'show']);
        Route::match(['put', 'patch'], '/{employee}', [EmployeeController::class, 'update']);
        Route::delete('/{employee}', [EmployeeController::class, 'destroy']);
        Route::get('/export', [EmployeeController::class, 'export']);
        Route::post('/change-password/{employee}', [EmployeeController::class, 'changePassword']);
        Route::post('/change-image/{employee}', [EmployeeController::class, 'changeImage']);
        Route::get('/my-order/{employee}', [EmployeeController::class, 'myOrder']);
        Route::get('/address/{employee}', [EmployeeAddressController::class, 'index']);
        Route::get('/address/show/{employee}/{address}', [EmployeeAddressController::class, 'show']);
        Route::post('/address/{employee}', [EmployeeAddressController::class, 'store']);
        Route::match(['put', 'patch'], '/address/{employee}/{address}', [EmployeeAddressController::class, 'update']);
        Route::delete('/address/{employee}/{address}', [EmployeeAddressController::class, 'destroy']);
    });

    Route::prefix('my-order')->group(function () {
        Route::get('/show/{user}/{order}', [MyOrderDetailsController::class, 'orderDetails']);
    });

    Route::prefix('promotion')->group(function () {
        Route::get('/', [PromotionController::class, 'index']);
        Route::get('/show/{promotion}', [PromotionController::class, 'show']);
        Route::post('/', [PromotionController::class, 'store']);
        Route::match(['post', 'put', 'patch'], '/{promotion}', [PromotionController::class, 'update']);
        Route::delete('/{promotion}', [PromotionController::class, 'destroy']);
        Route::get('/export', [PromotionController::class, 'export']);
        Route::post('/change-image/{promotion}', [PromotionController::class, 'changeImage']);

        Route::get('/product/{promotion}', [PromotionProductController::class, 'index']);
        Route::post('/product/{promotion}', [PromotionProductController::class, 'store']);
        Route::delete('/product/{promotion}/{promotionProduct}', [PromotionProductController::class, 'destroy']);
    });

    Route::prefix('campaign')->group(function () {
        Route::get('/', [CampaignController::class, 'index']);
        Route::get('/show/{campaign}', [CampaignController::class, 'show']);
        Route::post('/', [CampaignController::class, 'store']);
        Route::match(['post', 'put', 'patch'], '/{campaign}', [CampaignController::class, 'update']);
        Route::delete('/{campaign}', [CampaignController::class, 'destroy']);

        Route::get('/product/{campaign}', [CampaignProductController::class, 'index']);
        Route::post('/product/{campaign}', [CampaignProductController::class, 'store']);
        Route::match(['put', 'patch'], '/product/{campaign}/{campaignProduct}', [CampaignProductController::class, 'update']);
        Route::delete('/product/{campaign}/{campaignProduct}', [CampaignProductController::class, 'destroy']);
    });

    Route::prefix('product-section')->group(function () {
        Route::get('/', [ProductSectionController::class, 'index']);
        Route::get('/show/{productSection}', [ProductSectionController::class, 'show']);
        Route::post('/', [ProductSectionController::class, 'store']);
        Route::match(['post', 'put', 'patch'], '/{productSection}', [ProductSectionController::class, 'update']);
        Route::delete('/{productSection}', [ProductSectionController::class, 'destroy']);
        Route::get('/export', [ProductSectionController::class, 'export']);

        Route::get('/product/{productSection}', [ProductSectionProductController::class, 'index']);
        Route::post('/product/{productSection}', [ProductSectionProductController::class, 'store']);
        Route::delete('/product/{productSection}/{productSectionProduct}', [ProductSectionProductController::class, 'destroy']);
    });

    Route::prefix('transaction')->middleware(['auth:sanctum'])->group(function () {
        Route::get('/', [TransactionController::class, 'index']);
        Route::get('/export', [TransactionController::class, 'export']);
    });

    Route::prefix('sales-report')->group(function () {
        Route::get('/', [SalesReportController::class, 'index']);
        Route::get('/overview', [SalesReportController::class, 'salesReportOverview']);
        Route::get('/export', [SalesReportController::class, 'export']);
        Route::get('/export-pdf', [SalesReportController::class, 'exportPdf']);
    });

    Route::prefix('store-sales-report')->group(function () {
        Route::get('/', [StoreSalesReportController::class, 'index']);
        Route::get('/overview', [StoreSalesReportController::class, 'overview']);
        Route::get('/branch-summary', [StoreSalesReportController::class, 'branchSummary']);
        Route::get('/export', [StoreSalesReportController::class, 'export']);
        Route::get('/export-pdf', [StoreSalesReportController::class, 'exportPdf']);
    });

    Route::prefix('credit-balance-report')->group(function () {
        Route::get('/', [CreditBalanceReportController::class, 'index']);
        Route::get('/export', [CreditBalanceReportController::class, 'export']);
        Route::get('/export-pdf', [CreditBalanceReportController::class, 'exportPdf']);
    });

    Route::prefix('push-notification')->group(function () {
        Route::get('/', [PushNotificationController::class, 'index']);
        Route::post('/', [PushNotificationController::class, 'store']);
        Route::get('/show/{pushNotification}', [PushNotificationController::class, 'show']);
        Route::delete('/{pushNotification}', [PushNotificationController::class, 'destroy']);
        Route::get('/export', [PushNotificationController::class, 'export']);
    });

    Route::prefix('users')->group(function () {
        Route::get('/', [SimpleUserController::class, 'index']);
    });
    Route::prefix('coupon')->group(function () {
        Route::get('/', [CouponController::class, 'index']);
        Route::get('/show/{coupon}', [CouponController::class, 'show']);
        Route::post('/', [CouponController::class, 'store']);
        Route::match(['post', 'put', 'patch'], '/{coupon}', [CouponController::class, 'update']);
        Route::delete('/{coupon}', [CouponController::class, 'destroy']);
        Route::get('/export', [CouponController::class, 'export']);
    });

    Route::prefix('blog')->group(function () {
        Route::get('/', [BlogPostController::class, 'index']);
        Route::get('/show/{blogPost}', [BlogPostController::class, 'show']);
        Route::post('/', [BlogPostController::class, 'store']);
        Route::match(['post', 'put', 'patch'], '/{blogPost}', [BlogPostController::class, 'update']);
        Route::delete('/{blogPost}', [BlogPostController::class, 'destroy']);
    });

    Route::prefix('blog-category')->group(function () {
        Route::get('/', [BlogCategoryController::class, 'index']);
        Route::get('/show/{blogCategory}', [BlogCategoryController::class, 'show']);
        Route::post('/', [BlogCategoryController::class, 'store']);
        Route::match(['post', 'put', 'patch'], '/{blogCategory}', [BlogCategoryController::class, 'update']);
        Route::delete('/{blogCategory}', [BlogCategoryController::class, 'destroy']);
    });

    Route::prefix('blog-tag')->group(function () {
        Route::get('/', [BlogTagController::class, 'index']);
        Route::get('/show/{blogTag}', [BlogTagController::class, 'show']);
        Route::post('/', [BlogTagController::class, 'store']);
        Route::match(['post', 'put', 'patch'], '/{blogTag}', [BlogTagController::class, 'update']);
        Route::delete('/{blogTag}', [BlogTagController::class, 'destroy']);
    });

    Route::prefix('purchase')->group(function () {
        Route::get('/', [PurchaseController::class, 'index']);
        Route::post('/', [PurchaseController::class, 'store']);
        Route::get('/show/{purchase}', [PurchaseController::class, 'show']);
        Route::get('/edit/{purchase}', [PurchaseController::class, 'edit']);
        Route::match(['post', 'put', 'patch'], '/update/{purchase}', [PurchaseController::class, 'update']);
        Route::delete('/{purchase}', [PurchaseController::class, 'destroy']);
        Route::get('/export', [PurchaseController::class, 'export']);
        Route::get('/download-attachment/{purchase}', [PurchaseController::class, 'downloadAttachment']);
        Route::get('/payment/{purchase}', [PurchaseController::class, 'paymentHistory']);
        Route::post('/payment/{purchase}', [PurchaseController::class, 'payment']);
        Route::get('/payment/download-attachment/{purchasePayment}', [PurchaseController::class, 'paymentDownloadAttachment']);
        Route::delete('/payment/{purchase}/{purchasePayment}', [PurchaseController::class, 'paymentDestroy']);
    });

    Route::prefix('stock')->group(function () {
        Route::get('/', [StockController::class, 'index']);
        Route::get('/export', [StockController::class, 'export']);
        Route::get('/item-quantity', [StockController::class, 'itemQuantity']);
        Route::post('/update-item', [StockController::class, 'updateItem']);
        // Force total correction: the counted figure becomes the stock, lower
        // included. Behind the branch PIN.
        Route::post('/force-total', [StockController::class, 'forceTotal']);
        // The "stock cannot be zero" switch. Changing it needs the branch PIN.
        Route::get('/setup', [StockController::class, 'setup']);
        Route::match(['put', 'patch'], '/setup', [StockController::class, 'updateSetup']);
        // Which branch packs the website's delivery orders (no PIN: it cannot
        // let the shop sell more, only decide whose count goes down).
        Route::post('/online-packing', [StockController::class, 'onlinePacking']);
        // Sold beyond stock (2026-10-31): what was sold past recorded stock.
        Route::get('/sold-beyond-stock', [SoldBeyondStockController::class, 'index']);
        Route::get('/sold-beyond-stock/orders', [SoldBeyondStockController::class, 'orders']);

        Route::prefix('adjustment')->group(function () {
            Route::get('/', [StockAdjustmentController::class, 'index']);
            Route::post('/', [StockAdjustmentController::class, 'store']);
            Route::get('/show/{stockAdjustment}', [StockAdjustmentController::class, 'show']);
            Route::delete('/{stockAdjustment}', [StockAdjustmentController::class, 'destroy']);
        });
    });

    Route::prefix('cash-calculation')->group(function () {
        // Everything the page shows in one answer - one round trip on a slow line.
        Route::get('/page', [CashCalculationController::class, 'page']);
        Route::get('/outlets', [CashCalculationController::class, 'outlets']);
        Route::get('/employees', [CashCalculationController::class, 'employees']);
        Route::get('/summary', [CashCalculationController::class, 'summary']);
        Route::get('/entries', [CashCalculationController::class, 'entries']);
        Route::get('/alerts', [CashCalculationController::class, 'alerts']);
        // Saves are idempotent: a copy resent after a lost answer is not saved twice.
        Route::middleware('idempotent')->group(function () {
            Route::post('/add', [CashCalculationController::class, 'add']);
            Route::post('/mfs', [CashCalculationController::class, 'mfs']);
            Route::post('/count', [CashCalculationController::class, 'count']);
            Route::post('/withdraw', [CashCalculationController::class, 'withdraw']);
            Route::post('/transfer', [CashCalculationController::class, 'transfer']);
            Route::post('/reverse/{cashEntry}', [CashCalculationController::class, 'reverse']);
            Route::post('/mfs-toggle', [CashCalculationController::class, 'mfsToggle']);
            Route::post('/reset', [CashCalculationController::class, 'reset']);
        });
        // The branch PIN opens the page's figures for a few minutes.
        Route::post('/unlock', [CashCalculationController::class, 'unlock']);
        Route::post('/pin', [CashCalculationController::class, 'changePin']);
        Route::post('/method-pin', [CashCalculationController::class, 'methodPin']);
    });

    Route::prefix('reviews')->group(function () {
        Route::get('/', [ReviewController::class, 'index']);
        Route::get('/show/{productReview}', [ReviewController::class, 'show']);
        Route::get('/export', [ReviewController::class, 'export']);
    });

    Route::prefix('return-order')->group(function () {
        Route::get('/', [ReturnOrderController::class, 'index']);
        Route::post('/', [ReturnOrderController::class, 'store']);
        Route::get('/show/{returnOrder}', [ReturnOrderController::class, 'show']);
        Route::get('/edit/{returnOrder}', [ReturnOrderController::class, 'edit']);
        Route::match(['post', 'put', 'patch'], '/update/{returnOrder}', [ReturnOrderController::class, 'update']);
        Route::delete('/{returnOrder}', [ReturnOrderController::class, 'destroy']);
        Route::get('/export', [ReturnOrderController::class, 'export']);
        Route::get('/download-attachment/{returnOrder}', [ReturnOrderController::class, 'downloadAttachment']);
    });

    Route::prefix('damage')->group(function () {
        Route::get('/', [DamageController::class, 'index']);
        Route::post('/', [DamageController::class, 'store']);
        Route::get('/show/{damage}', [DamageController::class, 'show']);
        Route::get('/edit/{damage}', [DamageController::class, 'edit']);
        Route::match(['post', 'put', 'patch'], '/update/{damage}', [DamageController::class, 'update']);
        Route::delete('/{damage}', [DamageController::class, 'destroy']);
        Route::get('/export', [DamageController::class, 'export']);
        Route::get('/download-attachment/{damage}', [DamageController::class, 'downloadAttachment']);
    });

    Route::prefix('online-order')->group(function () {
        Route::get('/', [OnlineOrderController::class, 'index']);
        // Add Order: an order staff type in from Facebook, Messenger,
        // WhatsApp... Idempotent: a copy resent after a lost answer is not
        // booked - and its stock taken - twice.
        Route::post('/', [OnlineOrderController::class, 'store'])->middleware('idempotent');
        Route::get('/items', [OnlineOrderController::class, 'items']);
        Route::get('/customer', [OnlineOrderController::class, 'customer']);
        Route::post('/quote', [OnlineOrderController::class, 'quote']);
        Route::get('/show/{order}', [OnlineOrderController::class, 'show']);
        // No DELETE: OnlineOrderController has no destroy(), so the route only
        // ever produced a 500.
        Route::get('/export', [OnlineOrderController::class, 'export']);
        Route::post('/change-status/{order}', [OnlineOrderController::class, 'changeStatus']);
        Route::post('/change-payment-status/{order}', [OnlineOrderController::class, 'changePaymentStatus']);
        // Sends a confirmed order's parcel to Steadfast by hand: one that was
        // refused, or one confirmed before Steadfast was switched on.
        Route::post('/steadfast/{order}', [OnlineOrderController::class, 'steadfast'])->middleware('throttle:30,1,steadfast-send');
        // The list's parcel status refresh and the customer's Steadfast
        // record (fraud check). Steadfast rate-limits the check per merchant.
        Route::post('/steadfast-status/{order}', [OnlineOrderController::class, 'steadfastStatus'])->middleware('throttle:60,1,steadfast-status');
        // The rows on screen, brought up to date when the list opens and
        // every few minutes while it stays open.
        Route::post('/steadfast-statuses', [OnlineOrderController::class, 'steadfastStatuses'])->middleware('throttle:30,1,steadfast-statuses');
        Route::get('/fraud-check/{order}', [OnlineOrderController::class, 'fraudCheck'])->middleware('throttle:60,1,steadfast-fraud');
    });

    Route::prefix('products-report')->group(function () {
        Route::get('/', [ProductsReportController::class, 'index']);
        Route::get('/overview', [ProductsReportController::class, 'productsReportOverview']);
        Route::get('/export', [ProductsReportController::class, 'export']);
        Route::get('/export-pdf', [ProductsReportController::class, 'exportPdf']);
    });

    Route::prefix('pos-order')->group(function () {
        Route::get('/', [PosOrderController::class, 'index']);
        Route::get('show/{order}', [PosOrderController::class, 'show']);
        Route::delete('/{order}', [PosOrderController::class, 'destroy']);
        Route::get('/export', [PosOrderController::class, 'export']);
        Route::post('/change-status/{order}', [PosOrderController::class, 'changeStatus']);
        Route::post('/change-payment-status/{order}', [PosOrderController::class, 'changePaymentStatus']);
        // Corrections, behind PINs. Idempotent: a copy resent after a lost
        // answer is not applied twice.
        Route::middleware('idempotent')->group(function () {
            Route::post('/reverse/{order}', [PosOrderController::class, 'reverse']);
            Route::post('/change-method/{order}', [PosOrderController::class, 'changeMethod']);
        });
    });

    Route::prefix('pos')->group(function () {
        Route::post('/', [PosController::class, 'store']);
        Route::post('/customer', [PosController::class, 'storeCustomer']);
        Route::get('/employees', [PosController::class, 'employees']);
    });

    Route::prefix('return-and-refund')->middleware(['auth:sanctum'])->group(function () {
        Route::get('/', [ReturnAndRefundController::class, 'index']);
        Route::get('/show/{returnAndRefund}', [ReturnAndRefundController::class, 'show']);
        Route::post('/change-status/{returnAndRefund}', [ReturnAndRefundController::class, 'changeStatus']);
        Route::get('/export', [ReturnAndRefundController::class, 'export']);
    });

    Route::prefix('subscriber')->group(function () {
        Route::get('/', [SubscriberController::class, 'index']);
        Route::delete('/{subscriber}', [SubscriberController::class, 'destroy']);
        Route::get('/export', [SubscriberController::class, 'export']);
        Route::post('/send-email', [SubscriberController::class, 'sendEmail']);
    });
});

Route::prefix('checkout')->middleware(['auth:sanctum', 'throttle:60,1,checkout'])->group(function () {
    Route::get('/', [CheckoutController::class, 'list']);
    // Removed: POST /order (CheckoutController@order). Nothing in the
    // storefront called it, and its CheckoutService took subtotal/tax/total
    // and wallet_discount straight from the request with no balance check —
    // an authenticated user could mint an order for any amount and drive any
    // account's wallet negative. The live order path is POST /frontend/order.
    //
    // Removed too: GET /{order}/{paymentGateway}/payment|success|fail|cancel.
    // They handed the raw URL string to the gateways as the "order" (no model
    // binding), so they could never settle anything, and nothing called them.
    // Payments run through the web routes under /payment.
});

Route::group(['prefix' => 'frontend'], function () {
    // Removed: GET language/{code} and GET overview. Both pointed at controller
    // methods that do not exist, so every hit was a 500 with a stack trace in
    // laravel.log - unauthenticated and unthrottled.

    Route::prefix('setting')->middleware('cache.public:300,shared')->group(function () {
        Route::get('/', [FrontendSettingController::class, 'index']);
    });

    Route::prefix('country-code')->middleware('cache.public:3600,shared')->group(function () {
        Route::get('/', [FrontendCountryCodeController::class, 'index']);
        Route::get('/show/{country}', [FrontendCountryCodeController::class, 'show']);
        Route::get('/calling-code/{callingCode}', [FrontendCountryCodeController::class, 'callingCode']);
    });

    Route::prefix('address')->middleware(['auth:sanctum'])->group(function () {
        Route::get('/', [FrontendAddressController::class, 'index']);
        Route::get('/show/{address}', [FrontendAddressController::class, 'show']);
        Route::post('/', [FrontendAddressController::class, 'store'])->middleware('throttle:20,1,address-store');
        Route::match(['put', 'patch'], '/{address}', [FrontendAddressController::class, 'update']);
        Route::delete('/{address}', [FrontendAddressController::class, 'destroy']);
    });

    Route::prefix('language')->middleware('cache.public:300,shared')->group(function () {
        Route::get('/', [FrontendLanguageController::class, 'index']);
        Route::get('/show/{language}', [FrontendLanguageController::class, 'show']);
    });

    Route::prefix('slider')->middleware('cache.public:300,shared')->group(function () {
        Route::get('/', [FrontendSliderController::class, 'index']);
    });
    
    Route::prefix('mobile-section')->middleware('cache.public:300,shared')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\MobileSectionController::class, 'index']);
    });

    Route::prefix('product-category')->middleware('cache.public:300,shared')->group(function () {
        Route::get('/', [FrontendProductCategoryController::class, 'index']);
        Route::get('/ancestors-and-self/{productCategory:slug}', [FrontendProductCategoryController::class, 'ancestorsAndSelf']);
        Route::get('/tree', [FrontendProductCategoryController::class, 'tree']);
        Route::get('/show/{productCategory:slug}', [FrontendProductCategoryController::class, 'show']);
    });

    Route::prefix('product')->group(function () {
        Route::get('/', [FrontendProductController::class, 'index'])->middleware('cache.public:60');
        Route::get('/show/{product:slug}', [FrontendProductController::class, 'show'])->middleware('cache.public:60')
            // A slug a browser kept from before the product was renamed (a saved cart).
            ->missing(fn ($request, $missing) => \App\Support\MovedProduct::api($request, $missing));
        Route::get('/popular-products', [FrontendProductController::class, 'mostPopularProducts'])->middleware('cache.public:60');
        Route::get('/flash-sale-products', [FrontendProductController::class, 'flashSaleProducts'])->middleware('cache.public:60');
        Route::post('/category-wise-products', [FrontendProductController::class, 'categoryWiseProducts'])->middleware('cache.public:60');
        Route::get('/offer-products', [FrontendProductController::class, 'offerProducts'])->middleware('cache.public:60');
        Route::get('/wishlist-products', [FrontendProductController::class, 'wishlistProducts'])->middleware(['auth:sanctum']);
        Route::get('/related-products/{product:slug}', [FrontendProductController::class, 'relatedProducts'])->middleware('cache.public:60');
        Route::get('/initial-variation/{product}', [FrontendProductVariationController::class, 'initialVariation'])->middleware('cache.public:60');
        Route::get('/children-variation/{productVariation}', [FrontendProductVariationController::class, 'childrenVariation'])->middleware('cache.public:60');
        Route::get('/variation/ancestors-and-self/{productVariation}', [FrontendProductVariationController::class, 'ancestorsToString'])->middleware('cache.public:60');
        Route::get('/all-variation/{product:slug}', [FrontendProductVariationController::class, 'allVariation'])->middleware('cache.public:60');
        Route::get('/show-with-trashed/{product:slug}', [FrontendProductController::class, 'showWithTrashed'])->withTrashed();
    });

    // The storefront adviser (the mascot's chat panel, 2026-12-05). Its
    // answers hold products, so they are cached per anonymous visitor class
    // like every listing above and never `,shared`; nothing in them is about
    // the visitor. No route here may answer 401.
    //
    // The two questions share one limit, and it sits in front of the cache:
    // an answer is worked out from whole product types, and the question's
    // words are the cache key, so without a limit anyone could make the
    // server work one out again and again by changing a letter. Sixty a
    // minute is far above a shopper (one question per quiz), also where a
    // mobile carrier puts many shoppers behind one address.
    Route::prefix('adviser')->group(function () {
        Route::get('/routine', [FrontendAdviserController::class, 'routine'])->middleware(['throttle:60,1,adviser-ask', 'cache.public:120']);
        Route::get('/find', [FrontendAdviserController::class, 'find'])->middleware(['throttle:60,1,adviser-ask', 'cache.public:120']);
        // Counters only: reads the event's name and always answers 204.
        Route::post('/event', [FrontendAdviserController::class, 'event'])->middleware('throttle:60,1,adviser-event');
        // The frequent questions: the same list for everybody, so cached.
        Route::get('/faq', [FrontendAdviserController::class, 'faq'])->middleware(['throttle:60,1,adviser-faq', 'cache.public:300']);

        // The AI chat (2026-12-06). An answer belongs to one customer, so
        // these are never cached. Both always answer 200 with a `state`
        // (AdviserChatController). A new message may cost money, so it has
        // the tighter limit; `more` only carries an open message on.
        Route::post('/chat', [FrontendAdviserChatController::class, 'say'])->middleware('throttle:20,1,adviser-chat');
        Route::post('/chat/more', [FrontendAdviserChatController::class, 'more'])->middleware('throttle:60,1,adviser-chat-more');
    });

    Route::prefix('page')->middleware('cache.public:300,shared')->group(function () {
        Route::get('/', [FrontendPageController::class, 'index']);
        Route::get('/show/{page:slug}', [FrontendPageController::class, 'show']);
        Route::get('/page-info/{page}', [FrontendPageController::class, 'show']);
    });

    Route::prefix('blog')->middleware('cache.public:300,shared')->group(function () {
        Route::get('/', [FrontendBlogController::class, 'index']);
        // Declared before /show/{slug} so neither literal path can be captured
        // as a post slug.
        Route::get('/overview', [FrontendBlogController::class, 'overview']);
        Route::get('/categories', [FrontendBlogController::class, 'categories']);
        Route::get('/tags', [FrontendBlogController::class, 'tags']);
        Route::get('/sections', [FrontendBlogController::class, 'sections']);
        Route::get('/show/{slug}', [FrontendBlogController::class, 'show']);
        Route::get('/related/{slug}', [FrontendBlogController::class, 'related']);
    });

    Route::prefix('promotion')->middleware('cache.public:120')->group(function () {
        Route::get('/', [FrontendPromotionController::class, 'index']);
        Route::get('/show/{promotion:slug}', [FrontendPromotionController::class, 'show']);
        Route::get('/products/{promotion:slug}', [FrontendPromotionProductController::class, 'index']);
    });

    // Campaign pricing. `index` returns only campaigns inside their active
    // window and feeds the nav; `show` and `products` reject an expired
    // campaign server-side, so an old shared link cannot resurrect its prices.
    Route::prefix('campaign')->group(function () {
        Route::get('/', [FrontendCampaignController::class, 'index']);
        Route::get('/show/{campaign:slug}', [FrontendCampaignController::class, 'show']);
        Route::get('/products/{campaign:slug}', [FrontendCampaignController::class, 'products']);
    });

    Route::prefix('product-section')->middleware('cache.public:120')->group(function () {
        Route::get('/', [FrontendProductSectionController::class, 'index']);
        Route::get('/show/{productSection:slug}', [FrontendProductSectionController::class, 'show']);
        Route::get('/products/{productSection:slug}', [FrontendProductSectionProductController::class, 'index']);
    });

    Route::prefix('product-brand')->middleware('cache.public:300,shared')->group(function () {
        Route::get('/', [FrontendProductBrandController::class, 'index']);
    });

    // A brand or category page's intro, questions and related links - the
    // same words as its crawler fallback and FAQPage markup.
    Route::get('/collection-seo/{type}/{slug}', [FrontendCollectionSeoController::class, 'show'])
        ->where(['type' => 'brand|category|type|concern|origin|best', 'slug' => '[A-Za-z0-9\-_.]{1,200}'])
        ->middleware('cache.public:300,shared');

    // The published /product-type, /concern or origin (/korean-skincare) pages, for navigation.
    Route::get('/collection/{kind}', [FrontendCollectionSeoController::class, 'index'])
        ->where('kind', 'type|concern|origin')
        ->middleware('cache.public:300,shared');

    Route::prefix('benefit')->middleware('cache.public:300,shared')->group(function () {
        Route::get('/', [FrontendBenefitController::class, 'index']);
    });

    Route::prefix('wishlist')->middleware(['auth:sanctum'])->group(function () {
        Route::get('/', [FrontendWishlistController::class, 'index']);
        Route::post('/toggle', [FrontendWishlistController::class, 'toggle'])->middleware('throttle:60,1,wishlist-toggle');
    });

    Route::prefix('coupon')->group(function () {
        // Asked on every cart visit of a shopper with no session yet (the box
        // is shown to them so they can see what is on offer) and the answer
        // reads no user: today's coupons, the same for every anonymous
        // visitor. Not ",shared": a signed-in customer's list may differ, so
        // theirs goes to the database and is never stored.
        Route::get('/', [FrontendCouponController::class, 'index'])->middleware('cache.public:60');
        // Throttled: coupon codes are short and guessable.
        Route::post('/coupon-checking', [FrontendCouponController::class, 'couponChecking'])->middleware('throttle:10,1,coupon-check');
    });

    Route::prefix('payment-gateway')->middleware('cache.public:300,shared')->group(function () {
        Route::get('/', [FrontendPaymentGatewayController::class, 'index']);
    });

    Route::prefix('order-area')->middleware('cache.public:300,shared')->group(function () {
        Route::get('/', [FrontendOrderAreaController::class, 'index']);
    });

    Route::prefix('order')->middleware(['auth:sanctum'])->group(function () {
        Route::get('/', [FrontendOrderController::class, 'index']);
        Route::get('/show/{frontendOrder}', [FrontendOrderController::class, 'show']);
        Route::post('/', [FrontendOrderController::class, 'store'])->middleware('throttle:10,1,order-store');
        Route::post('/change-status/{frontendOrder}', [FrontendOrderController::class, 'changeStatus'])->middleware('throttle:20,1,order-status');
    });

    Route::prefix('device-token')->middleware(['auth:sanctum'])->group(function () {
        Route::post('/web', [TokenStoreController::class, 'webToken'])->middleware('throttle:20,1,device-token');
        Route::post('/mobile', [TokenStoreController::class, 'deviceToken'])->middleware('throttle:20,1,device-token');
    });

    Route::prefix('subscriber')->group(function () {
        Route::post('/', [FrontendSubscriberController::class, 'store'])->middleware('throttle:5,1,subscribe');
    });

    Route::prefix('return-reason')->middleware(['auth:sanctum'])->group(function () {
        Route::get('/', [FrontendReturnReasonController::class, 'index']);
    });

    Route::prefix('return-order')->middleware(['auth:sanctum'])->group(function () {
        Route::get('/', [FrontendReturnAndRefundController::class, 'index']);
        Route::post('/request/{order}', [FrontendReturnAndRefundController::class, 'store'])->middleware('throttle:5,1,return-request');
        Route::get('/show/{returnAndRefund}', [FrontendReturnAndRefundController::class, 'show']);
    });

    Route::prefix('overview')->middleware(['auth:sanctum'])->group(function () {
        Route::get('/total-orders', [OverviewController::class, 'totalOrders']);
        Route::get('/total-complete-orders', [OverviewController::class, 'totalCompletedOrders']);
        Route::get('/total-return-orders', [OverviewController::class, 'totalReturnedOrders']);
        Route::get('/wallet-balance', [OverviewController::class, 'walletBalance']);
    });

    Route::prefix('wallet')->middleware(['auth:sanctum'])->group(function () {
        Route::get('/balance', [FrontendWalletController::class, 'balance']);
        Route::get('/transactions', [FrontendWalletController::class, 'transactions']);
    });

    Route::prefix('product-review')->middleware(['auth:sanctum'])->group(function () {
        Route::post('/', [ProductReviewController::class, 'store'])->middleware('throttle:10,1,review-store');
        Route::get('/pending', [ProductReviewController::class, 'pending']);
        Route::get('/show/{productReview}', [ProductReviewController::class, 'show']);
        Route::match(['post', 'put', 'patch'], '/{productReview}', [ProductReviewController::class, 'update'])->middleware('throttle:20,1,review-update');
        Route::post('/upload-image/{productReview}', [ProductReviewController::class, 'uploadImage'])->middleware('throttle:20,1,review-image');
        Route::get('/delete-image/{productReview}/{index}', [ProductReviewController::class, 'deleteImage']);
    });

    // Opened from the review reminder: no login, the token is the authority (App\Support\ReviewLink).
    Route::prefix('rate')->group(function () {
        Route::get('/{order}/{token}', [RateLinkController::class, 'show'])->middleware('throttle:30,1,review-link');
        Route::post('/{order}/{token}', [RateLinkController::class, 'store'])->middleware('throttle:10,1,review-link-store');
    });

    Route::prefix('cookies')->group(function () {
        Route::get('/', [FrontendCookiesController::class, 'get']);
        Route::post('/', [FrontendCookiesController::class, 'set'])->middleware('throttle:30,1,cookie-consent');
    });

    // Mirrors the browser pixel's events to Meta's Conversions API, so an ad
    // blocker or iOS cannot hide them. Throttled because each call makes an
    // outbound request; the controller prices everything from the database, so
    // nothing here can inflate what ads are optimised on.
    Route::post('/track', [TrackingController::class, 'store'])->middleware('throttle:60,1,track');
    // The guest form or a sign-in naming the anonymous checkout events it
    // came after, so they carry the customer (App\Support\AnonymousEventHold).
    Route::post('/track/identify', [TrackingController::class, 'identify'])->middleware('throttle:20,1,track-identify');
    // The checkout form's autosave - saves the shopper's details and basket
    // as they type, so staff can call about it if they never finish (App\Services\CheckoutLeadCapture).
    Route::post('/checkout-lead', [CheckoutLeadController::class, 'store'])->middleware('throttle:120,1,checkout-lead');
    // The link in the "your order is waiting" text: the shopper's products as
    // they can be bought now, for the /c/{code} page to put back in the basket
    // (App\Services\CheckoutLeadBasket). Never cache.public: the same address
    // answers "expired" once the shopper has ordered.
    Route::get('/checkout-lead/basket/{code}', [CheckoutLeadController::class, 'basket'])->middleware('throttle:30,1,checkout-lead-basket');

    Route::prefix('country-state-city')->group(function () {
        Route::get('/countries', [FrontendCountryStateCityController::class, 'countries']);
        Route::get('/states/{country}', [FrontendCountryStateCityController::class, 'statesByCountry']);
        Route::get('/cities/{state}', [FrontendCountryStateCityController::class, 'citiesByState']);
    });

    Route::prefix('outlet')->middleware('cache.public:300,shared')->group(function () {
        Route::get('/', [FrontendOutletController::class, 'index']);
    });

    // The Rangpur store page (App\Support\StoresPage) for the app's /stores
    // screen: the same words the server renders for crawlers.
    Route::get('/stores', [FrontendStoresController::class, 'index'])->middleware('cache.public:300,shared');

    // The fashion department's page (App\Support\FashionPage) for the app's
    // /fashion screen. The structure - banner, departments, categories,
    // questions - is the same for everyone. The product rows carry wishlist
    // flags, so they are never "shared": a signed-in shopper gets their own.
    Route::get('/fashion', [FrontendFashionController::class, 'index'])->middleware('cache.public:300,shared');
    Route::get('/fashion/products', [FrontendFashionController::class, 'products'])->middleware('cache.public:60');
});
