# Deploy: Steadfast fixed and live - customer risk that works, parcel status that updates itself, a clearer Online Orders list (2026-11-17)

One zip: `suglow-COURIER-LIVE-2026-11-17.zip`, the whole website code.

It is built on `suglow-ORDER-ACTIONS-2026-11-17.zip`, which is what the site
is serving today (bundle `app-BgbRQbeP.js`). Deploy only this zip, and never
an older zip after it.

**This release has one migration. Export the database in phpMyAdmin before
you deploy.** It adds two columns to `steadfast_parcels` (Steadfast's tracking
message and time) and one to `steadfast_fraud_checks`, and **empties
`steadfast_fraud_checks`**: those rows came from the old fraud check that
said "no courier history" for everyone; they are asked again by themselves.

## What was wrong (owner's screenshot, 17 Nov)

- **"New: no courier history" for every customer.** The list asked
  Steadfast's older `/fraud_check/{phone}` first; on the live shop it
  answered "no parcels" for everyone. It also read an empty ratio as a clean
  record. It now asks only Steadfast's current fraud API
  (`/fraud_check/score/{phone}`), and "New customer" is shown only when
  Steadfast says the number has never had a parcel.
- **Parcels stuck on "Booked".** Those were booked before the last release and
  had not been read yet: the status was only read every 30 minutes, and only
  if the server cron runs. Steadfast itself was connected (the consignment
  numbers are real).
- **Hard to read.** Small badges and icons with no explanation.

## What it adds

### A clearer Online Orders list

- A blue line at the top says what the two Steadfast columns mean.
- **Customer risk** (its own column): **Good customer** (green, 80%+ of their
  parcels taken), **Be careful** (amber, 50-79%), **High risk** (red, under
  50%), **New customer** (never had a Steadfast parcel), **No result yet**
  (has parcels, none finished). Under it in words: "9 delivered, 16 returned
  (36% taken)", red "2 fraud reports" when other shops reported the number,
  and "Checked 2 h ago - Check again". Open orders are checked by themselves
  (pending ones first, up to 10 each time the list opens).
- **Steadfast delivery**: "Booked, waiting for pickup", "On the way to
  customer", "On hold at Steadfast", "Delivered to customer", "Returned, not
  delivered", "Problem (lost or damaged): call Steadfast"... with Steadfast's
  own message in quotes ("Rider assigned: ..."), "Track parcel 321113148",
  and "Updated 5 min ago - Check now". A pending order says "Goes to
  Steadfast when you accept"; one never sent has a "Send to Steadfast" button.

### Parcel status that updates itself

1. **Steadfast's webhook (instant).** Admin -> Settings -> Steadfast Courier
   now shows a **Callback URL** and an **Auth Token** with Copy buttons and
   three steps. Paste both into the Webhook page of your Steadfast merchant
   panel once; from then on Steadfast tells the website the moment a parcel
   moves, and a delivered parcel turns its order Delivered within seconds.
2. **The list checks its own rows**: when it opens, and every 3 minutes while
   it stays open, it asks Steadfast about the parcels on screen that can still
   move (only those not read for 3 minutes).
3. **Every 10 minutes** for all moving parcels (was 30), from the cron - and
   now also from the website itself when the cron is not running.

### `php artisan steadfast:check 01XXXXXXXXX`

Prints what Steadfast actually answers: the balance (keys right?), the
customer record for that phone (the current API and the old one side by
side), the newest parcel's status, whether the cron runs, when statuses were
last read, and whether the webhook token exists. Never prints the keys. Run
it if anything on the list looks wrong and send the output.

## Deploy

Over SSH, one command per line:

    cd ~/domains/suglow.com/public_html
    php artisan down
    unzip -o suglow-COURIER-LIVE-2026-11-17.zip
    rm suglow-COURIER-LIVE-2026-11-17.zip
    composer dump-autoload
    php artisan optimize:clear
    php artisan migrate --force
    php artisan route:cache
    php artisan view:cache
    php artisan up

Or in one paste:

    cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-COURIER-LIVE-2026-11-17.zip && rm suglow-COURIER-LIVE-2026-11-17.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache ; php artisan up

No new packages: `composer install` is not needed.

## Then, once: the webhook

1. Admin -> Settings -> **Steadfast Courier**. Under "Instant parcel updates
   (Webhook)" copy the **Callback URL** (`https://suglow.com/api/steadfast/webhook`)
   and the **Auth Token**.
2. Steadfast merchant panel -> the **Webhook** page (under API or Settings):
   paste both, save. If the panel has a "test" button, press it.
3. If Steadfast says the test failed, nothing breaks: the 10-minute check and
   the list's own check still update every parcel.

## Checks after the deploy

    curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1

`build/assets/app-27Pl2_a5.js` = the new code is live (before: `app-BgbRQbeP.js`).

    curl -s -o /dev/null -w "%{http_code}\n" -X POST https://suglow.com/api/steadfast/webhook

`401` = the webhook is live and refuses a call without the token. `404` =
`route:cache` did not run.

    php artisan migrate:status | grep 2026_11_17_000003

`Ran`.

    php artisan steadfast:check 01XXXXXXXXX

(a real customer's number from a recent order). "Customer record ...
(fraud_check/score, what the list uses): HTTP 200" followed by numbers =
the customer check works. Anything else: send me the whole output.

In the admin: Online Orders shows the blue explanation line and the two
columns **Customer risk** and **Steadfast delivery**; within a few seconds of
opening it the "Booked" parcels change to their real status.

## What was not verified

- No Steadfast keys here: the score API and webhook shapes come from
  Steadfast's own Laravel package, an SDK built against the live API and a
  maintained fraud-checker package, not from your account. `steadfast:check`
  shows the real answers.
- The webhook needs Steadfast's servers to reach suglow.com through the
  Hostinger CDN; if their test fails, the other two ways still update.

## What was tested

- PHPUnit, the whole suite. `tests/Feature/OnlineOrderListActionsTest.php`
  now has 42 tests: the score API only (keys in any case, `data` wrapper,
  ratio-only, null ratio is never clean, "none" band, refusals in plain words),
  the webhook (token required, delivered -> order Delivered, tracking message,
  out-of-order and backward news ignored, other shops' parcels ignored,
  invoice-only parcels), the list's own refresh (only stale moving rows), the
  10-minute schedule and its cron-less fallback, `steadfast:check` never
  printing the keys. `SteadfastCourierTest` checks the webhook token is stored
  encrypted and stays the same.
- `npm test`, the whole suite (`tests/js/onlineOrderActions.test.js`: the
  words, colours and icons, "updated 5 min ago", which rows are read again,
  ten checks at most, every label in English, Bangla and Arabic).
- The list, the order page and the Settings webhook box opened in a browser
  against a stand-in API answering with what the real endpoints sent.
