# Deploy: Incomplete Orders (call shoppers who did not finish) + CHECKOUT-PIXEL (2026-11-23)

Zip: `suglow-INCOMPLETE-ORDERS-2026-11-23.zip`, built on `suglow-CHECKOUT-PIXEL-2026-11-23.zip`
(itself built on the live `suglow-JEWELLERY-2026-11-23.zip`). Bundle: `app-BgHJ928K.js`.

**Deploy THIS zip only.** It already contains everything in CHECKOUT-PIXEL (checkout and
Pixel fixes, placed-order notifications, ad purchase hold). Never deploy the CHECKOUT-PIXEL
or JEWELLERY zip after it: that would remove the Incomplete Orders feature.

## What it does

- Checkout saves the shopper's name, phone, district, thana, address and basket as soon as
  a valid 11-digit mobile number is typed, and again at Continue, the payment page and
  Confirm Order. A short line under the guest form says the details are kept.
- Admin → Orders section → **Incomplete Orders** (new sidebar row; permission
  `incomplete-orders`, given to every role that has Customers): tabs To call / Ordered /
  Not interested / All, Call and WhatsApp buttons, basket, how far they got, status and note.
- A row turns **Ordered** by itself when that number places an order (website or Add Order).
- Telegram (shop chat): one "Incomplete order" message per shopper who has a basket and has
  been gone 30 minutes without ordering (at most 30 per hour).
- Rows older than 90 days are deleted daily.

## Migrations (5)

CHECKOUT-PIXEL: `2026_11_23_000001_create_placed_order_notifications_table`,
`2026_11_23_000002_hold_unconfirmed_ad_purchases`.
Incomplete Orders: `2026_11_23_100001_create_checkout_leads_table`,
`2026_11_23_100002_add_incomplete_orders_permission_and_menu`,
`2026_11_23_100003_add_phone_index_to_users_table`.
Take a phpMyAdmin export first.

## Commands (one per line)

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o ~/suglow-INCOMPLETE-ORDERS-2026-11-23.zip -x public/llms.txt
rm ~/suglow-INCOMPLETE-ORDERS-2026-11-23.zip
composer dump-autoload
php artisan optimize:clear
php artisan migrate --force
php artisan checkout-leads:backfill
php artisan route:cache
php artisan view:cache
php artisan up
```

`checkout-leads:backfill` runs once: it adds guests from the last 30 days who pressed
Continue but never ordered (no basket for those) and never sends Telegram for them.

## Checks after deploy

```
curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/incomplete-orders
php artisan migrate:status | grep -E 'placed_order_notifications|hold_unconfirmed|checkout_leads|incomplete_orders|phone_index'
php artisan schedule:list | grep checkout-leads
```

- Bundle `app-BgHJ928K.js` = new storefront live. `app-BPYyILfK.js` = old one still served.
- Admin route `401` = deployed; `404` = routes not re-cached (run `php artisan route:cache`).
- All five migrations show `Ran`.
- Two schedule lines: `checkout-leads:notify` (every 5 minutes) and `checkout-leads:prune` (03:40).
- Real test: open suglow.com in a private window, add something to the basket, go to checkout,
  type your own mobile number and wait 2 seconds, then open Admin → Incomplete Orders: your row
  is there with the basket. (Production logs run at error level, so this is the only proof
  the capture works on MySQL.) Afterwards set its status to "Not interested".
