# Sold beyond stock — design (2026-10-31)

## Intent

The owner wants the "Stock cannot be zero" switch to mean, in their words:

- **On:** a POS sale or an online order for a product with 0 stock says "stock out" and cannot check out.
- **Off:** the order is confirmed and the stock goes into minus, and that "leaves a sign" that the order was
  done without stock on record, and shows how many of which product were sold that way.

So when the switch is off, every sale made beyond recorded stock must stay visible: on the order itself, and
in one place that adds up which products were sold beyond stock, how many, where and when.

## Owner's decisions (asked 2026-10-31)

1. **Switch off sells beyond stock at the POS and on the website.** The website stops showing "Stock out"
   for 0-stock products while the switch is off, and those online orders get the sign too.
2. **The sign shows on orders and in a report:** a badge in the POS and online order lists, "N beyond
   stock" on each product line in the order details, and a report page.
3. **Switch on blocks early at the POS:** a 0-stock product shows "Stock out" on its tile and the till
   refuses to add it to the cart, by tap or by barcode.
4. **All products get the sign,** counted and uncounted ("Can Purchasable: No") alike. The owner was told
   many orders may show it.

## How it works today

- `App\Support\StockPolicy::cannotBeZero()` is the switch (settings `stock_setup.stock_cannot_be_zero`,
  default on, PIN-gated on the Stock page).
- `App\Services\StockGuard::settle()` runs after every stock write. For a sale it computes what the item
  holds after the movement (`$left`) and, while the switch is on, refuses a sale that ends below zero
  (422 "Not enough stock of :name at :branch: only :left left."). Uncounted products are skipped.
  Callers: POS sale (`OrderService`), online order placement (`FrontendOrderService`, checks only), COD
  confirmation (`Cashondelivery::success`, refuses while on), paid online order (`PaymentService`, never
  refuses: the money is taken). An online delivery order is compared with the shop-wide total.
- `App\Support\StorefrontStockGuard` refuses an online order past stock while the switch is on.
- The Stock page shows the current shortfall: 0 plus "N billed beyond stock" per item and branch, and the
  Excel export has the same column. Nothing on an order records that it sold beyond stock.
- Website: a product is "Stock out" when its reported `stock` is 0 or less, whatever the switch says.
  Uncounted products report the site's "non-purchase maximum quantity" setting (`NON_PURCHASE_QUANTITY`)
  instead of a count, so they never show "Stock out". `show_stock_out` is a separate, manual per-product
  "show as stock out" flag.
- POS: a 0-stock product goes into the cart (tap or barcode); the refusal only comes at checkout.
- A reversed POS sale is kept with status CANCELED; online orders can be CANCELED or REJECTED.

## Approaches considered (how to record the sign)

| | Approach | Trade-off |
|---|---|---|
| **A (chosen, builder's call)** | A `beyond_stock` count on the sale's own stock rows, written by `StockGuard::settle()` at the moment the sale takes the stock. | One place computes it for POS and online. Exact per product line, survives restocking as history, cheap to sum per order or group per product. Needs one additive migration on `stocks`. |
| B | A separate log table of "oversold" events. | Room for extra fields, but duplicates order and stock data and needs a second write per sale. |
| C | A flag on the order only. | Cannot say which product or how many, which is half of what the owner asked for. |

## Design

### 1. Recording

- New column `stocks.beyond_stock` (unsigned integer, default 0).
- When a sale takes stock, `StockGuard::settle()` works out, per item and place, how many of the units this
  sale took were not covered: `beyond = min(units sold now, max(0, -left))`. It writes that onto the sale's
  stock rows for the item. Place = the branch for a POS sale, the shop-wide total for an online delivery
  order, exactly as the refusal rule already compares.
- Sales only: POS sales, and online orders when their stock is taken (payment received or COD confirmed).
  Purchases, transfers, damage and adjustments are never marked.
- All products, counted and uncounted. Uncounted products are still never refused.
- Recorded in both switch positions. With the switch on, counted products cannot be sold below zero, so in
  practice only uncounted products get marked then.
- The mark is history: adding stock later does not remove it. The Stock page keeps showing what is still
  uncovered right now ("N billed beyond stock").

### 2. Showing it

- **Order lists** (POS orders, online orders): a red "Beyond stock" badge on any order with a marked line.
  The list query loads the sum with the orders, with no query per row.
- **Order details** (POS and online): "N beyond stock" on each marked product line, and a short banner on top.
- **Report page "Sold beyond stock"** in the admin menu next to Stock, behind the existing `stock`
  permission: opens on this month with a date range switcher and a branch filter (Online for delivery
  orders); rows are product, variation, SKU, units sold beyond stock and number of orders; a row opens its
  orders (number, date, branch, units). Cancelled or rejected orders (which includes reversed POS sales)
  are left out of the report; their badge stays on the order. Branch-limited staff see only their branches.
  Dates use the admin's vuepic datepicker, never a native date input.

### 3. Switch on: the POS blocks early (counted products only)

- The POS product data gains a server-computed `stock_out` flag: switch on, product counted, branch stock
  0 or less. Cashiers without the Stock permission get it with the products they already load.
- A tile with `stock_out` shows "Stock out"; tapping or scanning it is refused with the existing "Not
  enough stock" message; raising a cart line above the branch's stock is refused the same way.
- Uncounted products are never refused, as now. The checkout refusal on the server stays as the safety net.

### 4. Switch off: the website sells beyond stock (counted products)

- While the switch is off, a counted product is reported to the website like an uncounted one: no "Stock
  out", and the cart limit is the site's non-purchase maximum quantity, or the real stock when that is
  higher. A product manually set to "show stock out" still shows it.
- The server checks already let these orders through while the switch is off.
- The public catalogue cache must be cleared when the switch changes, so the website follows it at once.

## Non-goals

- No change to how stock is added or corrected.
- No notification for beyond-stock sales.
- No marks on purchases, transfers, damage or adjustments.
- No Excel export of the report in this round.
- No backfill: orders sold before this release carry no mark, because the stock each sale found then
  cannot be reconstructed reliably. The report starts from the release.

## Anti-goals

- A sale must never fail because of the mark: it is written in the same transaction as the sale's stock.
- With the switch on, counted products must stay unsellable past stock at the till and online.

## Constraints

- **Release chain:** build on the newest release zip in the folder, never on HEAD. The customer-review
  session's REVIEWS release is in progress and edits files this feature also needs
  (`ProductDetailsComponent.vue`, `SimpleProductDetailsResource.php`, `OrderProductResource.php`,
  `routes/api.php`, the language files). Those edits wait until REVIEWS ships, and this release is built
  on its zip. One migration, so the hand-off includes `php artisan migrate --force` with an export first.
- New admin endpoints need permission middleware (the route-coverage test checks) and branch scoping.
- New admin menu row by migration plus `MenuTableSeeder`, as earlier admin pages did.

## Left to the builder

- Exact wording and placement of badges and banners; the report's query; how the POS cart refuses a
  quantity increase; the test fixtures.
