# Add Order offers Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Online Orders -> Add Order gets a % / ৳ discount switch, campaign prices, an automatically chosen coupon, and a delivery charge that names its rule and follows the address again.

**Architecture:** The server keeps deciding every figure: `ManualOrderService::quote()` adds campaign prices, the best coupon and the delivery rule; `store()` re-checks the coupon under a row lock and writes `order_coupons`. The page only shows the quote and sends the staff's choices plus the total it showed.

**Tech Stack:** Laravel 11 / PHPUnit (sqlite in memory), Vue 3 options API, node:test.

**Spec:** `docs/superpowers/specs/2026-12-11-add-order-offers-design.md`

## Global Constraints

- Website checkout, POS till, Coupons / Campaigns admin: unchanged. `OrderTotals::deliveryCharge()` keeps its signature and results.
- No migration, no new package.
- `coupon_id` absent from a Place Order body = no coupon (pages open from before the deploy keep working).
- Language JSON: insert keys as text, never JSON round-trip (duplicate keys exist).
- PHPUnit only while `bootstrap/cache/config.php` is absent; PHP is `C:\Users\User\.config\herd\bin\php.bat`.

## Review Focus

- A coupon chosen by staff that stops qualifying (lines removed below its minimum) - quote returns no coupon, page shows "No coupon", Place Order sends 0. Test in Task 3.
- A coupon that expires between quote and Place Order - 422 with the website's expired message, nothing written. Task 3.
- Coupon limit counted over every customer row on the phone (guest + real account). Task 3.
- % above 100, and coupon + staff discount above the subtotal - Place Order disabled with a reason. Task 5 (page) and Task 3 (server refuses the sum).
- Campaign special price higher than the offer price, or 0 - catalogue price kept. Task 2.

---

### Task 1: Delivery rule

**Files:**
- Modify: `app/Support/OrderTotals.php` (deliveryCharge -> wrapper of new deliveryRule)
- Modify: `app/Services/ManualOrderService.php` (`quote()` answers `shipping_rule`)
- Test: `tests/Feature/ManualOrderOffersTest.php` (new; setUp copied from ManualOrderTest: roles, permission, staff, branch Main, COD gateway, Toner 150 with 5 in stock, events faked)

**Interfaces:**
- Produces: `OrderTotals::deliveryRule(int $orderType, ?string $country, ?string $state, array $lines, ?string $thana = null): array` -> `['cost' => float, 'kind' => 'none'|'flat'|'product'|'thana'|'district'|'default', 'area' => ?string]` (`area` = the thana for `thana`, the district for `district`, null otherwise). Quote key `shipping_rule => ['kind' => ..., 'area' => ...]`.

- [ ] Step 1: tests `test_the_quote_names_the_delivery_rule` (area-wise method; areas Rangpur+"Rangpur Sadar" 50, Rangpur whole 70, Dhaka 95, default 130: Rangpur Sadar -> thana/Rangpur Sadar/50, Rangpur Kotwali -> district/Rangpur/70, Dhaka Mirpur -> district/Dhaka/95, Sylhet -> default/null/130, no district -> default/null/130, pick-up -> none/null/0).
- [ ] Step 2: run, expect FAIL (no `shipping_rule`).
- [ ] Step 3: implement; `deliveryCharge()` returns `deliveryRule(...)['cost']`.
- [ ] Step 4: run new test + `tests/Feature/ManualOrderTest.php` + `tests/Feature/ThanaDeliveryChargeTest.php`-style existing delivery tests (grep `deliveryCharge` in tests) - PASS.

### Task 2: Campaign prices

**Files:**
- Modify: `app/Services/ManualOrderService.php` (`items()`, `item()`, `priceLines()`, `quote()` lines)
- Test: `tests/Feature/ManualOrderOffersTest.php`

**Interfaces:**
- Produces: private `campaignOffers(array $productIds): array` keyed by product id -> `['price' => float, 'id' => int, 'name' => string]` (lowest special_price over `Campaign::running()`); private `listPrice(Product, ?ProductVariation): float` (price before any offer). Priced line gains `old_price` (list price) and `campaign` (?string name). Quote lines and search items carry `old_price` and `campaign`.

- [ ] Step 1: tests
  - `test_a_running_campaign_price_is_used_when_it_is_lower` (campaign running, special 120: quote line price 120, campaign = name, old_price 150; Place Order 2 x 120 + 60 -> subtotal 240, stock row price 120).
  - `test_a_campaign_is_ignored_when_it_is_higher_zero_or_not_running` (special 140 with a 10% offer (135) -> 135; special 0 -> 150; ended campaign / status off -> 150).
  - `test_two_running_campaigns_give_the_lowest_price`.
  - `test_the_search_shows_the_campaign_price` (GET items -> price 120, campaign name).
- [ ] Step 2: FAIL. Step 3: implement (variation lines and products with sellable variations never take a campaign price). Step 4: PASS + ManualOrderTest.

### Task 3: Coupons in quote and store

**Files:**
- Modify: `app/Services/ManualOrderService.php`, `app/Http/Controllers/Admin/OnlineOrderController.php` (quote rules: `phone` nullable string max 30, `coupon_id` nullable integer min 0), `app/Http/Requests/ManualOrderRequest.php` (`coupon_id` nullable integer min 0)
- Test: `tests/Feature/ManualOrderOffersTest.php`

**Interfaces:**
- Quote input `coupon_id`: missing/null = best, 0 = none, N = that one. Quote output:
  `coupon => null | ['id','code','name','amount']`, `coupons => [['id','code','name','amount','usable' => bool,'reason' => null|'minimum_order'|'limit','minimum_order' => float]]` (inside dates only, ordered by amount desc).
- Store: `orders.discount = coupon amount + staff discount`; `order_coupons` row (order_id, coupon_id, user_id = customer, discount = coupon amount).

- [ ] Step 1: tests (coupons via `Coupon::create`, DiscountType PERCENTAGE/FIXED)
  - `test_the_quote_picks_the_coupon_that_saves_most` (10% max 100 and fixed 50 on subtotal 300 -> 10% = 30? no: pick fixed 50; with subtotal 1500 -> 10% capped 100).
  - `test_a_coupon_below_its_minimum_or_outside_its_dates_is_not_picked` (minimum 500 -> usable false reason minimum_order; future start / past end -> not listed).
  - `test_the_limit_counts_every_account_on_the_phone` (guest row + real row on 1712345678, one order_coupons row on the guest, limit 1 -> reason limit, coupon null).
  - `test_staff_can_choose_another_coupon_or_none` (coupon_id = other id -> that one; 0 -> null).
  - `test_a_chosen_coupon_that_no_longer_qualifies_is_dropped`.
  - `test_placing_with_a_coupon_records_it_and_adds_it_to_the_discount` (coupon 50 + staff 20: discount 70, total 290, order_coupons row with discount 50 for the customer).
  - `test_an_expired_coupon_is_refused_at_place_order` (coupon end_date past -> 422 `coupon_date_expired`, 0 orders).
  - `test_coupon_plus_discount_above_subtotal_is_refused`.
  - `test_an_order_without_coupon_id_takes_no_coupon` (old page body).
- [ ] Step 2: FAIL. Step 3: implement (store locks the coupon row with `lockForUpdate`, messages `minimum_order_amount`, `coupon_limit_exceeded`, `coupon_date_expired`, `coupon_not_exist`). Step 4: PASS + ManualOrderTest + GuestCouponTest.

### Task 4: Page arithmetic (rules module)

**Files:**
- Modify: `resources/js/services/manualOrderRules.js`
- Test: `tests/js/manualOrder.test.js`

**Interfaces:**
- `staffDiscount(subtotal, type, value): number` - type `'percent'` -> round2(subtotal * value / 100), else round2(value); never negative.
- `orderTotal({ subtotal, tax, discount, coupon = 0, shipping })`.
- `applyQuote` also copies `old_price` and `campaign` (null when absent).
- `payload(form, lines, total, { discount, couponId } = {})` -> body gains `coupon_id` (0 when none); `discount` = given discount, default round2(form.discount).

- [ ] Steps: tests (`10% of 1595 = 159.5`, `percent 0/blank = 0`, total with coupon, payload coupon_id default 0) -> FAIL -> implement -> `npm test` PASS.

### Task 5: The page

**Files:**
- Modify: `resources/js/components/admin/onlineOrders/OnlineOrderCreateComponent.vue`, `resources/js/languages/{en,bn,ar}.json` (`manual_order.*` keys, inserted as text)
- Test: `tests/js/manualOrderPage.test.js`

**Interfaces:** consumes Task 4 functions and quote keys of Tasks 1-3.

- Data: `form.discount_type` (`'fixed'` default, remembered in localStorage `manual_order_discount_type`), `couponChoice` (null = best), quote gains `coupon`, `coupons`, `shipping_rule`.
- Quote body gains `phone` and `coupon_id: couponChoice`; a valid phone requotes.
- Discount row: two-button switch (`%` / currency symbol) + box + "−amount" under it in % mode; `percent_too_big` when > 100; `discount_too_big` when staff + coupon > subtotal.
- Coupon row (only when `coupons.length`): select of usable coupons "CODE −amount", unusable ones disabled with their reason, and "No coupon".
- Line: campaign name badge and crossed `old_price` when above price.
- Delivery label: `choose_area` when District or Thana missing, else area name (thana/district) or `other_areas` (default).
- setDistrict / setThana that change the value clear `shippingTouched`.

- [ ] Steps: update existing page tests for the new quote/save bodies; add `percent discount, coupon and the delivery rule reach the total and the order` and `a new district brings the automatic charge back` -> FAIL -> implement -> `npm test` PASS.

### Task 6: Verify and release

- [ ] Full PHPUnit + `npm test`; browser check of the page with the mocked-API harness (fixtures from a PHPUnit probe); `npm run build`; make-zip `ADD-ORDER-OFFERS-2026-12-11` on CASH-RESEND (tree == zip), test-release + zipcheck; `DEPLOY-ADD-ORDER-OFFERS-2026-12-11.md`; retire CASH-RESEND zip/note; hand-off with commands in chat.
