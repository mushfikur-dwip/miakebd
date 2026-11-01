# POS split payment — design

Date: 2026-10-31. Status: decided and built in one session; the owner asked
for the feature in one message and was not available for questions, so every
choice the owner did not make is marked as Claude's call.

## Intent

The owner's ask (paraphrased from Banglish): at the till, a "Split payment"
tick box. When ticked, the cashier can say how much the customer pays in
cash and how much by card, MFS (bKash/Nagad) or other. The Cash Calculation
page must follow the split exactly — cash in the drawer, card and MFS as
e-money — and there must be no way for the figures to come out wrong.

Today a till sale has one payment method (`orders.pos_payment_method`) and
its whole `total` is posted to the one account that method points at
(`CashLedgerService::POS_ACCOUNTS`). A customer paying 3,000 by card and the
rest in cash cannot be recorded truthfully: the cashier picks one method and
either the drawer or the card figure is wrong for the day.

## Goals

1. One sale, several tenders: cash, card, MFS and "other" in any mix, each
   with the reference the till already asks for (card last 4 digits, MFS
   TrxID, a note), adding up to the total exactly.
2. The ledger posts each tender to its own account in the same movement, so
   the drawer, card and MFS figures (day, month, statement, blind count) are
   right without any manual adjustment.
3. Change due is computed on the cash part only; the receipt shows every
   tender, the cash handed over and the change.
4. Reverse and Change payment method keep working on a split sale, with the
   same PINs and the same paper trail (`pos_sale_changes`, Telegram).
5. Reports (sales report, store sales report, exports, order page, Telegram)
   show "Split" with the breakdown, never a wrong single method.
6. The arithmetic is checked on both sides and pinned by tests: a split that
   does not add up, a duplicate method, a short cash amount or a reference
   missing is refused before anything is saved.

## Non-goals and anti-goals

- No partial payment / due balance: a till sale is still paid in full at the
  counter. The tenders must sum to the total; nothing is "to pay later".
- No change in how single-method sales are stored, posted or reported. An
  order without the split flag behaves exactly as before.
- No editing of a sale's amounts after the fact; only the tenders (where the
  money came from) can be corrected, through the PIN-guarded Change payment
  method, as today.
- "Other" stays what it is: money that names no account. A split's "other"
  portion posts nowhere, as a whole "other" sale does today.
- No new Composer or npm package.

## Constraints

- Main checkout `E:\suglow-web\miakebd`, shared with other live sessions;
  targeted edits only, never `git commit` (the owner commits).
- `.env` points at production: no artisan writes locally. Tests run on the
  in-memory sqlite suite only while `bootstrap/cache/config.php` is absent.
- SQL must work on sqlite (tests) and MySQL (live).
- The ledger stays append-only and idempotent: `syncOrder` posts differences
  only, so re-running it after any save posts nothing new.
- The deploy ships a migration, so the hand-off needs `php artisan migrate`.

## Approaches considered

1. **A sentinel method plus a tender table (chosen).** `pos_payment_method`
   gets a fifth value, `SPLIT = 25`; the tenders of a split sale live in a
   new `pos_payments` table (one row per method: method, amount, note).
   Single-method sales are untouched and have no rows. Everything that
   needs the breakdown asks `Order::tenders()`, which returns the rows for a
   split sale and a one-element list built from the order's own columns
   otherwise. Trade-off: two shapes to read (rows vs. columns), hidden
   behind one method; `trans('posPaymentMethod.25')` prints "Split"
   everywhere for free; existing filters by method stay meaningful.
2. **A JSON column on `orders`.** One row, no ordering problem between the
   order and its tenders. But the day/month "by method" figures would need
   JSON functions that differ between sqlite and MySQL, or loading every
   split order into PHP; and the ledger's per-account arithmetic would be
   summing JSON by hand. Rejected: the arithmetic is the whole point.
3. **Tender rows for every sale (backfill).** Uniform reads, but one
   migration over every historical order, and two sources of truth for
   single-method sales (`pos_payment_method`/`total` and the row) that
   `changeMethod` and the observer would have to keep in step. Rejected as
   the riskier shape for exactly the mistakes the owner wants ruled out.

## The design

### Data

- `App\Enums\PosPaymentMethod::SPLIT = 25`; `lang/{en,bn,ar}/posPaymentMethod.php`
  gain the label ("Split" / "স্প্লিট" / "مقسّم"); the JS enum gains `SPLIT: 25`.
- Migration `2026_10_31_000001_create_pos_payments_table`: `id`, `order_id`
  (indexed, no FK — till sales are never deleted, and the POS tables keep to
  that convention), `method` tinyint, `amount` decimal(19,6), `note`
  string(200) nullable, timestamps.
- Model `App\Models\PosPayment` (fillable `order_id, method, amount, note`).
  `Order::posPayments()` hasMany ordered by id.
- `orders.pos_payment_note` of a split sale holds a server-built summary,
  e.g. `Card 3000.00৳ (1234) + Cash 2589.00৳`, so every place that already
  prints "method (note)" — exports, Telegram, the order page, the change
  history — shows the breakdown with no further change. It is derived and
  replaced together with the rows. Claude's call.
- `orders.pos_received_amount` keeps its meaning — the notes handed over —
  and applies to the cash tender only. Null when the split has no cash.

### One source of truth for the arithmetic: `App\Support\PosTenders`

Static helpers used by both form requests, the order service, the sale
service and the ledger:

- `METHODS` — the four real methods (never SPLIT).
- `rules(float $total): array` — validation rules for `pos_payments.*`
  (method in METHODS, amount numeric > 0, note per method: card `digits:4`,
  MFS required ≤ 100, other required ≤ 200, cash nullable).
- `check(Validator $validator, array $rows, float $total, ?float $received)` —
  after the field rules: at least two rows, no method twice, the amounts
  (rounded to 2 dp) add up to the total within 0.01 (error names the short
  or excess amount), and when a cash row exists the received amount is
  present and not below it.
- `normalize(array $rows): array` — `[['method' => int, 'amount' => float
  (2 dp), 'note' => ?string]]` in till order (cash, card, MFS, other).
- `summary(array $tenders): string`, `cashPortion(array $tenders): float`,
  `same(array $a, array $b): bool`, `label(Order $order, ?string $locale)`
  ("Split (…)" for a split sale, the plain method name otherwise).

### `Order`

- `tenders(): array` — the normalized rows for a split sale; otherwise one
  tender of `total` at `pos_payment_method` with `pos_payment_note`.
- `isSplit(): bool`; `cashDue(): float` — `total` for cash, the cash tender
  for a split, 0 otherwise. Change due is `received − cashDue`, never
  `received − total`.

### Ringing up (`PosOrderRequest`, `OrderService::posOrderStore`)

- `pos_payment_method` accepts SPLIT. When SPLIT: `pos_payments` is
  required (array), the PosTenders rules and check apply, `pos_payment_note`
  is ignored (the server writes the summary), `pos_received_amount` is
  required and ≥ the cash row when there is one, else null.
- `posOrderStore` strips `pos_payments` from the attributes, writes the
  summary note, creates the order (the observer's `created` sync finds no
  rows yet and posts nothing), creates the `pos_payments` rows, then calls
  `CashLedgerService::syncOrder` once more inside the same transaction,
  under the observer's policy (a ledger failure is logged, never stops the
  sale). The second call is idempotent for single-method sales.

### The ledger (`CashLedgerService`)

- `syncOrder` builds its targets from `Order::tenders()`: each tender's
  amount into `POS_ACCOUNTS[method]`, "other" nowhere. The existing
  difference-posting loop then handles any number of accounts, so a split
  sale posts one `POS_SALE` row per account in one group, a reversal takes
  each back, and a correction moves only what changed.
- "Moved" (a method correction, typed `POS_METHOD_IN/OUT` rather than sale
  and reversal) is now: the sale is live and either money leaves one
  account while arriving in another (as today) or the sale already has
  money posted somewhere. So re-splitting between cash and "other" is a
  move too. A reversed sale restored still posts as a sale. Claude's call.
- `salesBetween` reads the method figures from two sources and adds them:
  single-method orders grouped by `pos_payment_method` (null kept as today),
  and the `pos_payments` rows of the period's split orders grouped by
  method. Totals, counts, discount and tax come from all the orders. So
  `cash + card + mfs + other` still equals `total`, on the Cash Calculation
  page and in the statement.

### Corrections (`PosSaleService`, `PosSaleChangeRequest`)

- `changeMethod` accepts SPLIT with `pos_payments` (same rules, checked
  against the order's total). To SPLIT: rows written first, then the order
  saved (method, summary note, received = cash portion) so the observer's
  sync sees the rows and posts a clean move. From SPLIT to one method: order
  saved first, rows removed after. SPLIT to the same SPLIT is refused as
  "already paid that way", like any same-method change.
- `pos_sale_changes.from_method/to_method` take 25 and `from_note/to_note`
  the summaries, so the watch list, the order page history and the Telegram
  alert read "Split (Card … + Cash …) → Cash" with no change to them.
- Reverse needs nothing new: the ledger takes back every account the sale
  touched; the record keeps `from_method = SPLIT` and the summary.

### What the cashier sees (`PaymentComponent`, new `PosSplitEditorComponent`)

- Under the four method tabs, a tick box "Split payment". Ticked, the tabs
  give way to four rows — Cash, Card, MFS, Other — each with an amount box
  and, once an amount is typed, the reference the method needs (last 4
  digits, TrxID, note), plus a "Rest" button that fills the row with
  whatever is still unallocated.
- A live line under the rows: "Remaining 2,589.00৳" (amber) while short,
  "Adds up to the total" (green) when exact, "Over by …" (red) when over.
- When a cash row has an amount: a "Cash received" box prefilled with the
  cash portion, the same quick-note buttons the cash tab offers (exact,
  then 100/500/1000 round-ups of the cash portion) and the change due.
- The on-screen numpad stays and types into whichever split box was tapped
  last. Enter confirms.
- Confirm is disabled until: at least one row has an amount, the rows add
  up to the total exactly, every used non-cash row has its reference, and
  the cash received is not below the cash portion. With exactly one used
  row the sale is sent as that single method (it is not a split).
- The same editor, without the received box, appears in the Change payment
  method modal when "Split" is picked as the new method.

### Receipts and pages

- `OrderDetailsResource` adds `pos_payments` (method, name, amount, currency
  amount, note) and computes `change_currency_amount` from `cashDue()`.
- Both receipt components list the tenders under "Payment Type: Split",
  then "Received" and "Change" when cash was handed over. The POS order page
  lists the tenders; the sales report rows show the summary under "Split";
  exports and PDF blades print `PosTenders::label()`.
- The POS Telegram message prints "Payment Method: Split (…)".

## What is left to the builder

- Exact Tailwind classes of the split rows; they follow the modal's existing
  cash tab (same input, chip and numpad classes).
- Bangla and Arabic wording of the new labels.
- Whether to show a "split" count on the Cash Calculation page: not shown;
  the method figures already include the split portions.

## Tests that pin the rules

PHPUnit `tests/Feature/PosSplitPaymentTest.php`: a split sale posts each
tender to its account and the day figures add up; refused when the amounts
do not add up (short and over), a method repeats, only one row, an unknown
method, a card row without 4 digits, an MFS row without TrxID, cash
received below the cash portion; change due uses the cash portion; reverse
takes back both accounts and records SPLIT; change SPLIT → cash and cash →
SPLIT move the money as method moves with the right records and rows;
re-splitting identically is refused; an "other" portion posts nowhere; the
Telegram alert carries the breakdown; exports label the row "Split (…)".
`PosOrderValidationTest` gains the form-string cases. `tests/js/
posSplitPayment.test.js` pins the editor arithmetic (remaining, rest,
validity, single-row normalization, numpad routing) and the modal's
payload, and that the touched templates compile and the labels exist in
all three languages.
