# Add Order for Facebook / Messenger / WhatsApp — 10 November 2026

Archive: `suglow-MANUAL-ORDERS-2026-11-10.zip`, built on `suglow-CATEGORY-MODELS-2026-11-05.zip`
(every other shipped file is byte-identical to that zip). New bundle: `app-BxZ3Q3G0.js`.

**CATEGORY-MODELS is not live yet** (checked 10 Nov: `/product-category/mask` still shows the
default `cover.png`). This zip contains it, so deploy this one instead. Do not deploy
CATEGORY-MODELS or any older zip after it: every zip is the whole codebase and the last one
deployed wins.

**One migration** (two new columns on `orders`). Export the database in phpMyAdmin first.
No new Composer packages.

## What changes

- **Online Orders → Add Order** (`/admin/online-orders/create`), for anyone with the
  Online Orders permission:
  - Channel: Facebook, Messenger, WhatsApp, Instagram, Phone call, Other.
  - Packing branch (remembered on each device, locked when staff have one branch) and
    Home delivery / Branch pickup.
  - Customer by mobile number: an existing customer is found (name filled, earlier addresses
    offered as one-click chips), a new number becomes a new customer.
  - District + full address; delivery charge suggested from the shipping settings for the
    district (editable).
  - Products: search by name or SKU, or scan a barcode; each result shows the price and what
    the packing branch holds. Sizes/colours are separate items.
  - Order discount, Cash on delivery / Paid in advance, staff note.
- **Stock goes down at the packing branch the moment the order is placed** — the same rules as
  a till sale: refused when the branch is short while "Stock cannot be zero" is on, otherwise
  sold and marked Beyond stock. Cancelling or rejecting the order gives the units back to that
  branch.
- Prices always come from the catalogue (offers included); the server checks the total the
  page showed and refuses if a price moved.
- The order is saved **Confirmed**, with its channel in `orders.source`, who entered it
  (`orders.created_by_id`) and the note (`orders.staff_note`).
- The customer gets the same SMS/email as a confirmed website order (whatever Settings →
  Notification Alert has switched on); the shop Telegram chat gets "New Online Order" with
  Channel, Packed at, Entered by and the note.
- **Not sent to Meta/TikTok as a Purchase** — the browser placing it is staff's own.
- Online Orders list: Add Order button, a channel badge next to the order type, a Channel filter.
  Order page: Channel, Packed at, Entered by, Staff note. Sales Report: the channels in its
  Source filter.

## Deploy on the existing server

One click:

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-MANUAL-ORDERS-2026-11-10.zip && rm suglow-MANUAL-ORDERS-2026-11-10.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache && php artisan categories:attach-art --replace ; php artisan up
```

Line by line:

```
cd ~/domains/suglow.com/public_html
php artisan down --retry=60
unzip -o suglow-MANUAL-ORDERS-2026-11-10.zip
rm suglow-MANUAL-ORDERS-2026-11-10.zip
composer dump-autoload
php artisan optimize:clear
php artisan migrate --force
php artisan route:cache
php artisan view:cache
php artisan categories:attach-art --replace
php artisan up
```

`categories:attach-art --replace` is the CATEGORY-MODELS step (the 13 model photos on the
category tiles). Running it again later is harmless; leave it out if you do not want those
photos yet.

## After deploy

1. The live bundle is the new one:
   ```
   curl -s -A "Mozilla/5.0" https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
   ```
   `build/assets/app-BxZ3Q3G0.js`.
2. The new admin routes exist:
   ```
   curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/online-order/items
   ```
   `401` = deployed (it needs a login). `404` = the routes were not re-cached: run
   `php artisan route:cache` again.
3. `php artisan migrate --force` printed `2026_11_10_000001_add_manual_order_fields_to_orders_table ... DONE`.
4. Admin → Online Orders shows **Add Order** at the top right. Hard-refresh once (Ctrl+F5) if
   the button is missing: an admin page opened before the deploy keeps the old script.
5. Place the first real Facebook/WhatsApp order with it, then open Stock: that product's count
   at the packing branch is lower by the quantity ordered, and the other branch is unchanged.
   (To try it without a real order, use your own number and then Cancel the order — the stock
   comes back.)
6. CATEGORY-MODELS: `curl -s -A "Mozilla/5.0" https://suglow.com/product-category/mask | grep -o 'og:image" content="[^"]*'`
   ends in `mask-cover.jpg`.

## Tests

- PHPUnit: full suite 1299 tests passing; two more stock tests were added to
  `ManualOrderTest` afterwards (the Stock page and the till reading the branch back, and a
  size), test-only, passing in its own run. New: `ManualOrderTest` (30),
  `ManualOrderLookupTest` (11), `ManualOrderChannelTest` (5), plus additions to
  `OrderTotalsTest` and `OnlineOrderTelegramTest`. With the stock rows deliberately written
  without a branch, 8 of the ManualOrderTest tests fail — the packing-branch rule is pinned.
- `npm test`: 294 passing, including `manualOrder.test.js` and `manualOrderPage.test.js`.
- Checked in a browser against the real screens with the API mocked from real responses:
  place an order end to end, earlier-address fill, barcode scan, out-of-stock refusal, short
  branch blocking Place order, pick-up, channel filter, phone width and Bengali.
