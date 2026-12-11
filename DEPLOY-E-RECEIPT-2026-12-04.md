> **DO NOT DEPLOY THIS ZIP (retired 2026-12-05).** It was live until suglow-RECEIPT-WORDING-2026-12-05.zip, which is built on it and contains all of it (the E-receipt, the lock and its migration included). Deploying this one after RECEIPT-WORDING would bring back the old lock-page wording. Deploy it again only to undo RECEIPT-WORDING.

# Deploy: E-receipt at the till + the bill link locked by phone number (2026-12-04)

Zip: `suglow-E-RECEIPT-2026-12-04.zip`, built on the live `suglow-GOOGLE-UPDATE-2026-12-03.zip`
(bundle `app-CjlU_ANI.js` -> `app-DBgiWhez.js`). One migration (two columns on `pos_receipt_links`). No new package.

**Deploy THIS zip only.** It contains all of GOOGLE-UPDATE. Never deploy GOOGLE-UPDATE, ATTENDANCE-FINE or an
older zip after it: that would undo this release.

## What the owner asked

1. "make a option in pos like if i select e-recept then total purchage recept will go to customer phone number
   with message and customer can see that as there is a link can see bill of his purchage"
2. "cashier would choose e recept"
3. "skip for walking customer"
4. "redesign for bill link system, stronger the security"

## What this release changes

### 1. E-receipt in the till's payment box

- POS -> Order -> the payment box has one new line above the Confirm button:
  `[ ] E-receipt (SMS)  bill by SMS to 01712345678 (Rahim Uddin)`.
- Not ticked: the sale works exactly as before ("Confirm & Print Receipt").
- Ticked: the button reads "Confirm & Send E-receipt". After the sale the customer gets ONE SMS with the
  shop, time, date, invoice number, total and a link to the whole bill.
- It can be ticked only when the till's customer is a saved customer with a mobile number. For the Walking
  Customer (or a customer with no number) the line is grey and says why. The server checks the same thing
  again, so a sale can never ask for an e-receipt that has nobody to go to.
- Every sale starts unticked. Changing the customer unticks it too: a tick made for one number never goes
  to another.
- The sale never waits for the SMS company. The receipt on screen has a line at the top that says what
  happened (it is never printed):
  - amber "Sending the e-receipt to 017...",
  - green "E-receipt sent to 017...",
  - red "E-receipt NOT sent to 017..." with the reason (for example "1007: Balance Insufficient" or
    "No SMS gateway is switched on.") and "Print the receipt for the customer instead",
  - amber "E-receipt not confirmed yet" when the SMS company gave no answer in about 25 seconds: the sale's
    page under POS Orders then has the answer.
  The Print button stays on that receipt in every case.

### 2. The bill link is locked by the customer's own number

- Until now, whoever held the link could open the bill for 3 days.
- Now the link opens a lock page first: "Enter the last 4 digits of the mobile number this SMS was sent to"
  (English and Bangla, Bangla digits accepted). Only the right 4 digits show the bill.
- 5 wrong tries lock that link for good. Nobody can unlock it, the shop included; the customer gets a printed
  copy at the shop (POS Orders -> the sale -> print).
- The lock page shows nothing of the sale: no name, no number, no amount. Link previews (WhatsApp, Messenger,
  Facebook) and robots therefore see only the lock.
- Nothing is kept on the customer's phone (no cookie): every opening asks for the digits again.
- At most 20 tries a minute from one internet address, on top of the 5 per link.
- Links stay valid for 3 days, as before.

### 3. The sale's page keeps the record

POS Orders -> a sale -> "Receipt link (SMS)" now also shows "Wrong number typed N time(s)" and, for a locked
link, "Locked <time> after 5 wrong numbers". The note under it explains the 4 digits and the 5 tries.

## Settings to know

- **Settings -> Notification Alert -> SMS -> "POS Order Message" switch** still decides the AUTOMATIC message:
  - Off (as it ships): an SMS goes only when the cashier ticks E-receipt.
  - On: every till sale to a saved customer gets the SMS, ticked or not (as before). With E-receipt ticked
    it is still one SMS, never two.
- The wording of the e-receipt SMS is the shop's own "POS Order Message" text when that text contains
  `{link}`; otherwise: `Thanks for shopping at {shop} at {time} on {date}. Invoice: {order}, TK.{total},
  Details: {link}`.
- An SMS gateway must be switched on (Settings -> SMS Gateway). Without one the till says so in red.

## Steps

Before: phpMyAdmin -> Export (this release adds two columns to `pos_receipt_links`).
Upload the zip to `public_html` with File Manager, then over SSH:

    cd ~/domains/suglow.com/public_html
    ls -lh suglow-E-RECEIPT-2026-12-04.zip
    php artisan down
    unzip -o suglow-E-RECEIPT-2026-12-04.zip
    rm suglow-E-RECEIPT-2026-12-04.zip
    composer dump-autoload
    php artisan optimize:clear
    php artisan migrate --force
    php artisan route:cache
    php artisan view:cache
    php artisan up
    php artisan seo:llms

`migrate --force` should print `2026_12_04_000001_add_phone_check_to_pos_receipt_links ... DONE`.
`seo:llms` is there because every zip brings its own stale copy of `public/llms.txt`.

One line (stops before maintenance mode if the zip is missing):

    cd ~/domains/suglow.com/public_html && [ -f suglow-E-RECEIPT-2026-12-04.zip ] && php artisan down --retry=60 && unzip -o suglow-E-RECEIPT-2026-12-04.zip && rm suglow-E-RECEIPT-2026-12-04.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache ; php artisan up ; php artisan seo:llms

## Checks after the deploy

    curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1

`build/assets/app-DBgiWhez.js` (it was `app-CjlU_ANI.js`).

    curl -s -o /dev/null -w "%{http_code}\n" -X POST https://suglow.com/r/BCDFGHJKMNPQRSTV

`404` = the new lock is live and the routes are cached (before this release: `405`, measured on the live
site 2026-12-04).

    curl -s https://suglow.com/r/BCDFGHJKMNPQRSTV | grep -c "This receipt link is closed"

`1`, as before: a link that opens nothing still gets the plain "closed" page.

Then one real sale: POS -> choose your own saved customer (your own number) -> Order -> tick
"E-receipt (SMS)" -> Confirm. The receipt should turn green within a few seconds, the SMS should arrive,
the link should ask for 4 digits and show the bill after the right ones. Reverse the sale afterwards
(POS Orders -> the sale -> Reverse sale).

## Known limits

- "Sent" means the SMS company accepted the message, not that the phone received it.
- Links already sent in the last 3 days keep working, but they also ask for the 4 digits from now on.
- The lock stops somebody who has only the link (a forwarded message, a shared screen, a guess, a preview
  robot). It does not stop somebody who holds the customer's phone, or who knows both the link and the
  customer's number. The SMS company handles both for every SMS it sends.
- Till purchases are still not listed in the customer's website account.

## To undo

Deploy `suglow-GOOGLE-UPDATE-2026-12-03.zip` again (old-releases folder), with the same commands and without
`migrate`. The two new columns can stay; the older code ignores them.

## Tests

Clean run on 2026-12-04 in the project tree, on the built bundle:
`npm test` 771 tests, 0 failed; PHPUnit 2274 tests, 20340 assertions, 0 failed, 2 skipped (as before).

The first full PHPUnit run had one failure, `PosRoundingTest::test_the_sms_receipt_shows_the_adjustment`: it
opened the bill link directly and got the lock page. That test and its neighbour (which passed only because
the lock page has no "Adjustment" either) now open the bill with the 4 digits. No other test uses the link.

## What is in the zip besides this release's files

Compared file by file with the live `suglow-GOOGLE-UPDATE-2026-12-03.zip` (zipcheck): nothing lost, nothing
added, and nothing changed outside this release's 28 files, `public/build`, the retired GOOGLE-UPDATE note,
and these 14 files, which differ **in line endings only** (the live zip had Windows CRLF copies; the project
folder has them as the repository's `.gitattributes` asks, LF):

    app/Http/Controllers/Frontend/PaymentController.php
    app/Http/Requests/OrderRequest.php
    app/Services/FrontendOrderService.php
    app/Services/OnlineOrderTelegramNotificationService.php
    app/Services/PaymentService.php
    app/Services/PlacedOrderNotifications.php
    app/Support/OrderTotals.php
    database/migrations/2026_11_23_000001_create_placed_order_notifications_table.php
    tests/Feature/GuestCheckoutTest.php, OnlineOrderTelegramTest.php, OrderTotalsTest.php,
    PaymentSecurityTest.php, SiteBugFixTest.php, WalletPaymentSafetyTest.php

Checked with PHP's tokenizer: every one has the same tokens in both copies and no string, heredoc or inline
HTML that runs over a line break, so the running code is the same byte for byte where it matters. The
migration keeps its name, so `migrate` does not run it again.
