> **DO NOT DEPLOY THIS ZIP (retired 2026-12-11).** It was never deployed. suglow-PRODUCT-VARIANTS-2026-12-11.zip is built on it and contains all of it (Add Order's % discount, campaign prices and coupons, the cash fix, the mascot, the AI Helper page and MASCOT-AI's three migrations). Deploying this one after PRODUCT-VARIANTS would take the variants block out of the Add Product form again. The commands below are kept only as a record; use DEPLOY-PRODUCT-VARIANTS-2026-12-11.md. Everything else here - what the release changes, "Checks after the deploy", "Known limits" - still applies after that deploy (the bundle name is then the one in that note). Deploy this zip again only to undo PRODUCT-VARIANTS.

# Deploy: Add Order gets % discount, campaign prices, automatic coupon, delivery rule (2026-12-11)

Zip: `suglow-ADD-ORDER-OFFERS-2026-12-11.zip`, built on `suglow-CASH-RESEND-2026-12-07.zip`
(which was not deployed: on 2026-12-11 the live bundle is still `app-DBgiWhez.js`). New bundle:
`app-CkHCdcrU.js`. No migration of its own, no new package.

**Deploy THIS zip only, instead of CASH-RESEND.** It contains all of CASH-RESEND, MASCOT-AI,
MASCOT-STAGE-1, RECEIPT-WORDING and E-RECEIPT. Never deploy an older zip after it.

**Because CASH-RESEND and MASCOT-AI were never deployed, this deploy also brings them:** the cash
"saved twice" fix and the mascot / AI Helper page switched OFF, with MASCOT-AI's three migrations and
`seo:llms`. What those do: `DEPLOY-CASH-RESEND-2026-12-07.md` and `DEPLOY-MASCOT-AI-2026-12-06.md`
(their sections still apply; only their commands are replaced by the ones below).

## What the owner asked

2026-12-11, a photo of Online Orders -> Add Order (Subtotal 1595, Discount 127 typed by hand, Delivery
charge 130): "ai khan a pos ar discount moto % jeno thake / site a kuno promotion thakle auto jeno add kora
jay, delivary charge ta jeno system onujaye auto hoy address ar maddome". Asked which promotion: "Campaign
+ coupon". Approved the design ("Yes, build it"): `docs/superpowers/specs/2026-12-11-add-order-offers-design.md`.

## What changes on Add Order

- **Discount in % or ৳.** A small `% | ৳` switch beside the Discount box, like the till. % is a share of
  the items subtotal; the figure in taka shows under the box (5% of 2575 = −128.75) and is what the order
  stores. Over 100% is refused. The page remembers the last choice on that computer (first time: ৳).
- **Campaign prices by themselves.** A product in a running campaign (Campaigns page, inside its dates,
  switched on) is priced at the campaign's special price when that is lower than the website price. The
  line and the search list say "Winter Sale price" and show the old price crossed out. Sizes/colours
  never take a campaign price (the website's rule too).
- **The best coupon by itself.** Once products are added, a Coupon box shows the coupons that are inside
  their dates. The one that saves the most on this order is chosen by itself ("Best coupon picked
  automatically"). Staff can pick another or "No coupon". Greyed out: a coupon below its minimum order
  ("needs a 5000.00৳ order") or already used up on this phone number ("already used by this number").
  The limit counts every account on the number (a guest order and a later website account are one
  person). Customers without a website account can use coupons here. The coupon is saved like a website
  coupon (it counts toward the limit) and the order's Discount = coupon + staff discount.
- **Checked again at Place Order.** A coupon that ended, or was used up on that number, in the meantime
  stops the order with the website's own message and nothing is written; the page fetches fresh figures.
- **Delivery charge says which rule it follows.** Under "Delivery charge": the area (Rangpur Sadar /
  Rangpur / Dhaka), "Other areas" for the 130 default, or "Choose District and Thana" before an address
  is chosen. Choosing another District or Thana (or an earlier address) brings the automatic charge
  back even after someone typed a different charge.

Not changed: website checkout, the POS till, Coupons and Campaigns admin pages, receipts.

Files: `app/Services/ManualOrderService.php`, `app/Support/OrderTotals.php` (new `deliveryRule()`,
`deliveryCharge()` gives the same figures as before), `app/Http/Controllers/Admin/OnlineOrderController.php`,
`app/Http/Requests/ManualOrderRequest.php`, `resources/js/services/manualOrderRules.js`,
`resources/js/components/admin/onlineOrders/OnlineOrderCreateComponent.vue`,
`ManualOrderItemSearchComponent.vue`, `resources/js/languages/{en,bn,ar}.json` (10 `manual_order` keys);
tests `tests/Feature/ManualOrderOffersTest.php`, `tests/js/manualOrder.test.js`,
`tests/js/manualOrderPage.test.js`.

## Steps

Before: phpMyAdmin -> Export (MASCOT-AI's three migrations add six tables and one sidebar row).
Upload the zip to `public_html` with File Manager, then over SSH:

    cd ~/domains/suglow.com/public_html
    ls -lh suglow-ADD-ORDER-OFFERS-2026-12-11.zip
    php artisan down
    unzip -o suglow-ADD-ORDER-OFFERS-2026-12-11.zip
    rm suglow-ADD-ORDER-OFFERS-2026-12-11.zip
    composer dump-autoload
    php artisan optimize:clear
    php artisan migrate --force
    php artisan route:cache
    php artisan view:cache
    php artisan up
    php artisan seo:llms

`migrate --force` should print three lines ending in DONE:
`2026_12_05_000001_create_adviser_daily_counts_table`, `2026_12_05_000002_add_ai_helper_menu`,
`2026_12_06_000001_create_adviser_ai_tables` (if they were run already, "Nothing to migrate").

One line (stops before maintenance mode if the zip is missing):

    cd ~/domains/suglow.com/public_html && { [ -f suglow-ADD-ORDER-OFFERS-2026-12-11.zip ] || mv ~/suglow-ADD-ORDER-OFFERS-2026-12-11.zip . ; } && php artisan down --retry=60 && unzip -o suglow-ADD-ORDER-OFFERS-2026-12-11.zip && rm suglow-ADD-ORDER-OFFERS-2026-12-11.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache ; php artisan up ; php artisan seo:llms

## Checks after the deploy

    curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1

`build/assets/app-CkHCdcrU.js` (it was `app-DBgiWhez.js`).

    curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/adviser/ai

`401` = the routes are re-cached (before: `404`).

    curl -s https://suglow.com/api/frontend/adviser/faq

`{"data":[]}` = the migrations ran.

Then in the admin: **reload the page (F5) on every computer that has Add Order or a till open.** Open
Online Orders -> Add Order: the Discount box has `%` and `৳`, and under "Delivery charge" it says
"Choose District and Thana" until an address is chosen. The Coupon box appears only when a coupon is
inside its dates (on 2026-12-11 the live site had none, and no running campaign either).

## Known limits

- A coupon with "Maximum discount" 0 takes 0 off (the website's rule), so it is never picked. A coupon's
  "Limit per user" of 0 makes it unusable, as on the website.
- A % discount is a share of the items subtotal before the coupon, as at the till.
- The district names under "Delivery charge" are in English in the Bangla screen (as saved).
- Not clicked through on the live shop. Checked in a browser against the real page with answers recorded
  from the real API (search, customer, quote): campaign line, automatic coupon, "No coupon", 5%, the
  order body sent, Bangla, one-column layout.
- The website checkout takes its coupon lock after its first read, the way Add Order did before the
  review fix below. Two website orders on one number at the same instant could in theory both use a
  coupon's last use. Not changed here (website checkout is out of this release).

## To undo

Deploy `suglow-CASH-RESEND-2026-12-07.zip` again (old-releases folder) with the commands of its note:
Add Order is as before. No data to undo: orders placed with a coupon keep their `order_coupons` row.

## Tests

- `tests/Feature/ManualOrderOffersTest.php` 15/15. All Add Order tests (`--filter ManualOrder`)
  78/78, `OrderTotalsTest` 21/21, `GuestCouponTest` 3/3.
- Full PHPUnit 2026-12-11: 2513 tests, 2512 passed, 2 skipped, 1 failure:
  `SeoStructuredDataTest::test_a_category_page_states_when_its_products_last_changed` read the clock
  twice across a second boundary (15:05:40 vs 15:05:39). Run again: 25/25. Not related to this release.
- `npm test` 995/995, including the page test for a quote reply that lands after staff changed the
  form (fails without the fix, passes with it).
- An independent code review found no total mismatch between page and server. Its two timing findings
  are fixed: (1) a quote reply already on its way is ignored once the form changes, so it cannot bring
  back an old coupon and free Place Order; (2) `store()` takes the coupon lock as its very first
  statement, so on MySQL the use count it reads afterwards includes a parallel order on that coupon.
- `scripts/test-release.ps1` and the zip comparison against CASH-RESEND: only this release's files,
  the retired CASH-RESEND note and `public/build` differ.
