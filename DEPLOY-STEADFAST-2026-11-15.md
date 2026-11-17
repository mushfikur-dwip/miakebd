> **DO NOT DEPLOY `suglow-STEADFAST-2026-11-15.zip` (retired 2026-11-15).** It went live on 15 Nov and its code is inside `suglow-THANA-BANGLA-2026-11-15.zip`, which was built on it: deploy that zip with `DEPLOY-THANA-BANGLA-2026-11-15.md`. The old zip is in `old-releases-do-not-deploy`; deploying it would roll the site back. **The steps under "Then, in the admin" are still to be done** if you have not done them yet. The description below is kept as history.

# Deploy: Steadfast Courier, Thana on every delivery address, new delivery charges (2026-11-15)

One zip: `suglow-STEADFAST-2026-11-15.zip`, the whole website code. It is built
on `suglow-FASHION-2026-11-15.zip` (live since 15 Nov) and contains it, so
deploy only this zip, and never an older zip after it.

## What it adds

### 1. Confirmed online orders go to Steadfast by themselves

- **Accept an online order and its parcel is booked with Steadfast.** Customer
  name, 11-digit phone, address with thana and district, the order number as
  the invoice, the products as the item description.
- **Add Order too.** An order staff save with Add Order is Confirmed at once,
  so it is booked at once.
- **Only delivery orders.** Pick-up orders and POS sales are never sent.
- **Amount the rider collects:** the order total for Cash on Delivery; `0` for
  an order that is already paid (bKash, wallet, or "paid" ticked in Add Order).
- **Never twice.** One order makes one parcel, however often the buttons are
  pressed. Moving an old order back to Confirmed sends nothing.
- **The order page shows it.** A "Steadfast Courier" card with the consignment
  ID, the tracking code, a "Track parcel" link and the amount to collect.
- **If Steadfast says no** (wrong phone number, no balance, internet down) the
  order is still confirmed. The card shows Steadfast's reason and a **Send
  again** button. An order confirmed before this release shows **Send to
  Steadfast**.
- **Cancelled after booking:** the card reminds you to cancel the parcel in the
  Steadfast panel as well. The website does not cancel parcels at Steadfast.
- **Settings → Steadfast Courier:** an On/Off switch, the API Key and the
  Secret Key, and a **Check connection** button that shows your Steadfast
  balance when the keys are right. The keys are stored encrypted and are never
  shown again after saving.

It is **Off** until you switch it on. Nothing is sent to Steadfast before that.

### 2. Thana on every delivery address

- A **Thana** box under District, listing the thanas of the chosen district
  (597 in all: every upazila, plus the city thanas of Dhaka, Chattogram,
  Khulna, Rajshahi, Sylhet, Barishal, Rangpur, Gazipur and Narayanganj).
- It is on the **website checkout** (guest form and saved-address form), on
  the customer's **My Addresses** page, and on the admin **Add Order** form.
  It is required on all three.
- A customer whose saved address has no thana yet: at checkout the address
  form opens by itself with the Thana box marked, and "Save and Pay" waits
  for it.
- The thana is printed on the order page, in the Telegram order message, on
  the parcel sent to Steadfast, between the address and the district.

### 3. Delivery charges by thana

| Where | Charge |
|---|---|
| Rangpur city (thanas: Haragach, Hazirhat, Kotwali, Mahiganj, Parshuram, Rangpur Sadar, Tajhat) | 50 |
| The rest of Rangpur district | 70 |
| Dhaka district (the city and Savar, Keraniganj, Dhamrai, Dohar, Nawabganj) | 95 |
| Everywhere else | 130 |

- They are set by one command at deploy (below) and stay ordinary settings:
  **Settings → Shipping Setup**. A delivery area there now has an **Only these
  thanas** box: empty = the whole district, filled = a city charge for those
  thanas.
- An old saved address with no thana pays the district charge (Rangpur 70)
  until the customer adds the thana.
- If another district has a charge of its own in Shipping Setup, it keeps it.
  The command lists those when it runs; delete one there to put that district
  on 130.

## Deploy

Retired: no commands here. Deploy only the newest zip in the project folder.
`php artisan delivery:set-charges` is still in the code and safe to run again.

## Then, in the admin

1. In your Steadfast merchant panel, copy the **API Key** and the **Secret Key**.
2. Admin → Settings → **Steadfast Courier**: paste both, choose **On**, Save.
3. Press **Check connection**. "Connected to Steadfast. Balance: … Tk" means
   the keys are right. Anything else is Steadfast's own answer (wrong key,
   account not approved for API).
4. Accept one real order and open it: the Steadfast Courier card should show a
   consignment ID. Find the same parcel in your Steadfast panel.
5. Settings → **Shipping Setup**: the list should show Dhaka 95, Rangpur 70,
   and Rangpur with the seven city thanas 50.

## Checks after the deploy

    curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1

`build/assets/app-BRUvOA9_.js` = the new code is live (before: `app-DBKAQ195.js`).

    curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/setting/steadfast

`401` = the new routes are live. `404` = `route:cache` did not run.

    curl -s https://suglow.com/data/bd-thanas.json | head -c 60

Starts with `{"Bagerhat":["Bagerhat Sadar"` = the thana list is there.

    curl -s https://suglow.com/api/frontend/order-area | grep -o '"shipping_cost":"[0-9]*"' | sort | uniq -c

Shows `"50"`, `"70"` and `"95"` = the charges are set. If it needs an API key
header and answers an error, check in the browser instead (below).

In the browser: checkout with District Rangpur + Thana Kotwali shows delivery
50; Thana Pirganj shows 70; District Dhaka shows 95; any other district 130.

## What was tested

- PHPUnit, the whole suite, in a clean copy built from the live zip. New:
  `tests/Feature/SteadfastCourierTest.php` (21 tests) and tests added to
  `ManualOrderTest`, `ManualOrderLookupTest`, `GuestCheckoutTest` and
  `OrderTotalsTest`: what is sent to Steadfast, booked only once, a refusal
  or an outage leaves the order confirmed, the keys encrypted; a thana of
  another district is refused, Add Order requires one; the four charges, the
  district charge on a city address refused, the command safe to run twice.
- `npm test`, the whole suite. New: `tests/js/thanaDelivery.test.js`.
- The screens opened in a browser against a stand-in API: Steadfast settings
  and the order page card; the checkout address form on a phone-size screen
  (thana list follows the district, 50 / 70 / 95 / 130); the Add Order form;
  the delivery area form in Shipping Setup.
- **Not tested: a real parcel at Steadfast.** No Steadfast keys were available
  while building, so the requests follow Steadfast's published API
  (`portal.packzy.com/api/v1/create_order`, headers `Api-Key` / `Secret-Key`)
  but have not yet met the real service. Step 4 above is that test.
- **Not compared with Steadfast's own thana list.** That list is only readable
  with your keys. The thana goes to Steadfast as part of the address text, so
  a name they spell differently still arrives.

## Good to know

- A customer who had the checkout page open during the deploy and orders to
  Rangpur city may be told the total has changed; reloading the page fixes it.
