# Incomplete Orders Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Save every checkout attempt from the moment a valid mobile number is typed, and show the unfinished ones on an admin "Incomplete Orders" page with call/WhatsApp buttons, a Telegram ping after 30 idle minutes, and automatic "Ordered" detection.

**Architecture:** A new `checkout_leads` table fed by a public, always-204 capture endpoint that the checkout pages call (debounced, fire-and-forget). "Ordered" is computed in SQL from purchases by the same phone number, so the order code is not touched. An admin API + Vue page read and annotate the rows; artisan commands send the Telegram alert, prune old rows and backfill recent guests.

**Tech Stack:** Laravel 11 (PHP 8.2, Sanctum, Spatie permission), Vue 3 + Vuex SPA, PHPUnit on in-memory sqlite, `node --test` + esbuild for JS tests.

**Spec:** `docs/superpowers/specs/2026-11-23-incomplete-orders-design.md`

## Global Constraints

- **Work only in the worktree `C:UsersUsersuglow-incomplete-orders`** (branch `incomplete-orders`, based on b24f3c1 = the JEWELLERY release). Never edit `E:suglow-webmiakebd` — another session has unfinished work there. Git needs the safe-directory override: prefix git commands with `GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=safe.directory GIT_CONFIG_VALUE_0='*'` (never edit global git config).
- Never run `php artisan` at all: the worktree `.env` points at the production DB. PHPUnit is safe only while `bootstrap/cache/config.php` is absent (it is). Run tests from the worktree root: `cmd //c "C:UsersUser.configherdinphp.bat vendorinphpunit --filter X"` and `node --test tests/js/x.test.js`. Never run `npm run build` while PHPUnit runs.
- Every numbered throttle carries a bucket name: `throttle:120,1,checkout-lead` (ThrottleBucketsTest).
- The capture endpoint answers **204 to everything** (invalid phone, junk, signed-out); never 401/422.
- Phone stored as local digits `^1[3-9]\d{8}$` in `phone`, `country_code` `+880`. A user row is "on the number" when `users.phone` is in `[p, '0'.p, '880'.p, '+880'.p]` and `country_code` in `['+880', '880', '', null]` (mirrors `ManualOrderService::customersOn()`).
- Steps: 1 typing details, 2 pressed Continue / address chosen, 3 payment page, 4 pressed Confirm Order. Statuses: 1 New, 2 No answer, 3 Call back, 4 Not interested.
- Telegram: idle ≥ 30 min and ≤ 6 h, status New, not ordered, `notified_at` null; ≤ 20 per run; every 5 minutes.
- Prune: `last_seen_at` older than 90 days. Backfill: `--days=30` default.
- Reuse window for one person's row: 7 days.
- New rows per IP: at most 30 per hour (RateLimiter key `checkout-lead-new:<ip>`).
- A capture writes only the fields it carries: blank name/address/district/thana never erase saved ones; an empty basket never replaces a non-empty one; a non-empty basket replaces the old one whole.
- Items: ≤ 50 lines, quantity 1–999, product name from the DB; variation label ≤ 100 chars.
- Language JSON (`resources/js/languages/*.json`, `lang/*/all.php`) repeat keys: add keys as text edits, never JSON round-trip.
- Icons: Font Awesome for call/WhatsApp (`fa-solid fa-phone`, `fa-brands fa-whatsapp`); Iconly `lab-line-call` renders blank.
- Another session is editing `routes/console.php`, `app/Support/ScheduleFallback.php`, `frontendCart.js`, `store/index.js`, `FrontendOrderService.php`, `OrderObserver.php`: only additive edits to the first two, none to the rest. The admin page calls axios directly (no new Vuex module) to stay out of `store/index.js`.
- Commit on the worktree branch `incomplete-orders` at the end of each task (message `feat(incomplete-orders): …`). Never touch `stock-seo-checkout`, never push. Keep scratch files outside the repo.
- Language JSON exists in three files: `resources/js/languages/en.json`, `bn.json`, `ar.json` — every new key goes into all three (ar gets the English text). Existing tests check labels in all three.

## Review Focus

1. **Phone typed in other shapes** (`+8801712345678`, `8801712345678`, `01712345678`, Bangla digits converted client-side) → one row with `phone = 1712345678`. Test in Task 2.
2. **Typo corrected after a valid number was captured** → the same token's row changes phone; no second row. Test in Task 2.
3. **Customer whose account phone carries the leading 0 (or 880/+880, or a null country code) orders** → the lead shows Ordered. Test in Task 1.
4. **Returning browser whose token row is already Ordered / Not interested / older than 7 days** → a new row, not a silent update of a closed row. Test in Task 2.
5. **Basket with an unknown or deleted product id, or an empty basket (also: an empty basket arriving after a full one)** → row saved, unknown lines dropped, admin shows the rest. Test in Task 2 and Task 4.

---

### Task 1: Table, model and Ordered detection

**Files:**
- Create: `database/migrations/2026_11_23_100001_create_checkout_leads_table.php`
- Create: `app/Models/CheckoutLead.php`
- Test: `tests/Feature/CheckoutLeadOrderedTest.php`

**Interfaces:**
- Produces: `App\Models\CheckoutLead` with constants `STEP_TYPING=1, STEP_ADDRESS=2, STEP_PAYMENT=3, STEP_CONFIRM=4`, `STATUS_NEW=1, STATUS_NO_ANSWER=2, STATUS_CALL_BACK=3, STATUS_NOT_INTERESTED=4`; casts `items => array`, `total => decimal:2`, `last_seen_at/notified_at/ordered_at => datetime`; `static refreshOrdered(?iterable $leads = null): int` (stamps `ordered_order_id`/`ordered_at`, returns how many it stamped); scopes `ordered()` (`ordered_order_id` not null), `notOrdered()`, `open()` (notOrdered + status ≠ 4), `closed()` (notOrdered + status = 4); `orderedOrder()` belongsTo Order (`ordered_order_id`); `static phoneForms(string $local): array` (the four forms); `handler()` belongsTo User (`handled_by`); `static localPhone(?string $raw): ?string` (returns `1XXXXXXXXX` or null).

- [ ] **Step 1: Write the failing tests** — `CheckoutLeadOrderedTest` (RefreshDatabase, MakesShopFixtures):
  - `test_a_website_order_by_the_same_number_after_the_lead_marks_it_ordered` — lead phone `1712345678` created 10:00; customer user phone `1712345678` with an online order `active=YES` at 10:05 → after `CheckoutLead::refreshOrdered()` (returns 1), `ordered()->count() === 1`, `orderedOrder->id` is that order, `ordered_at` set.
  - `test_every_legacy_phone_form_counts` — data provider: user phone `01712345678` / `8801712345678` / `+8801712345678` with country_code `+880` / `880` / `''` / null → ordered.
  - `test_another_number_does_not_count` — a purchase on a different number → not ordered.
  - `test_refresh_only_looks_at_given_leads_and_leaves_ordered_ones_alone` — `refreshOrdered([$lead])` touches only that lead; a lead already stamped keeps its order id when a newer purchase appears.
  - `test_leads_older_than_ninety_days_are_not_refreshed_by_default`.
  - `test_an_order_before_the_lead_does_not_count` — order 09:00, lead 10:00 → `notOrdered()` has it.
  - `test_drafts_cancelled_and_rejected_orders_do_not_count` — `active=NO`; and `active=YES` with status CANCELED / REJECTED → not ordered.
  - `test_a_paid_till_sale_counts` — POS order `payment_status=PAID` after the lead → ordered.
  - `test_open_and_closed_split_on_not_interested` — not-ordered lead with status 4 is in `closed()` not `open()`; an ordered lead with status 4 is in neither.
  - `test_local_phone_normalises_every_shape` — `localPhone` of `'+8801712345678'`, `'8801712345678'`, `'01712345678'`, `'1712345678'`, `' 017-1234 5678 '` → `'1712345678'`; of `'0171234567'`, `'01212345678'`, `''`, `null` → `null`.

- [ ] **Step 2: Run to verify they fail**
  Run: `php.bat vendor/bin/phpunit --filter CheckoutLeadOrderedTest`
  Expected: FAIL (class `App\Models\CheckoutLead` not found).

- [ ] **Step 3: Migration** — columns exactly as the spec's table; `token` string(64) **nullable unique** (a row gives its token up when a new attempt starts on the same browser); `user_id` / `handled_by` nullable FKs to users `nullOnDelete`; `ordered_order_id` nullable FK orders `nullOnDelete`; `status` default 1, `step` default 1, `items` json nullable; indexes on `phone`, `last_seen_at`, `ordered_order_id`.

- [ ] **Step 4: Model** — `refreshOrdered()`: default set = `notOrdered()` with `last_seen_at >= now()-90d`; per chunk of 500, one query `Order::query()->purchase()->join(users)` with `whereIn(users.phone, all forms)` + the country-code rule + `orders.created_at >= min(lead.created_at)`, selecting `orders.id, orders.created_at, users.phone`; in PHP give each lead the earliest order whose phone maps to it and whose `created_at >= lead.created_at`. Reuse `Order::scopePurchase`, don't copy it.

- [ ] **Step 5: Run to verify they pass**
  Run: `php.bat vendor/bin/phpunit --filter CheckoutLeadOrderedTest`
  Expected: PASS.

- [ ] **Step 6: No commit** (owner commits the tree).

---

### Task 2: Capture endpoint

**Files:**
- Create: `app/Services/CheckoutLeadCapture.php`
- Create: `app/Http/Controllers/Frontend/CheckoutLeadController.php`
- Modify: `routes/api.php` (frontend group, beside `/track/identify` ~line 1284)
- Test: `tests/Feature/CheckoutLeadCaptureTest.php`

**Interfaces:**
- Consumes: `CheckoutLead`, `CheckoutLead::localPhone()`, `open()` scope (Task 1).
- Produces: `POST /api/frontend/checkout-lead` body `{token: string≤64, step: 1-4, name?, phone?, state?, city?, address?, items?: [{product_id, variation_id?, variation_names?, quantity, price}], total?}` → `204` always. `CheckoutLeadCapture::capture(array $input, ?User $user, string $ip): ?CheckoutLead`.

- [ ] **Step 1: Write the failing tests** — `CheckoutLeadCaptureTest` posts with header `x-api-key: test-key` (as GuestCheckoutTest does) to `/api/frontend/checkout-lead`:
  - `test_a_valid_number_saves_the_attempt_with_its_basket` — products Aloe Gel (550) and Banana Cream; payload token `t-1`, step 1, name `Rima`, phone `01712345678`, state `Dhaka`, city `Mirpur`, address `House 4`, two lines, total 1650 → 204; one row: phone `1712345678`, items names read from the DB (send `name: 'HACKED'` in the payload and assert it is not stored), total `1650.00`, step 1, status 1, `last_seen_at` set.
  - `test_other_number_shapes_land_on_the_same_row` — `+8801712345678`, `8801712345678` on the same token → one row, phone `1712345678`.
  - `test_an_invalid_or_missing_number_saves_nothing_and_still_answers_204` — `'0171234'`, `'abc'`, no phone, no token → 204, 0 rows.
  - `test_a_corrected_typo_updates_the_same_row` — token `t-1` phone `01712345678`, then `01712345679` → one row, phone `1712345679`.
  - `test_the_step_only_goes_up` — step 3 then step 1 → step 3; name/address from the later call still saved.
  - `test_a_second_browser_with_the_same_number_reuses_the_open_row` — token `t-1` then `t-2`, same phone → one row, token `t-2`.
  - `test_a_closed_or_ordered_or_stale_row_is_not_reused` — three cases, each a new row: token row status 4; token row with a purchase after it that was NOT yet stamped (capture must call `refreshOrdered([$row])` itself); token row `last_seen_at` 8 days ago. The old row keeps its data and its token becomes null.
  - `test_the_signed_in_shopper_fills_what_the_payload_lacks` — `Sanctum::actingAs` a customer `Nusrat` phone `1733333333`; payload with token + step 3, no name/phone → row name `Nusrat`, phone `1733333333`, `user_id` set.
  - `test_unknown_products_and_bad_quantities_are_dropped_or_clamped` — line with product id 999999 dropped; quantity 0 → 1; quantity 5000 → 999; 60 lines → 50 kept; `variation_names` 300 chars → 100; negative total → 0.
  - `test_an_empty_basket_still_saves_the_person` — no items → row with `items = []`.
  - `test_blank_fields_and_an_empty_basket_never_erase_saved_ones` — capture with name/address/two lines, then a capture with blank name, no address and `items: []` → name, address and both lines kept; a third capture with one line → basket is that one line.
  - `test_more_than_thirty_new_rows_from_one_ip_in_an_hour_are_refused` — 31 different tokens and phones → 30 rows; an 11th call that updates an existing token still works.
  - `test_the_route_has_a_named_throttle` — route `api/frontend/checkout-lead` middleware contains `throttle:120,1,checkout-lead`.

- [ ] **Step 2: Run to verify they fail**
  Run: `php.bat vendor/bin/phpunit --filter CheckoutLeadCaptureTest`
  Expected: FAIL (404 route).

- [ ] **Step 3: Implement `CheckoutLeadCapture::capture()`** — order of resolution: sanitise → phone = signed-in user's phone (via `localPhone`) else payload phone; null → return null. Before deciding, `refreshOrdered()` the candidate rows. Row = by token if `open()` and `last_seen_at >= now()-7d`; else the token's row (if any) gives up its token; then newest `open()` row with this phone and `last_seen_at >= now()-7d`; else create (guarded by `RateLimiter::attempt('checkout-lead-new:'.$ip, 30, …, 3600)`). Fill only non-blank fields (empty `items` never replaces a non-empty basket); `step = max`; `user_id` from the signed-in user; `last_seen_at = now()`. Never touches `status`, `note`, `notified_at`. Wrap in try/catch → `Log::info`, return null.

- [ ] **Step 4: Controller + route** — `store(Request $request)` reads `$request->user('sanctum')`, calls capture, returns `response()->noContent()`. Route: `Route::post('/checkout-lead', [CheckoutLeadController::class, 'store'])->middleware('throttle:120,1,checkout-lead');` with a one-line comment.

- [ ] **Step 5: Run to verify they pass**, plus `--filter ThrottleBucketsTest`.
  Expected: PASS.

---

### Task 3: Storefront capture

**Files:**
- Create: `resources/js/services/checkoutLead.js`
- Modify: `resources/js/components/frontend/checkout/checkout/GuestGateComponent.vue`
- Modify: `resources/js/components/frontend/checkout/checkout/CheckoutComponent.vue` (`syncAddresses` callback)
- Modify: `resources/js/components/frontend/checkout/payment/PaymentComponent.vue` (`mounted`, `confirmOrder`)
- Modify: `resources/js/languages/en.json`, `bn.json`, `ar.json` (`message.checkout_details_saved`)
- Test: `tests/js/checkoutLead.test.js`

**Interfaces:**
- Consumes: `POST frontend/checkout-lead` (Task 2); `phoneService.local/isValid`; store getters `frontendCart/lists`, `frontendCart/total`, `authInfo`.
- Produces (default export object): `token(): string`, `capture(payload: object, options?: {now?: boolean}): void`, `fromCart(lines: array, total: number): {items, total}`, `reset(): void`, constant `DEBOUNCE_MS = 1500`.

- [ ] **Step 1: Write the failing tests** — bundle the service with esbuild and an axios stub that records posts (same harness as `tests/js/pixelIdentify.test.js`), fake `window.localStorage`, `crypto.randomUUID`, and a manual `setTimeout`:
  - `token is created once and kept in localStorage` — two calls → same value, stored under `checkout-lead-token`.
  - `capture waits 1.5 s and sends only the last payload` — three captures, then flush → one post to `frontend/checkout-lead` with the third payload plus `token`.
  - `capture with now sends at once and cancels the pending one` — debounced capture then `{now:true}` → one post, the now payload.
  - `a failed post is swallowed` — axios stub rejects → no throw, no unhandled rejection.
  - `fromCart keeps product_id, variation_id, variation_names, quantity and price` — and drops image/taxes/stock.
  - `reset forgets the token` — after reset, `token()` is a new value.
  - `components wire the steps` (source assertions on the three .vue files): GuestGateComponent calls `checkoutLead.capture(` with `step: 1` inside a `phoneService.isValid` guard and with `step: 2` and `{ now: true }` after the address save; CheckoutComponent captures `step: 2`; PaymentComponent captures `step: 3` in `mounted`, `step: 4` with `{ now: true }` before `frontendOrder/save`, and calls `checkoutLead.reset()` in its success branch; GuestGateComponent renders `message.checkout_details_saved`.

- [ ] **Step 2: Run to verify they fail**
  Run: `node --test tests/js/checkoutLead.test.js`
  Expected: FAIL (module not found).

- [ ] **Step 3: Implement the service** — payload sent: `{token, step, name, phone, state, city, address, items, total}`; phone passed through `phoneService.local`. Storage access in try/catch (Safari private mode).

- [ ] **Step 4: Hooks** — GuestGateComponent: `watch: { form: { deep: true, handler } }` → when `phoneService.isValid(form.phone)` capture step 1 with `full_name, phone, state, city, address` (field names from `deliveryFormService.empty()`) + `fromCart`; after `frontendCart/billingAddress` succeeds capture step 2 `{now:true}`; a `<p class="guest-tip">`-style line with `$t('message.checkout_details_saved')` under the fields. CheckoutComponent: at the end of `syncAddresses()` when `authInfo.phone` exists, capture step 2 with `authInfo.name/phone` + the shipping address. PaymentComponent: in `mounted` (after the `leaving` return) capture step 3 with `authInfo` + `getShippingAddress`; in `confirmOrder` right before `frontendOrder/save` capture step 4 `{now:true}`; after `placedHere = true` call `checkoutLead.reset()`.
  Copy — en: `"checkout_details_saved": "We keep these details so we can help if your order doesn't go through."`; bn: `"checkout_details_saved": "অর্ডার সম্পূর্ণ না হলে সাহায্য করতে আমরা এই তথ্য রেখে দিই।"` (inside the `message` section; text insert).

- [ ] **Step 5: Run to verify they pass**
  Run: `node --test tests/js/checkoutLead.test.js` then `npm test`
  Expected: PASS (all).

---

### Task 4: Admin API, permission and menu

**Files:**
- Create: `database/migrations/2026_11_23_100002_add_incomplete_orders_permission_and_menu.php`
- Modify: `database/seeders/PermissionTableSeeder.php`, `database/seeders/RolePermissionTableSeeder.php`, `database/seeders/MenuTableSeeder.php`
- Create: `app/Services/IncompleteOrderService.php`, `app/Http/Controllers/Admin/IncompleteOrderController.php`, `app/Http/Resources/CheckoutLeadResource.php`, `app/Http/Requests/IncompleteOrderListRequest.php`, `app/Http/Requests/IncompleteOrderUpdateRequest.php`
- Modify: `routes/api.php` (admin group, beside `customer-follow-up` ~line 700)
- Modify: `lang/en/all.php`, `lang/bn/all.php`, `lang/ar/all.php` only if the menu needs a server-side label (check how `customer_follow_up` is labelled; mirror it)
- Test: `tests/Feature/IncompleteOrdersApiTest.php`, `tests/Feature/IncompleteOrdersMenuTest.php`

**Interfaces:**
- Consumes: `CheckoutLead` scopes, `refreshOrdered()` and `orderedOrder` (Task 1). `index` and `summary` call `CheckoutLead::refreshOrdered()` first.
- Produces:
  - `GET /api/admin/incomplete-orders?tab=open|ordered|closed|all&search=&page=&per_page=` → paginated `CheckoutLeadResource` (20 per page default, newest `last_seen_at` first).
  - `GET /api/admin/incomplete-orders/summary` → `{data: {open: int, ordered: int, closed: int, all: int}}`.
  - `PATCH /api/admin/incomplete-orders/{lead}` body `{status?: 1-4, note?: string≤1000|null}` → the updated resource.
  - Resource fields: `id, name, phone` (display `01XXXXXXXXX`), `dial` (`tel:+8801XXXXXXXXX`), `whatsapp` (`https://wa.me/8801XXXXXXXXX`), `state, city, address, items, total, step, status, note, handled_by_name, last_seen_at` (ISO), `created_at` (ISO), `is_guest` (bool from the user row, null when no user), `order` (`{id, serial}` or null).

- [ ] **Step 1: Write the failing tests**
  - `IncompleteOrdersApiTest` (`makeRoles(['incomplete-orders','customers'])`, staff POS_OPERATOR with `incomplete-orders`):
    - `test_staff_without_the_permission_get_403` and `test_a_guest_checkout_token_cannot_reach_the_page` (assert the same status `AdminAccessTest::test_a_guest_checkout_token_cannot_reach_the_admin_api` asserts).
    - `test_the_open_tab_lists_unordered_leads_newest_first` — three leads, one ordered, one Not interested → open shows the one; order by `last_seen_at` desc across two open ones.
    - `test_ordered_tab_carries_the_order_serial` — `order.serial` equals the order's `order_serial_no`.
    - `test_summary_counts_each_tab`.
    - `test_search_matches_name_and_phone_in_either_form` — `Rima`, `01712`, `1712` each find the row.
    - `test_staff_set_status_and_note_and_are_remembered` — PATCH `{status: 3, note: 'Call after 8pm'}` → saved, `handled_by` = staff, response `handled_by_name`.
    - `test_bad_status_is_refused` — status 9 → 422.
    - `test_resource_gives_call_and_whatsapp_links` — `dial` `tel:+8801712345678`, `whatsapp` `https://wa.me/8801712345678`, `phone` `01712345678`.
    - `test_an_empty_basket_lists_fine` — `items` `[]`.
  - `IncompleteOrdersMenuTest` (pattern: `tests/Feature/PriceSheetWishlistMenuTest.php`): roles holding `customers` get `incomplete-orders`, Customer never does; menu row `incomplete-orders` lands in the `online-orders` section with language `incomplete_orders`; running the migration twice adds nothing; empty `permissions` table → migration does nothing.

- [ ] **Step 2: Run to verify they fail**
  Run: `php.bat vendor/bin/phpunit --filter "IncompleteOrdersApiTest|IncompleteOrdersMenuTest"`
  Expected: FAIL.

- [ ] **Step 3: Migration + seeders** — copy the shape of `2026_11_16_000004_add_price_sheet_and_wishlist_box_menus.php`: permission `incomplete-orders` (title `Incomplete Orders`, url `incomplete-orders`, parent 0), granted to every role holding `customers` except Customer; menu beside `online-orders`, icon `lab lab-line-online-orders`, priority 100; forget the permission cache. Mirror in the three seeders.

- [ ] **Step 4: Service, requests, resource, controller, routes** — controller `implements HasMiddleware` with `new Middleware('permission:incomplete-orders')`; methods `index`, `summary`, `update`. Search: `name like %s%` or `phone like` the term with a leading 0 stripped. Status/note update never touches capture fields.

- [ ] **Step 5: Run to verify they pass**, plus `--filter "RouteActionsTest|AdminAccessTest|ThrottleBucketsTest"`.
  Expected: PASS.

---

### Task 5: Admin page

**Files:**
- Create: `resources/js/components/admin/incompleteOrders/IncompleteOrdersComponent.vue`
- Create: `resources/js/router/modules/incompleteOrderRoutes.js`
- Modify: `resources/js/router/index.js` (import + spread beside `customerFollowUpRoutes`)
- Modify: `resources/js/languages/en.json`, `bn.json`, `ar.json` (menu + labels)
- Test: `tests/js/incompleteOrders.test.js`

**Interfaces:**
- Consumes: the Task 4 API through `axios` directly (no Vuex module).
- Produces: route `{ path: "/admin/incomplete-orders", name: "admin.incompleteOrders", meta: { isFrontend: false, auth: true, permissionUrl: "incomplete-orders", breadcrumb: "incomplete_orders" } }`.

- [ ] **Step 1: Write the failing tests** — source assertions in `tests/js/incompleteOrders.test.js`:
  - the route file declares the path, name and `permissionUrl: "incomplete-orders"`; `router/index.js` imports and spreads it (also covered by `adminMenuRoutes.test.js` once the migration exists).
  - the component requests `admin/incomplete-orders`, `admin/incomplete-orders/summary`, and PATCHes `admin/incomplete-orders/` + id.
  - it renders `lead.dial` in an `href` and `lead.whatsapp` with `target="_blank"` and `rel="noopener"`; uses `fa-phone` / `fa-whatsapp`; no `lab-line-call`.
  - tabs `open`, `ordered`, `closed`, `all`; the status select offers 1–4 with labels from `$t('label.lead_status_*')`.
  - every `$t('…')` key the component uses exists in `en.json`, `bn.json` and `ar.json` (parse the files as text, look for `"key":`).

- [ ] **Step 2: Run to verify they fail**
  Run: `node --test tests/js/incompleteOrders.test.js`
  Expected: FAIL.

- [ ] **Step 3: Implement the page** — follow the Customer Follow-up page's chrome (breadcrumb, card, tab bar with counts, search box, pagination component it uses). Each row/card: time ago from `last_seen_at`, name + guest/customer badge, phone with Call and WhatsApp buttons, `city, state` + address, basket lines `name (variation) × qty`, total, step label (`label.lead_step_1..4`), Ordered badge as `<router-link :to="{ name: 'admin.order.show', params: { id: lead.order.id } }">` showing `lead.order.serial`, status `<select>` saved on change, note `<textarea>` saved on blur (only when changed), "Saved" toast via the alert service the follow-up page uses. Cards stack on phones.
  Language: `menu.incomplete_orders` "Incomplete Orders" / "অসম্পূর্ণ অর্ডার"; `label.lead_step_1` "Typing details" / "তথ্য লিখছিলেন", `lead_step_2` "Pressed Continue" / "কন্টিনিউ চেপেছেন", `lead_step_3` "On payment page" / "পেমেন্ট পেজে ছিলেন", `lead_step_4` "Pressed Confirm Order" / "কনফার্ম অর্ডার চেপেছেন"; `lead_status_1` "New" / "নতুন", `lead_status_2` "No answer" / "ফোন ধরেনি", `lead_status_3` "Call back" / "পরে কল করতে হবে", `lead_status_4` "Not interested" / "আগ্রহী নন"; tabs `lead_tab_open` "To call" / "কল করতে হবে", `lead_tab_ordered` "Ordered" / "অর্ডার করেছেন", `lead_tab_closed` "Not interested" / "আগ্রহী নন", `lead_tab_all` "All" / "সব"; `label.basket` "Basket" / "ঝুড়ি"; `label.no_items` "No basket saved" / "ঝুড়ির তথ্য নেই"; `label.whatsapp` "WhatsApp".

- [ ] **Step 4: Run to verify they pass**
  Run: `node --test tests/js/incompleteOrders.test.js` then `npm test` (adminMenuRoutes, adminSectionsAudit included)
  Expected: PASS.

---

### Task 6: Telegram alert, prune, backfill, schedule

**Files:**
- Create: `app/Console/Commands/NotifyCheckoutLeads.php` (`checkout-leads:notify`)
- Create: `app/Console/Commands/PruneCheckoutLeads.php` (`checkout-leads:prune`)
- Create: `app/Console/Commands/BackfillCheckoutLeads.php` (`checkout-leads:backfill {--days=30}`)
- Modify: `routes/console.php` (two lines + comment), `app/Support/ScheduleFallback.php` (two task entries) — additive only
- Test: `tests/Feature/CheckoutLeadTelegramTest.php`, `tests/Feature/CheckoutLeadHousekeepingTest.php`

**Interfaces:**
- Consumes: `CheckoutLead` scopes (Task 1); `App\Services\TelegramNotifier::enabled()/send(string $html, string $what)/escape()`.
- Produces: schedule `checkout-leads:notify` every five minutes `withoutOverlapping(5)`; `checkout-leads:prune` daily 03:40; ScheduleFallback entries `'checkout-lead-alerts' => [300, …]`, `'checkout-lead-prune' => [86400, …]` placed before `cache-prune`.

- [ ] **Step 1: Write the failing tests**
  - `CheckoutLeadTelegramTest` (Telegram settings + `Http::fake(['api.telegram.org/*' => ...])` as in `AttendanceTelegramTest`):
    - `test_a_lead_idle_for_thirty_minutes_is_announced_once` — `last_seen_at` 31 min ago → one request whose text contains the name, `01712345678`, the district, an item name, the total and `/admin/incomplete-orders`; second run → no new request; `notified_at` set.
    - `test_a_lead_still_active_is_not_announced` — 10 min ago → none.
    - `test_ordered_not_new_and_old_leads_are_skipped` — ordered; status 2; `last_seen_at` 7 h ago → none.
    - `test_at_most_twenty_per_run`.
    - `test_with_telegram_off_leads_are_marked_without_sending` — no request, `notified_at` set.
  - `CheckoutLeadHousekeepingTest`:
    - `test_prune_deletes_rows_older_than_ninety_days` — 91 days gone, 89 days kept.
    - `test_backfill_adds_recent_guests_who_never_ordered` — guest user created 3 days ago with an address, no order → one step-2 lead with name, phone, state/city/address from the newest address, `items` `[]`, `created_at` = guest's, `notified_at` not null.
    - `test_backfill_skips_guests_who_ordered_later_on_another_row` — same phone, newer guest row with a purchase → nothing.
    - `test_backfill_skips_numbers_that_already_have_a_lead_and_is_idempotent` — run twice → still one row.
    - `test_backfill_ignores_guests_older_than_the_window` — 40 days → nothing; `--days=60` → added.
    - `test_both_commands_are_scheduled_and_in_the_fallback` — `ScheduleFallback::tasks()` has both keys; the schedule lists both commands.

- [ ] **Step 2: Run to verify they fail**
  Run: `php.bat vendor/bin/phpunit --filter "CheckoutLeadTelegramTest|CheckoutLeadHousekeepingTest"`
  Expected: FAIL.

- [ ] **Step 3: Implement the three commands** — notify: `CheckoutLead::refreshOrdered()` first, then query `open()->where('status', 1)->whereNull('notified_at')->whereBetween('last_seen_at', [now()-6h, now()-30min])->orderBy('last_seen_at')->limit(20)`; message `<b>Incomplete order</b>`, name, number (`01…`), district/thana, up to 5 items `name × qty` (+ "and N more"), total, step label (English), admin link `config('app.url') . '/admin/incomplete-orders'`; set `notified_at` whether or not Telegram is on; never throws. Prune: delete in chunks. Backfill: guests (`is_guest = YES`) created in the window, newest first, one per phone, having an `addresses` row, skipping phones with a purchase after the guest's `created_at` (any user row on the number, all four forms, as in Task 1) or with an existing lead.

- [ ] **Step 4: Schedule** — `routes/console.php` and `ScheduleFallback::tasks()` entries as in Interfaces, each with a one-line comment.

- [ ] **Step 5: Run to verify they pass**
  Run: `php.bat vendor/bin/phpunit --filter "CheckoutLeadTelegramTest|CheckoutLeadHousekeepingTest|ScheduleFallback"`
  Expected: PASS.

---

### Task 7: Whole-suite check, browser check, release

- [ ] **Step 1:** `npm test` and the full PHPUnit suite (in the C: clean release copy — the E: tree's testing disk is stuck, see memory `jewellery-department`). Expected: all green except failures that also fail on the base zip.
- [ ] **Step 2:** Browser harness (memory `storefront-browser-harness`): guest form → type a valid number → a `frontend/checkout-lead` request leaves after ~1.5 s with the basket; Continue → step 2 sent at once; payment page → step 3; admin page renders mocked rows with working Call/WhatsApp links on a phone-width viewport.
- [ ] **Step 3:** Release per memory `deploy-handoff-format`: build on the newest chain-head zip in a `C:\Users\User\suglow-release-incomplete-orders` copy, copy only this feature's files plus additive patches to shared files, `npm run build`, tests, `make-zip.ps1 -Name INCOMPLETE-ORDERS-2026-11-23`, test-release + zipcheck, DEPLOY note with `php artisan migrate --force` and `php artisan checkout-leads:backfill`, old-style command block in chat.
