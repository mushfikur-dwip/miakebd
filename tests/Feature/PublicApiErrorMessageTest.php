<?php

namespace Tests\Feature;

use App\Services\CouponService;
use App\Services\ProductService;
use App\Services\SettingService;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PDOException;
use Tests\TestCase;

/**
 * What an anonymous caller is told when a public API call fails.
 *
 * bootstrap/app.php deliberately turns a QueryException into "A database error
 * occurred.", but the Frontend controllers catch Exception themselves and
 * echoed $exception->getMessage() - with APP_DEBUG off, that handed a stranger
 * the SQLSTATE code, the SQL with its table and column names and the bindings.
 * The messages the shop means a customer to read (a coupon that expired, stock
 * that ran out) must still arrive unchanged.
 */
class PublicApiErrorMessageTest extends TestCase
{
    use RefreshDatabase;

    private function databaseFailure(): QueryException
    {
        return new QueryException(
            'mysql',
            'select * from `settings` where `group` = ? and `name` = ?',
            ['company', 'company_name'],
            new PDOException('SQLSTATE[HY000] [2002] Operation not permitted')
        );
    }

    public function test_a_database_failure_tells_the_customer_nothing_about_the_query(): void
    {
        config(['app.debug' => false]);

        $this->mock(SettingService::class, function ($mock) {
            $mock->shouldReceive('list')->andThrow($this->databaseFailure());
        });

        $response = $this->getJson('/api/frontend/setting')->assertStatus(422);

        $body = $response->getContent();
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringNotContainsString('select ', $body);
        $this->assertStringNotContainsString('settings', $body);
        $this->assertSame(__('all.message.database_error_message'), $response->json('message'));
        $this->assertFalse($response->json('status'));
    }

    /** The same for the product endpoints, which are the ones under load. */
    public function test_a_database_failure_on_the_product_list_says_the_same(): void
    {
        config(['app.debug' => false]);

        $this->mock(ProductService::class, function ($mock) {
            $mock->shouldReceive('list')->andThrow($this->databaseFailure());
        });

        $response = $this->getJson('/api/frontend/product?paginate=0')->assertStatus(422);

        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
        $this->assertSame(__('all.message.database_error_message'), $response->json('message'));
    }

    /** With APP_DEBUG on, a developer still sees the real thing. */
    public function test_the_real_message_is_kept_for_a_developer(): void
    {
        config(['app.debug' => true]);

        $this->mock(SettingService::class, function ($mock) {
            $mock->shouldReceive('list')->andThrow($this->databaseFailure());
        });

        $this->getJson('/api/frontend/setting')->assertStatus(422)
            ->assertJsonFragment(['status' => false]);

        $this->assertStringContainsString('SQLSTATE', $this->getJson('/api/frontend/setting')->getContent());
    }

    /**
     * The cookie pop-up asks for its summary on the first page of every visit,
     * with no login at all.
     */
    public function test_a_database_failure_on_the_cookie_endpoint_says_the_same(): void
    {
        config(['app.debug' => false]);

        $this->mock(\App\Services\CookiesService::class, function ($mock) {
            $mock->shouldReceive('get')->andThrow($this->databaseFailure());
        });

        $response = $this->getJson('/api/frontend/cookies')->assertStatus(422);

        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
        $this->assertStringNotContainsString('select ', $response->getContent());
        $this->assertSame(__('all.message.database_error_message'), $response->json('message'));
    }

    /** The footer's newsletter box, also anonymous. */
    public function test_a_database_failure_on_the_subscribe_box_says_the_same(): void
    {
        config(['app.debug' => false]);

        $this->mock(\App\Services\SubscriberService::class, function ($mock) {
            $mock->shouldReceive('store')->andThrow($this->databaseFailure());
        });

        $response = $this->postJson('/api/frontend/subscriber', ['email' => 'shopper@example.com'])
            ->assertStatus(422);

        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
        $this->assertSame(__('all.message.database_error_message'), $response->json('message'));
    }

    /**
     * The device-token and overview endpoints sit behind auth:sanctum, so a
     * leak there needs a signed-in customer - but they are the same catch
     * blocks in the same folder, and the next person to copy one of them
     * should copy the guarded shape.
     */
    public function test_no_frontend_controller_echoes_a_raw_exception_message(): void
    {
        $files = glob(app_path('Http/Controllers/Frontend/*.php'));

        $this->assertNotEmpty($files);

        $leaking = [];

        foreach ($files as $file) {
            if (str_contains(file_get_contents($file), "'message' => \$exception->getMessage()")) {
                $leaking[] = basename($file);
            }
        }

        // The customer's own screens (all behind auth:sanctum) are still on the
        // list: a leak there needs a signed-in account, and those files belong
        // to other lanes.
        $this->assertSame([], array_values(array_diff($leaking, [
            'AddressController.php',
            'OrderController.php',
            'ProductReviewController.php',
            'ProfileController.php',
            'ReturnAndRefundController.php',
            'WishlistController.php',
        ])));
    }

    /**
     * app/Libraries/QueryExceptionLibrary.php decided the same question with
     * env('APP_DEBUG'), which returns null once the server runs config:cache -
     * the behaviour would flip silently. It reads config('app.debug') now.
     */
    public function test_the_query_exception_library_follows_the_debug_config(): void
    {
        $exception = $this->constraintFailure();

        config(['app.debug' => true]);
        $this->assertStringContainsString('SQLSTATE', \App\Libraries\QueryExceptionLibrary::message($exception));

        config(['app.debug' => false]);
        $this->assertSame(
            trans('all.message.database_error_message'),
            \App\Libraries\QueryExceptionLibrary::message($exception)
        );
    }

    /** A QueryException that carries errorInfo, as a real PDO failure does. */
    private function constraintFailure(): QueryException
    {
        $pdo             = new PDOException('SQLSTATE[HY000]: General error: 1030 Got error from storage engine');
        $pdo->errorInfo  = ['HY000', 1030, 'Got error from storage engine'];

        return new QueryException('mysql', 'select * from `products`', [], $pdo);
    }

    /** A message the shop wrote for the shopper must not be swallowed. */
    public function test_a_business_message_still_reaches_the_customer(): void
    {
        config(['app.debug' => false]);

        $this->mock(CouponService::class, function ($mock) {
            $mock->shouldReceive('couponChecking')->andThrow(new Exception(trans('all.message.coupon_date_expired'), 422));
        });

        // `total` and `code`, the pair CouponComponent sends: with anything
        // else CouponCheckRequest answers 422 before the service is reached and
        // the test proves nothing.
        $this->postJson('/api/frontend/coupon/coupon-checking', ['code' => 'EID10', 'total' => 500])
            ->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.coupon_date_expired'));
    }
}
