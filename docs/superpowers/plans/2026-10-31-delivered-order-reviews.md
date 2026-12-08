# Reviews After Delivery Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let a customer rate each product of a delivered order in place (order page, account overview, product page, and a no-login signed link), and send one SMS/email reminder with that link three days after delivery.

**Architecture:** The existing review API keeps its rules (delivered order required, one review per product per customer); a service refactor exposes `storeFor`/`updateFor`/`pending` so three callers share them: the signed-in routes, a token-guarded `rate` route pair opened by `App\Support\ReviewLink`, and the storefront. `orders` gains `delivered_at` (stamped by `OrderObserver`) and `review_reminder_sent_at`; an hourly `reviews:remind` command sends the reminder through a new Notification Alert row. One Vue component, `RateProductComponent`, renders the star row everywhere.

**Tech Stack:** Laravel 12 (PHP via Herd `php.bat`), Vue 3 + Vuex + vue-i18n SPA, Tailwind, PHPUnit on in-memory sqlite, `node --test` for component logic.

**Spec:** `docs/superpowers/specs/2026-10-31-delivered-order-reviews-design.md`

## Global Constraints

- No new composer packages (the host lacks ext-sodium).
- PHP is `C:\Users\User\.config\herd\bin\php.bat`; run PHPUnit as `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\X.php"`. Never run it while `bootstrap/cache/config.php` exists, and never run `npm run build` while PHPUnit is running.
- Never run `php artisan migrate` or any artisan command that touches the database from the project directory: the local `.env` points at the production database. Tests (sqlite in memory) are the only database work done locally.
- Every numbered `throttle:` on an API route names a bucket as its third argument (`ThrottleBucketsTest`).
- Every path in `resources/js/router/modules/*.js` must classify as non-missing in `App\Support\StorefrontPaths` (`StorefrontNotFoundTest`).
- Reminder constants: delay **3 days**, stale after **14 days**, sending hours **10:00–21:00** site time, link valid **60 days** after delivery, token **32 hex chars**.
- Notification Alert row: name `Review Reminder Message`, language `review_reminder_message`, default text `Hi {name}, how are you liking your order #{order}? Rate your products in one tap: {link}`, SMS ON, mail ON, push OFF.
- Star 1–5 required; review text optional (stored as `''`); up to 5 photos jpg/jpeg/png/webp ≤ 2048 KB.
- Translations go into all three of `resources/js/languages/{en,bn,ar}.json`, in the existing `label`, `button`, `message` sections, keys appended at the end of their section (another session is editing these files; append only).
- **No commits in this plan.** The owner commits the whole tree themselves; another session's uncommitted edits (PosComponent.vue, language files, BranchStockTest.php, tests/js/*.test.js) must not be touched. Each task ends with its tests green instead.
- Temporary files go to `%TEMP%`, never the project folder.

## Review Focus

1. **Same product in two delivered orders** → the pending list shows it once; rating through either order's link updates one review rather than creating a second (Task 4 `test_rating_the_same_product_again_through_the_link_updates_the_review`, Task 3 `test_the_pending_list_names_a_product_once_and_only_until_it_is_reviewed`).
2. **Order leaves the Delivered state after the link was sent** (admin reverts to Confirmed, or cancels) → the link answers 404 (Task 4 `test_a_link_stops_working_once_the_order_is_no_longer_delivered`).
3. **SMS gateway throws mid-run** → the order is already stamped, the command continues with the next order and exits 0 (Task 5 `test_a_failing_gateway_does_not_stop_the_run_or_cause_a_retry`).
4. **Product deleted since the order** → products soft-delete and `Stock::product()` loads trashed ones, so the pending list and the link page must skip a line whose product is missing or `trashed()` instead of offering a review of a product the shop no longer sells (Task 3 `test_the_pending_list_skips_a_product_that_was_deleted`, Task 4 `test_the_link_page_skips_a_product_that_was_deleted`).
5. **Review photo that is really HTML through the link** → refused, nothing stored (Task 4 `test_a_photo_that_is_really_html_is_refused_through_the_link`).

---

### Task 1: Delivery stamp, reminder columns, Notification Alert row

**Files:**
- Create: `database/migrations/2026_10_31_000002_add_review_reminder_to_orders.php`
- Modify: `app/Models/Order.php:20-68` (fillable + casts)
- Modify: `app/Observers/OrderObserver.php` (add `saving`)
- Modify: `database/seeders/NotificationAlertTableSeeder.php:14-52`
- Test: `tests/Feature/OrderDeliveredStampTest.php`

**Interfaces:**
- Produces: `orders.delivered_at` (nullable timestamp, indexed), `orders.review_reminder_sent_at` (nullable timestamp), both `datetime` casts and fillable on `App\Models\Order`; a `notification_alerts` row with `language = 'review_reminder_message'`.

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\Source;
use App\Enums\Status;
use App\Enums\SwitchBox;
use App\Models\NotificationAlert;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** When an order was delivered is the clock every review reminder runs on. */
class OrderDeliveredStampTest extends TestCase
{
    use RefreshDatabase;

    private function order(int $status = OrderStatus::PENDING): Order
    {
        $user = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.com', 'password' => bcrypt('secret123'),
            'phone' => '1711111111', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);

        return Order::create([
            'user_id' => $user->id, 'order_type' => OrderType::DELIVERY, 'subtotal' => 500, 'total' => 595,
            'discount' => 0, 'tax' => 0, 'shipping_charge' => 95, 'status' => $status, 'payment_status' => 5,
            'source' => Source::WEB, 'payment_method' => 2, 'active' => Ask::YES, 'order_datetime' => now(),
        ]);
    }

    public function test_an_order_is_stamped_the_first_time_it_is_saved_as_delivered(): void
    {
        Carbon::setTestNow('2026-11-01 12:00:00');
        $order = $this->order();
        $this->assertNull($order->fresh()->delivered_at);

        $order->status = OrderStatus::DELIVERED;
        $order->save();

        $this->assertSame('2026-11-01 12:00:00', $order->fresh()->delivered_at->format('Y-m-d H:i:s'));
    }

    public function test_the_stamp_is_not_moved_by_later_saves(): void
    {
        Carbon::setTestNow('2026-11-01 12:00:00');
        $order = $this->order(OrderStatus::DELIVERED);

        Carbon::setTestNow('2026-11-03 12:00:00');
        $order->status = OrderStatus::CONFIRMED;
        $order->save();
        $order->status = OrderStatus::DELIVERED;
        $order->save();

        $this->assertSame('2026-11-01 12:00:00', $order->fresh()->delivered_at->format('Y-m-d H:i:s'));
    }

    public function test_an_order_created_delivered_is_stamped_at_creation(): void
    {
        Carbon::setTestNow('2026-11-01 12:00:00');

        $this->assertSame('2026-11-01 12:00:00', $this->order(OrderStatus::DELIVERED)->fresh()->delivered_at->format('Y-m-d H:i:s'));
    }

    public function test_the_reminder_row_ships_with_sms_and_mail_on(): void
    {
        $alert = NotificationAlert::where('language', 'review_reminder_message')->first();

        $this->assertNotNull($alert, 'the row Settings > Notification Alert lists');
        $this->assertSame('Review Reminder Message', $alert->name);
        $this->assertSame((int) SwitchBox::ON, (int) $alert->sms);
        $this->assertSame((int) SwitchBox::ON, (int) $alert->mail);
        $this->assertSame((int) SwitchBox::OFF, (int) $alert->push_notification);
        $this->assertSame('Hi {name}, how are you liking your order #{order}? Rate your products in one tap: {link}', $alert->sms_message);
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\OrderDeliveredStampTest.php"`
Expected: FAIL (no `delivered_at` column; no reminder row).

- [ ] **Step 3: Write the migration `2026_10_31_000002_add_review_reminder_to_orders.php`**

Pattern: `database/migrations/2026_09_11_000001_add_pos_order_message_notification_alert.php`. `up()`: when `orders` lacks `delivered_at`, add `timestamp('delivered_at')->nullable()->index()` and `timestamp('review_reminder_sent_at')->nullable()`; then insert the Notification Alert row if no row has `language = 'review_reminder_message'`, with the Global Constraints' name, text (same for mail, sms and push) and switches, `created_at`/`updated_at` now. `down()`: drop the two columns and delete the row. Add `public const LANGUAGE = 'review_reminder_message';` on the migration class.

- [ ] **Step 4: Make `Order` carry the columns**

Add `'delivered_at'` and `'review_reminder_sent_at'` to `$fillable`, and `'delivered_at' => 'datetime'`, `'review_reminder_sent_at' => 'datetime'` to `$casts` in `app/Models/Order.php`.

- [ ] **Step 5: Add `public function saving(Order $order): void` to `app/Observers/OrderObserver.php`**

When `(int) $order->status === OrderStatus::DELIVERED` and `$order->delivered_at === null`, set `$order->delivered_at = now()`. Nothing else. A doc comment: the stamp is the reminder clock and is set once, so a status bounce never moves it.

- [ ] **Step 6: Add the row to `NotificationAlertTableSeeder` for fresh installs**

Append `'Review Reminder Message'` to `'name'` and the default text to `'message'`. After the `foreach`, `NotificationAlert::where('language', 'review_reminder_message')->update(['sms' => SwitchBox::ON, 'mail' => SwitchBox::ON]);` so a fresh install matches the migration.

- [ ] **Step 7: Run the test to verify it passes**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\OrderDeliveredStampTest.php"`
Expected: PASS (4 tests). Also run `tests\Feature\PosOrderSmsTest.php` and `tests\Feature\CustomerDataTest.php` to check nothing around orders broke: PASS.

---

### Task 2: Signed link and message placeholders

**Files:**
- Create: `app/Support/ReviewLink.php`
- Create: `app/Support/OrderMessage.php`
- Modify: `app/Mail/OrderMail.php:22-32`
- Modify: `app/Services/OrderSmsNotificationBuilder.php:62-72`, `app/Services/OrderMailNotificationBuilder.php:58-64`, `app/Services/OrderPushNotificationBuilder.php:64-78`
- Test: `tests/Feature/ReviewLinkTest.php` (started here, extended in Task 4), `tests/Feature/OrderMessageTest.php`

**Interfaces:**
- Produces:
  - `App\Support\ReviewLink::VALID_DAYS = 60`
  - `ReviewLink::token(int $orderId): string` — first 32 hex chars of `hash_hmac('sha256', 'order-review|' . $orderId, (string) config('app.key'))`
  - `ReviewLink::url(Order $order): string` — `rtrim(config('app.url'), '/') . '/rate/' . $order->id . '/' . token`
  - `ReviewLink::open(int $orderId, string $token, ?Carbon $now = null): ?Order` — the order only when `hash_equals(token, $token)`, `active == Ask::YES`, `status == OrderStatus::DELIVERED`, `!isTillOrder()`, `delivered_at` not null and ≥ `$now - 60 days`; else `null`
  - `App\Support\OrderMessage::fill(string $template, Order $order, ?User $user): string` — `{name}` → first word of `$user->name` (`''` without a user), `{order}` → `order_serial_no`, `{link}` → `ReviewLink::url($order)`; uses `strtr`
  - `App\Mail\OrderMail::__construct($name, $orderId, $message, ?string $subject = null)` — assigns the inherited public `Mailable::$subject` property, so `Mail::fake()` assertions can read it without `build()`; `build()` calls `$this->subject($this->subject ?: 'Order Notification')`
- Consumes: Task 1 columns.

- [ ] **Step 1: Write the failing tests**

`tests/Feature/ReviewLinkTest.php` (fixtures: copy `customer()` and `deliveredOrder()` from `CustomerDataTest`, with `deliveredOrder()` also accepting `$status` and setting `delivered_at` via `Carbon::setTestNow` before creating):

```php
public function test_the_token_is_32_hex_characters_bound_to_the_order_id(): void
{
    $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', ReviewLink::token(5));
    $this->assertNotSame(ReviewLink::token(5), ReviewLink::token(6));
    $this->assertSame(ReviewLink::token(5), ReviewLink::token(5));
}

public function test_the_url_points_at_the_rate_page(): void
{
    config(['app.url' => 'https://suglow.com/']);
    $order = $this->deliveredOrder($this->customer('Rima'));

    $this->assertSame('https://suglow.com/rate/' . $order->id . '/' . ReviewLink::token($order->id), ReviewLink::url($order));
}

public function test_open_accepts_only_a_matching_token_on_a_recently_delivered_web_order(): void
{
    Carbon::setTestNow('2026-11-01 10:00:00');
    $owner = $this->customer('Rima');
    $order = $this->deliveredOrder($owner);

    $this->assertTrue(ReviewLink::open($order->id, ReviewLink::token($order->id))?->is($order));
    $this->assertNull(ReviewLink::open($order->id, 'not-the-token'));
    $this->assertNull(ReviewLink::open($order->id + 99, ReviewLink::token($order->id + 99)));

    $this->assertNull(ReviewLink::open($order->id, ReviewLink::token($order->id), Carbon::parse('2026-12-31 10:00:00')), 'expired after 60 days');
    $this->assertNotNull(ReviewLink::open($order->id, ReviewLink::token($order->id), Carbon::parse('2026-12-30 10:00:00')), 'still open on day 59');

    $pending = $this->deliveredOrder($owner, OrderStatus::CONFIRMED);
    $this->assertNull(ReviewLink::open($pending->id, ReviewLink::token($pending->id)));

    $till = $this->deliveredOrder($owner);
    $till->forceFill(['source' => Source::POS])->save();
    $this->assertNull(ReviewLink::open($till->id, ReviewLink::token($till->id)));

    $inactive = $this->deliveredOrder($owner);
    $inactive->forceFill(['active' => Ask::NO])->save();
    $this->assertNull(ReviewLink::open($inactive->id, ReviewLink::token($inactive->id)));
}
```

`tests/Feature/OrderMessageTest.php` (same `customer()` / `deliveredOrder()` fixtures as `ReviewLinkTest`):

```php
public function test_placeholders_are_filled_from_the_order_and_its_customer(): void
{
    config(['app.url' => 'https://suglow.com']);
    $owner = $this->customer('Rima Akter');
    $order = $this->deliveredOrder($owner);

    $this->assertSame(
        'Hi Rima, order #' . $order->order_serial_no . ' https://suglow.com/rate/' . $order->id . '/' . ReviewLink::token($order->id),
        OrderMessage::fill('Hi {name}, order #{order} {link}', $order, $owner)
    );
    $this->assertSame('Your order is on the way.', OrderMessage::fill('Your order is on the way.', $order, $owner));
    $this->assertSame('Hi , bye', OrderMessage::fill('Hi {name}, bye', $order, null));
}

public function test_the_order_mail_takes_an_optional_subject(): void
{
    $this->assertSame('Order Notification', (new OrderMail('Rima', 'SN1', 'Hello'))->build()->subject);
    $this->assertSame('How are you liking order #SN1?', (new OrderMail('Rima', 'SN1', 'Hello', 'How are you liking order #SN1?'))->build()->subject);
}
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\ReviewLinkTest.php tests\Feature\OrderMessageTest.php"`
Expected: FAIL with class not found.

- [ ] **Step 3: Implement `App\Support\ReviewLink` and `App\Support\OrderMessage`**

Final classes with the static methods and constant from the Interfaces block. Doc comment on `ReviewLink` in the style of `PaymentLink`: what the link may do (rate that order's products as that customer) and why it needs no login (guests cannot log in).

- [ ] **Step 4: Give `OrderMail` the optional subject**

Add the constructor parameter to `app/Mail/OrderMail.php`, assign it to the inherited `$this->subject` (do not redeclare the property), and make `build()` use `$this->subject ?: 'Order Notification'`.

- [ ] **Step 5: Route every status message through `OrderMessage::fill`**

In each of the three builders, the private send method (`sms()`, `mail()`, `notification()`) receives the template; wrap it as `OrderMessage::fill($message, $this->order, User::find($this->order->user_id))` before sending (load the user once in `send()` and keep it on the builder rather than querying again).

- [ ] **Step 6: Run the tests to verify they pass**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\ReviewLinkTest.php tests\Feature\OrderMessageTest.php tests\Feature\PosOrderSmsTest.php"`
Expected: PASS.

---

### Task 3: Review API shape: star 1–5, optional text, pending list, product-page flags

**Files:**
- Modify: `app/Http/Requests/ProductReviewRequest.php:33-39`
- Modify: `app/Services/ProductReviewService.php` (refactor `store`, `update`; add `storeFor`, `updateFor`, `pending`; make `hasReceived` public)
- Modify: `app/Http/Controllers/Frontend/ProductReviewController.php` (add `pending`)
- Create: `app/Http/Resources/PendingReviewResource.php`
- Modify: `app/Http/Resources/OrderProductResource.php:49-50` (add `my_review`)
- Modify: `app/Http/Resources/SimpleProductDetailsResource.php:39-42` (add `can_review`, `my_review`)
- Modify: `routes/api.php:1148-1154`
- Test: `tests/Feature/CustomerDataTest.php` (reviews section)

**Interfaces:**
- Produces:
  - `ProductReviewService::storeFor(int $userId, int $productId, int $star, ?string $review, array $images = []): ProductReview` — throws `Exception` (code 422, message `trans('all.message.review_requires_delivered_order')`) unless `hasReceived`, and (`review_already_exists`) when a review exists; stores `review` as `''` when null; attaches each `UploadedFile` in `$images` to the `product-review` media collection.
  - `ProductReviewService::updateFor(ProductReview $review, int $star, ?string $text): ProductReview`
  - `ProductReviewService::pending(int $userId): \Illuminate\Support\Collection` of objects `{product: Product, order: Order}` — products on the customer's delivered, active, non-till orders with no review by them, one per product (latest order), lines whose product is `null` or `trashed()` skipped, newest order first, max 20.
  - `ProductReviewService::hasReceived(int $userId, int $productId): bool` (now public).
  - `GET /api/frontend/product-review/pending` → `PendingReviewResource` collection: `product_id, product_name, product_slug, product_image (thumb), order_id, order_serial_no, delivered_date` (`AppLibrary::date($order->delivered_at ?? $order->order_datetime)`).
  - `OrderProductResource` gains `my_review` => `['id','star','review','images']` or `null` (the two old keys stay).
  - `SimpleProductDetailsResource` gains `can_review` (bool) and `my_review` => `['id','star','review']` or `null`.
  - `ProductReviewRequest` rules: `star` `['required','integer','between:1,5']`, `review` `['nullable','string','max:5000']`.

- [ ] **Step 1: Write the failing tests** (append to the reviews section of `CustomerDataTest`; `deliveredOrder()` already exists there)

```php
public function test_a_review_needs_at_least_one_star(): void
{
    $owner = $this->customer('Rima');
    $this->deliveredOrder($owner);
    Sanctum::actingAs($owner);

    $this->postJson('/api/frontend/product-review', ['product_id' => $this->product->id, 'star' => 0, 'review' => 'Hmm'])
        ->assertStatus(422)->assertJsonValidationErrors('star');
}

public function test_a_star_only_review_is_accepted(): void
{
    $owner = $this->customer('Rima');
    $this->deliveredOrder($owner);
    Sanctum::actingAs($owner);

    $this->postJson('/api/frontend/product-review', ['product_id' => $this->product->id, 'star' => 4])->assertCreated();

    $this->assertSame('', ProductReview::sole()->review);
    $this->assertSame(4, ProductReview::sole()->star);
}

public function test_the_pending_list_names_a_product_once_and_only_until_it_is_reviewed(): void
{
    $owner = $this->customer('Rima');
    $this->deliveredOrder($owner);
    $latest = $this->deliveredOrder($owner);
    $this->deliveredOrder($owner, OrderStatus::CONFIRMED);
    Sanctum::actingAs($owner);

    $this->getJson('/api/frontend/product-review/pending')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.product_id', $this->product->id)
        ->assertJsonPath('data.0.order_id', $latest->id)
        ->assertJsonPath('data.0.product_slug', 'serum');

    ProductReview::create(['user_id' => $owner->id, 'product_id' => $this->product->id, 'star' => 5, 'review' => '']);

    $this->getJson('/api/frontend/product-review/pending')->assertOk()->assertJsonCount(0, 'data');
}

public function test_the_pending_list_is_the_callers_own(): void
{
    $this->deliveredOrder($this->customer('Rima'));
    Sanctum::actingAs($this->customer('Mallory'));

    $this->getJson('/api/frontend/product-review/pending')->assertOk()->assertJsonCount(0, 'data');
}

public function test_the_pending_list_skips_a_product_that_was_deleted(): void
{
    $owner = $this->customer('Rima');
    $this->deliveredOrder($owner);
    $this->product->delete();
    Sanctum::actingAs($owner);

    $this->getJson('/api/frontend/product-review/pending')->assertOk()->assertJsonCount(0, 'data');
}

public function test_the_product_page_tells_a_buyer_they_can_rate_and_shows_their_rating_afterwards(): void
{
    $owner = $this->customer('Rima');
    $this->deliveredOrder($owner);

    $this->getJson('/api/frontend/product/show/serum')->assertOk()
        ->assertJsonPath('data.can_review', false)->assertJsonPath('data.my_review', null);

    Sanctum::actingAs($owner);
    $this->getJson('/api/frontend/product/show/serum')->assertOk()->assertJsonPath('data.can_review', true);

    $review = ProductReview::create(['user_id' => $owner->id, 'product_id' => $this->product->id, 'star' => 3, 'review' => 'Fine']);
    $this->getJson('/api/frontend/product/show/serum')->assertOk()
        ->assertJsonPath('data.can_review', false)
        ->assertJsonPath('data.my_review.id', $review->id)
        ->assertJsonPath('data.my_review.star', 3);
}

public function test_the_order_page_carries_the_customers_review_of_each_line(): void
{
    $owner = $this->customer('Rima');
    $order = $this->deliveredOrder($owner);
    Sanctum::actingAs($owner);

    $this->getJson("/api/frontend/order/show/{$order->id}")->assertOk()->assertJsonPath('data.order_products.0.my_review', null);

    $review = ProductReview::create(['user_id' => $owner->id, 'product_id' => $this->product->id, 'star' => 5, 'review' => 'Lovely']);
    $this->getJson("/api/frontend/order/show/{$order->id}")->assertOk()
        ->assertJsonPath('data.order_products.0.my_review.id', $review->id)
        ->assertJsonPath('data.order_products.0.my_review.review', 'Lovely');
}
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\CustomerDataTest.php"`
Expected: the seven new tests FAIL (star 0 accepted, star-only refused, 404 on pending, missing keys).

- [ ] **Step 3: Change the rules in `ProductReviewRequest`**

As in the Interfaces block. Update the comment above the rules (star was 0–5; text is optional now, stored empty).

- [ ] **Step 4: Refactor `ProductReviewService`**

Add `storeFor`, `updateFor`, `pending`, make `hasReceived` public; `store()` becomes `storeFor((int) Auth::id(), (int) $request->validated('product_id'), (int) $request->validated('star'), $request->validated('review'), $request->file('images') ?? [])` inside the existing try/catch; `update()` calls `updateFor`. `pending()`: load the customer's delivered, active orders with `source != Source::POS`, newest first, with `orderProducts.product`; one query for the product ids the customer has reviewed; walk the lines, skip products that are missing or `trashed()` and products already reviewed, keep the first sighting of each product id, stop at 20.

- [ ] **Step 5: Add the pending endpoint, resources and flags**

- `ProductReviewController::pending(): AnonymousResourceCollection` → `PendingReviewResource::collection($this->productReviewService->pending((int) auth()->id()))`.
- Route inside the `product-review` group: `Route::get('/pending', [ProductReviewController::class, 'pending']);` **above** `/show/{productReview}`.
- `PendingReviewResource::toArray` maps the `{product, order}` object to the fields in the Interfaces block.
- `OrderProductResource`: `'my_review' => $this->product?->userReview ? ['id' => ..., 'star' => ..., 'review' => ..., 'images' => $this->product->userReview->images] : null`.
- `SimpleProductDetailsResource`: `'can_review' => Auth::check() && !$this->userReview && app(ProductReviewService::class)->hasReceived((int) Auth::id(), (int) $this->id)`, `'my_review' => $this->userReview ? ['id','star','review'] : null`. Comment: per-user, so it rides on bearer requests bypassing `cache.public`.

- [ ] **Step 6: Run the tests to verify they pass**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\CustomerDataTest.php tests\Feature\PublicResponseCacheTest.php"`
Expected: PASS.

---

### Task 4: The `rate` link endpoints

**Files:**
- Create: `app/Http/Controllers/Frontend/RateLinkController.php`
- Create: `app/Http/Requests/RateLinkRequest.php`
- Create: `app/Http/Resources/RateLinkResource.php`
- Modify: `routes/api.php` (new `rate` group next to `product-review`)
- Modify: `app/Support/StorefrontPaths.php:35` (`PRIVATE_TREES` gains `'rate'`)
- Modify: `app/Services/GuestMergeService.php:23-36` (`product_reviews` moves with the guest)
- Modify: `lang/*/all.php` message array (the file that holds `review_requires_delivered_order`): add `review_product_not_on_order` => `This product was not part of this order.`
- Modify: `tests/Feature/ThrottleBucketsTest.php:97-106` (`$expected` gains `'POST api/frontend/rate/{order}/{token}'`)
- Test: `tests/Feature/ReviewLinkTest.php` (extend)

**Interfaces:**
- Consumes: `ReviewLink::open`, `ProductReviewService::storeFor/updateFor` (Tasks 2, 3).
- Produces:
  - `GET /api/frontend/rate/{order}/{token}` → `throttle:30,1,review-link` → 200 `{data: {order_serial_no, first_name, products: [{product_id, name, slug, image, my_review: {id, star, review, images}|null}]}}` (`image` is `$product->thumb`); 404 when `ReviewLink::open` returns null. One entry per distinct product; lines whose product is missing or `trashed()` skipped.
  - `POST /api/frontend/rate/{order}/{token}` → `throttle:10,1,review-link-store` → body `product_id` (required, integer), `star` (required, integer, between 1,5), `review` (nullable, string, max 5000), `images` (nullable, array, max 5), `images.*` (image, mimes jpg,jpeg,png,webp, max 2048). 404 for a bad link; 422 `{status: false, message}` when the product is not a line of that order; 201 with `ProductReviewResource` on create, 200 on update of the order's customer's existing review (star/text only).

- [ ] **Step 1: Write the failing tests** (append to `ReviewLinkTest`; `$this->product` and a second product `Toner` (slug `toner`, sku `TONER1`) created in `setUp`)

```php
private function link(Order $order): string
{
    return "/api/frontend/rate/{$order->id}/" . ReviewLink::token($order->id);
}

public function test_the_link_page_shows_the_orders_products_and_nothing_personal(): void
{
    $owner = $this->customer('Rima Akter');
    $order = $this->deliveredOrder($owner);

    $response = $this->getJson($this->link($order))->assertOk()
        ->assertJsonPath('data.order_serial_no', $order->order_serial_no)
        ->assertJsonPath('data.first_name', 'Rima')
        ->assertJsonCount(1, 'data.products')
        ->assertJsonPath('data.products.0.product_id', $this->product->id)
        ->assertJsonPath('data.products.0.my_review', null);

    $this->assertStringNotContainsString($owner->phone, $response->getContent());
    $this->assertStringNotContainsString($owner->email, $response->getContent());
}

public function test_a_wrong_token_is_a_404(): void
{
    $order = $this->deliveredOrder($this->customer('Rima'));

    $this->getJson("/api/frontend/rate/{$order->id}/" . str_repeat('0', 32))->assertNotFound();
    $this->postJson("/api/frontend/rate/{$order->id}/" . str_repeat('0', 32), ['product_id' => $this->product->id, 'star' => 5])->assertNotFound();
}

public function test_rating_through_the_link_stores_the_review_under_the_orders_customer(): void
{
    $owner = $this->customer('Rima');
    $order = $this->deliveredOrder($owner);

    $this->postJson($this->link($order), ['product_id' => $this->product->id, 'star' => 5, 'review' => 'Glowing'])->assertCreated();

    $review = ProductReview::sole();
    $this->assertSame($owner->id, $review->user_id);
    $this->assertSame(5, $review->star);
    $this->getJson($this->link($order))->assertJsonPath('data.products.0.my_review.id', $review->id);
}

public function test_rating_the_same_product_again_through_the_link_updates_the_review(): void
{
    $owner = $this->customer('Rima');
    $first  = $this->deliveredOrder($owner);
    $second = $this->deliveredOrder($owner);

    $this->postJson($this->link($first), ['product_id' => $this->product->id, 'star' => 2])->assertCreated();
    $this->postJson($this->link($second), ['product_id' => $this->product->id, 'star' => 4, 'review' => 'Better now'])->assertOk();

    $this->assertSame(1, ProductReview::count());
    $this->assertSame(4, ProductReview::sole()->star);
    $this->assertSame('Better now', ProductReview::sole()->review);
}

public function test_a_product_that_was_not_on_the_order_is_refused(): void
{
    $order = $this->deliveredOrder($this->customer('Rima'));

    $this->postJson($this->link($order), ['product_id' => $this->toner->id, 'star' => 5])->assertStatus(422);
    $this->assertSame(0, ProductReview::count());
}

public function test_a_link_stops_working_once_the_order_is_no_longer_delivered(): void
{
    $order = $this->deliveredOrder($this->customer('Rima'));
    $order->forceFill(['status' => OrderStatus::CONFIRMED])->save();

    $this->getJson($this->link($order))->assertNotFound();
}

public function test_the_link_page_skips_a_product_that_was_deleted(): void
{
    $order = $this->deliveredOrder($this->customer('Rima'));
    $this->product->delete();

    $this->getJson($this->link($order))->assertOk()->assertJsonCount(0, 'data.products');
}

public function test_a_photo_that_is_really_html_is_refused_through_the_link(): void
{
    $order = $this->deliveredOrder($this->customer('Rima'));

    $this->post($this->link($order), [
        'product_id' => $this->product->id, 'star' => 5,
        'images' => [UploadedFile::fake()->createWithContent('photo.html', '<script>alert(1)</script>')],
    ], ['Accept' => 'application/json'])->assertStatus(422);
    $this->assertSame(0, ProductReview::count());
}

public function test_a_photo_is_stored_with_a_review_made_through_the_link(): void
{
    Storage::fake('public');
    $order = $this->deliveredOrder($this->customer('Rima'));

    $this->post($this->link($order), [
        'product_id' => $this->product->id, 'star' => 5,
        'images' => [UploadedFile::fake()->image('photo.png', 20, 20)],
    ], ['Accept' => 'application/json'])->assertCreated();
    $this->assertSame(1, ProductReview::sole()->getMedia('product-review')->count());
}

public function test_a_guests_link_reviews_follow_the_account_they_claim(): void
{
    $guest = $this->customer('Guest');
    $guest->forceFill(['is_guest' => Ask::YES])->save();
    $order = $this->deliveredOrder($guest);
    $this->postJson($this->link($order), ['product_id' => $this->product->id, 'star' => 5])->assertCreated();

    $account = $this->customer('Rima');
    app(GuestMergeService::class)->merge($account, collect([$guest]));

    $this->assertSame($account->id, ProductReview::sole()->user_id);
}

public function test_the_rate_page_is_a_private_storefront_screen(): void
{
    $this->assertSame(StorefrontPaths::NOINDEX, StorefrontPaths::classify('rate/12/abcdef'));
}
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\ReviewLinkTest.php"`
Expected: the new tests FAIL with 404s (no route) and `MISSING` classification.

- [ ] **Step 3: Implement the request, resource and controller**

- `RateLinkRequest` (`authorize` true) with the rules from the Interfaces block.
- `RateLinkResource` wraps the `Order` (loaded with `orderProducts.product`): `first_name` = first word of `$this->user?->name ?? ''`; `products` = distinct product ids in line order, skipping lines whose product is null or `trashed()`, each with `my_review` from `ProductReview::where(['user_id' => $this->user_id, 'product_id' => ...])->first()` (one query for all of them, keyed by product id).
- `RateLinkController::show(int $order, string $token)`: `$found = ReviewLink::open($order, $token) ?? abort(404); return new RateLinkResource($found->load('orderProducts.product', 'user'));`
- `RateLinkController::store(RateLinkRequest $request, int $order, string $token)`: open or 404; refuse with `response(['status' => false, 'message' => trans('all.message.review_product_not_on_order')], 422)` unless `$found->orderProducts()->where('product_id', $productId)->exists()`; existing review by `$found->user_id` for the product → `updateFor` → 200; else `storeFor($found->user_id, ...)` → 201. Wrap the service calls in the controller's usual try/catch returning 422 with the message.

- [ ] **Step 4: Routes, StorefrontPaths, guest merge, translation, throttle list**

- `routes/api.php`, after the `product-review` group:
  ```php
  // Opened from the review reminder: no login, the token is the authority (App\Support\ReviewLink).
  Route::prefix('rate')->group(function () {
      Route::get('/{order}/{token}', [RateLinkController::class, 'show'])->middleware('throttle:30,1,review-link');
      Route::post('/{order}/{token}', [RateLinkController::class, 'store'])->middleware('throttle:10,1,review-link-store');
  });
  ```
  plus the `use` line.
- `StorefrontPaths::PRIVATE_TREES` → `['account', 'checkout', 'admin', 'rate']`.
- `GuestMergeService::USER_OWNED_TABLES` → add `'product_reviews'`; rewrite the comment line 23–25: reviews are reachable for a guest through the rate link, so they move.
- Add `review_product_not_on_order` to every `lang/*/all.php` that has `review_requires_delivered_order`.
- `ThrottleBucketsTest::$expected` gains `'POST api/frontend/rate/{order}/{token}'`.

- [ ] **Step 5: Run the tests to verify they pass**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\ReviewLinkTest.php tests\Feature\ThrottleBucketsTest.php tests\Feature\StorefrontNotFoundTest.php tests\Feature\OtpAbuseTest.php"`
Expected: PASS.

---

### Task 5: The reminder service, command and schedule

**Files:**
- Create: `app/Services/ReviewReminderService.php`
- Create: `app/Console/Commands/SendReviewReminders.php`
- Modify: `routes/console.php` (append)
- Modify: `app/Support/ScheduleFallback.php:63-72` (`tasks()` gains `'review-reminders' => [3600, fn () => Artisan::call('reviews:remind')]`)
- Test: `tests/Feature/ReviewReminderTest.php`

**Interfaces:**
- Consumes: Task 1 columns and alert row, `OrderMessage::fill`, `ReviewLink::url`, `OrderMail` subject.
- Produces:
  - `ReviewReminderService::ALERT = 'review_reminder_message'`, `DELAY_DAYS = 3`, `STALE_DAYS = 14`, `SEND_FROM_HOUR = 10`, `SEND_UNTIL_HOUR = 21`
  - `ReviewReminderService::withinSendingHours(Carbon $now): bool` — `10 <= hour < 21`
  - `ReviewReminderService::candidates(Carbon $now): Builder` — orders with `status = DELIVERED`, `active = YES`, `source != POS` and `order_type != OrderType::POS`, `review_reminder_sent_at IS NULL`, `delivered_at` between `$now - 14 days` and `$now - 3 days`, no `return_and_refunds` row (`whereDoesntHave('returnAndRefund')`), `whereHas('user', fn ($q) => $q->where('status', Status::ACTIVE)->whereNull('deleted_at'))` (the `user` relation is `withTrashed`, so the null check is what keeps a deleted customer out)
  - `ReviewReminderService::unratedProductIds(Order $order): array`
  - `ReviewReminderService::run(bool $dryRun = false, ?Carbon $now = null): array{sent: int, skipped: int, quiet: bool}` — outside sending hours returns `quiet: true` and does nothing; otherwise for each candidate: all products rated → stamp `review_reminder_sent_at`, `skipped++`; else stamp first, then send through each switched-on channel the customer has an address for, `sent++`. Dry run stamps and sends nothing but counts the same way. SMS: `app(SmsManagerService::class)->gateway(app(SmsService::class)->gateway())`, `status()` checked, `send($user->country_code, $user->phone, OrderMessage::fill($alert->sms_message, ...))`. Mail: `Mail::to($user->email)->send(new OrderMail($user->name, $order->order_serial_no, OrderMessage::fill($alert->mail_message, ...), 'How are you liking order #' . $order->order_serial_no . '?'))`. Push: `FirebaseService::sendNotification` as `OrderPushNotificationBuilder::notification` does, when `web_token`/`device_token` exist. Each channel in its own try/catch that logs and continues.
  - Command `reviews:remind {--dry-run : Count what would be sent without sending or stamping}` printing `Quiet hours (10:00-21:00); nothing sent.` or `Sent {sent} review reminder(s), skipped {skipped}.`, exit code 0.

- [ ] **Step 1: Write the failing tests** (fixtures as in `ReviewLinkTest`; `gateway()` mock copied from `PosOrderSmsTest::gateway`; every test calls `Carbon::setTestNow('2026-11-04 12:00:00')` first, and `deliveredOrder()` is created with `delivered_at` = `2026-11-01 12:00:00` unless a test says otherwise)

```php
public function test_only_orders_delivered_three_to_fourteen_days_ago_qualify(): void
{
    $owner = $this->customer('Rima');
    $two   = $this->deliveredOrderAt($owner, '2026-11-02 12:00:00');
    $three = $this->deliveredOrderAt($owner, '2026-11-01 11:59:00');
    $old   = $this->deliveredOrderAt($owner, '2026-10-20 12:00:00');
    $unstamped = $this->deliveredOrderAt($owner, null);

    $ids = app(ReviewReminderService::class)->candidates(now())->pluck('id')->all();

    $this->assertSame([$three->id], $ids);
}

public function test_a_reminder_goes_out_once_with_the_link_and_the_order_stamped(): void
{
    config(['app.url' => 'https://suglow.com']);
    $owner = $this->customer('Rima Akter');
    $order = $this->deliveredOrderAt($owner, '2026-11-01 12:00:00');
    Mail::fake();
    $this->gateway(function (MockInterface $mock) use ($order, $owner) {
        $mock->shouldReceive('send')->once()->with('+880', $owner->phone,
            'Hi Rima, how are you liking your order #' . $order->order_serial_no . '? Rate your products in one tap: https://suglow.com/rate/' . $order->id . '/' . ReviewLink::token($order->id));
    });

    $this->artisan('reviews:remind')->expectsOutput('Sent 1 review reminder(s), skipped 0.')->assertSuccessful();
    $this->artisan('reviews:remind')->expectsOutput('Sent 0 review reminder(s), skipped 0.')->assertSuccessful();

    $this->assertNotNull($order->fresh()->review_reminder_sent_at);
    Mail::assertSent(OrderMail::class, fn (OrderMail $mail) => $mail->hasTo($owner->email) && $mail->subject === 'How are you liking order #' . $order->order_serial_no . '?');
}

public function test_a_fully_rated_order_is_stamped_and_skipped_without_a_message(): void
{
    $owner = $this->customer('Rima');
    $order = $this->deliveredOrderAt($owner, '2026-11-01 12:00:00');
    ProductReview::create(['user_id' => $owner->id, 'product_id' => $this->product->id, 'star' => 5, 'review' => '']);
    Mail::fake();
    $this->gateway(fn (MockInterface $mock) => $mock->shouldNotReceive('send'));

    $this->artisan('reviews:remind')->expectsOutput('Sent 0 review reminder(s), skipped 1.')->assertSuccessful();

    $this->assertNotNull($order->fresh()->review_reminder_sent_at);
    Mail::assertNothingSent();
}

public function test_till_sales_returned_orders_and_inactive_customers_are_left_alone(): void
{
    $owner = $this->customer('Rima');
    $till = $this->deliveredOrderAt($owner, '2026-11-01 12:00:00');
    $till->forceFill(['source' => Source::POS])->save();
    $returned = $this->deliveredOrderAt($owner, '2026-11-01 12:00:00');
    $reason = ReturnReason::firstOrCreate(['title' => 'Damaged'], ['status' => Status::ACTIVE]);
    ReturnAndRefund::create([
        'user_id' => $owner->id, 'order_id' => $returned->id, 'order_serial_no' => $returned->order_serial_no,
        'return_reason_id' => $reason->id, 'note' => 'Damaged', 'status' => ReturnOrderStatus::PENDING,
    ]);
    $blocked = $this->customer('Blocked');
    $blocked->forceFill(['status' => Status::INACTIVE])->save();
    $this->deliveredOrderAt($blocked, '2026-11-01 12:00:00');

    $this->assertSame([], app(ReviewReminderService::class)->candidates(now())->pluck('id')->all());
}

public function test_nothing_is_sent_outside_ten_to_nine(): void
{
    Carbon::setTestNow('2026-11-04 03:00:00');
    $this->deliveredOrderAt($this->customer('Rima'), '2026-11-01 02:00:00');
    Mail::fake();
    $this->gateway(fn (MockInterface $mock) => $mock->shouldNotReceive('send'));

    $this->artisan('reviews:remind')->expectsOutput('Quiet hours (10:00-21:00); nothing sent.')->assertSuccessful();

    $this->assertNull(Order::sole()->review_reminder_sent_at);
}

public function test_switching_the_channels_off_sends_nothing_but_still_stamps(): void
{
    NotificationAlert::where('language', ReviewReminderService::ALERT)->update(['sms' => SwitchBox::OFF, 'mail' => SwitchBox::OFF]);
    $order = $this->deliveredOrderAt($this->customer('Rima'), '2026-11-01 12:00:00');
    Mail::fake();
    $this->gateway(fn (MockInterface $mock) => $mock->shouldNotReceive('send'));

    $this->artisan('reviews:remind')->assertSuccessful();

    $this->assertNotNull($order->fresh()->review_reminder_sent_at);
    Mail::assertNothingSent();
}

public function test_a_dry_run_counts_without_sending_or_stamping(): void
{
    $order = $this->deliveredOrderAt($this->customer('Rima'), '2026-11-01 12:00:00');
    Mail::fake();
    $this->gateway(fn (MockInterface $mock) => $mock->shouldNotReceive('send'));

    $this->artisan('reviews:remind --dry-run')->expectsOutput('Sent 1 review reminder(s), skipped 0.')->assertSuccessful();

    $this->assertNull($order->fresh()->review_reminder_sent_at);
    Mail::assertNothingSent();
}

public function test_a_failing_gateway_does_not_stop_the_run_or_cause_a_retry(): void
{
    $owner = $this->customer('Rima');
    $first  = $this->deliveredOrderAt($owner, '2026-11-01 12:00:00');
    $second = $this->deliveredOrderAt($owner, '2026-11-01 12:00:00');
    Mail::fake();
    $this->gateway(fn (MockInterface $mock) => $mock->shouldReceive('send')->twice()->andThrow(new \RuntimeException('gateway down')));

    $this->artisan('reviews:remind')->assertSuccessful();

    $this->assertNotNull($first->fresh()->review_reminder_sent_at);
    $this->assertNotNull($second->fresh()->review_reminder_sent_at);
    $this->assertSame(0, app(ReviewReminderService::class)->candidates(now())->count());
}

public function test_the_reminder_is_scheduled_hourly_and_in_the_fallback(): void
{
    // Same shape as SearchLogTest::test_the_prune_is_scheduled_and_in_the_fallback.
    $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'reviews:remind'));

    $this->assertCount(1, $events);
    $this->assertSame('0 * * * *', $events->first()->expression);
    $this->assertArrayHasKey('review-reminders', \App\Support\ScheduleFallback::tasks());
}
```

`deliveredOrderAt(User $owner, ?string $deliveredAt): Order` creates the delivered order (as `CustomerDataTest::deliveredOrder`) and then sets the stamp with `DB::table('orders')->where('id', $order->id)->update(['delivered_at' => $deliveredAt])` — a plain query, because the observer's `saving` would put the stamp back on a null — and returns `$order->fresh()`.

- [ ] **Step 2: Run the tests to verify they fail**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\ReviewReminderTest.php"`
Expected: FAIL with class not found / command not found.

- [ ] **Step 3: Implement `ReviewReminderService`**

Constants, `withinSendingHours`, `candidates`, `unratedProductIds` (line product ids minus `ProductReview::where('user_id', ...)->whereIn('product_id', ...)->pluck('product_id')`), and `run` exactly as the Interfaces block describes. Doc comment at the top in the style of `PosOrderSmsNotificationBuilder`: what must hold for a message to leave, why the stamp precedes the send, why quiet hours.

- [ ] **Step 4: Implement the command and schedule**

`SendReviewReminders` with the signature and the two output strings; `routes/console.php`: `Schedule::command('reviews:remind')->hourly()->withoutOverlapping();` with a two-line comment; `ScheduleFallback::tasks()` gains the entry.

- [ ] **Step 5: Run the tests to verify they pass**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\ReviewReminderTest.php tests\Feature\OrderDeliveredStampTest.php"`
Expected: PASS.

---

### Task 6: `RateProductComponent` and the store actions

**Files:**
- Create: `resources/js/components/frontend/components/RateProductComponent.vue`
- Modify: `resources/js/store/modules/frontend/frontendProductReview.js`
- Modify: `resources/js/languages/en.json`, `bn.json`, `ar.json` (append keys)
- Test: `tests/js/rateProduct.test.js`

**Interfaces:**
- Produces, component `RateProductComponent`:
  - props: `product` (Object: `{id, name, image, slug}`), `review` (Object|null: `{id, star, review, images}`), `save` (Function `(formData, review) => Promise<axiosResponse>`), `canManagePhotos` (Boolean, default `false`), `compact` (Boolean, default `false`)
  - data: `star: 0`, `text: ''`, `files: Array(5).fill(null)`, `previews: Array(5).fill(null)`, `open: false`, `saving: false`, `saved: false`, `errors: {}`
  - computed: `rated` (`!!this.review && !this.open`), `canSubmit` (`this.star >= 1 && !this.saving`)
  - methods: `pick(n)` (sets `star = n`, `open = true`, clears `errors.star`), `edit()` (prefills `star`/`text` from `review`, `open = true`), `cancel()`, `addFile(event, index)`, `removeFile(index)`, `formData()` (returns a `FormData` with `product_id`, `star`, `review`, and `images[]` only for `File` entries of `files`), `submit()` (refuses with `errors.star = [$t('message.choose_a_star')]` when `star < 1`; else `saving = true` and returns `this.save(this.formData(), this.review)` → on success emits `saved` with `res.data.data`, sets `saved = true`, `open = false`; on failure `errors = err.response?.data?.errors || {}` and shows `err.response?.data?.message` through `alertService.error` when present). `review.images` may be absent (the product page sends `{id, star, review}` only): read it as `(this.review && this.review.images) || []`.
  - emits: `saved(review)`
  - states rendered: unrated (thumbnail, name, five `lab-fill-star` buttons at `text-3xl`, caption `label.tap_a_star_to_rate`), open form (stars, textarea placeholder `label.anything_to_add`, five photo slots when `!review || canManagePhotos`, Submit `button.submit_review` disabled unless `canSubmit`, Cancel `button.cancel`), rated (filled stars, first line of text, `button.edit_review` link), saved tick `message.thanks_for_your_review` for 2 s then rated.
- Produces, store `frontendProductReview`:
  - state `pending: []`, getter `pending`
  - action `pending()` → `GET frontend/product-review/pending`, commits `pending`
  - action `saveFor({form, reviewId})` → `POST /frontend/product-review` or `POST /frontend/product-review/${reviewId}` when `reviewId`; resolves the response
  - action `rateLinkShow({order, token})` → `GET frontend/rate/${order}/${token}`
  - action `rateLinkSave({order, token, form})` → `POST frontend/rate/${order}/${token}`
- Language keys (en / bn / ar), appended to their sections:
  - `label.waiting_for_your_review`: `Waiting for your review` / `আপনার রিভিউর অপেক্ষায়` / `في انتظار تقييمك`
  - `label.tap_a_star_to_rate`: `Tap a star to rate` / `রেটিং দিতে একটি স্টারে ট্যাপ করুন` / `اضغط على نجمة للتقييم`
  - `label.anything_to_add`: `Anything you'd like to add? (optional)` / `আরও কিছু বলতে চান? (ঐচ্ছিক)` / `هل تريد إضافة شيء؟ (اختياري)`
  - `label.your_rating`: `Your rating` / `আপনার রেটিং` / `تقييمك`
  - `label.you_bought_this_rate_it`: `You bought this — rate it` / `আপনি এটি কিনেছেন — রেটিং দিন` / `لقد اشتريت هذا — قيّمه`
  - `label.rate_your_products`: `Rate your products` / `আপনার প্রোডাক্টগুলো রেট করুন` / `قيّم منتجاتك`
  - `label.you_can_use`: `You can use` / `আপনি ব্যবহার করতে পারেন` / `يمكنك استخدام`
  - `message.rate_order_greeting`: `Hi {name}, how are you liking order #{order}?` / `হাই {name}, অর্ডার #{order} কেমন লাগছে?` / `مرحباً {name}، كيف تجد طلبك #{order}؟`
  - `message.thanks_for_your_review`: `Thanks for your review!` / `আপনার রিভিউর জন্য ধন্যবাদ!` / `شكراً على تقييمك!`
  - `message.rate_link_expired`: `This link has expired. Sign in to rate your orders.` / `এই লিংকের মেয়াদ শেষ। অর্ডার রেট করতে সাইন ইন করুন।` / `انتهت صلاحية هذا الرابط. سجّل الدخول لتقييم طلباتك.`
  - `message.choose_a_star`: `Please choose a star rating.` / `অনুগ্রহ করে একটি স্টার রেটিং বেছে নিন।` / `يرجى اختيار تقييم بالنجوم.`
  - `button.done`: `Done` / `সম্পন্ন` / `تم` (`button.cancel` already exists in all three files; `button.done` does not).

- [ ] **Step 1: Write the failing tests** (`tests/js/rateProduct.test.js`, helpers as in `auditFixes.test.js`)

```js
test('a fresh rating starts with no star and cannot be submitted', async () => {
    const rate = await component('frontend/components/RateProductComponent.vue');
    const ctx = { ...data(rate), review: null, $t: (k) => k, $emit() {} };

    assert.equal(ctx.star, 0);
    assert.equal(rate.computed.canSubmit.call(ctx), false);
    assert.equal(rate.computed.rated.call(ctx), false);
});

test('tapping a star opens the form and allows submitting', async () => {
    const rate = await component('frontend/components/RateProductComponent.vue');
    const ctx = { ...data(rate), ...rate.methods, review: null, $t: (k) => k, $emit() {} };

    ctx.pick(4);

    assert.equal(ctx.star, 4);
    assert.equal(ctx.open, true);
    assert.equal(rate.computed.canSubmit.call(ctx), true);
});

test('submitting without a star is refused locally', async () => {
    const rate = await component('frontend/components/RateProductComponent.vue');
    let called = 0;
    const ctx = { ...data(rate), ...rate.methods, review: null, product: { id: 7 }, save: () => { called++; return Promise.resolve(); }, $t: (k) => k, $emit() {} };

    ctx.submit();

    assert.equal(called, 0);
    assert.deepEqual(plain(ctx.errors.star), ['message.choose_a_star']);
});

test('the form sends product, star, text and only newly chosen files', async () => {
    const rate = await component('frontend/components/RateProductComponent.vue');
    const ctx = { ...data(rate), ...rate.methods, review: null, product: { id: 7 }, $t: (k) => k, $emit() {} };
    ctx.pick(5);
    ctx.text = 'Glowing';
    ctx.files[0] = new File(['x'], 'a.png', { type: 'image/png' });
    ctx.files[1] = 'https://cdn/old.png';

    const fd = ctx.formData();

    assert.equal(fd.get('product_id'), '7');
    assert.equal(fd.get('star'), '5');
    assert.equal(fd.get('review'), 'Glowing');
    assert.equal(fd.getAll('images[]').length, 1);
});

test('a saved rating is announced and closes the form', async () => {
    const rate = await component('frontend/components/RateProductComponent.vue');
    const emitted = [];
    const ctx = {
        ...data(rate), ...rate.methods, review: null, product: { id: 7 }, $t: (k) => k,
        $emit: (name, payload) => emitted.push([name, payload]),
        save: () => Promise.resolve({ data: { data: { id: 3, star: 5 } } }),
    };
    ctx.pick(5);

    await ctx.submit();

    assert.deepEqual(plain(emitted), [['saved', { id: 3, star: 5 }]]);
    assert.equal(ctx.open, false);
    assert.equal(ctx.saved, true);
});

test('the write-review page no longer starts at one star', async () => {
    const review = await component('frontend/account/review/ProductReviewComponent.vue');
    assert.equal(data(review).activeRate, 0);
});
```

(The last test belongs to Task 7's change of `ProductReviewComponent`; it fails until then and is listed here so the file is complete.)

- [ ] **Step 2: Run the tests to verify they fail**

Run: `npm test -- tests/js/rateProduct.test.js` (or `node --test tests/js/rateProduct.test.js`)
Expected: FAIL (component file missing).

- [ ] **Step 3: Write `RateProductComponent.vue`**

The Interfaces block is the contract. Import `alertService` from `../../../services/alertService`. Styling follows `ProductReviewComponent.vue` (stars `lab-fill-star`, active colour `!text-[#F6A609]`, inactive `text-line`; photo slots copied from there). `compact` hides the thumbnail and name (used where the product is already shown, i.e. the order page lines). Keep the template free of `{{ }}` around literal braces.

- [ ] **Step 4: Extend the store module and add the language keys**

Add the state, getter, actions and mutation from the Interfaces block to `frontendProductReview.js`. Append the keys to the three language files (`label`, `message`, `button` sections), validating each file afterwards with `node -e "JSON.parse(require('fs').readFileSync('resources/js/languages/en.json','utf8'))"` and the same for `bn` and `ar`.

- [ ] **Step 5: Run the tests to verify they pass**

Run: `node --test tests/js/rateProduct.test.js`
Expected: the five component tests PASS; the write-review test still FAILS until Task 7.

---

### Task 7: Rate in place: order page, overview, product page, old review pages

**Files:**
- Modify: `resources/js/components/frontend/account/orderDetails/OrderDetailsComponent.vue` (lines 224–236 of the template, the two router-links; script: `components`, a `saveReview` method)
- Modify: `resources/js/components/frontend/account/overview/OverviewComponent.vue` (a card above the "order history" heading; `mounted`, `computed`, `methods`)
- Modify: `resources/js/components/frontend/product/ProductDetailsComponent.vue` (top of `#tab_reviews`, lines 303–306; `components`, `methods`)
- Modify: `resources/js/components/frontend/account/review/ProductReviewComponent.vue` (`activeRate: 0`, star check in `save()`, `router.back()` after saving)
- Test: `tests/js/rateProduct.test.js` (the last test), browser check in Task 10

**Interfaces:**
- Consumes: `RateProductComponent` props/emits and store actions `frontendProductReview/saveFor`, `frontendProductReview/pending` (Task 6); `my_review` on order lines and product details (Task 3).

- [ ] **Step 1: Order details**

Replace the two router-links with
```html
<RateProductComponent v-if="order.status === enums.orderStatusEnum.DELIVERED" class="w-full mt-3" compact
    :product="{ id: orderProduct.product_id, name: orderProduct.product_name, image: orderProduct.product_image, slug: orderProduct.product_slug }"
    :review="orderProduct.my_review" :save="saveReview" :can-manage-photos="true" @saved="reloadOrder" />
```
Register the component; `saveReview(form, review)` returns `this.$store.dispatch('frontendProductReview/saveFor', { form, reviewId: review ? review.id : null })`; `reloadOrder()` re-dispatches `frontendOrder/show` with `this.$route.params.id` (same as `onGuestClaimed`).

- [ ] **Step 2: Account overview**

Dispatch `frontendProductReview/pending` in `mounted`; computed `pendingReviews` from the getter. Above the `flex items-center justify-between mb-5` heading row, a card `v-if="pendingReviews.length"` (`rounded-2xl shadow-card bg-white p-4 sm:p-6 mb-8`) titled `label.waiting_for_your_review`, listing each item with `RateProductComponent` (`:product="{ id: item.product_id, name: item.product_name, image: item.product_image, slug: item.product_slug }"`, `:review="null"`, `:save="saveReview"`, `:can-manage-photos="true"`), and under the name a line `#{{ item.order_serial_no }} · {{ item.delivered_date }}`. `saveReview` as in Step 1. Rated items stay on the card in their rated state until the next visit (no refetch).

- [ ] **Step 3: Product page**

At the top of `#tab_reviews` (before the `h3`), `v-if="product.can_review || product.my_review"`: a card headed `label.you_bought_this_rate_it` (when `can_review`) or `label.your_rating` (when `my_review`) containing `RateProductComponent` with `:product="{ id: product.id, name: product.name, image: product.image, slug: product.slug }"`, `:review="product.my_review"`, `:save="saveReview"`, `:can-manage-photos="true"`, `@saved="reloadProduct"`; `reloadProduct()` re-dispatches `frontendProduct/show` with `this.props.search` so the reviews list and the flags refresh. Register the component.

- [ ] **Step 4: Old write/edit review pages**

In `ProductReviewComponent.vue`: `activeRate: 0`; in `save()`, when `this.activeRate < 1` set `this.errors = { star: [this.$t('message.choose_a_star')] }` and return before building the form; after a successful save replace `this.$router.push({ name: "frontend.account.orderHistory" })` with `window.history.length > 1 ? this.$router.back() : this.$router.push({ name: "frontend.account.orderHistory" })`. Update the `(activeRate)` caption to read `label.tap_a_star_to_rate` while `activeRate === 0`.

- [ ] **Step 5: Run the component tests and the existing audit tests**

Run: `npm test`
Expected: PASS, including `the write-review page no longer starts at one star` and every test in `auditFixes.test.js`.

---

### Task 8: The public rate page

**Files:**
- Create: `resources/js/components/frontend/rate/RateOrderComponent.vue`
- Modify: `resources/js/router/modules/frontendRoutes.js` (new top-level route before the `/account` entry; an import line at the top)
- Test: `tests/Feature/StorefrontNotFoundTest.php` (existing `test_every_spa_route_is_known_to_the_server` picks the route up), browser check in Task 10

**Interfaces:**
- Consumes: `frontendProductReview/rateLinkShow`, `frontendProductReview/rateLinkSave` (Task 6), `RateProductComponent`.
- Produces: route `{ path: "/rate/:order/:token", component: RateOrderComponent, name: "frontend.rate", meta: { isFrontend: true, auth: false } }`.

- [ ] **Step 1: Add the route**

As in the Interfaces block, with `const RateOrderComponent = () => import("../../components/frontend/rate/RateOrderComponent");`.

- [ ] **Step 2: Write `RateOrderComponent.vue`**

Structure after `WishlistComponent.vue` (`<section class="mb-10 sm:mb-20"><div class="container">`). data: `loading`, `state: 'loading' | 'ready' | 'expired'`, `order: { order_serial_no: '', first_name: '', products: [] }`. `mounted`: dispatch `rateLinkShow` with `this.$route.params`; on success `order = res.data.data`, `state = 'ready'`; on any error `state = 'expired'`. Ready: `h2` with `$t('message.rate_order_greeting', { name: order.first_name, order: order.order_serial_no })`, one `RateProductComponent` per product (`:product="{ id: p.product_id, name: p.name, image: p.image, slug: p.slug }"`, `:review="p.my_review"`, `:save="saveFor(p)"` where `saveFor(p)` returns `(form) => this.$store.dispatch('frontendProductReview/rateLinkSave', { ...this.$route.params, form })`, `@saved="(review) => p.my_review = review"`), then a `router-link` to `frontend.home` labelled `button.done`. Expired: `message.rate_link_expired` with a `router-link` to `auth.login`.

- [ ] **Step 3: Run the route test**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\StorefrontNotFoundTest.php"`
Expected: PASS (the new path classifies as a private screen via Task 4's `StorefrontPaths` change).

---

### Task 9: Admin placeholder hint

**Files:**
- Modify: `resources/js/components/admin/settings/NotificationAlert/NotificationAlertComponent.vue` (under each `<textarea>` in the mail, sms and push tabs)

**Interfaces:**
- Consumes: `label.you_can_use` (Task 6).

- [ ] **Step 1: Add the hint**

A method `placeholders(language)` returning `true` for `order_pending_message`, `order_confirmation_message`, `order_on_the_way_message`, `order_delivered_message`, `order_canceled_message`, `order_rejected_message`, `review_reminder_message`. Under each textarea: `<p v-if="placeholders(notification.language)" class="text-xs text-text mt-1">{{ $t('label.you_can_use') }} {name}, {order}, {link}</p>` (plain braces are literal text in a Vue template).

- [ ] **Step 2: Build once to prove the template compiles**

Run: `npm run build` (only when no PHPUnit run is in progress)
Expected: build completes with no template errors.

---

### Task 10: Verification, build, zip and deploy hand-off

**Files:**
- Create: `DEPLOY-REVIEWS-2026-10-31.md` (project root, per the hand-off rule)
- Create: `suglow-REVIEWS-2026-10-31.zip` via `make-zip.ps1`

- [ ] **Step 1: Full PHPUnit suite** (about 5 minutes; run in the background)

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit"`
Expected: `OK` with no failures. Fix anything red before going on.

- [ ] **Step 2: Node tests, then the production build**

Run: `npm test` then `npm run build`
Expected: both succeed; `public/build/manifest.json` regenerated.

- [ ] **Step 3: Browser check with the storefront harness**

Follow the memory note "Storefront browser harness" (real Chrome, mocked API). Check: a delivered order's lines show the star rows; tapping a star opens the form and Submit is disabled until a star is picked; the overview shows the "Waiting for your review" card; `/rate/1/<token>` renders the greeting and star rows against a mocked `GET /api/frontend/rate/...`, and an error response shows the expired message. Screenshot each.

- [ ] **Step 4: Check nothing else ships**

Run `git status` and `find . -newer <newest suglow-*.zip> -not -path './node_modules/*' -not -path './storage/*' -not -path './public/build/*'`. The tree also carries another session's uncommitted edits (PosComponent.vue, language files, BranchStockTest.php, tests/js). If that work is unfinished, build the zip from a clean copy as the hand-off memory describes; otherwise list what else ships in the hand-off.

- [ ] **Step 5: Zip and verify**

Run: `powershell -NoProfile -ExecutionPolicy Bypass -File make-zip.ps1 -Name REVIEWS-2026-10-31 -Extra @('DEPLOY-REVIEWS-2026-10-31.md')` then `powershell -File scripts/test-release.ps1 -Archive suglow-REVIEWS-2026-10-31.zip`.
Expected: verification passes (forward slashes, no `.env`/`storage/`, changed files byte-identical).

- [ ] **Step 6: Write the hand-off and paste it in the chat reply** (Bengali, old-style block, one command per line plus the one-click line; this release ships a migration, so `php artisan migrate --force` is in it after a phpMyAdmin export)

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-REVIEWS-2026-10-31.zip
rm suglow-REVIEWS-2026-10-31.zip
composer dump-autoload
php artisan optimize:clear
php artisan migrate --force
php artisan route:cache
php artisan view:cache
php artisan up
```

Post-deploy checks: Settings → Notification Alert lists "Review Reminder Message" with SMS and email on; `php artisan reviews:remind --dry-run` prints `Sent 0 review reminder(s), skipped 0.` (or the quiet-hours line); a signed-in customer's delivered order page shows the star rows; `curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1` names the new bundle; `curl -s -H "Accept: application/json" https://suglow.com/api/frontend/rate/1/x` answers 404 JSON.
