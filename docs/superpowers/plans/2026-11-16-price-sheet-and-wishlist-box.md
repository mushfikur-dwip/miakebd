# Price Sheet and Wishlist Box Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Give the owner (1) one-click increase/decrease of every product price with an exact undo, (2) a page with one special-price box per product that saves as it is typed, for the whole shop or for one campaign, and (3) a Wishlist Box listing what customers saved on the website plus wishes staff type in by hand.

**Architecture:** Three small admin modules on the existing Laravel 12 API + Vue 3 admin. Special prices ride on the existing offer mechanism (`products.discount` percent + offer window), which ~20 price sites already read, so nothing that prints or charges a price changes; a new nullable `products.special_price` records the typed amount so it stays put when the regular price moves. Bulk changes are planned in PHP, written in one transaction with a before/after snapshot per product, and undone from those snapshots.

**Tech Stack:** Laravel 12 / PHP 8.3 (PHPUnit on in-memory sqlite), Vue 3 + Vuex 4 + vue-router 4, Tailwind 3, node --test.

**Spec:** the Design section below (agreed in chat on 2026-11-16).

## Design

**What the owner asked (their words):** "price of all item can increase in one click and also can decrease one click"; "special price can set one product one box all product like in a colum like excel sheet" and then "not excel sheet import a box with product name put the price there and works"; "make wishlist box where can see customer wishlist and manual wishlist can be add". Asked where a typed special price applies, the owner chose **"Both, with a switch"** (whole shop, or one chosen campaign).

**What was found (live site, 2026-11-16):** 1,565 storefront products, none with variations, every price a whole taka (95% end in 0 or 5), no running offer and no running campaign. "Special Price" is today only the label on the Campaign product form, which adds one product at a time. The storefront's price sort and price filter read `products.variation_price`, which product edits and imports never keep in step with `selling_price`, so both are wrong on the live site.

**Approaches considered for the special price**
1. *Percent only* (no new column): convert the typed price to the offer percent. Smallest change, but the typed price drifts to odd numbers whenever the regular price is edited or bulk-changed, and a heuristic would be needed to tell a typed price from a typed percent.
2. *A real `special_price` everywhere*: change every price computation (~20 sites) to read it. Exact, but touches checkout, POS, feeds and schema for no visible gain.
3. **Chosen: typed amount stored, percent derived.** `special_price` is the source of truth for a typed price; `discount` and the offer window are derived from it, so every existing price site keeps working untouched, and one model hook re-derives the percent whenever the regular price moves.

**Decisions (mine unless marked owner):**
- Owner: sheet target switch, whole shop or one campaign. Owner: no file import; type in the box and it works (so boxes save on Enter or on leaving the box, no Save button).
- A whole-shop special price has no end date ("until the box is cleared"); it shows on the website and at the POS till like any offer. It must be above 0 and below the regular price.
- A campaign special price keeps today's campaign rule (above 0 only) and today's meaning (that campaign's page only).
- Bulk change: by percent or by fixed taka; rounded to 1, 5 or 10 taka (default 1); all products, or one category with its sub-categories, or one brand; buying price never touched; campaign prices never touched; a price never moves the wrong way and never reaches 0; typed special prices stay as typed unless "change special prices too" is ticked; a special price that would no longer be below the regular price is dropped.
- Undo restores the exact old prices of the newest change; products edited by hand since are left alone and counted.
- New permission `price-sheet` (Admin role only until the owner grants it); new permission `wishlist-box` (every staff role, like Attendance).
- Manual wishes live in their own table and are not written into the customer's website wishlist. Customer and product can each be picked from the list or typed by hand.
- Repair in the same release: keep `variation_price` equal to `selling_price` for products without variations (hook + one data patch), because the bulk change has to write that column anyway.
- Row refusals travel as a `reason` code and are worded by the admin's language files; the rare whole-request refusals are plain English (the admin API sets no locale).

**Non-goals:** Excel import/export of prices; per-variation special prices; scheduled (dated) special prices from the sheet (the product page's Offer tab still does dated percent offers); stock or "notify customer" actions in the Wishlist Box.

## Global Constraints

- PHPUnit only while `bootstrap/cache/config.php` is absent; PHP is `C:\Users\User\.config\herd\bin\php.bat`; never run `artisan migrate` locally (local `.env` is production).
- Every new admin route sits in the `/api/admin` group and its controller names a `permission:` for every method (`AdminAccessTest`).
- No `DB::rollBack()` in a `catch` (it wipes RefreshDatabase fixtures).
- Language JSON (`resources/js/languages/{en,bn,ar}.json`) is edited by text insertion only, never a JSON round trip; new keys go in their own sections `price_sheet` and `wishlist_box`, plus `menu.price_sheet` and `menu.wishlist_box`.
- Admin screens: no native date inputs, no `d-block` on span/small, only icon classes that exist in `iconly.min.css` / `fontawesome.css`.
- No scratch files in the project folder.
- Money in the admin prints without thousands separators (`৳2900.00`).

## Review Focus

1. A special price typed at or above the regular price, at 0, or as text: refused for that row with a reason, nothing written, other rows in the same request still saved. (Task 2)
2. The regular price later falls to or below a typed special price (product page edit, bulk decrease, undo): the special price is dropped, never charged above the regular price; otherwise its percent is re-derived so the typed amount stands. (Tasks 1, 3)
3. A decrease that would take a product to 0 or below, and a product whose price is 0: skipped and counted, never written. (Task 3)
4. The change button pressed twice, or by two people at once: one change is written, the other is refused. (Task 3)
5. Undo after some prices were edited by hand: those products are left alone and counted, the rest return exactly; an older change cannot be undone before a newer one. (Task 3)

---

### Task 1: Special price column, model hook, variation_price repair

**Files:**
- Create: `database/migrations/2026_11_16_000001_add_special_price_to_products_table.php` (nullable unsigned `decimal(19,6)` `special_price` after `discount`)
- Create: `database/migrations/2026_11_16_000005_sync_variation_price_with_selling_price.php` (data patch: products with no `product_variations` row and `variation_price != selling_price` get `variation_price = selling_price`)
- Create: `app/Support/SpecialPrice.php`
- Modify: `app/Models/Product.php` (fillable + cast `special_price`; `booted()` saving hook)
- Modify: `app/Services/ProductService.php` (`productOffer` and `clearOffer` set `special_price = null`)
- Test: `tests/Feature/SpecialPriceTest.php`, `tests/Feature/VariationPriceSyncTest.php`

**Interfaces — produces:**
- `SpecialPrice::NO_END = '2099-12-31 23:59:59'`
- `SpecialPrice::percent(float $regular, float $special): float` (6 decimals)
- `SpecialPrice::priceAt(float $regular, float $percent): float` (currency decimals; the figure every resource prints)
- `SpecialPrice::put(Product $product, float $special): void` (sets `special_price`, derived `discount`, start = existing start while an offer runs else now, end = `NO_END`; does not save)
- `SpecialPrice::clear(Product $product): void` (`special_price` null, `discount` 0, both dates null, `add_to_flash_sale` NO; does not save)
- `SpecialPrice::keepInStep(Product $product): void` (saving hook: no-op unless `special_price` is set and `selling_price` or `special_price` is dirty; clears when special <= 0 or >= regular, else re-derives)
- Product saving hook also sets `variation_price = selling_price` when `selling_price` is dirty, `variation_price` is not, and the product has no variation rows.

- [ ] Tests first: typed price reproduced by every price site (`SimpleProductResource.flat_discounted_price`, `OrderPriceGuard::cataloguePrice`) for 1299→999, 333→111, 5500→4999, 3→2; regular price edit keeps the typed amount; regular price at or below it drops the offer; Offer tab save and clear null the column; update through `ProductService::update` syncs `variation_price`; an explicit `variation_price` write is respected; a product with variation rows is left alone; the data patch repairs stale rows once and is idempotent.
- [ ] Run them (fail), implement, run them (pass).

### Task 2: Price sheet API (list, options, save boxes)

**Files:**
- Create: `app/Http/Controllers/Admin/PriceSheetController.php`, `app/Services/PriceSheetService.php`, `app/Http/Requests/PriceSheetRequest.php`, `app/Http/Requests/SpecialPriceRequest.php`, `app/Http/Resources/PriceSheetRowResource.php`
- Modify: `routes/api.php` (admin group, prefix `price-sheet`)
- Test: `tests/Feature/PriceSheetApiTest.php`

**Interfaces — produces:**
- `GET /api/admin/price-sheet` (`permission:price-sheet`): `paginate`, `page`, `per_page`, `search` (name or SKU), `product_category_id` (with descendants), `product_brand_id`, `only_special` 0/1, `campaign_id`. Rows by name. Row: `id, name, sku, cover, status, category_name, price` (flat regular), `has_variations`, `special_price` (flat or `""`, for the chosen target), `offer` (shop target only: `null` or `{typed, percent, running, starts, ends}`; `ends` null for a typed price).
- `GET /api/admin/price-sheet/options`: `{categories:[{id,label}], brands:[{id,name}], campaigns:[{id,name,running,starts,ends}]}`; campaigns empty without `campaigns_edit`.
- `POST /api/admin/price-sheet/special`: `{campaign_id?, rows:[{product_id, special_price}]}` (1–2000 rows). Always 200 with `{saved, cleared, failed, rows:[{product_id, status: saved|cleared|unchanged|error, reason, special_price, offer}]}`; `reason` is `not_found | not_a_price | variations | not_lower`. Shop rows: blank clears. Campaign rows need `campaigns_edit` (else 403 for the request); blank deletes the `campaign_products` row; > 0 upserts it.

- [ ] Tests first: gates (customer 403, staff without permission 403); list shape, search, category with sub-category, brand, only_special for both targets; save/clear for the shop target and what the storefront then shows; each refusal from Review Focus 1 with a good row in the same request still saved; campaign upsert/delete and the `campaigns_edit` gate; options hide campaigns without the permission.
- [ ] Run (fail), implement, run (pass).

### Task 3: One-click price change (preview, apply, history, undo)

**Files:**
- Create: `database/migrations/2026_11_16_000002_create_price_changes_tables.php` (`price_changes`: user_id, direction, mode, amount, round_to, scope, scope_id, scope_name, move_special, changed, unchanged, skipped, undone_at, undone_by, restored, left_alone, timestamps; `price_change_items`: price_change_id, product_id, json `before`, json `after`)
- Create: `app/Support/PriceMath.php`, `app/Models/PriceChange.php`, `app/Models/PriceChangeItem.php`, `app/Services/PriceChangeService.php`, `app/Http/Controllers/Admin/PriceChangeController.php`, `app/Http/Requests/PriceChangeRequest.php`, `app/Http/Resources/PriceChangeResource.php`
- Modify: `routes/api.php`
- Test: `tests/Unit/PriceMathTest.php`, `tests/Feature/PriceChangeApiTest.php`

**Interfaces — produces:**
- `PriceMath::apply(float $price, string $direction, string $mode, float $amount, int $roundTo): ?float` — null when the price is <= 0 or the result would be below 1. Round to the step; if that lands at or below 0 or on the wrong side of the old price, round to whole taka instead.
- Request: `direction` increase|decrease, `mode` percent|fixed, `amount` > 0 (percent: <= 500 up, <= 90 down; fixed: <= 1000000), `round_to` 1|5|10, `scope` all|category|brand, `scope_id` (required unless all), `move_special` bool.
- `POST /api/admin/price-sheet/change/preview` → `{changed, unchanged, skipped, below_cost, specials:{kept, moved, dropped}, samples:[{name, before, after}] (5)}`; writes nothing.
- `POST /api/admin/price-sheet/change` → the saved change; one at a time (`Cache::lock('price-change', 60)`, 422 when held).
- `GET /api/admin/price-sheet/change` → newest 20, each with `can_undo`.
- `POST /api/admin/price-sheet/change/{priceChange}/undo` → 422 when already undone or a newer change is not undone.
- Snapshot keys: `selling_price, variation_price, discount, special_price, offer_start_date, offer_end_date, add_to_flash_sale, variations{id:price}`; decimals as 6-place strings.

- [ ] Tests first: every `PriceMath` rule; preview writes nothing; percent up for all products (selling + variation_price, buying untouched, deleted untouched, campaign prices untouched); category scope takes sub-categories, brand scope only its brand; fixed decrease skips what would reach 0; rounding to 5; typed special stays and its percent is re-derived, is dropped when no longer below, moves when ticked; a percent offer keeps its percent; variation rows scaled and the product takes the lowest; the public response cache version moves; history order and `can_undo`; undo restores exactly, leaves hand-edited products alone, refuses twice and refuses out of order; the lock refuses a second change; gates.
- [ ] Run (fail), implement, run (pass).

### Task 4: Wishlist Box API

**Files:**
- Create: `database/migrations/2026_11_16_000003_create_manual_wishes_table.php` (user_id null, customer_name, customer_phone null, product_id null, product_name, note null, created_by null, timestamps)
- Create: `app/Models/ManualWish.php`, `app/Services/WishlistBoxService.php`, `app/Http/Controllers/Admin/WishlistBoxController.php`, `app/Http/Requests/WishlistBoxRequest.php`, `app/Http/Requests/ManualWishRequest.php`, `app/Http/Resources/WishlistBoxRowResource.php`
- Modify: `routes/api.php`
- Test: `tests/Feature/WishlistBoxApiTest.php`

**Interfaces — produces (all `permission:wishlist-box`):**
- `GET /api/admin/wishlist-box`: `paginate, page, per_page, search` (customer name, phone or product name), `source` all|website|staff. Newest first. Row: `key` (`website-<id>` | `staff-<id>`), `id, source, customer_id, customer_name, customer_phone, product_id, product_name, note, added_by, date, can_delete`. Website rows of deleted customers or deleted products are hidden.
- `GET /api/admin/wishlist-box/customers?search=` and `/products?search=` (2+ characters, 10 rows): `{id, name, phone}` / `{id, name, sku}`.
- `POST /api/admin/wishlist-box`: `user_id` (a customer) or `customer_name`; `customer_phone` optional; `product_id` or `product_name`; `note` optional (500). Names are stored as plain text; picked rows snapshot the customer's name/phone and the product's name.
- `DELETE /api/admin/wishlist-box/{manualWish}`: staff rows only (website rows have no delete route).

- [ ] Tests first: gates; website and staff rows in one list, newest first; search by each of the three; source filter; add with picked customer + picked product, with typed customer + typed product, mixed; a non-customer `user_id` refused; tags stripped; delete; suggestions.
- [ ] Run (fail), implement, run (pass).

### Task 5: Permissions and sidebar rows

**Files:**
- Create: `database/migrations/2026_11_16_000004_add_price_sheet_and_wishlist_box_menus.php`
- Modify: `database/seeders/PermissionTableSeeder.php`, `database/seeders/MenuTableSeeder.php`, `database/seeders/RolePermissionTableSeeder.php`
- Test: `tests/Feature/PriceSheetWishlistMenuTest.php`

**Decided values:** permission `price-sheet` (title "Price Sheet", url `price-sheet`) granted to role 1 only; permission `wishlist-box` (title "Wishlist Box", url `wishlist-box`) granted to every role but Customer. Menu "Price Sheet": language `price_sheet`, url `price-sheet`, icon `lab lab-fill-offers`, parent = parent of `products`, priority 100. Menu "Wishlist Box": language `wishlist_box`, url `wishlist-box`, icon `lab lab-line-heart`, parent = parent of `customers`, priority 101. No-op on an unseeded database; idempotent; forgets the cached permissions.

- [ ] Tests first (rows land once, grants as above, no-op when unseeded, running twice adds nothing), implement, pass.

### Task 6: Admin pages

**Files:**
- Create: `resources/js/services/priceSheetRules.js` (pure: `cleanPrice(text)`, `percentOff(regular, special)`, `boxWarning(regular, special, target)`, `parsePaste(text)`, `changeLine(change)`)
- Create: `resources/js/store/modules/priceSheet.js`, `resources/js/store/modules/wishlistBox.js`; register both in `resources/js/store/adminModules.js`
- Create: `resources/js/router/modules/priceSheetRoutes.js` (`/admin/price-sheet`, `permissionUrl: 'price-sheet'`, breadcrumb `price_sheet`), `resources/js/router/modules/wishlistBoxRoutes.js` (`/admin/wishlist-box`, `permissionUrl: 'wishlist-box'`, breadcrumb `wishlist_box`); register both in `resources/js/router/index.js`
- Create: `resources/js/components/admin/priceSheet/PriceSheetComponent.vue`, `PriceChangeModalComponent.vue`, `PriceChangeHistoryComponent.vue`
- Create: `resources/js/components/admin/wishlistBox/WishlistBoxComponent.vue`, `WishlistAddModalComponent.vue`
- Modify: `resources/js/components/admin/campaigns/product/CampaignProductListComponent.vue` (link to the sheet with `?campaign=<id>`), `resources/js/languages/{en,bn,ar}.json`
- Test: `tests/js/priceSheet.test.js`, `tests/js/wishlistBox.test.js`

**Behaviour the tests pin:** a box saves on Enter and on blur only when its cleaned value differs from the saved one; Enter and the arrow keys move between rows; a multi-line paste fills the rows below and saves them in one request; the percent-off column and the "not lower than the regular price" / "more than half off" warnings; a row with variations is read-only for the shop target; the target switch reloads with `campaign_id`; the change dialog asks for a preview before it enables its button and names the count on it; history shows Undo on the newest change only; the wishlist add form sends `user_id`/`product_id` when a suggestion was picked and the typed text otherwise; both screens compile, name only icons that exist, carry no `d-block`, and every label exists in en, bn and ar.

- [ ] Tests first, implement, `npm test`.

### Task 7: Verify and release

- [ ] `npm test`; full PHPUnit suite; `npm run build`.
- [ ] Browser check of both pages against a mocked API whose fixtures a PHPUnit probe captured (harness outside the project).
- [ ] `make-zip.ps1 -Name PRICE-SHEET-WISHLIST-2026-11-16`, `scripts/test-release.ps1`, zipcheck against `suglow-PRODUCT-REWRITE-2026-11-16.zip`; write `DEPLOY-PRICE-SHEET-WISHLIST-2026-11-16.md` (needs `php artisan migrate --force`); retire the base zip.
