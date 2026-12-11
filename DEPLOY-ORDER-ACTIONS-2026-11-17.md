> **DO NOT DEPLOY `suglow-ORDER-ACTIONS-2026-11-17.zip` (retired 2026-11-17).** It went live on 17 Nov (bundle `app-BgbRQbeP.js`), and its code is inside `suglow-COURIER-LIVE-2026-11-17.zip`, which was built on it: deploy that zip with `DEPLOY-COURIER-LIVE-2026-11-17.md`. The old zip is in `old-releases-do-not-deploy`; deploying it after the new one would bring back the "no courier history for everyone" fraud check. The description below is kept as history.

# Deploy: Online Orders list - Accept / Reject / Cancel, parcel status, Steadfast fraud check (2026-11-17)

One zip: `suglow-ORDER-ACTIONS-2026-11-17.zip`, the whole website code.

It is built on `suglow-PRICE-SHEET-WISHLIST-2026-11-16.zip`, which is what the
site is serving today (bundle `app-DLsRagER.js`, `/api/admin/price-sheet`
answers 401). Deploy only this zip, and never an older zip after it.

**This release has two migrations. Export the database in phpMyAdmin before
you deploy.** They add two columns to `steadfast_parcels` and one new table
`steadfast_fraud_checks`. Nothing is changed or deleted.

## What it adds

### On every row of Admin -> Online Orders

- **Pending order: Accept and Reject buttons.** Accept asks "Accept this
  order?" and then confirms it. A delivery order is booked with Steadfast
  exactly as the order page's Accept does. Reject asks for the reason first.
- **Accepted order (Confirmed or On the way): a Cancel button.** It asks for
  the reason. If the parcel is already booked with Steadfast, the box says so:
  the website cannot cancel a parcel at Steadfast (their API has no cancel),
  so cancel it in the Steadfast panel too. Stock goes back to the shelf and a
  paid order's money back to the wallet, as cancelling always did.
- **New "Parcel" column:** where the parcel is at Steadfast now - In review,
  In transit, On hold, Delivered, Cancelled, ... - with the consignment number
  (opens Steadfast tracking) and a small refresh button. "Not booked" (hover
  for Steadfast's reason) with a "Send again" button when Steadfast refused it.
  A cancelled order whose parcel is still live at Steadfast says "Cancel it in
  the Steadfast panel too".
- **Courier record under the customer's name (Steadfast fraud check):**
  "✓9 ✗16 · 36%" = 9 parcels delivered, 16 cancelled, 36% taken. Green 80%+,
  amber 50-79%, red under 50%, grey "New: no courier history"; "2 fraud
  reports" in red when other merchants reported the number. Pending orders are
  checked by themselves when the list opens (one at a time); other rows have a
  "Courier check" link. An answer is kept for 24 hours; the small arrow asks
  Steadfast again.

### On the order page

- The same courier record beside Accept / Reject.
- A **Cancel order** button beside the status box (it had no way to cancel).
- The Steadfast card shows the parcel status with the refresh button.
- The Accept box no longer says "You will not be able to cancel the order!".

### Rules the server now keeps

- Only a **pending** order can be rejected; an accepted one is cancelled.
- A **delivered** order cannot be cancelled (use Return and Refund).
- A second Reject or Cancel is refused, so a paid order is never refunded
  to the wallet twice.
- **Accept from a screen that is out of date is refused.** If someone else
  accepted, rejected or cancelled the order while your list was open, Accept
  says "This order was changed on another screen meanwhile (it is now ...)"
  and the list reloads.

### Parcel status kept fresh by itself

`php artisan steadfast:sync-status` runs every 30 minutes from the cron that
already runs the other jobs. It asks Steadfast about booked parcels that have
not been delivered or cancelled yet (last 45 days, at most 150 a run).

### Delivered at Steadfast = Delivered here

When Steadfast says a parcel is **delivered** (its final status, the money
settled), the order becomes **Delivered** by itself - at the next 30-minute
look, or at once when someone presses the parcel's refresh button. It is the
same as choosing Delivered on the order page: the delivered time is set, the
wallet cashback (when it is switched on) is given, the review reminder starts
and the customer gets the usual "delivered" message.

- Only an order still **Confirmed** or **On the way** moves. A pending,
  cancelled, rejected or already delivered order is never touched.
- "Delivered, awaiting approval" and "Partly delivered" do not move the
  order: staff decide those.
- It happens once, on the step to delivered. If staff move the order back
  afterwards, it is not set to Delivered again.
- The **payment status is not changed**: mark a Cash on Delivery order Paid
  as before.

**Everything Steadfast here appears only while Steadfast is switched on**
(Settings -> Steadfast Courier, with both keys). Accept / Reject / Cancel work
either way.

## Deploy

Retired: no commands here. Deploy only the newest zip in the project folder
(on 17 Nov: `suglow-COURIER-LIVE-2026-11-17.zip` with `DEPLOY-COURIER-LIVE-2026-11-17.md`).
Its migrations were `2026_11_17_000001` and `2026_11_17_000002`.

## Checks after the deploy

    curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1

`build/assets/app-BgbRQbeP.js` = the new code is live (before: `app-DLsRagER.js`).

    curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/online-order/fraud-check/1

`401` = the new routes are live. `404` = `route:cache` did not run.

    php artisan migrate:status | grep 2026_11_17

Both `2026_11_17_000001` and `2026_11_17_000002` say `Ran`.

    php artisan steadfast:sync-status

"Asked about N parcels; M changed." (Steadfast on) or "Steadfast is switched
off; nothing asked." Either way the command is there.

In the admin: Online Orders shows the **Parcel** column; a pending order has
green **Accept** and red **Reject**; a confirmed one has **Cancel**. With
Steadfast on, a pending order's customer gets a courier record line within a
second or two.

## What was not verified

- No Steadfast keys were available here, so the fraud check, the status calls
  and their answers were tested against Steadfast's documented shapes only
  (`/fraud_check/{phone}`, its newer `/fraud_check/score/{phone}`, and
  `/status_by_cid/{id}`). If the courier line says "Courier check failed",
  hover it: the text is Steadfast's own answer.
- Steadfast rate-limits the fraud check per merchant. Answers are kept for a
  day and the list stops checking by itself at the first failure.

## What was tested

- PHPUnit, the whole suite. New: `tests/Feature/OnlineOrderListActionsTest.php`
  (32 tests): the list's parcel and courier record in one query each, nothing
  while Steadfast is off, the fraud check (keys, any key casing, `data`
  wrapper, the score fallback, 24-hour reuse, refusal, outage, bad phone),
  the status refresh and the 30-minute sync (only parcels that can still
  move), booking keeping "in_review", Reject / Cancel rules, a stale Accept
  refused, the list still opening if the Steadfast lookup fails, permissions;
  delivered at Steadfast making the order Delivered (once, only from
  Confirmed / On the way, customer message sent, payment status untouched,
  not for "awaiting approval" or "partly delivered").
- `npm test`, the whole suite. New: `tests/js/onlineOrderActions.test.js`.
- The list and the order page clicked through in a browser against a stand-in
  API answering with what the real endpoints sent: Accept (booked, toast),
  Reject (reason required), Cancel with the Steadfast warning, parcel refresh,
  Send again refused, courier record good / risky / new / failed, Bangla.
