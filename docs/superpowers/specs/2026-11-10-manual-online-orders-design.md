# Manual online orders (Facebook / Messenger / WhatsApp) — design

Date: 2026-11-10
Status: approved in chat (stock source chosen by the owner: "Branch that packs it")

## Intent

Staff take orders in Facebook comments, Messenger and WhatsApp chats. Today
those orders live outside the system, so the shop's stock never goes down for
them and they are missing from Online Orders, reports and the customer's
history. The owner wants an **Add Order** option on the Online Orders page so
staff can type such an order in, and **stock must go down the moment the order
is saved**, exactly as it does for a placed website order.

## Goals

- An **Add Order** button on Online Orders opening a full-page form.
- The order records which channel it came from: Facebook, Messenger,
  WhatsApp (asked for), plus Instagram, Phone call and Other (my call: the same
  form then covers every order taken by hand).
- Saving takes the items off the **branch that packs the order** (picked on the
  form, like the till), with the same rules every other sale answers to
  (`StockGuard`): refused when the branch is short while "Stock cannot be zero"
  is on; otherwise allowed and marked *Beyond stock*.
- Cancelling or rejecting the order later puts the stock back (already true
  for every order through `OrderObserver::syncStock`).
- The list shows the channel and can be filtered by it; the order page shows
  the channel, the branch, the staff member who entered it and their note.

## Non-goals

- Editing an order after it is saved (cancel and re-enter instead).
- Partial advance payments (e.g. delivery charge paid by bKash, rest on
  delivery). The note records it; the order is either unpaid (COD) or paid.
- Sending manual orders to Meta / TikTok as conversions (see anti-goals).
- Changing how website orders take stock (they keep using the whole-shop pool).

## Anti-goals (would make this a failure even if it works)

- **Reporting a staff-typed order to Meta/TikTok as a website Purchase.**
  `OrderObserver::reportPurchase` uses the creating browser's cookies, IP and
  user agent. For a manual order that browser is the admin's, so the ad
  platforms would credit (and retarget) the shop's own staff. Manual orders
  are excluded.
- Staff-entered prices. Line prices always come from the database (catalogue
  price, offer discount inside its window), the same figure the website
  charges. Staff adjust with an order-level discount only.
- Writing anything when the order is refused (one transaction).
- Letting a branch-limited staff member book stock out of another branch
  (`EnsureBranchAccess` already refuses requests naming such a branch).

## Approaches considered

1. **Branch picked on the form (chosen by the owner).** The order carries
   `outlet_id`; stock rows are written ACTIVE against that branch; `StockGuard`
   checks that branch's shelf. Keeps the till and Stock page right for the
   shelf the parcel really left.
2. Whole shop like website delivery orders (`outlet_id` null). Only the total
   goes down ("Unassigned -N" on the Stock page); branch counts drift and the
   till can sell a unit that already went out in a parcel. Rejected.
3. Reuse the POS screen with an "online" mode. Mixes till-only rules (paid at
   the counter, cash drawer, receipts, reverse PIN) into online orders.
   Rejected.

## Design

### Data

- `App\Enums\Source` gains channel values: `FACEBOOK = 20`, `MESSENGER = 25`,
  `WHATSAPP = 30`, `INSTAGRAM = 35`, `PHONE = 40`, `OTHER = 45`, and
  `Source::MANUAL` listing them. Stored in the existing `orders.source`.
  Nothing else special-cases `source` except POS, so reports keep working.
- Migration adds to `orders`: `staff_note` (text, nullable) and
  `created_by_id` (unsigned big int, nullable, indexed) — the staff member who
  entered the order.
- `Order::isManual()` — source in `Source::MANUAL`.

### Server (all under `api/admin/online-order`, permission `online-orders`)

- `GET items?q=&outlet_id=` — sellable items matching a name or SKU: products
  without variations and each leaf variation (`sku` not null) of products with
  them. Each item: product_id, variation_id, name, variation_names, sku,
  image, price, old_price, stock at the branch, `stock_limited`.
- `GET customer?phone=` — the customer a phone number belongs to (a real
  account first, else the newest guest row with that number), their order
  count and recent delivery addresses for one-click fill.
- `POST quote` — per-line price and tax, subtotal, tax and the *suggested*
  delivery charge from the shop's shipping settings (flat / product-wise /
  area-wise by district), using the same rules as `OrderTotals`.
- `POST /` — places the order (`ManualOrderService::store`), in one
  transaction:
  1. Validate (`ManualOrderRequest`): channel in `Source::MANUAL`; active
     branch; order type Delivery or Pick-up; Bangladeshi phone (normalised
     like guest checkout: local digits, `+880`); name; district + address for
     delivery; 1..100 lines of product_id / variation_id / quantity (1..10000);
     discount 0..subtotal; delivery charge >= 0 (delivery only); paid flag;
     note <= 1000 chars; the total the form showed.
  2. Prices and tax from the database; total =
     subtotal - discount + tax + delivery charge. If the form's total differs
     by more than 0.01 the order is refused ("prices changed") — staff told the
     customer a figure, so it is never silently replaced.
  3. Customer: the account found by phone, else a new guest customer row
     (`is_guest = YES`, random password, role Customer) — the same kind of row
     the till's "add customer" writes.
  4. Order: source = channel, order_type, outlet_id = branch,
     status CONFIRMED, payment_status PAID or UNPAID, payment_method = the
     cash-on-delivery gateway, active YES, created_by_id = staff, staff_note.
  5. Stock rows ACTIVE (quantity negative) against the branch, tax rows, then
     `StockGuard::settle($changes)` — refuses or marks beyond stock, and
     announces an item down to its last unit.
  6. Address: Delivery writes shipping + billing `order_addresses` rows from
     the form; Pick-up writes `order_outlet_addresses` from the branch.
  7. After the response: customer SMS / mail / push for status Confirmed
     (each follows the shop's notification settings) and the shop Telegram
     "New Online Order" message, which now names the channel, branch, who
     entered it and the note.
- `OrderObserver::reportPurchase` skips manual orders.
- `OrderDetailsResource` adds `channel_name`, `staff_note`,
  `created_by_name`; the export's source column reads the new labels.

### Admin screen

- Online Orders list: **Add Order** button (top right, before Filter); a
  channel badge next to the order type; a Channel filter.
- New page `/admin/online-orders/create`:
  - **Order from:** channel pills; **Branch** (preselected, remembered per
    device, locked when only one); **Order type:** Delivery / Pick up.
  - **Customer:** phone (+880) → shows "Existing customer · N orders" or
    "New customer"; name; district (same list as checkout); full address;
    previous addresses as quick fill.
  - **Products:** one search box (name, SKU or barcode scan + Enter). Results
    show variation, SKU, price and "N at <branch>" / "Stock out". Lines with
    quantity steppers, line totals and a warning when a line asks for more than
    the branch has.
  - **Summary:** subtotal, tax (only when non-zero), discount, delivery charge
    (prefilled from the quote, editable; untouched it follows the district),
    total; payment Cash on delivery / Paid in advance; note; **Place order**.
  - On success: toast and the order's detail page.
- Order page: channel, branch, entered by and note shown for manual orders.

## Left to the builder

Exact copy, spacing and icons (use Font Awesome where Iconly has no glyph;
no native date inputs needed), debounce timings, and test layout.
