# Customer Follow-up Page Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An admin page that lists customers who have not bought in 7 / 14 / 30 days (and the regulars), with call/WhatsApp links, call notes, Excel export, and a group picker in the Customer Message SMS tool.

**Architecture:** One shared "purchase" rule on `Order`; a `CustomerFollowUpService` that joins a per-customer purchase aggregate onto `users` and answers list / summary / ids-for-SMS; a thin controller + resources; a notes table; the SMS campaign service takes an `audience`. Vue side: one page component, one note modal, one Vuex module, one route module, a select and a query-param hook in Customer Message.

**Tech Stack:** Laravel 12 (sanctum, spatie/permission, maatwebsite/excel), Vue 3 + Vuex + vue-router (Vite build), PHPUnit on in-memory sqlite, `node --test` for JS.

**Spec:** `docs/superpowers/specs/2026-10-24-customer-follow-up-design.md`

## Global Constraints

- No new composer or npm packages (the host lacks ext-sodium; see `composer.json`).
- Every `/api/admin` route must declare a `permission:` middleware in its controller's `middleware()` (`tests/Feature/AdminAccessTest::test_every_admin_route_declares_a_permission`). This feature uses `permission:customers` everywhere.
- Queries must run on MySQL and sqlite: compute cut-off dates in PHP, use `SUM(CASE WHEN … THEN 1 ELSE 0 END)` for conditional counts, no `DATEDIFF`/`NOW()`.
- Never run `php artisan migrate` locally: the local `.env` points at the production database. Tests migrate the in-memory sqlite themselves.
- Never run `npm run build` while PHPUnit is running (two tests read `public/build/manifest.json`).
- Do not commit: the owner commits the whole tree. Commit steps are omitted on purpose.
- PHP is Herd's: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\X.php"`.
- Labels go in `resources/js/languages/en.json` only (precedent: Customer Message added no `bn.json` keys; the admin runs in English).
- Exclusions everywhere: `username = 'default-customer'` (the Walking Customer), `status != ACTIVE`, non-Customer roles.
- Group names, exactly: `lapsed_7`, `lapsed_14`, `lapsed_30`, `regular`; SMS audience adds `all`.
- Cut-off for `N` days = `now()->startOfDay()->subDays(N)` in `config('app.timezone')`; "lapsed_N" = `last_purchase_at < cutoff(N)`; "regular" = `recent_count >= 2` where recent = `order_datetime >= cutoff(30)`.

## Review Focus

- A phone stored with spaces, dashes or a leading zero (`+880` / `017-09 786330`) must give `dial = 8801709786330`; the WhatsApp link is built only from `dial`. (Task 1 test `test_dial_strips_everything_but_digits_and_the_leading_zero`.)
- A customer whose only order is cancelled, rejected or an abandoned checkout is in no lapsed group and is counted as never bought. (Task 1 test `test_cancelled_rejected_and_abandoned_orders_are_not_purchases`.)
- A purchase made 7 days ago at 10:00 is *not* lapsed_7 today (the cut-off is midnight 7 days back); one at 23:00 eight days ago is. (Task 1 test `test_the_cutoff_is_midnight_n_days_back`.)
- A missing or unknown `group`, an empty note, or a 1,001-character note must answer 422, never 500. (Task 2 tests `test_an_unknown_group_is_refused`, `test_a_note_must_be_between_1_and_1000_characters`.)
- An SMS audience of `lapsed_30` must still dedupe shared phone numbers (a web account and a POS guest with the same number get one SMS) and skip no-phone customers. (Task 4 test `test_a_group_audience_still_lists_each_phone_once`.)

---

### Task 1: Purchase rule, dial helper and the follow-up query service

**Files:**
- Modify: `app/Models/Order.php` (after `scopeCountedAsSale`)
- Create: `app/Enums/FollowUpGroup.php`
- Create: `app/Support/PhoneDial.php`
- Modify: `app/Services/SmsCampaignService.php:209-219` (`normalisePhone` delegates to `PhoneDial`)
- Create: `app/Services/CustomerFollowUpService.php`
- Test: `tests/Feature/CustomerFollowUpServiceTest.php`

**Interfaces:**
- Consumes: `Order` columns `user_id, order_type, payment_status, status, active, total, order_datetime`; enums `OrderType::POS`, `PaymentStatus::PAID`, `OrderStatus::CANCELED/REJECTED`, `Ask::YES`, `Role::CUSTOMER`, `Status::ACTIVE`.
- Produces:
  - `Order::scopePurchase($query)` — POS: `payment_status = PAID`; otherwise `active = YES`; both: `status NOT IN (CANCELED, REJECTED)`.
  - `interface FollowUpGroup { const LAPSED_7 = 'lapsed_7'; const LAPSED_14 = 'lapsed_14'; const LAPSED_30 = 'lapsed_30'; const REGULAR = 'regular'; const ALL = [...the four]; const DAYS = ['lapsed_7' => 7, 'lapsed_14' => 14, 'lapsed_30' => 30]; }`
  - `PhoneDial::digits(?string $countryCode, ?string $phone): string` — country-code digits + local digits with leading zeros dropped (when a code exists); `''` when there is no phone.
  - `CustomerFollowUpService`:
    - `public static function cutoff(int $days): \Carbon\Carbon`
    - `public function query(string $group, ?string $search = null): \Illuminate\Database\Eloquent\Builder` — `users` in scope, left-joined to the purchase aggregate, selecting `users.*`, `last_purchase_at`, `purchase_count`, `purchase_total`, `recent_count`, filtered and sorted for `$group`.
    - `public function list(string $group, ?string $search, int $perPage)` — `query()->paginate($perPage)` then `withLastContact()` on the items.
    - `public function all(string $group, ?string $search): \Illuminate\Support\Collection` — every row, decorated (for export).
    - `public function summary(): array` — `['lapsed_7' => int, 'lapsed_14' => int, 'lapsed_30' => int, 'regular' => int, 'never_bought' => int]`.
    - `public function customerIds(string $group): \Illuminate\Database\Query\Builder` — a query selecting `users.id` for `$group` (for `whereIn`).
    - `public function withLastContact(\Illuminate\Support\Collection $users): void` — sets `$user->last_note` (`CustomerFollowUpNote` or null; Task 2 creates the model, so this task stubs it as `null` until then) and `$user->last_sms_at` (`max(created_at)` of `sms_campaign_recipients` with `status = SENT` for that `user_id`, or null).

- [ ] **Step 1: Write the failing tests**

`tests/Feature/CustomerFollowUpServiceTest.php` (RefreshDatabase; create roles as `SmsCampaignTest::setUp` does; helpers `customer(string $name, string $phone, array $extra = [])` and `order(User $u, string $when, array $extra = [])` building `Order::create([...])` as `tests/Feature/CustomerDataTest.php:84-88` does, with `order_datetime => Carbon::parse($when)`). Tests:

```php
public function test_a_paid_pos_sale_and_an_active_online_order_are_purchases(): void
// POS: order_type POS, payment_status PAID, status DELIVERED  -> purchase
// Online: order_type DELIVERY, active YES, payment_status UNPAID, status PENDING -> purchase
// assert Order::purchase()->count() === 2

public function test_cancelled_rejected_and_abandoned_orders_are_not_purchases(): void
// cancelled online, rejected POS (paid), online with active NO -> Order::purchase()->count() === 0
// and summary()['never_bought'] === 1 for that customer, summary()['lapsed_30'] === 0

public function test_lapsed_groups_nest_by_days_since_last_purchase(): void
// A bought 3 days ago, B 10 days ago, C 20 days ago, D 45 days ago
// ids in query('lapsed_7') === [D, C, B]; 'lapsed_14' === [D, C]; 'lapsed_30' === [D]

public function test_the_cutoff_is_midnight_n_days_back(): void
// Carbon::setTestNow('2026-10-24 15:00:00');  E bought '2026-10-17 10:00' -> not in lapsed_7; F bought '2026-10-16 23:00' -> in lapsed_7

public function test_regular_means_two_purchases_in_thirty_days(): void
// G: 2 purchases 5 and 20 days ago -> regular; H: 1 purchase 2 days ago -> not; I: 2 purchases 31 and 40 days ago -> not
// query('regular') ids === [G]; row G has recent_count 2, purchase_count 2

public function test_walking_customer_staff_and_inactive_customers_are_left_out(): void
// username default-customer with a 40-day-old sale; a Manager with one; an INACTIVE customer with one -> lapsed_30 empty, summary all zeros

public function test_rows_carry_totals_last_purchase_and_last_sms(): void
// J: POS 500 (40 days ago) + online 1095 (35 days ago); an sms_campaign_recipient SENT for J created 3 days ago
// row: purchase_count 2, purchase_total 1595.0, last_purchase_at date == 35 days ago, last_sms_at == 3 days ago (after withLastContact)

public function test_search_matches_name_or_phone(): void
// 'Rina' and 'Mina' both lapsed_30; search 'rin' -> [Rina]; search '01811' (Mina's phone) -> [Mina]

public function test_dial_strips_everything_but_digits_and_the_leading_zero(): void
// PhoneDial::digits('+880', '017-09 786330') === '8801709786330'; digits(null, '01709786330') === '01709786330'; digits('+880', null) === ''
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\CustomerFollowUpServiceTest.php"`
Expected: errors — class `App\Services\CustomerFollowUpService` / `App\Support\PhoneDial` not found.

- [ ] **Step 3: Implement `Order::scopePurchase`, `FollowUpGroup`, `PhoneDial`, and point `SmsCampaignService::normalisePhone` at `PhoneDial::digits`**

- [ ] **Step 4: Implement `CustomerFollowUpService`**

The aggregate is a `DB::table('orders')` subquery (`selectRaw`) grouped by `user_id`, filtered by the same conditions as `scopePurchase` (write them once as a closure applied to both the Eloquent scope and the query-builder subquery, or build the subquery from `Order::purchase()->toBase()`); columns `MAX(order_datetime) AS last_purchase_at`, `COUNT(*) AS purchase_count`, `SUM(total) AS purchase_total`, `SUM(CASE WHEN order_datetime >= ? THEN 1 ELSE 0 END) AS recent_count` with the 30-day cut-off bound. `leftJoinSub($aggregate, 'p', 'p.user_id', '=', 'users.id')`. Scope: `->role(Role::CUSTOMER)->where('users.status', Status::ACTIVE)->where('users.username', '!=', 'default-customer')`. Group filters and sort order per Global Constraints and the spec (lapsed: `last_purchase_at ASC`; regular: `recent_count DESC, last_purchase_at DESC`). `summary()` runs one base query per group count plus `never_bought` (`whereNull('p.user_id')`). Dates compare as `'Y-m-d H:i:s'` strings.

- [ ] **Step 5: Run the tests to verify they pass**

Run: the same command. Expected: `OK (9 tests, …)`.

- [ ] **Step 6: Run the SMS campaign tests to prove the dial refactor changed nothing**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\SmsCampaignTest.php"`
Expected: OK.

---

### Task 2: Notes table, API, resources and Excel export

**Files:**
- Create: `database/migrations/2026_10_24_000001_create_customer_follow_up_notes_table.php`
- Create: `app/Enums/FollowUpChannel.php`
- Create: `app/Models/CustomerFollowUpNote.php`
- Modify: `app/Services/CustomerFollowUpService.php` (`withLastContact` loads the real last note; add `notes(User $customer)` and `addNote(User $customer, User $author, int $channel, string $note)`)
- Create: `app/Http/Requests/CustomerFollowUpListRequest.php`, `app/Http/Requests/CustomerFollowUpNoteRequest.php`
- Create: `app/Http/Resources/CustomerFollowUpResource.php`, `app/Http/Resources/CustomerFollowUpNoteResource.php`
- Create: `app/Http/Exports/CustomerFollowUpExport.php` (namespace `App\Exports`, beside `CustomerExport.php`)
- Create: `app/Http/Controllers/Admin/CustomerFollowUpController.php`
- Modify: `routes/api.php` (after the `customer-message` group, ~line 668)
- Test: `tests/Feature/CustomerFollowUpApiTest.php`

**Interfaces:**
- Consumes: Task 1's service and `FollowUpGroup`; `PaginateRequest` (`per_page`, `page`); `AppLibrary::date()`, `AppLibrary::currencyAmountFormat()`; `EnsureStaff` + `permission:customers`.
- Produces:
  - `interface FollowUpChannel { const CALL = 1; const WHATSAPP = 2; const SMS = 3; const OTHER = 4; const ALL = [1, 2, 3, 4]; }`
  - Table `customer_follow_up_notes`: `id`, `user_id` FK users cascade, `author_id` FK users nullOnDelete, `channel` unsignedTinyInteger default 1, `note` text, timestamps, index `(user_id, created_at)`.
  - `CustomerFollowUpNote` (`$fillable = ['user_id','author_id','channel','note']`; `customer()` and `author()` BelongsTo).
  - `CustomerFollowUpListRequest extends PaginateRequest`: `group` required, `Rule::in(FollowUpGroup::ALL)`; `search` nullable string max 100.
  - `CustomerFollowUpNoteRequest`: `note` required string min 1 max 1000; `channel` required integer `Rule::in(FollowUpChannel::ALL)`.
  - `CustomerFollowUpResource` → `id, name, phone, country_code, dial, is_guest (int), last_purchase_at (AppLibrary::date or null), days_since (int or null), purchase_count (int), purchase_total (currencyAmountFormat), last_note ({note, channel, created_at (date), by (author name or '')} or null), last_sms_at (date or null)`.
  - `CustomerFollowUpNoteResource` → `id, note, channel, created_at (AppLibrary::date), by`.
  - Routes (all `permission:customers`, inside the admin group):
    - `GET  admin/customer-follow-up`                 → `index(CustomerFollowUpListRequest)` → paginated `CustomerFollowUpResource` collection
    - `GET  admin/customer-follow-up/summary`         → `summary()` → `['data' => [...summary array]]`
    - `GET  admin/customer-follow-up/export`          → `export(CustomerFollowUpListRequest)` → `Excel::download(new CustomerFollowUpExport($service, $request), 'Customer-Follow-up.xlsx')`
    - `GET  admin/customer-follow-up/notes/{customer}` → `notes(User $customer)` → note collection, newest first
    - `POST admin/customer-follow-up/notes/{customer}` → `storeNote(CustomerFollowUpNoteRequest, User $customer)` → the new note, 201
  - Export headings: Name, Phone, Last purchase, Days since, Purchases, Spent, Last note, Last SMS — rows in the same order as the page.

- [ ] **Step 1: Write the failing tests**

`tests/Feature/CustomerFollowUpApiTest.php` (RefreshDatabase; roles as before; `Permission::findOrCreate('customers', 'sanctum')` granted to a Manager user; `Sanctum::actingAs($manager)`; the same `customer()` / `order()` helpers as Task 1):

```php
public function test_the_list_returns_the_group_with_contact_fields(): void
// K bought 40 days ago (POS 500), note by manager "called, will order Friday" channel CALL
// GET /api/admin/customer-follow-up?group=lapsed_30&paginate=1&per_page=10 -> 200
// json data[0]: name K, dial '880…', days_since 40, purchase_count 1, purchase_total contains '500', last_note.note 'called, will order Friday', last_note.by manager name

public function test_summary_counts_every_group(): void  // -> ['data' => [lapsed_7 =>…, …, never_bought => …]]

public function test_an_unknown_group_is_refused(): void   // ?group=lapsed_90 -> 422; no group -> 422

public function test_a_note_is_stored_with_its_author_and_listed_newest_first(): void
// POST notes/{K} {note: 'no answer', channel: 2} -> 201; POST again 'will visit' channel 1
// GET notes/{K} -> [0].note 'will visit', [1].note 'no answer', [0].by == manager name

public function test_a_note_must_be_between_1_and_1000_characters(): void  // '' -> 422; str_repeat('x', 1001) -> 422; channel 9 -> 422

public function test_a_customer_token_cannot_reach_the_follow_up_api(): void  // Sanctum::actingAs(customer) -> GET list 403, POST note 403

public function test_the_export_has_the_same_rows_as_the_page(): void
// (new CustomerFollowUpExport($service, $request-with-group-lapsed_30))->collection() has one row [K, '+880…', date, 40, 1, '…500…', 'called, will order Friday', '']
// headings() === the eight headings above
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\CustomerFollowUpApiTest.php"`
Expected: 404s / class-not-found errors.

- [ ] **Step 3: Write the migration, enum and model; make `withLastContact` load the latest note per customer in one query**

Latest note per user for the page's ids: `CustomerFollowUpNote::whereIn('user_id', $ids)->orderBy('id', 'desc')->get()->unique('user_id')` (page-sized, fine).

- [ ] **Step 4: Write the requests, resources, export, controller and routes**

Controller `middleware()`: `[new Middleware('permission:customers')]` (all methods). `storeNote` uses `$request->user()` as author. `days_since` = `Carbon::parse($last)->startOfDay()->diffInDays(now()->startOfDay())`.

- [ ] **Step 5: Run the tests to verify they pass**

Run: the same command. Expected: `OK (7 tests, …)`.

- [ ] **Step 6: Run the access and route tests**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\AdminAccessTest.php tests\Feature\RouteActionsTest.php"`
Expected: OK (every new route declares `permission:customers`).

---

### Task 3: Menu entry (migration + seeder) and labels

**Files:**
- Create: `database/migrations/2026_10_24_000003_add_customer_follow_up_menu.php`
- Modify: `database/seeders/MenuTableSeeder.php:280-289` (add a row after Customers)
- Modify: `resources/js/languages/en.json` (`menu.customer_follow_up`, new `label.*` and `button.*` keys listed below)
- Test: `tests/Feature/CustomerFollowUpMenuTest.php`

**Interfaces:**
- Produces: menu row `name 'Customer Follow-up', language 'customer_follow_up', url 'customer-follow-up', icon 'lab lab-line-cunstomers' (the seeder's Customers icon; confirm `.lab-line-cunstomers:before` exists in `public/themes/default/fonts/iconly/iconly.css`, else use `lab lab-line-user`), parent = the Customers menu's parent, type MenuType::BACKEND, priority 102, status 1`.
- Labels (en.json): `menu.customer_follow_up: "Customer Follow-up"`; `label.follow_up_lapsed_7: "7 days"`, `label.follow_up_lapsed_14: "14 days"`, `label.follow_up_lapsed_30: "30 days"`, `label.follow_up_regular: "Regular"`, `label.never_bought: "Never bought"`, `label.last_purchase: "Last purchase"`, `label.days_since: "Days"`, `label.purchases: "Purchases"`, `label.spent: "Spent"`, `label.last_note: "Last note"`, `label.last_sms: "Last SMS"`, `label.follow_up_note: "Follow-up note"`, `label.channel: "Reached by"`, `label.channel_call: "Call"`, `label.channel_whatsapp: "WhatsApp"`, `label.channel_sms: "SMS"`, `label.channel_other: "Other"`, `label.note_history: "Earlier notes"`, `label.no_notes_yet: "No notes yet"`, `label.search_name_or_phone: "Name or phone"`, `label.audience: "Send to"`, `label.audience_all: "All customers"`, `button.sms_this_group: "Send SMS to this group"`, `button.add_note: "Add note"`, `button.save_note: "Save note"`, `label.follow_up_hint: "Not bought in the last N days, but bought before. Longest gap first."`.

- [ ] **Step 1: Write the failing test**

Model it on `SmsCampaignTest::test_the_menu_entry_reaches_the_sidebar_above_customers` (lines ~250-311: it seeds the menu rows, runs the migration's `up()`, and reads the sidebar through `MenuService`):

```php
public function test_the_menu_entry_sits_in_the_customers_section(): void
// after seeding + migration: a menu with url 'customer-follow-up' exists once, same parent as 'customers', priority 102, language 'customer_follow_up'

public function test_running_the_migration_twice_adds_one_row(): void

public function test_the_migration_does_nothing_on_an_unseeded_database(): void   // menus empty -> still empty
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\CustomerFollowUpMenuTest.php"`
Expected: FAIL — no such menu row.

- [ ] **Step 3: Write the migration (copy the structure of `2026_09_17_000004_create_sms_campaigns_table.php:55-80`, `down()` deletes the row) and the seeder row; add the en.json keys**

- [ ] **Step 4: Run the test to verify it passes**

Run: the same command. Expected: OK (3 tests).

---

### Task 4: SMS audience in the campaign service and API

**Files:**
- Create: `database/migrations/2026_10_24_000002_add_audience_to_sms_campaigns_table.php`
- Create: `app/Enums/SmsAudience.php`
- Modify: `app/Models/SmsCampaign.php` (`audience` in `$fillable` and `$casts`)
- Modify: `app/Services/SmsCampaignService.php:42-49, 52-63, 72-118`
- Modify: `app/Http/Requests/SmsCampaignRequest.php:14-22`
- Modify: `app/Http/Controllers/Admin/SmsCampaignController.php:47-54, 66-75`
- Modify: `app/Http/Resources/SmsCampaignResource.php:15-26`
- Test: `tests/Feature/SmsCampaignAudienceTest.php`

**Interfaces:**
- Consumes: `CustomerFollowUpService::customerIds(string $group)` (Task 1); `FollowUpGroup::ALL`.
- Produces:
  - `interface SmsAudience { const ALL = 'all'; const LIST = ['all', 'lapsed_7', 'lapsed_14', 'lapsed_30', 'regular']; }`
  - Column `sms_campaigns.audience` string(20) nullable (null reads as `all`).
  - `SmsCampaignService::recipientQuery(string $audience = SmsAudience::ALL)` — for a follow-up group adds `->whereIn('users.id', $followUp->customerIds($audience))`.
  - `SmsCampaignService::audienceSize(string $audience = SmsAudience::ALL): int`
  - `SmsCampaignService::create(string $message, ?string $title = null, string $audience = SmsAudience::ALL): SmsCampaign` — stores `audience`.
  - `SmsCampaignController::audience(Request $request)` reads `$request->query('audience', 'all')`, 422 when not in `SmsAudience::LIST`; `store()` passes `$request->input('audience', 'all')`.
  - `SmsCampaignRequest` rule: `'audience' => ['nullable', 'string', Rule::in(SmsAudience::LIST)]`.
  - `SmsCampaignResource` adds `'audience' => $this->audience ?? 'all'`.

- [ ] **Step 1: Write the failing tests**

`tests/Feature/SmsCampaignAudienceTest.php` (same helpers as `SmsCampaignTest`: roles, `customer()`, `fakeGateway()`; plus Task 1's `order()` helper):

```php
public function test_audience_size_counts_only_the_group(): void
// L lapsed 40 days, M bought yesterday, N never bought -> audienceSize('lapsed_30') === 1; audienceSize('all') === 3; audienceSize('regular') === 0

public function test_a_campaign_freezes_only_the_group_and_remembers_it(): void
// create('Hi {name}', null, 'lapsed_30') -> total_count 1, recipients phone == L's, campaign->audience === 'lapsed_30'; resource json has audience

public function test_a_group_audience_still_lists_each_phone_once(): void
// web account and POS guest with the same number, both lapsed 40 days; a lapsed customer with no phone -> audienceSize('lapsed_30') === 1; create(...)->total_count === 1

public function test_an_unknown_audience_is_refused_by_the_api(): void
// as Manager with permission customers: GET /api/admin/customer-message/audience?audience=vip -> 422; POST /api/admin/customer-message {message, audience: 'vip'} -> 422
// GET …/audience?audience=lapsed_7 -> 200 {total: n}

public function test_an_old_campaign_without_an_audience_reads_as_all(): void  // insert row with audience null -> resource audience 'all'
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\SmsCampaignAudienceTest.php"`
Expected: FAIL (argument count / unknown column `audience`).

- [ ] **Step 3: Write the migration, enum, model, service, request, controller and resource changes**

- [ ] **Step 4: Run the new and the existing campaign tests**

Run: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\SmsCampaignAudienceTest.php tests\Feature\SmsCampaignTest.php"`
Expected: OK.

---

### Task 5: The follow-up page (Vuex module, route, page, note modal)

**Files:**
- Create: `resources/js/store/modules/customerFollowUp.js`; register in `resources/js/store/index.js` next to `smsCampaign`
- Create: `resources/js/router/modules/customerFollowUpRoutes.js`; register in `resources/js/router/index.js:85` after `customerMessageRoutes`
- Create: `resources/js/components/admin/customerFollowUp/CustomerFollowUpComponent.vue`
- Create: `resources/js/components/admin/customerFollowUp/FollowUpNoteModal.vue`
- Test: `tests/js/customerFollowUp.test.js`

**Interfaces:**
- Consumes: Task 2's API and row fields; Task 3's labels; existing components `LoadingComponent`, `TableLimitComponent`, `PaginationBox`, `PaginationSMBox`, `PaginationTextComponent`, `PrintComponent`, `ExcelComponent`, `appService.requestHandler`, `appService.permissionChecker`.
- Produces:
  - Store `customerFollowUp`: state `lists, pagination, page, summary`; actions `lists(payload)` (`GET admin/customer-follow-up` + `requestHandler(payload)`, commits lists/page/pagination as `customer.js:46-70` does), `summary()` (`GET …/summary`, commits), `notes(id)` (`GET …/notes/${id}`), `saveNote({id, form})` (`POST …/notes/${id}`), `export(payload)` (`GET …/export` + query, `responseType: 'blob'`, as `customer.js:129-141`).
  - Route `{ path: "/admin/customer-follow-up", component, name: "admin.customerFollowUp", meta: { isFrontend: false, auth: true, permissionUrl: "customers", breadcrumb: "customer_follow_up" } }`.
  - `CustomerFollowUpComponent`: `data.props.search = { paginate: 1, page: 1, per_page: 10, group: 'lapsed_7', search: '' }`; tabs for the four groups showing `summary[group]` badges and the never-bought line; a search input + per-page + print + Excel + the SMS button (`<router-link :to="{ name: 'admin.customerMessage', query: { audience: props.search.group } }">`); the table columns in the spec's order; phone cell renders `<a :href="'tel:+' + row.dial">` with `lab lab-line-call-calling` and `<a :href="'https://wa.me/' + row.dial" target="_blank" rel="noopener">` with the same inline WhatsApp SVG `FrontendFooterComponent.vue` uses (`.footer-wa` block); the note button opens the modal with the row; `@saved` from the modal updates that row's `last_note` in place.
  - `FollowUpNoteModal` props `customer` (row object) and `show`; emits `close` and `saved(note)`; loads `notes(customer.id)` when opened; form `{ channel: 1, note: '' }`; channel radio/select over `FollowUpChannel` values 1–4 with the `label.channel_*` labels; history list below.

- [ ] **Step 1: Write the failing test**

`tests/js/customerFollowUp.test.js` — compile both SFC templates with `@vue/compiler-sfc` (`parse` + `compileTemplate`, as `tests/js/socialLinks.test.js:1-25` does) and assert:

```js
test('the follow-up page compiles and wires calls, WhatsApp, the four groups and the SMS hand-off', …)
// compiled.errors deep-equals []
// page source includes "'tel:+' + row.dial", "'https://wa.me/' + row.dial", "lapsed_7", "lapsed_14", "lapsed_30", "regular", "admin.customerMessage", "audience"
test('the note modal compiles and offers the four channels', …)   // errors [] ; source includes channel_call, channel_whatsapp, channel_sms, channel_other
test('the route and store are registered', …)                       // router/index.js includes customerFollowUpRoutes; store/index.js includes customerFollowUp
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `node --test tests/js/customerFollowUp.test.js`
Expected: FAIL — files not found.

- [ ] **Step 3: Write the store module, route module, registrations, page and modal**

Match the Customers page markup (`CustomerListComponent.vue`): `db-card`, `db-card-header`, `db-table`, filter slide-down optional (a plain search row is enough here).

- [ ] **Step 4: Run the test and the full JS suite**

Run: `npm test`
Expected: all pass (previous 162 + 3).

- [ ] **Step 5: Build and open the page**

Run: `npx vite build` (only when no PHPUnit run is in progress). Expected: `✓ built`. Then check the page renders in the admin through the browser harness or the live admin after deploy; at minimum confirm the chunk for `CustomerFollowUpComponent` exists in `public/build/manifest.json`.

---

### Task 6: Group picker in Customer Message

**Files:**
- Modify: `resources/js/store/modules/smsCampaign.js:24-26` (`audience: function (context, audience) { return axios.get("admin/customer-message/audience", { params: { audience } }); }`)
- Modify: `resources/js/components/admin/customerMessage/CustomerMessageComponent.vue` (template ~lines 10-30 and 57-65, 109-130; script 144-200, 232)
- Modify: `resources/js/languages/en.json` (`label.audience*` keys from Task 3 if not already there)
- Test: `tests/js/customerMessageAudience.test.js`

**Interfaces:**
- Consumes: Task 4's `?audience=` query and `audience` field; Task 3 labels.
- Produces: `form.audience` (default `'all'`, initialised from `this.$route.query.audience` when it is one of the five values); a `<select>` above the message with the five options; `loadAudience()` passes `form.audience` and is re-run on change; the "send" button label becomes `button.send` when the audience is not `all`; the history table gains a "Send to" column showing the group label (`audience_all` for `'all'`/null).

- [ ] **Step 1: Write the failing test**

```js
test('customer message compiles with the audience select and reads it from the route', …)
// compiled.errors []; source includes "$route.query.audience", "form.audience", "audience_all", "lapsed_30", "smsCampaign/audience"
```

- [ ] **Step 2: Run it to verify it fails**  — `node --test tests/js/customerMessageAudience.test.js`

- [ ] **Step 3: Make the template and script changes**

- [ ] **Step 4: Run `npm test`** — Expected: all pass.

---

### Task 7: Verification, release zip and hand-off

**Files:**
- Create: `DEPLOY-CUSTOMER-FOLLOW-UP-2026-10-24.md`
- Modify: memory `storefront-brand-art.md`? No — add a new memory `customer-follow-up-page.md` (project) and an index line in `MEMORY.md`.

- [ ] **Step 1: Full PHPUnit** — Run the whole suite in the background (`vendor\bin\phpunit`, ~6 min). Expected: OK, previous 802 + new tests.
- [ ] **Step 2: `npm test`** — Expected: all pass.
- [ ] **Step 3: `npx vite build`** after PHPUnit finishes — Expected: `✓ built`; note the new `app-*.js` name.
- [ ] **Step 4: Zip** — `powershell -File ./make-zip.ps1 -Name CUSTOMER-FOLLOW-UP-2026-10-24 -Extra DEPLOY-CUSTOMER-FOLLOW-UP-2026-10-24.md`; verify with `scripts/test-release.ps1 -Archive …`, `%TEMP%/suglow-speed/zipcheck.mjs`, and `%TEMP%/suglow-fcp/zipdiff.mjs` against `suglow-AUTH-ANIMATED-2026-10-24.zip` (expected delta: only this feature's files).
- [ ] **Step 5: Hand-off in Bengali** with the one-line and step-by-step SSH blocks **including `php artisan migrate --force`** after `composer dump-autoload`, and post-deploy checks: bundle name on `/`, `/api/admin/customer-follow-up/summary` answers when logged in (or: the menu shows "Customer Follow-up"), Customer Message shows the "Send to" select.
