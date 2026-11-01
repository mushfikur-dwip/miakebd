# POS split payment — implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let a till sale be paid by several methods at once (cash + card / MFS / other) with every taka posted to the right cash account, the receipt and every report showing the split, and the arithmetic refused when it does not add up.

**Architecture:** `pos_payment_method = SPLIT (25)` marks a split sale; its tenders are rows of a new `pos_payments` table. `Order::tenders()` hides the two shapes (rows for a split, one tender from the order's own columns otherwise) and `App\Support\PosTenders` owns all the arithmetic and validation. `CashLedgerService::syncOrder` posts one line per account from the tenders; `salesBetween` adds the split rows to the per-method figures. A new `PosSplitEditorComponent` is shared by the POS payment modal and the Change-payment-method modal.

**Tech Stack:** Laravel 12 (PHP 8.2), PHPUnit on in-memory sqlite, Vue 3 (Options API) + Vuex, Vite, node:test with esbuild/compiler-sfc.

**Spec:** `docs/superpowers/specs/2026-10-31-pos-split-payment-design.md`

## Global Constraints

- Main checkout `E:\suglow-web\miakebd`, shared with other live sessions: targeted edits only (never `Write` an existing shared file), never `git commit`.
- `.env` points at production: no artisan writes locally. PHP tests: `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\X.php"`, only while `bootstrap/cache/config.php` is absent.
- SQL portable between sqlite and MySQL (no JSON functions).
- Amounts compared after `round(x, 2)`; "adds up" means `abs(sum - total) < 0.01`.
- The ledger stays append-only; `syncOrder` posts differences only and is safe to call twice.
- Existing single-method behaviour and every existing test stay green.
- No new Composer or npm package.

## Review Focus

1. A split sent with one row whose amount equals the total is not a split; the UI must send it as that single method (Task 4) and the server must refuse a one-row SPLIT (Task 2).
2. A split whose cash row is 0.004 short because of float noise (e.g. 1999.996 + 3589) must still be accepted after rounding to 2 dp; one short by 0.01 must be refused (Task 2).
3. An old till order with `pos_payment_method = NULL` must still count in the day total and in no method, exactly as before the change (Task 2).
4. Changing a split sale to a single method must leave no `pos_payments` rows behind and must record the whole breakdown in `pos_sale_changes.from_note` (Task 3).
5. The POS payment modal's Confirm must stay disabled while the cash received is below the cash part, and the receipt's change must be `received − cash part`, never `received − total` (Tasks 2, 4, 5).

---

### Task 1: Enum, table, model and the arithmetic helper

**Files:**
- Modify: `app/Enums/PosPaymentMethod.php`, `lang/en/posPaymentMethod.php`, `lang/bn/posPaymentMethod.php`, `lang/ar/posPaymentMethod.php`, `app/Models/Order.php`, `lang/en/all.php` (message keys)
- Create: `database/migrations/2026_10_31_000001_create_pos_payments_table.php`, `app/Models/PosPayment.php`, `app/Support/PosTenders.php`
- Test: `tests/Unit/PosTendersTest.php`

**Interfaces (produces):**
- `PosPaymentMethod::SPLIT = 25`.
- `PosPayment` model: fillable `order_id, method, amount, note`; casts `method` int, `amount` decimal:6.
- `Order::posPayments(): HasMany` (ordered by id); `Order::isSplit(): bool`; `Order::tenders(): array<int, array{method:int, amount:float, note:?string}>`; `Order::cashDue(): float`.
- `PosTenders::METHODS` (cash, card, MFS, other); `PosTenders::rules(): array` (keys `pos_payments`, `pos_payments.*`, `pos_payments.*.method`, `pos_payments.*.amount`, `pos_payments.*.note`); `PosTenders::check(Validator $validator, mixed $rows, float $total, mixed $received, bool $withReceived = true): void`; `PosTenders::normalize(array $rows): array`; `PosTenders::summary(array $tenders): string`; `PosTenders::cashPortion(array $tenders): float`; `PosTenders::same(array $a, array $b): bool`; `PosTenders::label(Order $order, ?string $locale = null): string`.
- Messages in `lang/en/all.php` → `message`: `pos_split_min_rows`, `pos_split_duplicate`, `pos_split_short` (`:amount`), `pos_split_over` (`:amount`), `pos_split_card_note`, `pos_split_mfs_note`, `pos_split_other_note`, `pos_split_received` (`:amount`), `pos_split_same`.

- [ ] **Step 1: Write the failing unit test** `tests/Unit/PosTendersTest.php` (extends `Tests\TestCase`, no database):
  - `normalize([['method' => '10', 'amount' => '3000', 'note' => ' 1234 '], ['method' => 5, 'amount' => 2588.999, 'note' => null]])` → `[['method' => 5, 'amount' => 2589.0, 'note' => null], ['method' => 10, 'amount' => 3000.0, 'note' => '1234']]` (till order, 2 dp, trimmed).
  - `summary(...)` of that → `'Cash ' . AppLibrary::currencyAmountFormat(2589) . ' + Card ' . AppLibrary::currencyAmountFormat(3000) . ' (1234)'`.
  - `cashPortion(...)` → 2589.0; of `[['method' => 10, ...]]` alone → 0.0.
  - `same(a, b)` true for the same rows in another order and `'3000'` vs `3000.0`; false when an amount or a note differs.
  - `check()` through `Validator::make`: rows adding to 5589 pass; `[cash 2589, card 2999.99 (1234)]` fails on `pos_payments` with the `pos_split_short` message carrying `0.01`; `[cash 2589, card 3000.01]` fails with `pos_split_over`; `[cash 1999.996, card 3589 (1234)]` against 5589 passes (Review Focus 2); one row fails `pos_split_min_rows`; two cash rows fail `pos_split_duplicate`; card note `'12'` fails on `pos_payments.1.note`; MFS note `''` fails; other note `''` fails; received `2000` below cash 2589 fails on `pos_received_amount`; received missing with a cash row fails; received ignored when `$withReceived = false`.
- [ ] **Step 2: Run** `phpunit tests\Unit\PosTendersTest.php` → fails (class missing).
- [ ] **Step 3: Implement.** Enum constant; the three label files (`'Split'`, `'স্প্লিট'`, `'مقسّم'`); migration (`id`, `order_id` indexed, `method` unsignedTinyInteger, `amount` decimal(19,6), `note` string(200) nullable, timestamps; no FK); `PosPayment`; `Order` relation + `isSplit()` + `tenders()` (rows via the relation for SPLIT, else `[['method' => (int) pos_payment_method, 'amount' => round(total, 2), 'note' => pos_payment_note]]`) + `cashDue()`; `PosTenders` with `check()` adding errors to `pos_payments`, `pos_payments.{i}.note` or `pos_received_amount`; `label()` = `trans('posPaymentMethod.X', [], $locale)` plus `' (' . pos_payment_note . ')'` for a split with a note.
- [ ] **Step 4: Run** the unit test → passes.

### Task 2: Ringing up a split sale and posting it

**Files:**
- Modify: `app/Http/Requests/PosOrderRequest.php`, `app/Services/OrderService.php:195-284` (`posOrderStore`), `app/Services/CashLedgerService.php` (`syncOrder`, `salesBetween`), `app/Http/Resources/OrderDetailsResource.php`
- Test: `tests/Feature/PosSplitPaymentTest.php` (new, modelled on `PosSaleChangeTest`: same setUp, `ringUp()` helper taking a payload array), `tests/Feature/PosOrderValidationTest.php`

**Interfaces:**
- Consumes Task 1.
- Produces: request field `pos_payments` (array of `{method, amount, note}`) accepted when `pos_payment_method = 25`; `OrderDetailsResource` fields `pos_payments` (`[{method, method_name, amount, amount_currency, note}]`, empty for a single method) and `change_currency_amount` = `currencyAmountFormat(max(0, received − cashDue()))`.

- [ ] **Step 1: Write the failing feature tests**
  - `test_a_split_sale_posts_each_tender_to_its_own_account`: total 5589, card 3000 (1234) + cash 2589, received 3000 → 201/200; `Order` has method 25, note `PosTenders::summary(...)`, received 3000; `pos_payments` has two rows (5 → 2589, 10 → 3000 '1234'); drawer balance 2589, `POS_CARD` 3000, `CashEntry::count() === 2`, both `POS_SALE`, same `group_ref`, `order_id` set; `cash-calculation/summary` → `sales.day.methods` `['cash' => 2589, 'card' => 3000, 'mfs' => 0, 'other' => 0]`, `total` 5589, `count` 1; `pos-order/show` → `pos_payments` has 2 entries with `method_name` `Card`/`Cash`, `change_currency_amount` equals `currencyAmountFormat(411)`.
  - `test_a_split_with_an_other_portion_posts_it_nowhere`: cash 4589 + other 1000 ('Gift voucher') → drawer 4589, one entry; methods other 1000, cash 4589.
  - `test_a_split_must_add_up_to_the_total`: short by 0.01 → 422 with `pos_payments` error; over → 422; float-noise cash 1999.996 + card 3589 → success (Review Focus 2).
  - `test_a_split_needs_two_distinct_methods_with_their_references`: one row → 422 `pos_payments`; cash twice → 422; unknown method 99 → 422; card note `'12'` → 422 `pos_payments.1.note`; MFS note `''` → 422.
  - `test_cash_received_must_cover_the_cash_part`: received 2000 for cash 2589 → 422 `pos_received_amount`; received missing → 422; no cash row (card 3000 + MFS 2589, received null) → success with `pos_received_amount` null and `change_currency_amount` = `currencyAmountFormat(0)`.
  - `test_a_split_is_counted_once_in_the_day_figures_beside_single_sales`: one cash 150, one split (card 100 + cash 50 of 150), one card 300, one old order written with `Order::withoutEvents` and `pos_payment_method = null` (Review Focus 3) → `total` = 600 + the null order's total, `count` 4, methods cash 200, card 400.
  - `test_a_failed_ledger_cannot_stop_a_split_sale` is NOT written (the observer's policy is reused; existing tests cover it).
  - In `PosOrderValidationTest`: `pos_payment_method => '25'` with no `pos_payments` fails on `pos_payments`; with two valid rows (strings) and `pos_received_amount => '3000'` passes through the full `PosOrderRequest` rules (build the validator with `$request->rules()` and run `$request->withValidator()` via `Validator` `after` hook — or simply assert through the feature test and keep this test to the "required when SPLIT" case).
- [ ] **Step 2: Run** `phpunit tests\Feature\PosSplitPaymentTest.php` → fails (SPLIT refused by `Rule::in`).
- [ ] **Step 3: Implement `PosOrderRequest`:** add `SPLIT` to `Rule::in`; when `$paymentMethod === SPLIT`: merge `PosTenders::rules()`, `pos_payment_note` → `['nullable', 'string']`, `pos_received_amount` → `['nullable', 'numeric', 'between:0,999999999999']`; add `withValidator(Validator $validator)` calling `PosTenders::check($validator, $this->input('pos_payments'), (float) $this->input('total'), $this->input('pos_received_amount'))` only for SPLIT. Messages for `pos_payments.*.amount` and `pos_payments.*.method`.
- [ ] **Step 4: Implement `posOrderStore`:** `$attributes = Arr::except($request->validated(), ['pos_payments'])`; for SPLIT: `$tenders = PosTenders::normalize($request->pos_payments)`, `$attributes['pos_payment_note'] = PosTenders::summary($tenders)`, `$attributes['pos_received_amount'] = PosTenders::cashPortion($tenders) > 0 ? $request->pos_received_amount : null`; after `Order::create`: `$this->order->posPayments()->createMany($tenders)` then `$this->followLedger()` — a private method mirroring `OrderObserver::syncCashDrawer` (try `app(CashLedgerService::class)->syncOrder($this->order)`, catch `\Throwable` → `Log::error`).
- [ ] **Step 5: Implement `CashLedgerService::syncOrder`:** replace the single `$account/$target` with `$targets` (account => amount) built from `$order->tenders()` when live; `$wanted[outlet:account] = amount` for each; `$live` boolean; `$moved = $live && (($differences && min < 0 && max > 0) || round(array_sum($posted->all()), 2) > 0)`. Update the docblock.
- [ ] **Step 6: Implement `salesBetween`:** `$figures` = one aggregate over all orders (`SUM(total), SUM(tax), SUM(discount), COUNT(*)`); `$byMethod` from orders `where(fn($q) => $q->where('pos_payment_method', '!=', SPLIT)->orWhereNull('pos_payment_method'))`; `$splitRows = PosPayment::whereIn('order_id', (clone $orders)->where('pos_payment_method', SPLIT)->select('id'))->groupBy('method')->selectRaw('method, SUM(amount) as total')`; `$method(int $m)` = single + split, rounded.
- [ ] **Step 7: Implement `OrderDetailsResource`:** `pos_payments` list (empty unless `isSplit()`), `change_currency_amount` from `cashDue()`.
- [ ] **Step 8: Run** `PosSplitPaymentTest`, `PosOrderValidationTest`, `CashCalculationTest`, `PosSaleChangeTest`, `PosBranchAccessTest`, `SalesByTest` → all pass.

### Task 3: Corrections, alerts and reports for a split sale

**Files:**
- Modify: `app/Services/PosSaleService.php`, `app/Http/Requests/PosSaleChangeRequest.php`, `app/Http/Controllers/Admin/PosOrderController.php:49-62` (`changeMethod` passes `pos_payments`), `app/Services/PosOrderTelegramNotificationService.php`, `app/Http/Exports/SalesReportExport.php`, `app/Http/Exports/StoreSalesReportExport.php`, `app/Http/Resources/StoreSalesReportResource.php`, `app/Http/Resources/SimpleOrderResource.php`, `resources/views/reports/salesReport.blade.php:130`, `resources/views/reports/storeSalesReport.blade.php:80`
- Test: `tests/Feature/PosSplitPaymentTest.php`

**Interfaces:**
- `PosSaleService::changeMethod(Order $order, int $method, ?string $paymentNote, string $reason, ?string $pin, array $payments = []): Order`; `PosSaleService::METHODS` includes SPLIT.
- `PosSaleChangeRequest` `changeMethod` rules accept `pos_payment_method = 25` + `pos_payments` (checked with `PosTenders::check(..., withReceived: false)` against `$this->route('order')->total`).
- Resources gain `pos_payment_note`; exports and blades print `PosTenders::label($order)` / `PosTenders::label($order, 'en')`.

- [ ] **Step 1: Write the failing tests**
  - `test_reversing_a_split_sale_takes_back_every_account`: split card 3000 + cash 2589, reverse with the branch PIN → drawer 0, card 0, two `POS_SALE_REVERSAL` rows; `PosSaleChange` `from_method` 25, `from_note` = summary; summary `reversed.total` 5589.
  - `test_a_split_sale_can_be_changed_to_one_method`: split → cash with `112233` → drawer 5589, card 0, `POS_METHOD_OUT` −3000 on card and `POS_METHOD_IN` +3000 on drawer sharing a group_ref, no reversal rows; `pos_payments` empty; order method 5, note null, received 5589; change `from_method` 25 / `to_method` 5, `from_note` = summary (Review Focus 4).
  - `test_a_single_sale_can_be_changed_to_a_split`: card 300 → `pos_payment_method` 25 with `[card 100 (4321), mfs 200 (TRX9)]` → card 100, MFS 200, moves typed METHOD, two rows, note = summary, received null; alerts `method_changes[0]` `to` = `Split`.
  - `test_resplitting_the_same_way_is_refused`: same rows (different order, strings) → 422, no change rows, `CashEntry::count()` unchanged.
  - `test_a_resplit_between_cash_and_other_is_a_method_move`: split cash 4589 + other 1000 → cash 5089 + other 500 → one `POS_METHOD_IN` +500 on the drawer, no `POS_SALE`.
  - `test_a_split_change_needs_rows_that_add_up`: `pos_payment_method` 25 with rows summing to 299 → 422 `pos_payments`.
  - `test_the_telegram_alert_names_every_tender`: change cash 5589 → split, `PosSaleChangeTelegramNotificationService::send` text contains `'Method: Cash → Split (' . summary . ')'`; `PosOrderTelegramNotificationService::send` for a split sale contains `'Payment Method: Split (' . summary . ')'`.
  - `test_reports_label_a_split_sale_with_its_breakdown`: `GET /api/admin/store-sales-report` row has `pos_payment_method_name` `Split` and `pos_payment_note` = summary; `SalesReportExport` collection row 5 = `'Split (' . summary . ')'` (build with `app(OrderService::class)` and a `PaginateRequest`).
- [ ] **Step 2: Run** → fails (SPLIT refused in `changeMethod`).
- [ ] **Step 3: Implement `PosSaleChangeRequest`** (SPLIT branch: `PosTenders::rules()` + `withValidator`), **`PosOrderController::changeMethod`** (pass `(array) $request->input('pos_payments', [])`), **`PosSaleService::changeMethod`**: SPLIT → `$tenders = PosTenders::normalize($payments)`; same-check uses `PosTenders::same($tenders, $sale->tenders())`; to SPLIT: delete old rows, `createMany($tenders)`, then set method/note(summary)/received(cash portion) and save; from SPLIT to single: save first, then delete rows; `record()` with `from_note`/`to_note` as the sale's notes before/after.
- [ ] **Step 4: Implement the labels:** Telegram POS order line via `PosTenders::label($order)`; exports/blades/resources as listed.
- [ ] **Step 5: Run** `PosSplitPaymentTest`, `PosSaleChangeTest`, `CashCalculationTest`, `OnlineOrderTelegramTest` → pass.

### Task 4: The split editor and the payment modal

**Files:**
- Modify: `resources/js/enums/modules/posPaymentMethodEnum.js`, `resources/js/components/admin/pos/PaymentComponent.vue`, `resources/js/components/admin/pos/PosComponent.vue:712-735` (`orderSubmit`: add `pos_payments: data.pos_payments || null`), `resources/js/languages/en.json`, `resources/js/languages/bn.json`, `resources/js/languages/ar.json` (label keys `split`, `split_payment`, `split_help`, `remaining`, `rest_amount`, `adds_up`, `over_by`, `cash_received`)
- Create: `resources/js/components/admin/pos/PosSplitEditorComponent.vue`
- Test: `tests/js/posSplitPayment.test.js`

**Interfaces (produces):**
- `PosSplitEditorComponent`: props `amount: Number`, `withReceived: {Boolean, default true}`; emits `update` with `{ valid, used, remaining, payload }` on every change; data `rows` keyed by method `{amount: '', note: ''}`, `received`, `receivedTouched`, `focus {method, field}`; computed `methods` (ordered `[{value, label, noteLabel, inputmode, maxlength}]`), `allocated`, `remaining` (2 dp, negative when over), `used` (methods with amount > 0, till order), `cashPortion`, `receivedAmount`, `changeDue`, `shortBy`, `noteErrors` (method → bool), `valid`, `quickAmounts` (exact cash portion then 100/500/1000 round-ups above it); methods `amountOf(method)`, `fillRest(method)`, `setReceived(value)`, `focusField(method, field)`, `type(char)`, `backspace()`, `clear()`, `reset()`, `payload()`.
- `payload()` → with one used row `{pos_payment_method: row.method, pos_payment_note: cash ? '' : note, pos_payments: null, pos_received_amount: cash ? String(received) : null}`; with two or more `{pos_payment_method: 25, pos_payment_note: '', pos_payments: [{method, amount, note}], pos_received_amount: cashPortion > 0 ? String(received) : null}`.
- `PaymentComponent`: data `split: false`, `splitState: {valid: false, payload: null}`; `onSplitUpdate(state)`; `canConfirm` returns `splitState.valid` while `split`; `confirm()` emits `splitState.payload` while `split`; `toggleSplit(on)` resets both the single-method boxes and the editor; numpad keys route to `$refs.split` while `split`; `reset()` clears `split`.

- [ ] **Step 1: Write the failing JS tests** (load scripts with the `posBranchAccess.test.js` harness, copied into the new file):
  - Editor: amount 5589, card `3000` + cash `2589` → `remaining` 0, `used` `[5, 10]`, `valid` false until card note `1234` → true; `payload()` as above with `pos_received_amount` `'2589'` (prefilled); `setReceived(3000)` → `changeDue` 411; received `2000` → `valid` false; `fillRest(5)` after card `3000` → cash `'2589'`; card `3000.01` → `remaining` −0.01 and `valid` false; only cash `5589` → `payload().pos_payment_method === 5` and `pos_payments === null`; `type('7')` appends to the focused field, `backspace()` removes, `clear()` empties it; `withReceived: false` → `valid` without received; `reset()` empties everything.
  - Modal: `split = true`, `onSplitUpdate({valid: true, payload: {...}})` → `canConfirm` true and `confirm()` emits exactly that payload then resets; `onSplitUpdate({valid: false})` → `canConfirm` false; `solve('1', 'cashInput')` while split calls `$refs.split.type('1')`.
  - `PosComponent.orderSubmit` passes `pos_payments` through (stub `$store.dispatch` capturing the form).
  - Templates compile: `PaymentComponent.vue`, `PosSplitEditorComponent.vue`; the eight new labels exist in en/bn/ar.
- [ ] **Step 2: Run** `node --test tests/js/posSplitPayment.test.js` → fails (component missing).
- [ ] **Step 3: Implement** the enum, the editor (template: four rows with amount input `inputmode="decimal"`, "Rest" chip, note input shown when `amountOf(method) > 0`, status line, received box with quick chips and change line, all with the modal's existing classes; `watch` on `rows` (deep) and `received` → `emitState()`), the modal (tick box under the tabs; `v-if="!split"` on the tabs' panels; split panel with the editor and a numpad built from `keys` with row-span for backspace/clear), `PosComponent.orderSubmit`, the labels.
- [ ] **Step 4: Run** `npm test` → all JS tests pass (including `posBranchAccess.test.js`).

### Task 5: Receipts, order page, change-method modal and report lists

**Files:**
- Modify: `resources/js/components/admin/pos/ReceiptComponent.vue:149-171`, `resources/js/components/admin/posOrders/PosOrderReceiptComponent.vue:149-158`, `resources/js/components/admin/posOrders/PosOrderShowComponent.vue:49-78`, `resources/js/components/admin/posOrders/PosSaleActionModalComponent.vue`, `resources/js/components/admin/salesReport/SalesReportListComponent.vue:176-178`, `resources/js/components/admin/storeSalesReport/StoreSalesReportListComponent.vue:170`
- Test: `tests/js/posSplitPayment.test.js`

**Interfaces:**
- Consumes `OrderDetailsResource.pos_payments`, `pos_payment_note`, `change_currency_amount`; the editor from Task 4.
- `PosSaleActionModalComponent`: `methodOptions` gains `{value: 25, label: $t('label.split')}`; data `form.payments: null`; `onSplitUpdate(state)`; `submit()` sends `pos_payments` and `pos_payment_method: 25` when the split option is picked and the editor payload has two or more rows (a one-row payload is sent as that single method with its note).

- [ ] **Step 1: Write the failing JS tests:** the action modal with `form.method = 25` and an editor state of two rows posts `pos_payment_method: 25` and `pos_payments`; with a one-row state posts that method and its note; `methodOptions` omits 25 when the order is already split; receipt and order-page templates contain `pos_payments` loops (string assertions) and compile.
- [ ] **Step 2: Run** → fails.
- [ ] **Step 3: Implement:** receipts list `order.pos_payments` (method name, note in brackets, `amount_currency`) under Payment Type, then `label.received` / `label.change` rows when `pos_received_amount > 0` (the single-cash receipt keeps its current rows); order page lists the tenders when `pos_payment_method == 25`; report lists show `pos_payment_note` in a small line under "Split"; action modal as above.
- [ ] **Step 4: Run** `npm test` → passes.

### Task 6: Verification and hand-off

- [ ] Run the full PHPUnit suite (per the phpunit memory: temp `LARAVEL_STORAGE_PATH` if a Vite dev server is running) → all green; record the count.
- [ ] `npm test` → all green; `npm run build` after PHPUnit has finished.
- [ ] Check `git status` for other sessions' uncommitted work that the zip will carry; list it in the hand-off.
- [ ] `make-zip.ps1 -Name POS-SPLIT-PAYMENT-2026-10-31 -Extra @('DEPLOY-POS-SPLIT-PAYMENT-2026-10-31.md')`, verify with `scripts/test-release.ps1`.
- [ ] Hand-off in the chat (Bengali): one-click line and line-by-line block with `php artisan migrate --force` (new table), post-deploy checks (bundle name from live HTML, admin route 401 with JSON accept, one split sale on the till and the Cash Calculation day figures).
