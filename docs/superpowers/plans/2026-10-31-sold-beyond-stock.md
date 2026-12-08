# Sold Beyond Stock Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every sale that takes stock below zero records how many units it sold beyond stock; orders and a report show it; the "Stock cannot be zero" switch blocks early at the POS when on and lets the website sell past stock when off.

**Architecture:** `StockGuard::settle()` already computes each item's balance after a sale; it now also writes the uncovered units onto the sale's own stock rows (`stocks.beyond_stock`). Admin resources sum those rows per order and per line; a report service groups them per item. Stock limits reach the POS as server-computed flags; the storefront's reported stock goes through one helper that knows the switch.

**Tech Stack:** Laravel 11 / PHP 8.3, Vue 3 + Vuex, PHPUnit (in-memory SQLite), node:test.

**Spec:** `docs/superpowers/specs/2026-10-31-sold-beyond-stock-design.md`

## Global Constraints

- PHPUnit only through Herd's `php.bat`, with `LARAVEL_STORAGE_PATH` pointing at a temp storage tree, and never while `bootstrap/cache/config.php` exists. Never run `artisan migrate` locally (the local `.env` is the production database).
- New admin endpoints: `HasMiddleware` with `permission:stock`; their lists go through `BranchAccess::current()->scopeOrNull(...)` (branch staff see their branches and branchless online orders).
- Admin date filters use the vuepic `Datepicker` with `utc="false"`; never a native date input. Admin report pages open on the current month.
- Every new label exists in `resources/js/languages/en.json`, `bn.json` and `ar.json`.
- Migrations: `2026_10_31_100001_add_beyond_stock_to_stocks_table.php`, `2026_10_31_100002_add_sold_beyond_stock_menu.php`.
- **Phase A** touches only files no other session is editing. **Phase B** touches files the customer-review session (REVIEWS release) is still editing: `app/Http/Resources/SimpleProductDetailsResource.php`, `app/Http/Resources/OrderProductResource.php`, `routes/api.php`, `resources/js/languages/*.json`, `lang/*/all.php`. Phase B starts only after REVIEWS ships, and the release is built on the REVIEWS zip.
- Admin-only fields are added with `$this->when($request->is('api/admin/*'), ...)` so customer-facing responses do not change.

## Review Focus

1. A sale of an item already below zero marks every unit it sold, not only the newest shortfall. Test in Task 1.
2. One item on two lines of the same sale: the mark is split across the lines and adds up to the shortfall. Test in Task 1.
3. An online delivery order (no branch) is judged against the shop-wide total, never one branch. Test in Task 1.
4. Switch on and an uncounted product: the sale goes through and is still marked. Test in Task 1.
5. Branch-limited staff open the report: no row from another branch. Test in Task 7.

---

## Phase A — now

### Task 1: Record beyond-stock units on sales

**Files:**
- Create: `database/migrations/2026_10_31_100001_add_beyond_stock_to_stocks_table.php`
- Modify: `app/Services/StockGuard.php` (`settle`, `changesOf`)
- Modify: `app/Services/OrderService.php` (POS sale `$changes`, around line 225-290)
- Test: `tests/Feature/SoldBeyondStockRecordTest.php`

**Interfaces:**
- Produces: column `stocks.beyond_stock` (unsigned integer, default 0). `StockGuard::changesOf()` entries gain `'stock_id' => int` and `'model_type' => string`. POS sale changes carry the same two keys. `settle()` marks rows whose `model_type` is `App\Models\Order` and whose quantity is negative; no new parameter.

- [ ] **Step 1: Write the failing tests** (fixtures as in `tests/Feature/BranchStockTest.php` and `Tests\Feature\Concerns\StocksShelves`; switch set through `Settings::group(StockPolicy::GROUP)->set(...)` then `app(StockPolicy::class)->forget()`):
  - `test_a_pos_sale_past_branch_stock_marks_the_uncovered_units`: switch off, branch holds 1, POS sale of 3 → the sale's stock row has `beyond_stock` 2.
  - `test_a_sale_covered_by_stock_is_not_marked`: holds 5, sells 3 → 0.
  - `test_an_item_already_below_zero_marks_every_unit`: holds -2, sells 3 → 3.
  - `test_two_lines_of_one_item_share_the_mark`: holds 1, one sale with lines of 2 and 2 → marks sum to 3, each line at most its own quantity.
  - `test_an_uncounted_product_is_marked_even_with_the_switch_on`: `can_purchasable` NO, switch on, holds 0, sells 2 → sale succeeds, 2.
  - `test_a_counted_product_is_still_refused_with_the_switch_on`: switch on, holds 0 → 422, no order written.
  - `test_a_paid_online_order_is_marked_against_the_shop_total`: two branches hold 1 each, online paid order of 3 (`PaymentService::payment`) → 1, not 2 or 3.
  - `test_a_cod_confirmation_marks_the_order`: switch off, shop holds 0, COD confirmation of 2 → 2.
  - `test_purchases_transfers_and_damage_are_never_marked`: a damage that takes stock below zero leaves `beyond_stock` 0 on its rows.
- [ ] **Step 2: Run** `... vendor\bin\phpunit tests\Feature\SoldBeyondStockRecordTest.php` → FAIL (no column).
- [ ] **Step 3: Implement.** Migration adds the column after `quantity`. In `settle()`, compute `$left` for every group (counted or not); keep the refusal and the low-stock alert for counted products only; then, when `$moved < 0 && $left < 0`, write `min(-$moved, -$left)` across the group's Order rows in `stock_id` order, each row taking at most its own units (`Stock::whereKey($id)->update(['beyond_stock' => $n])`). `changesOf()` adds `stock_id` and `model_type`; the POS sale adds them from the created row.
- [ ] **Step 4: Run** the new test file, `StockZeroSwitchTest`, `CodConfirmationStockTest`, `BranchStockTest`, `PosBranchAccessTest` → PASS.

### Task 2: The sign on order lists and order banners

**Files:**
- Modify: `app/Http/Resources/OrderResource.php`, `app/Http/Resources/OrderDetailsResource.php`
- Modify: `resources/js/components/admin/posOrders/PosOrderListComponent.vue`, `PosOrderShowComponent.vue`, `resources/js/components/admin/onlineOrders/OnlineOrderListComponent.vue`, `OnlineOrderShowComponent.vue`
- Test: `tests/Feature/SoldBeyondStockOrderTest.php`, `tests/js/soldBeyondStockBadges.test.js`

**Interfaces:**
- Consumes: `stocks.beyond_stock` (Task 1); `orderProducts` is already eager-loaded by `OrderService::list()`.
- Produces: admin-only `beyond_stock` (int, sum of the order's rows) on both resources. Vue: lists show a red badge (`label.beyond_stock`) when `beyond_stock > 0`; show pages a banner (`message.order_sold_beyond_stock`, `{n}`).

- [ ] **Step 1: Failing tests:** `test_admin_pos_list_reports_the_order_total`, `test_admin_online_list_reports_the_order_total` (3 marked units → `data.0.beyond_stock` 3); `test_customer_order_endpoints_do_not_show_it` (`/api/frontend/order` has no `beyond_stock` key). JS: each list template compiles and renders the badge only for `beyond_stock > 0` (SSR-compiled template, as `tests/js/posBranchAccess.test.js` compiles).
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement** the field with `$this->when($request->is('api/admin/*'), fn () => (int) $this->orderProducts->sum('beyond_stock'))` and the badge/banner markup.
- [ ] **Step 4: Run** → PASS.

### Task 3: POS blocks stock-out items while the switch is on (counted products)

**Files:**
- Modify: `app/Http/Resources/PosProductResource.php`, `app/Http/Resources/SimpleProductVariationResource.php`
- Create: `resources/js/components/admin/pos/posStockRule.js`
- Modify: `resources/js/store/modules/posCart.js`, `resources/js/components/admin/pos/ProductListComponent.vue`, `ProductDetailsComponent.vue`, `BarcodeProductComponent.vue`, `PosComponent.vue` (quantity buttons)
- Test: `tests/Feature/PosStockLimitTest.php`, `tests/js/posStockRule.test.js`

**Interfaces:**
- Produces (admin requests only): `stock_limited` (bool: switch on and product counted) and `stock_out` (bool: `stock_limited && stock <= 0`) on POS products and variations. JS: `exceedsStock(line, wanted): boolean` (true when `line.stock_limited` and `wanted > line.stock`). `posCart/lists` and `posCart/quantity` reject with `{ message: 'stockOut' }` when `exceedsStock`. Cart lines carry `stock` and `stock_limited`.

- [ ] **Step 1: Failing tests:** PHP `test_flags_follow_the_switch_and_the_counted_setting` (four cases: on+counted+0 → out; on+counted+5 → limited not out; off → neither; uncounted → neither). JS: `exceedsStock` table (limited 2 wanted 3 → true; unlimited → false); `posCart/lists` rejects the third unit of a limited line with stock 2 and leaves quantity 2; `quantity` action refuses the increment; the tile click on a `stock_out` product does not open the details and raises the "Stock Out" alert.
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement.** Resources read `app(StockPolicy::class)->cannotBeZero()` and `can_purchasable`. Tiles show `label.stock_out`; refusals alert `product name: label.stock_out` until Phase B adds a message key. The comment in `posCart.js` about "no stock ceiling" is replaced by the rule.
- [ ] **Step 4: Run** → PASS; `tests/js/posBranchAccess.test.js` still passes.

### Task 4: Website sells past stock while the switch is off (counted products)

**Files:**
- Create: `app/Support/StorefrontStock.php`
- Modify: `app/Http/Resources/SimpleProductResource.php` (`listingStock`), `SimpleProductVariationResource.php`, `ProductAllVariationResource.php`, `CampaignProductResource.php`
- Test: `tests/Feature/StorefrontStockReportTest.php`

**Interfaces:**
- Produces: `StorefrontStock::reported(int $real, int $canPurchasable, int $showStockOut, bool $forAdmin = false): int` — manual stock-out → 0; uncounted → `NON_PURCHASE_QUANTITY`; switch off and not admin → `max($real, NON_PURCHASE_QUANTITY)`; otherwise `$real`.

- [ ] **Step 1: Failing tests:** `test_switch_off_reports_a_counted_zero_like_an_uncounted_product`, `test_switch_off_keeps_a_higher_real_stock`, `test_switch_on_reports_the_real_stock`, `test_a_manual_stock_out_still_reads_zero`, `test_admin_requests_see_the_real_stock`, and one listing call: `GET /api/frontend/product/...` list with the switch off returns the non-purchase quantity for a 0-stock counted product.
- [ ] **Step 2: Run** → FAIL. **Step 3:** implement the helper and route the four resources through it. **Step 4:** run with `StockZeroSwitchTest`, `GuestCheckoutTest`, `OrderTotalsTest` → PASS.

### Task 5: Report service

**Files:**
- Create: `app/Services/SoldBeyondStockService.php`, `app/Http/Controllers/Admin/SoldBeyondStockController.php`
- Test: `tests/Feature/SoldBeyondStockServiceTest.php`

**Interfaces:**
- Produces: `items(array $filters): array` — rows `{product_id, item_type, item_id, product_name, variation_names, sku, units, orders}` sorted by units desc; `orders(array $filters): array` — rows `{order_id, order_serial_no, order_datetime, branch_name, source, units}` for one `item_type` + `item_id`. Filters: `from_date`, `to_date` (Y-m-d, inclusive, on `orders.order_datetime`), `outlet_id` (null all, 0 online, else branch). Excludes orders with status CANCELED or REJECTED. Scoped with `BranchAccess::current()->scopeOrNull` on the order. Controller: `index(Request)`, `orders(Request)`, middleware `permission:stock`.

- [ ] **Step 1: Failing tests** on the service: grouping and totals; date window; `outlet_id` 0 (online) and a branch; cancelled and reversed sales left out.
- [ ] **Step 2-4:** run → FAIL, implement, run → PASS.

## Phase B — after REVIEWS ships

### Task 6: Per-line count, POS flags on the details resource, storefront helper there

**Files:** `app/Http/Resources/OrderProductResource.php` (admin-only `beyond_stock` per line), `app/Http/Resources/SimpleProductDetailsResource.php` (`stock_limited`/`stock_out` for admin, `StorefrontStock::reported` for the stock), the two show components (per-line "N beyond stock").
- [ ] Tests first: `test_admin_order_lines_show_their_count`; the POS details flags; the product page stock with the switch off. Then implement, then run.

### Task 7: Report page wiring

**Files:** `routes/api.php` (`admin/sold-beyond-stock` `GET /` and `GET /orders`), `database/migrations/2026_10_31_100002_add_sold_beyond_stock_menu.php` and `database/seeders/MenuTableSeeder.php` (row next to Stock, url `sold-beyond-stock`, language `sold_beyond_stock`), `resources/js/router/modules/soldBeyondStockRoutes.js` (`admin.soldBeyondStock`, `permissionUrl: stock`), `resources/js/store/modules/soldBeyondStock.js`, `resources/js/components/admin/soldBeyondStock/SoldBeyondStockComponent.vue`, registrations in `resources/js/router/index.js` and `resources/js/store/adminModules.js`, labels in the three language files (menu, badge, banner, report columns, refusal message).
- [ ] Tests first: API 403 without the Stock permission; branch staff see only their branch; menu row visible to Stock staff; `tests/js/adminMenuRoutes.test.js` passes; the page sends `from_date`/`to_date` for the current month and `outlet_id`, and opens a row's orders.
- [ ] Implement, run the suites, check the page in the headless-Chrome harness.

### Task 8: Release

- [ ] Unzip the newest chain zip (REVIEWS) into a clean `%TEMP%` copy, copy in only this feature's files (re-applying label keys onto the zip's language files), robocopy `vendor`, link `node_modules`, build, run `npm test` and the full PHPUnit there, `make-zip.ps1 -Name SOLD-BEYOND-STOCK-2026-10-31`, `test-release.ps1`, compare against the base zip (only this feature's files and `public/build` differ), deploy note with `migrate --force`.
