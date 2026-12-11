# Incomplete Orders — design

Date: 2026-11-23. Approved by the owner in chat ("As they type", then "Approve").

## Intent

The owner wants to call or WhatsApp shoppers who started an order on suglow.com
and did not finish, and win the order back. Today those people are invisible:

- The server learns about a guest only when they press **Continue to payment**
  (GuestGateComponent → `POST auth/guest/start` creates an `is_guest` user,
  then `frontendAddress/save`). Anyone who types their details and leaves before
  that button leaves nothing.
- The basket lives only in the browser (`frontendCart`, persisted to
  localStorage), so even for guests who pressed the button nobody can see what
  they wanted.
- Logged-in customers who reach checkout and leave leave no trace; bKash drafts
  abandoned at the gateway are deleted after 3 days (`orders:sweep-drafts`).

Success: an admin page listing those shoppers, newest first, with everything
needed for one phone call — name, number, address, basket, how far they got —
and a Telegram ping so the call can happen while the shopper is still warm.

## Goals

1. Capture a checkout attempt **as soon as a valid Bangladeshi mobile number is
   typed** in the guest form (owner's choice), updating it as the shopper
   types, presses Continue, opens the payment page and presses Confirm Order.
2. Capture logged-in (and returning guest-session) customers when they open
   the checkout / payment page.
3. Admin → Online Orders section → **Incomplete Orders** page: tabs, call /
   WhatsApp buttons, basket, status, note.
4. A row becomes **Ordered** automatically when that phone number has a real
   purchase after the attempt started — website order or a staff-typed Add
   Order after the call.
5. One Telegram message per attempt when the shopper has been gone 30 minutes
   without ordering.
6. On deploy, guests from the last 30 days who pressed Continue but never
   ordered appear in the list (no basket for them).
7. Rows older than 90 days are deleted automatically.

## Non-goals

- A "Make order from this" button that pre-fills Add Order (possible later).
- Automatic SMS / WhatsApp messages to shoppers.
- Capturing anything before a valid mobile number is typed (no name-only or
  address-only rows).
- Changing how orders, guest sessions or the cart work.

## Anti-goals (a failure even if it "works")

- The capture ever slowing, blocking or erroring the checkout. Every capture
  call is fire-and-forget; the endpoint always answers 204, never 401/422
  (a 401 would sign the store out — see `services/sessionGuard.js`).
- Creating users, guest sessions or addresses while someone types (that would
  hand out logins for any typed number and pollute customers / SMS audiences).
- Calling someone who already ordered: Ordered detection must cover every
  stored phone form (`1712345678` and `01712345678`) and every purchase source.
- A Telegram flood (backfilled or old rows must never alert).
- Returning any stored lead data from the public endpoint.

## Constraints (from the project)

- Throttles must carry a named bucket (`throttle:N,M,name`; ThrottleBucketsTest).
- Admin routes sit behind `auth:sanctum, active, staff, branch`; every admin
  controller method needs a permission (admin route-coverage test).
- Language JSON files repeat keys: add keys as text, never JSON round-trip.
- Iconly has missing glyphs (`lab-line-call`, lock, wallet, plus/minus/close…):
  use Font Awesome for the call/WhatsApp icons.
- Users store `phone` as local digits without the 0 (`1712345678`) plus
  `country_code` `+880`; old accounts may carry the leading 0.
- A purchase is `Order::scopePurchase()` (online needs `active = YES`, POS needs
  PAID, never cancelled/rejected). Manual orders create or reuse a user with the
  phone (ManualOrderService), so phone matching on `users` covers them.
- Telegram goes through `App\Services\TelegramNotifier` (`enabled()`, `send()`,
  `escape()`), the same shop chat as POS / online-order alerts.
- The scheduler runs from the server cron; ScheduleFallback is the backup.
- Another session is editing checkout/order files today (FrontendOrderService,
  PaymentController, frontendCart.js, OrderObserver, routes/console.php,
  ScheduleFallback, new PlacedOrderNotifications). Touch shared files with small
  additive edits only.

## Approaches considered

1. **New `checkout_leads` table fed by a public capture endpoint** — chosen.
   Self-contained, nothing about orders or sessions changes, the basket and the
   step reached are stored with the person.
2. Create guest users/addresses as people type — rejected: mints a login for
   any typed number, fills the customer list, follow-up page and SMS audiences
   with strangers.
3. Use bKash draft orders — rejected: they exist only after Confirm Order and
   are swept after 3 days; most shoppers leave earlier.

## The design

### Data: `checkout_leads`

| column | notes |
|---|---|
| id | |
| token | string(64), unique — the browser's attempt id |
| user_id | nullable FK users, null on delete — the session's user, when there is one |
| name | string(120) nullable |
| phone | string(20) — local digits `1XXXXXXXXX` |
| country_code | string(8), `+880` |
| state | district, string(100) nullable |
| city | thana, string(100) nullable |
| address | text nullable (≤ 500 chars) |
| items | JSON: `[{product_id, variation_id, name, variation, quantity, price}]` |
| total | decimal(13,2) nullable |
| step | tinyint: 1 typing details, 2 pressed Continue / address chosen, 3 payment page, 4 pressed Confirm Order |
| status | tinyint: 1 New, 2 No answer, 3 Call back, 4 Not interested |
| note | text nullable |
| handled_by | nullable FK users (who last set status/note) |
| notified_at | datetime nullable (Telegram sent) |
| ordered_order_id | nullable FK orders, null on delete (see Ordered detection) |
| ordered_at | datetime nullable |
| last_seen_at | datetime — last capture from the browser |
| timestamps | |

Indexes: phone, last_seen_at.

`step` only ever goes up for a given row. Status is staff-owned; captures never
change it.

### Capture endpoint

`POST /api/frontend/checkout-lead` in the frontend group (x-api-key like its
neighbours), always 204.

- Phone normalised server-side (Latin digits, drop `+880`/`880`/`0`); anything
  not `^1[3-9]\d{8}$` is ignored (still 204).
- If a sanctum user is signed in (cookie token), their name/phone fill in what
  the payload lacks; `user_id` is set.
- Upsert: the row with this `token` if it is **open** (no purchase since it
  started, status ≠ Not interested) and was seen in the last 7 days; otherwise
  that row gives up its token (column nullable) and is left as it is. Next, the
  newest open row with the same phone seen in the last 7 days — so one person
  keeps one row; else a new row, but at most 30 new rows per IP per hour
  (RateLimiter, bucket `checkout-lead-new`; *builder's call*: 30, not 10,
  because Bangladeshi carriers put many shoppers behind one CGNAT address and
  a refused capture is invisible). A returning browser whose old row is
  Ordered, Not interested or stale therefore starts a fresh row.
- *Builder's call:* a capture only writes fields it actually carries: blank
  name/address/district/thana never erase saved ones, and an empty basket never
  replaces a non-empty one (the cart can read empty for a moment while it
  rehydrates). A non-empty basket replaces the old basket whole.
- Route throttle `throttle:120,1,checkout-lead` (typing sends one capture per
  1.5 s pause; CGNAT shares the counter).
- Items: at most 50 lines, quantity 1–999; product names read from the database
  (unknown product ids dropped); variation label and price taken from the
  payload, truncated / clamped. Total numeric, clamped ≥ 0.
- `last_seen_at = now()`; step = max(old, new).

### Storefront

`resources/js/services/checkoutLead.js`:
- `token()` — attempt id in localStorage (`checkout-lead-token`), created on
  first use (`crypto.randomUUID` with a fallback).
- `capture(payload, { now })` — debounced 1.5 s per page; `now: true` sends at
  once. Fire-and-forget; errors swallowed.
- `fromCart(store)` — items (product_id, variation_id, name, variation_names,
  quantity, price) + total from `frontendCart`.
- `reset()` — forget the token after an order is created, so the next checkout
  is a new attempt.

Hooks:
- **GuestGateComponent**: deep watch on the form; once `phoneService.isValid`
  → capture step 1 (debounced). After a successful submit → capture step 2 now.
  A short line under the form: "We keep these details so we can help if your
  order doesn't go through." (en + bn).
- **CheckoutComponent** (signed-in layout): after the address list syncs →
  capture step 2 with the profile's name/phone and the selected shipping
  address (skipped when there is no phone).
- **PaymentComponent**: on mount → step 3; in `confirmOrder` just before
  `frontendOrder/save` → step 4 now; on success → `reset()`.

### Ordered detection

A lead is **Ordered** when some customer row on the lead's number owns an
order in `Order::purchase()` created at or after the lead's `created_at`.
"On the number" mirrors `ManualOrderService::customersOn()`: `users.phone` in
`[p, '0'.p, '880'.p, '+880'.p]` with `country_code` in `['+880', '880', '',
null]` — legacy rows carry every one of those forms.

*(Builder's call, after the review: stored and refreshed rather than computed
per row in SQL.)* Columns `ordered_order_id` (nullable FK orders, null on
delete) and `ordered_at`. `CheckoutLead::refreshOrdered()` takes the not-yet-
ordered leads seen in the last 90 days (or a given set), looks up purchases for
all their numbers in one indexed `whereIn('users.phone', …)` query per 500
leads, and stamps the earliest qualifying order. It runs at the start of every
admin list/summary request, before the Telegram run, and on the candidate row
inside a capture — so a late cash confirmation or a staff Add Order is picked
up without hooks into the order code, and the tab filters are plain column
checks. Once Ordered, a lead stays Ordered.

### Admin

API (`permission:incomplete-orders`), under `/api/admin/incomplete-orders`:
- `GET /` — `tab` = `open` (default: not ordered, status ≠ Not interested) |
  `ordered` | `closed` (Not interested, not ordered) | `all`; `search` on name /
  phone; paginated 20, newest `last_seen_at` first.
- `GET /summary` — counts per tab.
- `PATCH /{lead}` — `status` and/or `note`; sets `handled_by`.

Permission `incomplete-orders` (new), granted by the migration to every role
that holds `customers` (the Customer Follow-up roles), and mirrored in the
seeders. Menu row `incomplete-orders` beside `online-orders`, language key
`incomplete_orders`.

Page `/admin/incomplete-orders` (IncompleteOrdersComponent): tab bar with
counts, search, rows showing time ago, name, phone (display `01…`), Call
(`tel:+880…`) and WhatsApp (`https://wa.me/880…`) buttons, district / thana /
address, basket lines with quantity and total, step label, Ordered badge with
order link, status select and note (saved on change / blur). Mobile-friendly
cards; staff will use it on a phone.

### Telegram

`php artisan checkout-leads:notify`, every 5 minutes: leads with
`notified_at` null, `last_seen_at` between 6 hours and 30 minutes ago, status
New, not ordered → one "Incomplete order" message each (name, number, district,
items, total, step, admin link), at most 20 per run, then `notified_at = now()`.
Nothing when Telegram is disabled (rows still marked, so enabling it later does
not flood).

### Housekeeping

- `php artisan checkout-leads:prune` daily: delete rows with `last_seen_at`
  older than 90 days.
- `php artisan checkout-leads:backfill --days=30` (run once at deploy): for
  each guest user created in the window that has an address and whose number
  has no purchase since — newest per number, skipping numbers that already have
  a lead — insert a step-2 lead with the newest address, empty items,
  `created_at`/`last_seen_at` = the guest's `created_at`, `notified_at = now()`.

## Left to the builder

- Exact Vue layout and styling (follow the Customer Follow-up / Online Orders
  pages), the step and status labels' wording in Bangla.
- Whether capture reads the profile from `authInfo` or the server's session
  user wins (server wins when both exist).
- Test structure; the tests listed in the plan.
- Registering the new commands with ScheduleFallback if it runs the other
  periodic commands.
