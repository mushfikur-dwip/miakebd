# Manual Online Orders Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Staff can add an order taken on Facebook / Messenger / WhatsApp from the Online Orders page, and saving it takes the items off the packing branch's stock at once.

**Architecture:** One new service (`ManualOrderService`) behind four new `OnlineOrderController` actions (items search, customer lookup, quote, store). Prices, tax and the delivery-charge suggestion reuse the checkout's own rules (`OrderPriceGuard`, `OrderTotals`); stock goes through `StockGuard` like every other sale. The channel is stored in the existing `orders.source`. A new Vue page under Online Orders drives it.

**Tech Stack:** Laravel 11 (PHP 8.3), Spatie permissions, Vue 3 + Vuex admin SPA, PHPUnit on in-memory sqlite, `node --test` for JS.

**Spec:** `docs/superpowers/specs/2026-11-10-manual-online-orders-design.md`

## Global Constraints

- Channels and values: `FACEBOOK = 20`, `MESSENGER = 25`, `WHATSAPP = 30`, `INSTAGRAM = 35`, `PHONE = 40`, `OTHER = 45`; `Source::MANUAL` lists them.
- Every new admin action is behind `permission:online-orders` (AdminAccessTest enforces it).
- Saved order: `status = CONFIRMED`, `active = YES`, `outlet_id = packing branch`, `payment_method = cash-on-delivery gateway id`, `payment_status = PAID` or `UNPAID`, `created_by_id = staff`, `staff_note`.
- Line prices from the database only (`OrderPriceGuard::cataloguePrice`); staff adjust with an order discount (0..subtotal).
- Total = subtotal - discount + tax + delivery charge; refused if it differs from the total the form showed by more than 0.01.
- Phone normalised like guest checkout: Bengali digits → Latin, non-digits stripped, `880` prefix and leading zeros dropped, must match `^1[3-9][0-9]{8}$`, stored with `country_code = '+880'`; address `country = 'Bangladesh'`.
- Manual orders are never reported to Meta/TikTok.
- Run PHP as `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit <path>"`, only while `bootstrap/cache/config.php` is absent.
- Icons: check every `lab-*` class exists in `public/themes/default/fonts/iconly/iconly.css`; otherwise Font Awesome.

## Review Focus

1. The same item on two lines (or added twice) must be checked against the branch as one demand — `StockGuard` groups by item; pinned by `test_two_lines_of_the_same_item_count_as_one_demand` (Task 3).
2. A phone typed as `01712…`, `+880 1712…`, `8801712…` or in Bengali digits is one customer — pinned by `test_a_number_typed_any_way_finds_the_same_customer` (Task 4).
3. Discount above the subtotal, quantity 0 / negative / fractional, a variation of another product — refused with nothing written; pinned in Task 3 (`test_bad_lines_and_discounts_are_refused`).
4. Place order clicked twice / resent on a slow line must not book stock twice — the store route uses the `idempotent` middleware and the page sends one `X-Idempotency-Key` per payload; pinned by `test_a_resent_order_is_not_booked_twice` (Task 3).
5. A product deleted or switched off after it was added to the form is refused (`StorefrontOrderGuard::assertOnSale`) — pinned by `test_a_product_taken_off_sale_is_refused` (Task 3).

---

### Task 1: Channels, order columns, no ad-platform report

**Files:**
- Modify: `app/Enums/Source.php`, `lang/en/source.php`, `lang/bn/source.php`, `lang/ar/source.php`
- Create: `database/migrations/2026_11_10_000001_add_manual_order_fields_to_orders_table.php`
- Modify: `app/Models/Order.php`, `app/Observers/OrderObserver.php`, `app/Http/Resources/OrderDetailsResource.php`
- Test: `tests/Feature/ManualOrderChannelTest.php`

**Interfaces:**
- Produces: `Source::FACEBOOK..OTHER`, `Source::MANUAL`; columns `orders.staff_note` (text, nullable), `orders.created_by_id` (unsigned big int, nullable, indexed); `Order::isManual(): bool`; `Order::createdBy(): BelongsTo`; resource keys `is_manual`, `channel_name`, `staff_note`, `created_by_name`.

- [ ] **Step 1: Write the failing tests** — `test_a_manual_order_is_not_reported_to_meta_or_tiktok` (Meta + TikTok enabled as in `MetaConversionsTest`; `Order::create([... 'source' => Source::MESSENGER ...])`; assert no `meta_events` / `tiktok_events` rows) and `test_the_admin_order_names_its_channel_and_who_entered_it` (GET `/api/admin/online-order/show/{id}` as staff with `online-orders`; `data.channel_name === 'Messenger'`, `data.created_by_name === 'Staff'`, `data.staff_note === 'Deliver after 5pm'`, `data.is_manual === true`).
- [ ] **Step 2: Run** `... vendor\bin\phpunit tests\Feature\ManualOrderChannelTest.php` — expected FAIL (no constant / columns).
- [ ] **Step 3: Implement** enum values, labels (en: Facebook, Messenger, WhatsApp, Instagram, Phone call, Other; bn: ফেসবুক, মেসেঞ্জার, হোয়াটসঅ্যাপ, ইনস্টাগ্রাম, ফোন কল, অন্যান্য), migration (down drops both), fillable/casts, `isManual()`, `createdBy()`, early return in `OrderObserver::reportPurchase` when `$order->isManual()`, resource keys (`channel_name` = `trans('source.' . $this->source)` only when manual, else `''`).
- [ ] **Step 4: Run the test** — PASS; also `MetaConversionsTest`, `TikTokEventsTest`.
- [ ] **Step 5: Commit** `feat(orders): manual order channels and staff note columns`.

### Task 2: Reusable price, tax and delivery-charge rules

**Files:**
- Modify: `app/Support/OrderPriceGuard.php` (`cataloguePrice` becomes public), `app/Support/OrderTotals.php`
- Test: `tests/Feature/OrderTotalsTest.php` (add)

**Interfaces:**
- Produces: `OrderPriceGuard::cataloguePrice(Product $product, int $variationId): float` (throws 422 for a foreign variation); `OrderTotals::lineTax(?Product $product, float $price, int $quantity): array` → `[float $tax, array $taxes]`; `OrderTotals::deliveryCharge(int $orderType, ?string $country, ?string $state, array $lines): float` where each line is `['product' => ?Product, 'quantity' => int]`. Private `shipping()` delegates to it with the shipping `Address`'s country/state.

- [ ] **Step 1: Write the failing test** `test_delivery_charge_follows_the_district_without_a_saved_address` — area-wise setup, an `OrderArea` for (`Bangladesh`, `Rangpur`) at 60 and default 120: `deliveryCharge(DELIVERY, 'Bangladesh', 'Rangpur', [])` is `60.0`, `'Dhaka'` is `120.0`, `PICK_UP` is `0.0`.
- [ ] **Step 2: Run** — FAIL (undefined method).
- [ ] **Step 3: Implement** the three signatures above; checkout behaviour unchanged.
- [ ] **Step 4: Run** `OrderTotalsTest`, `PaymentSecurityTest`, `GuestCheckoutTest` — PASS.
- [ ] **Step 5: Commit** `refactor(orders): share catalogue price, line tax and delivery charge rules`.

### Task 3: Place a manual order (store)

**Files:**
- Create: `app/Http/Requests/ManualOrderRequest.php`, `app/Services/ManualOrderService.php`
- Modify: `app/Http/Controllers/Admin/OnlineOrderController.php` (add `store`; permission `only` list), `routes/api.php` (online-order group: `Route::post('/', ...)->middleware('idempotent')`), `lang/en/all.php` (+ bn, ar) message `manual_order_total_changed`
- Test: `tests/Feature/ManualOrderTest.php`

**Interfaces:**
- Consumes: Task 1 constants/columns; Task 2 `cataloguePrice`, `lineTax`.
- Produces: `POST /api/admin/online-order` with body `{ source, outlet_id, order_type, phone, full_name, state, address, lines: [{product_id, variation_id, quantity}], discount, shipping_charge, paid (bool), note, total }` → `OrderDetailsResource` (201/200). `ManualOrderService::store(array $validated, User $staff): Order`; `ManualOrderService::normalisePhone(?string $raw): string`; `ManualOrderService::findCustomer(string $phone): ?User` (non-guest first, else newest guest).

- [ ] **Step 1: Write the failing tests** (setup like `PosStockLimitTest`: roles, `online-orders` permission, staff via `Sanctum::actingAs`, branches Main + Second, Cash On Delivery gateway, `Event::fake([SendOrderSms::class, SendOrderMail::class, SendOrderPush::class, SendOnlineOrderTelegram::class])`):
  - `test_an_order_from_messenger_takes_the_stock_off_the_packing_branch` — Main holds 5 Toner; order 2 → 201; order row `source 25, status 5, active 5, outlet Main, created_by staff, payment_status 10`; `StockGuard::held(Product, toner, Main) === 3`; Second unchanged.
  - `test_a_branch_short_of_stock_refuses_the_order_and_writes_nothing` — switch on, Main holds 1, order 2 → 422 with `stock_not_enough` text; `orders` and `users` counts unchanged.
  - `test_with_the_switch_off_the_order_goes_through_marked_beyond_stock` — Main holds 1, order 3 → 201; the line's `beyond_stock === 2`.
  - `test_two_lines_of_the_same_item_count_as_one_demand` — Main holds 1, two lines of 1 → 422.
  - `test_cancelling_it_puts_the_stock_back` — place, then `POST /change-status/{id}` CANCELED with reason → held back to 5.
  - `test_prices_come_from_the_catalogue_and_a_stale_total_is_refused` — offer 10 % live on a 150 product: saved line price 135; total sent 999 → 422 `manual_order_total_changed`.
  - `test_bad_lines_and_discounts_are_refused` — quantity 0, 1.5, -1; variation of another product; discount > subtotal: each 422, nothing written (one failing request per test method or fresh asserts per request — see memory: a failed request may roll back fixtures, so put each case in its own test or data provider).
  - `test_a_product_taken_off_sale_is_refused` — product status INACTIVE → 422.
  - `test_a_new_number_becomes_a_guest_customer_and_a_known_one_is_reused`.
  - `test_pick_up_orders_carry_no_delivery_charge_and_the_branch_address` — `shipping_charge` 0 saved, `order_outlet_addresses` row from Main.
  - `test_delivery_orders_keep_the_typed_address` — shipping + billing `order_addresses` rows, phone `1712345678`, `+880`, country `Bangladesh`.
  - `test_customer_messages_and_the_shop_chat_follow_the_order` — `SendOrderSms` dispatched with status CONFIRMED; `SendOnlineOrderTelegram` dispatched.
  - `test_staff_without_the_permission_get_403` and `test_branch_limited_staff_cannot_pack_from_another_branch` (outlet_user to Second, order from Main → 403).
  - `test_a_resent_order_is_not_booked_twice` — same `X-Idempotency-Key` twice → one order, stock down once.
- [ ] **Step 2: Run** — FAIL (route missing).
- [ ] **Step 3: Implement** `ManualOrderRequest` (rules per Global Constraints; `prepareForValidation` normalises phone; `lines` 1..100; `quantity` integer 1..10000; `discount` numeric ≥ 0; `shipping_charge` numeric ≥ 0; `note` ≤ 1000; `outlet_id` exists in active outlets; `source` in `Source::MANUAL`; `order_type` in DELIVERY, PICK_UP; `state`/`address` required for delivery) and `ManualOrderService::store` (one `DB::transaction`: assertOnSale → prices/tax → discount ≤ subtotal → total check → customer → order → stock rows ACTIVE + tax rows → `StockGuard::settle($changes)` → serial no → addresses). Notifications after the response with `app()->terminating(...)`.
- [ ] **Step 4: Run** `ManualOrderTest`, `AdminAccessTest`, `ReleaseCancelledOrderStockTest` — PASS.
- [ ] **Step 5: Commit** `feat(orders): staff can place Facebook/Messenger/WhatsApp orders that take branch stock`.

### Task 4: Lookups for the form (items, customer, quote)

**Files:**
- Modify: `app/Services/ManualOrderService.php`, `app/Http/Controllers/Admin/OnlineOrderController.php`, `routes/api.php`
- Test: `tests/Feature/ManualOrderLookupTest.php`

**Interfaces:**
- Produces:
  - `GET /api/admin/online-order/items?q=&outlet_id=` → `{ data: [{ product_id, variation_id|null, name, variation_names, sku, image, price, old_price, stock, counted, stock_limited }] }`, at most 20, active non-deleted products; name LIKE or SKU (product or variation) LIKE.
  - `GET /api/admin/online-order/customer?phone=` → `{ data: { customer: {id, name, phone, country_code, orders} | null, addresses: [{full_name, phone, state, address}] } }` (≤ 5 distinct recent shipping addresses).
  - `POST /api/admin/online-order/quote` with `{ order_type, state, lines }` → `{ data: { lines: [{product_id, variation_id, price, tax}], subtotal, tax, shipping_charge } }`.
- [ ] **Step 1: Write the failing tests** — `test_items_list_products_and_each_sellable_variation_with_branch_stock` (variation item name `Body Wash`, `variation_names` like `Size: 250ml`, `stock` = Main's count, offer price), `test_a_sku_finds_its_variation`, `test_a_number_typed_any_way_finds_the_same_customer` (`01712345678`, `+880 1712-345678`, `8801712345678`, `০১৭১২৩৪৫৬৭৮`), `test_an_unknown_number_has_no_customer`, `test_quote_prices_lines_and_suggests_the_district_charge`.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement** `items(string $q, ?int $outletId): array`, `customer(string $phone): array`, `quote(array $input): array` (shares the price/tax code with `store`).
- [ ] **Step 4: Run** `ManualOrderLookupTest`, `AdminAccessTest` — PASS.
- [ ] **Step 5: Commit** `feat(orders): item search, customer lookup and quote for manual orders`.

### Task 5: Shop Telegram names the channel

**Files:**
- Modify: `app/Services/OnlineOrderTelegramNotificationService.php`
- Test: `tests/Feature/OnlineOrderTelegramTest.php` (add)

- [ ] **Step 1: Write the failing test** `test_a_manual_order_names_its_channel_branch_and_staff` — manual order (source MESSENGER, outlet `RAMC Outlet`, created_by `Staff`, note `Gift wrap`): text contains `Channel: Messenger`, `Packed at: RAMC Outlet`, `Entered by: Staff`, `Note: Gift wrap`; website orders unchanged (existing tests).
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement** the four lines (escaped) for `isManual()` orders, after `Order No`.
- [ ] **Step 4: Run** `OnlineOrderTelegramTest` — PASS.
- [ ] **Step 5: Commit** `feat(telegram): manual orders name their channel`.

### Task 6: Admin screens

**Files:**
- Create: `resources/js/services/manualOrderRules.js`, `resources/js/components/admin/onlineOrders/OnlineOrderCreateComponent.vue`, `tests/js/manualOrder.test.js`
- Modify: `resources/js/enums/modules/sourceEnum.js`, `resources/js/router/modules/onlineOrderRoutes.js` (child `create` → `admin.order.create`, breadcrumb `add`), `OnlineOrderListComponent.vue` (Add Order router-link, channel badge, Channel filter on `source`), `OnlineOrderShowComponent.vue` (channel, branch, entered by, note), `resources/js/languages/{en,bn,ar}.json`

**Interfaces:**
- Consumes: Task 3/4 endpoints; `save()` from `components/admin/cashCalculation/cashHttp.js` for the idempotent POST.
- Produces (`manualOrderRules.js`): `addItem(lines, item) → lines` (same product+variation raises quantity), `setQuantity(lines, index, qty) → lines` (integer ≥ 1), `shortfall(line) → number` (units beyond `stock` when `counted`), `orderTotal({subtotal, tax, discount, shipping}) → number` (rounded to 2), `payload(form, lines) → object` (Task 3 body).

- [ ] **Step 1: Write the failing JS tests** — rules: adding the same variation twice gives one line of 2; quantity `0`/`'abc'` becomes 1; shortfall 2 for qty 5 / stock 3, 0 when not counted; `orderTotal({subtotal:300, tax:0, discount:50, shipping:60}) === 310`; `payload` carries `lines` without names/prices. Compile test for the five touched `.vue` files (as `soldBeyondStockBadges.test.js`). Icon test: every `lab-*`/`fa-*` class in the new/changed online-order components exists in iconly.css / Font Awesome (as `adminSectionsAudit.test.js`).
- [ ] **Step 2: Run** `npm test` — FAIL.
- [ ] **Step 3: Implement** the rules module, the page (layout per spec: channel pills, branch + order type, customer, products search with results dropdown and lines, summary card with payment, note, Place order; branch remembered in localStorage `manual_order_branch`; quote debounced 300 ms; delivery charge follows the quote until edited), the route, list and show changes and the language keys.
- [ ] **Step 4: Run** `npm test` — PASS; `npm run build` — OK.
- [ ] **Step 5: Commit** `feat(admin): Add Order page for Facebook, Messenger and WhatsApp orders`.

### Task 7: Verify and release

- [ ] **Step 1:** Full PHPUnit suite (config uncached; LARAVEL_STORAGE_PATH temp dir if a Vite dev server is running) and `npm test` — all pass.
- [ ] **Step 2:** Browser check of the new page with a mocked API (admin harness in `%TEMP%`, fixtures from a PHPUnit probe): place an order, see the refusal message, see the list badge and the order page fields.
- [ ] **Step 3:** `npm run build`; `make-zip.ps1 -Name MANUAL-ORDERS-2026-11-10 -Extra @('DEPLOY-MANUAL-ORDERS-2026-11-10.md')`; verify with `scripts/test-release.ps1`; Bengali hand-off with migrate.
