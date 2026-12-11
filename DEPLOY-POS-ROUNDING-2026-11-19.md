# DO NOT DEPLOY: already live (bundle app-DOSQVO_c.js) and superseded by suglow-BLOG-SET-2026-11-19.zip, which carries all of it.

# Deploy: POS bill always a whole taka, with "Adjustment" on the receipt (2026-11-19)

One zip: `suglow-POS-ROUNDING-2026-11-19.zip`, the whole website code.

It is built on `suglow-COURIER-LIVE-2026-11-17.zip`, which is what the site is
serving today (bundle `app-27Pl2_a5.js`). Deploy only this zip, and never an
older zip after it. New bundle: `app-DOSQVO_c.js`.

**This release has one migration: export the database in phpMyAdmin first.**
It only ADDS a column `orders.rounding` (default 0). Nothing is changed or
deleted; older sales keep 0 and show no adjustment.

## What changes

- A till bill is always rounded **up** to the next whole taka. Bill 55.50 →
  **Adjustment +0.50**, **Total 56**. Bill 55.03 → Adjustment +0.97, Total 56.
  A bill already whole (55.00) has no adjustment line.
- Shown on the till itself (above Total), in the payment window (cash and
  split must cover 56), on the receipt that opens after the sale, on the POS
  order page and its printed receipt, and on the SMS receipt page (/r/...).
- The server does the rounding, so the stored total, the cash drawer, the
  reports and the SMS/Telegram messages all use 56. The 0.50 is kept in
  `orders.rounding`.
- Online orders are not changed.

## Deploy

Over SSH, one command per line:

    cd ~/domains/suglow.com/public_html
    php artisan down
    unzip -o suglow-POS-ROUNDING-2026-11-19.zip
    rm suglow-POS-ROUNDING-2026-11-19.zip
    composer dump-autoload
    php artisan optimize:clear
    php artisan migrate --force
    php artisan route:cache
    php artisan view:cache
    php artisan up

Or in one paste:

    cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-POS-ROUNDING-2026-11-19.zip && rm suglow-POS-ROUNDING-2026-11-19.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache ; php artisan up

No new packages: `composer install` is not needed.

## Checks after the deploy

1. New bundle is live (should print `build/assets/app-DOSQVO_c.js`):

       curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1

2. The column exists (should print `rounding`):

       php artisan tinker --execute="echo implode(',', array_intersect(['rounding'], Schema::getColumnListing('orders')));"

3. In the POS (Ctrl+Shift+R first): add products that make a bill with paisa,
   e.g. 55.50. The till shows "Adjustment +৳0.50" and "Total ৳56.00"; the
   payment window asks for 56; the receipt after the sale shows the same line.

## What was tested

- `tests/Feature/PosRoundingTest.php` (8): 55.50 → 56 with 0.50 kept, cash
  55.50 refused, whole bill no adjustment, client cannot pick the rounding,
  split must add up to 56, SMS receipt shows / hides the Adjustment line.
- `tests/js/posRounding.test.js` (4): the rounding rule, the till charges the
  rounded total, every receipt view prints the line, labels in en + bn.
- Full suites: JS 693/693; PHPUnit 2048 tests, 1 failure that was already
  there before this change (`AttachCategoryArtTest`: expects 13 category
  pictures, the fashion department added 4 more; not related to POS).
- Not tried in a real browser till; check 3 above covers it after deploy.
