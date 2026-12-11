# Mascot Adviser, Stage 1 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Put the mascot on the storefront with a chat panel that builds a skin or hair routine, finds one product and runs the typed search, with no AI bill, behind an admin switch that ships off.

**Architecture:** A deterministic picker in PHP (`AdviserPicker`) scores catalogue products by concern, skin type, rating, popularity and photo, inside a budget split per routine step, and answers through two cacheable `GET` endpoints that reuse `SimpleProductResource`. The storefront gets a tiny launcher mounted in `DefaultComponent.vue`; the panel is its own async chunk fetched on the first tap, driven by small pure-JS services (gate, moods, quiz, memory) that are unit-tested without a browser. Settings live in a new `adviser` settings group exposed through `SettingResource`; a new admin page "AI Helper" edits them, shows the daily counters and runs the request-ceiling probe.

**Tech Stack:** Laravel 12, PHPUnit on in-memory sqlite, Vue 3 + Vuex + vue-i18n, Tailwind, `node:test` for `tests/js`, ffmpeg for art.

**Spec:** `docs/superpowers/specs/2026-12-05-mascot-ai-adviser-design.md` (sections "Design: the mascot", "Design: launcher and panel", "Design: the free adviser (stage 1)", the probe paragraph of "Design: the AI chat", the stage-1 lines of "Design: admin", "Rollout" item 1, "Checks before each hand-over").

## Global Constraints

- No new Composer package and no new npm package. The server keeps its own `vendor/`.
- Never run `artisan migrate` or any artisan write locally: the local `.env` points at the production database. PHPUnit only (in-memory sqlite, PHP through Herd `php.bat`, no Vite dev server running while image tests run).
- No commit and no push: the owner commits the tree. Every task ends with a green-tests checkpoint instead of a commit.
- Scratch files go in `%TEMP%\suglow-mascot\`, never in the project folder.
- The mascot switch (`adviser_status`) is off until saved on; an install that never saved the `adviser` group must behave exactly as today.
- No adviser endpoint may answer 401. No adviser payload may carry a page URL or path.
- She is never titled doctor or dermatologist. The panel header shows the "AI" label; the honesty line says: AI adviser, not a doctor, chats are saved.
- Working name আভা / Abha, held in settings, never hard-coded in a component.
- Every numbered throttle carries a bucket name as its third argument.
- Product-bearing routes use `cache.public:N`, never `,shared`.
- Language files have duplicate keys: insert text, never parse and re-serialise JSON. `ar.json` gets the same keys with the English text.
- New art uses new file names under `public/images/art/` and is pinned in `BrandArtTest`.
- Clips: H.264 MP4, 320 px, muted, `playsinline`, no audio track; each at most 60 KB, all eight under 300 KB.
- Launcher: 56 px on phones, 64 px on desktop, `z-20`, fixed bottom right, above the 84 px phone bar plus the safe-area inset. Panel below the cookie popup (`z-50`).
- Hidden on route names `frontend.checkout.*`, `frontend.account.orderDetails`, `auth.*`, `frontend.rate`, and outside the storefront theme.
- Panel: phone bottom sheet at 85% height; desktop card 380 by 600 px.
- Budgets (taka): 1000, 2500, 5000, 0 = no limit. Skin types: oily, dry, combination, sensitive, unsure. At most two concerns.

## Review Focus

1. **Settings never saved or not loaded yet** (older install, first tick): the launcher stays hidden and nothing throws. Test in Task 6 (`test_an_install_that_never_saved_the_group_is_off`) and Task 8 (`adviserOn(undefined)`).
2. **A step with nothing to sell** (no product of the type, or all out of stock): the step comes back empty with its "see more" link, the other steps still answer, and `mood` is `handover` only when every step is empty. Test in Task 4.
3. **A budget below the cheapest routine** (under 1,000 for four steps): each step shows its cheapest product with `fits: false`, the total is the real total and `within_budget` is false. Test in Task 3.
4. **Video that will not autoplay** (reduced motion, Save-Data, low-power mode): the still is shown, no play button, no broken frame. Test in Task 8 (`stillsOnly`) and a rejected `play()` in Task 10.
5. **localStorage refused or full** (private mode): the panel works without memory and the teaser shows at most once per page load. Test in Task 8 (`adviserMemory` with a throwing storage).
6. **"Add all to cart" with a pick that has shades or sizes, or a double tap:** products with variations are skipped and named with a link to their page; a second tap while the first is running adds nothing. Test in Task 8 (`addAllPlan`) and Task 10.

---

### Task 1: Mascot art files

**Files:**
- Create: `public/images/art/mascot-{idle,hello,noting,thinking,found,celebrate,handover,caring}.mp4`
- Create: `public/images/art/mascot-{idle,noting,thinking,found,celebrate,handover,caring,oops}.webp` (320 px), `public/images/art/mascot-launcher.webp` (128 px)
- Create: `resources/js/services/adviser/adviserArt.js`
- Modify: `tests/Feature/BrandArtTest.php`

**Interfaces:**
- Produces: `adviserArt.js` exports `ART_BASE = "/images/art/"`, `CLIPS` (array of the eight clip names), `STILLS` (array of the eight still names), `LAUNCHER = "mascot-launcher.webp"`, `clipUrl(base, pose)`, `stillUrl(base, pose)`; `hello` has no still of its own and `stillUrl(base, "hello")` returns the `idle` still.

Sources are in `%TEMP%\suglow-mascot\clips\small\*.mp4` (already 320 px H.264) and `%TEMP%\suglow-mascot\poses\*.png` (`neutral.png` is idle). If Temp was swept, fetch the originals again by job id (design doc, "Final art" and "Clips drawn").

- [ ] **Step 1: Write the failing test** in `BrandArtTest`

```php
public function test_every_mascot_pose_ships_and_stays_small(): void
{
    $js = file_get_contents(resource_path('js/services/adviser/adviserArt.js'));
    $total = 0;
    foreach (['idle','hello','noting','thinking','found','celebrate','handover','caring'] as $pose) {
        $this->assertStringContainsString('"' . $pose . '"', $js);
        $file = public_path("images/art/mascot-$pose.mp4");
        $this->assertFileExists($file);
        $this->assertLessThanOrEqual(60 * 1024, filesize($file), "$pose clip is over 60 KB");
        $total += filesize($file);
    }
    $this->assertLessThan(300 * 1024, $total);
    foreach (['idle','noting','thinking','found','celebrate','handover','caring','oops'] as $pose) {
        $this->assertFileExists(public_path("images/art/mascot-$pose.webp"));
        $this->assertLessThanOrEqual(40 * 1024, filesize(public_path("images/art/mascot-$pose.webp")));
    }
    $this->assertLessThanOrEqual(12 * 1024, filesize(public_path('images/art/mascot-launcher.webp')));
}
```

- [ ] **Step 2: Run it** (`php.bat vendor/bin/phpunit --filter test_every_mascot_pose_ships_and_stays_small`). Expected: FAIL, file missing.
- [ ] **Step 3: Produce the files.** Clips: copy the eight `small` files; re-encode with `-an` if `ffprobe` shows an audio stream. Stills: `ffmpeg -i <png> -vf scale=320:320:flags=lanczos -quality 80 mascot-<pose>.webp`. Launcher: a square crop of `neutral.png` around the face and shoulders (find the box from the picture, not by guess), scaled to 128, on its own blush background, so no transparent edge and no halo to clean. Look at every output (contact sheet) before going on.
- [ ] **Step 4: Write `adviserArt.js`**, run the test. Expected: PASS.
- [ ] **Step 5: Checkpoint:** full `BrandArtTest` green.

### Task 2: One price for the card and the budget

**Files:**
- Create: `app/Support/CardPrice.php`, `tests/Feature/CardPriceTest.php`
- Modify: `app/Http/Resources/SimpleProductResource.php:21-37`

**Interfaces:**
- Produces: `final class CardPrice { public readonly float $price; public readonly float $discounted; public readonly bool $isOffer; public static function of(Product $product): self; public static function from(float $sellingPrice, float $variationPrice, bool $hasVariations, float $discount, mixed $offerStart, mixed $offerEnd): self; public function charged(): float; }`. `charged()` is `isOffer ? discounted : price`, rounded the way `AppLibrary::flatAmountFormat` prints it: the amount `ProductListComponent.cartLine` puts in the cart.

- [ ] **Step 1: Write the failing tests** (`RefreshDatabase`, products built as `BestForPageTest::product` does)

```php
// one case each: plain price; percent offer inside its window; offer ended yesterday;
// a typed special price (SpecialPrice::put($p, 990) on selling_price 1220);
// a product with one variation (variation_price 1500, selling_price 1220)
$card  = (new SimpleProductResource($product->fresh()->load('variations', 'taxes')))->toArray(request());
$price = CardPrice::of($product->fresh()->load('variations'));
$this->assertSame($card['is_offer'], $price->isOffer);
$this->assertEquals((float) $card['flat_price'], round($price->price, 2));
$this->assertEquals((float) $card['flat_discounted_price'], round($price->discounted, 2));
$this->assertEquals($card['is_offer'] ? (float) $card['flat_discounted_price'] : (float) $card['flat_price'], $price->charged());
// typed special price: charged() === 990.0
// from(...) with the same numbers and hasVariations true/false equals of(...)
```

- [ ] **Step 2: Run.** Expected: FAIL, class not found.
- [ ] **Step 3: Implement `CardPrice`** with exactly the resource's arithmetic (`price - price/100*discount`, `AppLibrary::isBetweenDate`), then make the resource read `price`, `discounted`, `isOffer` from `CardPrice::of($this->resource)`. No output field changes.
- [ ] **Step 4: Run** `CardPriceTest` plus every test that touches cards: `--filter "CardPrice|PriceSheet|SpecialPrice|ProductList|BestFor|PublicResponseCache"`. Expected: PASS.
- [ ] **Step 5: Checkpoint.**

### Task 3: The quiz vocabulary and the picking rule

**Files:**
- Modify: `app/Support/ProductTypes.php` (a `step` value on seven types, one new method)
- Create: `app/Support/Adviser/AdviserQuiz.php`, `app/Services/Adviser/AdviserPicker.php`
- Test: `tests/Feature/Adviser/AdviserPickerTest.php`, `tests/Unit/AdviserQuizTest.php`

**Interfaces:**
- Consumes: `CardPrice::from()`, `StorefrontStock::reported(int $real, int $canPurchasable, int $showStockOut)`, `Fashion::has($categoryId)`, `Product::storefront()`, `->withStockQuantity()`, `->withReviewRating()`.
- Produces:
  - `ProductTypes::stepTypes(string $step): array` (type slugs). Steps: `face-wash` → `cleanser`; `serum`, `toner` → `treatment`; `moisturizer` → `moisturizer`; `sunscreen` → `sunscreen`; `shampoo` → `shampoo`; `conditioner` → `conditioner`; `hair-oil` → `hair-oil`.
  - `AdviserQuiz::ROUTINES = ['skin' => ['cleanser' => 0.20, 'treatment' => 0.35, 'moisturizer' => 0.25, 'sunscreen' => 0.20], 'hair' => ['shampoo' => 0.40, 'conditioner' => 0.30, 'hair-oil' => 0.30]]`; `SKIN_WEIGHTS = ['oily' => ['oil-control' => 1.0], 'dry' => ['hydration' => 1.0], 'sensitive' => ['soothing' => 1.0], 'combination' => ['oil-control' => 0.5, 'hydration' => 0.5], 'unsure' => []]`; `BUDGETS = [1000, 2500, 5000]`; `HAIR_CONCERNS = ['hair-fall', 'dandruff']`; static `kind(mixed): string` (`skin` unless `hair`), `skin(mixed): string` (`unsure` unless listed), `concerns(mixed $dotted, string $kind): array` (registry slugs, at most two, hair kinds only from `HAIR_CONCERNS`), `budget(mixed): ?int` (null unless one of `BUDGETS`), `type(mixed): ?string` (a registry type slug or null). Unknown input never throws.
  - `AdviserPicker::routine(string $kind, string $skin, array $concerns, ?int $budget): array` → `['kind', 'budget', 'total' => float, 'within_budget' => bool, 'steps' => [['step' => string, 'type' => string (first type slug, for the see-more link), 'fits' => bool, 'products' => Collection<Product>]]]`, up to three products per step, the first is the pick.
  - `AdviserPicker::find(string $type, array $concerns, ?int $budget): array` → `['type', 'fits' => bool, 'products' => Collection<Product>]`, up to six.
  - Every returned `Product` is loaded for `SimpleProductResource` (`media`, `variations`, `taxes`, stock sum, rating) and has `setRelation('wishlist', null)`.

The rule, in two passes so a request never hydrates the whole type:

```text
pass 1 (light rows per step): storefront, active, seo_type in the step's types;
  columns id, product_category_id, selling_price, variation_price, discount, offer dates,
  seo_concerns, show_stock_out, can_purchasable + stock sum + rating sum/count
  + withCount variations, orderCountable, media(collection product) as photo_count
keep a row when StorefrontStock::reported(...) > 0 and !Fashion::has(category)
charged = CardPrice::from(...)->charged()
score = 3.0*[first concern on product] + 2.0*[second concern on product]
      + 1.5*sum(SKIN_WEIGHTS[skin][c] for c on product)
      + 0.6*(average rating/5)*log10(1 + rating count)
      + 0.4*log10(1 + order count)
order: photo first, score desc, charged asc, id asc
routine, with a budget: cap(step) = share*budget; pick = first row with charged <= cap, plus the next two
  under the cap; steps left empty then take, in order, the first row with charged <= budget - sum(picks);
  a step still empty shows its cheapest row with fits=false
no budget: first three rows. find: first six rows with charged <= budget; none → three cheapest, fits=false
pass 2: load the chosen ids as full models, in picked order
```

- [ ] **Step 1: Write the failing tests** (fixtures as `BestForPageTest`: `product()`, `withStock()`; a photo is a `media` row with `collection_name` `product`)

```php
test_each_step_holds_only_its_own_types            // serum never under cleanser
test_a_matching_concern_outranks_a_better_seller   // ',acne,' beats 40 orders
test_the_first_concern_weighs_more_than_the_second
test_oily_skin_prefers_oil_control_and_combination_takes_both_at_half
test_a_pick_stays_inside_its_share                 // budget 2500: cleanser pick charged <= 500
test_an_empty_share_borrows_from_what_is_unspent   // only a 900 Tk sunscreen, budget 2500 → picked, fits true
test_below_the_cheapest_routine_shows_the_cheapest_and_says_so   // budget 1000, cheapest four cost 2,300 → fits false somewhere, within_budget false, total 2300.0
test_fashion_products_are_never_picked             // category inside the Fashion tree
test_out_of_stock_products_are_never_picked        // show_stock_out off + 0 stock
test_a_product_without_a_photo_comes_last
test_a_step_with_no_product_is_empty_and_the_rest_still_answer
test_the_budget_is_checked_against_the_offer_price // 1220 with a typed 990 fits a 1000 cap
test_find_returns_at_most_six_and_never_a_wishlist_state
test_the_same_question_always_gives_the_same_answer
// AdviserQuizTest: kind('x') === 'skin'; skin('OILY ') === 'unsure' is NOT wanted → trims and lowercases to 'oily';
// concerns('acne.brightening.hydration', 'skin') === ['acne', 'brightening']; concerns('acne', 'hair') === [];
// budget('2500') === 2500; budget('7') === null; budget(0) === null; type('nope') === null
```

- [ ] **Step 2: Run.** Expected: FAIL, classes not found.
- [ ] **Step 3: Implement** `ProductTypes::stepTypes`, `AdviserQuiz`, `AdviserPicker` as above.
- [ ] **Step 4: Run** `--filter "AdviserPicker|AdviserQuiz|ProductTypes|SeoConcern|LlmsTxt"`. Expected: PASS (the registry tests must not notice the new key).
- [ ] **Step 5: Checkpoint.**

### Task 4: The two answer endpoints

**Files:**
- Create: `app/Http/Controllers/Frontend/AdviserController.php`, `app/Support/Adviser/AdviserReply.php`
- Modify: `routes/api.php` (frontend group, after the product routes near line 1144), `app/Http/Middleware/CachePublicResponse.php:58-80`
- Test: `tests/Feature/Adviser/AdviserEndpointsTest.php`

**Interfaces:**
- Consumes: `AdviserQuiz`, `AdviserPicker`, `SimpleProductResource`.
- Produces:
  - `GET /api/frontend/adviser/routine?kind=skin|hair&skin=&concern=a.b&budget=` and `GET /api/frontend/adviser/find?type=&concern=&budget=`, both `cache.public:120`.
  - Whitelist: `skin` joins `TOKENS`; `budget` joins `COUNTS` with ceiling 5000. `kind`, `type`, `concern` are already there.
  - Routine reply: `{"data": {"mood": "found"|"handover", "kind", "budget": int|null, "within_budget": bool, "total_flat": string, "total_currency": string, "steps": [{"step", "fits": bool, "more_url": "/product-type/<slug>", "products": [<card>]}]}}`.
  - Find reply: `{"data": {"mood", "type", "fits", "more_url", "products": [<card>]}}`; an unknown `type` answers 200 with no products and `mood: handover`.
  - `<card>` is `SimpleProductResource` output with `wishlist` always false. `mood` is `found` when any product came back.

- [ ] **Step 1: Write the failing tests**

```php
test_a_skin_routine_answers_four_steps_in_order     // cleanser, treatment, moisturizer, sunscreen
test_a_hair_routine_answers_three_steps
test_the_cards_carry_stock_and_never_a_wishlist     // stock !== null, wishlist === false, for a signed-in customer too
test_nothing_to_show_is_a_handover_not_an_error     // empty catalogue → 200, mood handover, four empty steps with more_url
test_one_empty_step_still_answers_found
test_nonsense_parameters_fall_back_instead_of_failing   // ?kind=zz&skin=<script>&budget=abc&concern=.. → 200
test_no_adviser_answer_is_ever_a_401                // with a revoked bearer token
test_a_repeat_question_is_served_from_the_cache     // second identical GET runs no product query (DB::getQueryLog)
test_find_with_an_unknown_type_is_an_empty_handover
```

- [ ] **Step 2: Run.** Expected: FAIL, 404.
- [ ] **Step 3: Implement** `AdviserController::routine(Request)`, `::find(Request)` (normalise through `AdviserQuiz`, call the picker, shape with `AdviserReply::routine(array): array` and `::find(array): array`), the routes, the two whitelist entries.
- [ ] **Step 4: Run** `--filter "AdviserEndpoints|PublicResponseCache|ThrottleBuckets"`. Expected: PASS.
- [ ] **Step 5: Checkpoint.**

### Task 5: Daily counters

**Files:**
- Create: `database/migrations/2026_12_05_000001_create_adviser_daily_counts_table.php`, `app/Support/Adviser/AdviserEvents.php`
- Modify: `app/Http/Controllers/Frontend/AdviserController.php`, `routes/api.php`
- Test: `tests/Feature/Adviser/AdviserEventTest.php`

**Interfaces:**
- Produces:
  - Table `adviser_daily_counts`: `id`, `day` (date), `event` (string 30), `count` (unsigned integer, default 0), unique (`day`, `event`). No timestamps, no visitor column.
  - `AdviserEvents::NAMES = ['panel_opened', 'quiz_started', 'quiz_finished', 'search_typed', 'card_opened', 'add_to_cart', 'buy_now', 'hand_off']`; `AdviserEvents::record(string $event): void` (unknown names ignored; one row per day and event, incremented; safe when two requests race); `AdviserEvents::figures(): array` → `['today' => [event => int], 'last_7' => [...], 'last_30' => [...]]` with every name present.
  - `POST /api/frontend/adviser/event` body `{"event": "<name>"}`, middleware `throttle:60,1,adviser-event`, answers 204 with no body whatever happens, reads nothing but `event`.

- [ ] **Step 1: Write the failing tests**

```php
test_a_known_event_is_counted_once_per_day_row      // three posts → one row, count 3
test_an_unknown_event_is_a_quiet_204_and_counts_nothing
test_a_missing_table_is_still_a_204                 // Schema::drop first: a deploy before migrate must not break the storefront
test_only_the_event_name_is_read                    // posting url/path/phone alongside stores nothing else (the table has no such column)
test_figures_cover_today_7_and_30_days              // rows dated today, 5 and 20 days ago
test_a_signed_out_token_never_gets_a_401
```

- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement** the migration (guard with `Schema::hasTable`), `AdviserEvents`, `AdviserController::event(Request)`.
- [ ] **Step 4: Run** `--filter "AdviserEvent|ThrottleBuckets"`. Expected: PASS.
- [ ] **Step 5: Checkpoint.**

### Task 6: Settings, the switch, and the admin API

**Files:**
- Create: `app/Support/Adviser/AdviserSettings.php`, `app/Support/Adviser/Waiter.php`, `app/Http/Controllers/Admin/AdviserController.php`, `app/Http/Requests/AdviserRequest.php`
- Modify: `app/Services/SettingService.php:20`, `app/Http/Resources/SettingResource.php` (after the cookies line 72), `routes/api.php` (admin group, beside the `cookies` prefix near line 440)
- Test: `tests/Feature/Adviser/AdviserSettingsTest.php`, `tests/Feature/Adviser/AdviserAdminTest.php`

**Interfaces:**
- Produces:
  - Settings group `adviser`, keys `adviser_status` (`Activity::ENABLE` 5 / `Activity::DISABLE` 10), `adviser_name_bn`, `adviser_name_en`, `adviser_greeting_bn`, `adviser_greeting_en`.
  - `AdviserSettings::DEFAULTS` (status off; names `আভা` / `Abha`; greetings `আমি আভা, সাগ্লোর AI স্কিনকেয়ার অ্যাডভাইজার। আপনার ত্বক বা চুলের জন্য কী খুঁজছেন?` / `I'm Abha, Suglow's AI skincare adviser. What are you looking for today?`); `AdviserSettings::all(): array` (one read of the group, over the defaults; an empty saved value falls back to its default); `AdviserSettings::status(array $info): int`; `AdviserSettings::forStorefront(array $info): array` (the five keys, defaults filled, tolerant of nulls and missing keys).
  - `SettingService::list()` merges `AdviserSettings::all()`; `SettingResource` spreads `AdviserSettings::forStorefront($this->info)`.
  - Admin, all behind `permission:settings`: `GET admin/adviser` → `{"data": {"settings": {...five keys}, "figures": AdviserEvents::figures()}}`; `PUT|PATCH admin/adviser` (`AdviserRequest`: status in 5/10; names required, string, max 30; greetings required, string, max 200) → the same shape; `GET admin/adviser/probe?seconds=N` with `throttle:6,1,adviser-probe` → `{"data": {"asked": int, "waited_ms": int}}`, `seconds` clamped to 0..40, the wait done by `Waiter::wait(int $seconds): void` (container-resolved, so tests swap it).

- [ ] **Step 1: Write the failing tests**

```php
// AdviserSettingsTest
test_an_install_that_never_saved_the_group_is_off          // forStorefront([])['adviser_status'] === Activity::DISABLE; names আভা / Abha
test_null_values_from_the_settings_table_fall_back         // array_fill_keys(keys, null) → defaults, no notice
test_the_storefront_settings_carry_the_five_keys           // GET /api/frontend/setting
test_reading_twice_in_one_request_is_safe                  // the single-use group handle: two all() calls agree
// AdviserAdminTest
test_staff_with_settings_can_read_and_save                 // PUT then GET returns the saved name; storefront settings show it
test_staff_without_settings_and_customers_are_refused      // 403, never 200
test_a_name_longer_than_30_or_an_empty_greeting_is_a_422
test_saving_clears_the_public_cache                        // storefront setting changes on the next anonymous request
test_the_probe_waits_what_was_asked_and_never_more_than_40 // fake Waiter records 40 for seconds=999, 0 for seconds=-3
test_the_probe_is_staff_only
```

- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.** The admin controller follows `Admin\CookiesController`; alias the frontend controller as `FrontendAdviserController` in `routes/api.php`.
- [ ] **Step 4: Run** `--filter "Adviser|BrandArt|CookiePopup|ThrottleBuckets|AdminRoute|Staff"` and the admin route-coverage test. Expected: PASS.
- [ ] **Step 5: Checkpoint.**

### Task 7: The admin page "AI Helper"

**Files:**
- Create: `database/migrations/2026_12_05_000002_add_ai_helper_menu.php`, `resources/js/router/modules/adviserRoutes.js`, `resources/js/components/admin/adviser/AdviserComponent.vue`, `resources/js/store/modules/adviser.js`
- Modify: `database/seeders/MenuTableSeeder.php` (a row after Settings, line 518), `resources/js/router/index.js`, `resources/js/store/adminModules.js`, `resources/js/languages/{en,bn,ar}.json` (text inserts)
- Test: `tests/Feature/Adviser/AiHelperMenuTest.php`, `tests/js/adviserAdminPage.test.js`

**Interfaces:**
- Consumes: the three admin endpoints of Task 6.
- Produces: sidebar row `name` AI Helper, `language` `ai_helper`, `url` `ai-helper`, icon `lab lab-line-chat`, priority 99, parent = the parent of the `settings` row; route `/admin/ai-helper`, name `admin.aiHelper`, `meta: {isFrontend: false, auth: true, permissionUrl: "settings", breadcrumb: "ai_helper"}`; store module `adviser` with actions `show`, `save(payload)`, `probe(seconds)`; language keys `menu.ai_helper` and a top-level `adviser_admin` section.

The page, top to bottom: the switch with one line under it ("Off: customers see nothing new"); her name in Bangla and English; the greeting in both; Save; the figures table (eight rows, columns Today / 7 days / 30 days); the probe box (a seconds field starting at 30, a "Run test" button, the measured time, and one plain sentence saying what a cut-off means). No native date inputs; icons checked against the Iconly missing-glyph list (Font Awesome where blank).

- [ ] **Step 1: Write the failing tests**

```php
// AiHelperMenuTest, shaped like CustomerSearchesMenuTest
test_the_menu_entry_sits_beside_settings; test_running_the_migration_twice_adds_one_row;
test_the_migration_does_nothing_on_an_unseeded_database
```
```js
// adviserAdminPage.test.js
// the route file declares path "/admin/ai-helper" with permissionUrl "settings";
// adminModules registers `adviser`; en/bn/ar each contain "ai_helper" under menu and an "adviser_admin" section
// with the same key names; the page uses no <input type="date"> and no `d-block`
```

- [ ] **Step 2: Run** PHPUnit filter and `node --test tests/js/adviserAdminPage.test.js tests/js/adminMenuRoutes.test.js`. Expected: FAIL.
- [ ] **Step 3: Implement** migration, seeder row, route, store module, page, language keys.
- [ ] **Step 4: Run** the same commands plus `tests/js/adminSectionsAudit.test.js`. Expected: PASS.
- [ ] **Step 5: Checkpoint.**

### Task 8: Storefront adviser services (no DOM)

**Files:**
- Create under `resources/js/services/adviser/`: `adviserGate.js`, `adviserMoods.js`, `adviserQuiz.js`, `adviserMemory.js`, `adviserApi.js`, `adviserContact.js`
- Create: `resources/js/services/cardCartLine.js`
- Modify: `resources/js/components/frontend/components/ProductListComponent.vue:222-267` (delegate to the service), the two tests that load that component with stubbed imports (`tests/js/cardCartLine.test.js`, `tests/js/productCardBuyNow.test.js`) so the stub resolves `cardCartLine`
- Test: `tests/js/adviserGate.test.js`, `adviserMoods.test.js`, `adviserQuiz.test.js`, `adviserMemory.test.js`, `adviserPayload.test.js`

**Interfaces:**
- Produces:
  - `cardCartLine.js`: `cardCartLine(product)` (the body of today's `cartLine`, unchanged) and `cartErrorKey(err)` (`message.maximum_quantity` / `message.stock_out` / `message.something_went_wrong`).
  - `adviserGate.js`: `adviserOn(setting)`; `hiddenOnRoute(routeName)`; `hiddenOnPath(pathname)` for the tick before the router has matched (`/checkout`, `/account/order-details`, `/rate/`, the auth paths: read the real paths from `frontendRoutes.js` and `authRoutes.js`); `showLauncher({setting, route, pathname, isFrontend})`.
  - `adviserMoods.js`: `createMoods({now, reduced})` → `{state(), send(event)}`; events `open`, `key`, `sent`, `waiting`, `answer(mood)`, `added`, `offline`, `tick`; `state()` returns `{pose, loop, still, tick}`. Rules from the design's situations table: `open` plays `hello` once then `idle` loops; `key` → `noting` loop until 1500 ms after the last key; `sent` → gold tick flag for one beat; `waiting` → `thinking` loop; `answer('found')` once then idle; `answer('handover')` and `answer('caring')` once then hold their still; `added` → `celebrate` once; `offline` → `oops` still; `reduced` → stills only for every pose. One pose at a time.
  - `adviserQuiz.js`: `SKIN_TYPES`, `SKIN_CONCERNS` (label key → registry slug: acne → `acne`, dark spots and dullness → `brightening`, dryness → `hydration`, oil and pores → `oil-control`, redness → `soothing`, fine lines → `anti-aging`), `HAIR_CONCERNS`, `BUDGETS` (`1000`, `2500`, `5000`, `0`), `FIND_TYPES`; `routineQuery(answers)` and `findQuery(answers)` return plain param objects (`concern` joined with a dot, at most two, `budget` omitted when 0); `addAllPlan(steps)` → `{add: [product], open: [product]}` (first product of each step; variations go to `open`; out-of-stock skipped).
  - `adviserMemory.js`: `createMemory(storage, now)` → `load()` (at most 30 messages, none older than 24 h), `save(messages)`, `teaserDue()` / `teaserShown()` (once per calendar day), `noticeSeen()` / `markNotice()`. Every method survives a storage that throws.
  - `adviserApi.js`: `routine(params)`, `find(params)`, `search(term)` (`frontend/product` with the same parameters the storefront search box sends, limit 8), `event(name)` (posts `{event: name}` and swallows every error).
  - `adviserContact.js`: `contactNumbers(setting)` → `{whatsapp, call, display}` with the fallbacks `OrderHelpComponent.vue` uses; `whatsappLink(setting, text)`; no route or URL parameter anywhere.

- [ ] **Step 1: Write the failing tests** (each assertion below is one `test()`)

```js
// adviserGate
adviserOn(undefined) === false; adviserOn({adviser_status: 5}) === true; adviserOn({adviser_status: "5"}) === true; adviserOn({adviser_status: 10}) === false
hiddenOnRoute('frontend.checkout.cartList') && hiddenOnRoute('frontend.checkout.payment') && hiddenOnRoute('frontend.account.orderDetails') && hiddenOnRoute('auth.login') && hiddenOnRoute('frontend.rate')
!hiddenOnRoute('frontend.home') && !hiddenOnRoute('frontend.product.details') && !hiddenOnRoute('frontend.account.overview')
showLauncher({setting: on, route: {name: undefined, matched: []}, pathname: '/checkout', isFrontend: true}) === false   // blank first tick
showLauncher({setting: on, route: {name: undefined, matched: []}, pathname: '/', isFrontend: true}) === true
showLauncher({setting: on, route: home, pathname: '/', isFrontend: false}) === false
// adviserMoods (a fake clock)
open → hello once → idle loop; key,key → noting; +1499 ms still noting; +1500 ms idle; sent sets tick then clears;
waiting → thinking; answer('found') → found then idle; answer('handover') holds handover still; added → celebrate then idle;
offline → oops still; with reduced: true every state has still === true and no clip
// adviserQuiz
routineQuery({kind:'skin', skin:'oily', concerns:['acne','brightening','hydration'], budget:2500}) deep-equals {kind:'skin', skin:'oily', concern:'acne.brightening', budget:2500}
routineQuery({..., budget:0}) has no budget key; addAllPlan puts a has_variations pick in `open`, a stock 0 pick nowhere
// adviserMemory
31 saved → 30 loaded; a 25-hour-old message is dropped; a storage whose getItem/setItem throw: load() === [], save() does not throw, teaserDue() true once then false
// adviserPayload
cardCartLine(p) deep-equals ProductListComponent's cartLine(p) for a plain product, an offer product and a null-stock product;
the body event() sends has the single key `event`; no file under services/adviser or components/frontend/adviser contains "fullPath", "location.href" or "pathname" in a payload or wa.me text
```

- [ ] **Step 2: Run** `node --test tests/js/adviser*.test.js`. Expected: FAIL, modules missing.
- [ ] **Step 3: Implement** the services; move `cartLine` and the error mapping into `cardCartLine.js` and delegate from `ProductListComponent`.
- [ ] **Step 4: Run** `npm test`. Expected: all PASS, the existing card tests included.
- [ ] **Step 5: Checkpoint.**

### Task 9: The launcher

**Files:**
- Create: `resources/js/components/frontend/adviser/AdviserLauncherComponent.vue`
- Modify: `resources/js/components/DefaultComponent.vue:12-36` (mount after `<FrontendCookiesComponent />`), `resources/js/languages/{en,bn,ar}.json` (a top-level `adviser` section)
- Test: `tests/js/adviserLauncher.test.js`

**Interfaces:**
- Consumes: `adviserGate`, `adviserArt`, `adviserMemory`, `adviserApi.event`.
- Produces: `<AdviserLauncherComponent />`: nothing rendered unless `showLauncher(...)`; a fixed-size button (56 / 64 px, `z-20`, bottom offset `calc(84px + env(safe-area-inset-bottom))` on phones and above the product page's sticky buy bar there) whose picture is requested only after the window `load` event; the teaser bubble at most once a day, dismissable; on first tap (prefetch on `touchstart` / `mouseenter`) it loads `defineAsyncComponent(() => import("./AdviserPanelComponent.vue"))` and opens it; emits nothing upward. Motion is CSS only and off under `prefers-reduced-motion`.

- [ ] **Step 1: Write the failing tests**

```js
// the launcher source has no static import of AdviserPanelComponent and one dynamic import("./AdviserPanelComponent.vue")
// DefaultComponent imports AdviserLauncherComponent statically and places it after <FrontendCookiesComponent />, inside the frontend block
// the launcher source references no clip (.mp4) and no adviserMoods import: panel-only code stays out of the main bundle
// en, bn and ar each have an "adviser" section with identical key names; bn values contain Bangla script; none contains "doctor"/"ডাক্তার" as a title for her
// the image has width and height attributes (no layout shift)
```

- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement** the launcher, the mount, the language section (all panel strings of Task 10 go in now, so the key list is written once).
- [ ] **Step 4: Run** `npm test`. Expected: PASS.
- [ ] **Step 5: Checkpoint.**

### Task 10: The panel

**Files:**
- Create under `resources/js/components/frontend/adviser/`: `AdviserPanelComponent.vue` (shell, messages, footer, flows), `AdviserPortraitComponent.vue` (framed clip or still), `AdviserProductCardComponent.vue` (compact row card)
- Test: `tests/js/adviserPanel.test.js`

**Interfaces:**
- Consumes: every Task 8 service, `adviserArt`, the Vuex `frontendCart/lists` action, `pixelService.addToCart`, `frontendSetting/lists`, `alertService`.
- Produces: the async chunk the launcher loads. Props: `open` (Boolean). Emits: `close`.

Behaviour, in the order a shopper meets it:
1. **Header:** portrait (72 px frame with its own blush background), her name by site language, an "AI" label, close. The portrait stays visible when the phone keyboard is open.
2. **Welcome:** the greeting from settings, then chips: Skin routine, Hair routine, Find a product, Fashion (a link to `frontend.fashion`, shown only when the storefront category tree holds the slug `fashion`: the same test as `FrontendNavBarComponent.hasFashion`, read from the same store getter).
3. **Skin routine:** skin type → up to two concerns (a "Done" chip after the first) → budget → `adviserApi.routine` → a result message: four steps, each one pick with "2 more" that unfolds, the total, a line when `within_budget` is false or a step has `fits: false` ("This one is a little over your budget; it is the lowest price we have"), "Add all to cart", and each step's "See more" link. An empty step says so and keeps its link.
4. **Hair routine** and **Find a product** follow the same pattern with their own chips.
5. **Typed text:** `adviserApi.search`, up to eight cards; none found → the handover message with the two contact buttons.
6. **Cards:** photo, name, price (offer price with the old one struck), stock line, Add to Cart and Buy Now through `cardCartLine` and `frontendCart/lists` with `pixelService.addToCart(product, 1)` after a successful add; a product with variations shows "Choose options" and opens its page; a tap on the photo or name opens the product page and counts `card_opened`.
7. **Add all:** `addAllPlan`; a guard flag so a second tap does nothing while the first runs; one success message naming how many were added and which need options.
8. **Talk to a person:** WhatsApp and Call from `adviserContact`; the WhatsApp text is one fixed greeting line, never the page address; counts `hand_off`.
9. **Honesty line:** under the text box from the first focus on: AI adviser, not a doctor, chats are saved. No tick box.
10. **Moods:** `createMoods` drives the portrait; clips load as the design's loading rule says (`idle` and `hello` on open, `noting` on first focus, the rest on first need); a rejected `video.play()` switches that portrait to stills for the session.
11. **Memory:** messages saved through `adviserMemory` and restored on open; product cards are stored as the card data the server sent, and "Add to cart" on a restored card still goes through the cart's own stock rules.
12. **Counters:** `panel_opened` once per open, `quiz_started`, `quiz_finished`, `search_typed`, `add_to_cart`, `buy_now`.
13. **Layout:** phone bottom sheet 85% of the screen, desktop 380 by 600 px at the bottom right, above the cart drawer and bottom bar, below `z-50`; logical properties or `ltr:`/`rtl:` pairs so right-to-left holds; Escape and the backdrop close it; focus goes to the panel on open and back to the launcher on close.

- [ ] **Step 1: Write the failing tests** (source-level and method-level, loaded the way `cardCartLine.test.js` loads a component)

```js
// the card's add method dispatches "frontendCart/lists" with cardCartLine(product) and calls pixelService.addToCart(product, 1) only after it resolves
// a has_variations product never reaches the dispatch
// addAll called twice in a row dispatches each product once
// a rejected play() sets stillsOnly and the template then renders the <img>, not the <video>
// every <video> in the portrait has muted, playsinline and no controls attribute
// the WhatsApp link is built by adviserContact and the panel source contains no "$route.fullPath"
// the header template contains the AI label key and the honesty key appears under the text box
// every $t("adviser....") key used in the three components exists in en.json
```

- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement** the three components.
- [ ] **Step 4: Run** `npm test` and `npm run build`. Expected: PASS; the build output has a separate chunk for the panel.
- [ ] **Step 5: Checkpoint.**

### Task 11: Real-browser check and page speed

**Files:** none in the project (harness files in `%TEMP%`; a temporary `.claude/launch.json` entry, removed afterwards).

- [ ] **Step 1:** Storefront browser harness with the mocked API (memory note "Storefront browser harness"): fixtures for settings (switch on), routine, find, search.
- [ ] **Step 2:** Phone (375 by 812) and desktop: launcher clear of the bottom bar, the cart button, the product page's sticky bar and the cookie popup; hidden on cart, checkout, order details, sign-in and `/rate`; panel opens, each flow ends in cards, Add to Cart changes the cart count, "Add all" works, the keyboard leaves the portrait visible; Bangla, English and right-to-left.
- [ ] **Step 3:** Network panel: no panel chunk and no `.mp4` before the first tap; the launcher picture after `load`.
- [ ] **Step 4:** Page speed before and after with the existing harness (memory note "PageSpeed: HOME-SPEED"): first paint unchanged, CLS 0.
- [ ] **Step 5:** Fix what the browser shows, re-run `npm test` and the PHPUnit adviser filter, screenshot the result for the owner.

### Task 12: Release

- [ ] **Step 1:** Full PHPUnit run and `npm test`; restore `public/llms.txt` if PHPUnit rewrote it.
- [ ] **Step 2:** `npm run build`, then `make-zip.ps1` as the memory note "Deploy hand-off format" describes (zip verified, only the newest zip in the root).
- [ ] **Step 3:** `DEPLOY-MASCOT-STAGE-1-2026-12-05.md` in the house style, and the old-style SSH block in chat. The deploy runs `migrate`. After it: Admin → AI Helper → type her name, switch on, run the probe once at 30 s and tell me the number.
- [ ] **Step 4:** Update the memory note `mascot-ai-adviser` (stage 1 built, zip name, what is still the owner's to decide).
