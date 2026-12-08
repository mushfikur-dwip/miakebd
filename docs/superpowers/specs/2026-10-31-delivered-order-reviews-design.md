# Reviews after delivery — design

Date: 2026-10-31. Status: approved by the owner on 2026-10-31.

## Intent

When an order is marked Delivered, the customer should be able to rate and
review each product they received with as little friction as possible, and
the shop should ask them to do it a few days later, when they have actually
tried the product.

Today a review is reachable from exactly one place: Account → Order History →
open the order → "Write Review" on each line, which opens a separate page per
product. That page starts with **1 star preselected** (a customer who types a
few words and taps Submit leaves a 1-star review), the text is required, and
after saving the customer lands on Order History rather than back on the
order. Nothing else invites a review: not the product page, not the account
overview, and the "Order Delivered" SMS/email is plain text with no link.
Reviews are rare as a result.

The API side is sound and stays: a review is refused unless the product was
on one of the customer's delivered orders, one review per customer per
product, ownership checks on edit, photo uploads validated.

## Goals

- **Rate in place.** On a delivered order's page every line shows a star row;
  tapping a star opens a short form (optional words, optional photos, Submit)
  without leaving the page. Once rated, the line shows the rating with an
  Edit link.
- **Be reminded.** One SMS/email per delivered order, three days after
  delivery, only if something on it is still unrated, with a one-tap link.
- **One-tap link.** The link opens a page for that order only: its products
  with the same star rows, no login. It works for customers who checked out
  as guests (who cannot log in at all) and for customers whose session has
  expired.
- **Be invited everywhere it makes sense.** The account overview lists
  "waiting for your review" items with the same star rows. The product page
  tells a signed-in buyer "You bought this — rate it" (or shows their rating
  with Edit).
- **No accidental 1-star reviews.** Every form starts with no star selected
  and asks for one.
- **Owner stays in control.** The reminder's text and channels (SMS, email,
  push) live in Settings → Notification Alert like every other order message;
  the owner can switch it off.

## Non-goals

- Review moderation, replies, "helpful" votes, or review incentives
  (coupons for reviews).
- A public "all my reviews" page or a reviews tab in the account menu; the
  overview's pending list and the order pages cover it.
- Reminders for till (POS) sales. Those are handed over at the counter and
  often sit on the Walking Customer row.
- Reminders for orders delivered before this release (see anti-goals).
- A configurable delay in the admin UI. Three days is a code constant.
- "Rate" badges on the Order History table rows.
- Telegram notice to the shop on a new review.

## Anti-goals

- **Spam.** Never more than one reminder per order. Never to orders
  delivered before this release: on deploy there is no stamp of *when* older
  orders were delivered, so none of them qualify. Never to orders with a
  return/refund request. A reminder older than 14 days past delivery is not
  sent at all (the scheduler was down; a two-week-late nudge reads as spam).
- **The link grants nothing but rating.** The signed link lets whoever holds
  it rate the products of that one order in that customer's name, and
  nothing else: no order details beyond product names and pictures, no
  address, no phone, no account. It stops working 60 days after delivery.
- **Caching a signed-in response.** `can_review`/`my_review` on the product
  page are per-user; they ride on the existing rule that bearer-token
  requests bypass the public response cache. Nothing user-specific may be
  marked `shared`.
- **Breaking the existing review pages.** `/account/write-review/:slug` and
  `/account/edit-review/:slug/:id` keep working (bookmarks, old emails); they
  reuse the new form.

## Constraints

- Laravel 12 + Vue 3 SPA, MySQL on Hostinger shared hosting. No new composer
  packages (host lacks ext-sodium). Tests run on in-memory sqlite.
- Scheduled work runs through `routes/console.php` plus
  `App\Support\ScheduleFallback` (a request-driven fallback when cron is
  down); new commands register in both.
- Every numbered `throttle:` on an API route must name its own bucket
  (`tests/Feature/ThrottleBucketsTest.php`).
- Every Vue route must be classified in `App\Support\StorefrontPaths`
  (`tests/Feature/StorefrontNotFoundTest.php`).
- Notification templates are rows of `notification_alerts` (name, language
  key, three messages, three switches); the admin page lists every row, so
  adding a row is what puts the switch on screen (precedent:
  `2026_09_11_000001_add_pos_order_message_notification_alert.php`).
- Guest checkout creates a user row with `is_guest = YES`; the login endpoint
  refuses guest rows; `GuestMergeService` moves guest-owned rows onto the
  claimed account.
- `OrderSmsNotificationBuilder` / `OrderMailNotificationBuilder` /
  `OrderPushNotificationBuilder` send the template text verbatim today (no
  placeholders). The POS message builder already substitutes `{name}`,
  `{order}`, `{total}`.
- A customer SMS to Bangladesh is cheapest in one GSM-7 segment (160 chars);
  the link must stay short.

## Approaches considered

For the nudge (the on-site part is the same in all three):

- **A. A link inside the existing "Order Delivered" message.** Placeholder
  support in the status messages; the owner edits the template. No extra
  SMS, but it arrives before the product has been tried, and the URL risks a
  second SMS segment.
- **B. A separate reminder a few days after delivery with a signed, order-
  scoped link (chosen).** New Notification Alert row with its own switches
  and text; a scheduled job sends it once per order, three days after
  delivery, only when something on the order is unrated. The link needs no
  login, so it works for guests. One SMS per delivered order; the owner can
  turn it off or go email-only. The same `{link}` placeholder becomes
  available in the delivered message, so A is available by editing text.
- **C. The same reminder, link behind a login.** Nobody holding the SMS could
  rate in the customer's name, but guests are locked out and everyone else
  detours through the login page (which also drops them on the home page).

The owner picked B on 2026-10-31.

## Design

### 1. Data

`orders` gains two nullable timestamps:

- `delivered_at` — set by the existing `App\Observers\OrderObserver` the
  first time an order is saved with status Delivered (every path: admin
  status change, the customer's own change, a till sale created delivered).
  Indexed. Never backfilled.
- `review_reminder_sent_at` — set when the reminder goes out, whatever the
  channel outcome, so a failing gateway cannot cause a second attempt later.

`notification_alerts` gains one row, inserted by the same migration if
missing: name "Review Reminder Message", language key
`review_reminder_message`, default text for all three channels

> Hi {name}, how are you liking your order #{order}? Rate your products in one
> tap: {link}

with **SMS ON, email ON, push OFF**. The owner can change any of it in
Settings → Notification Alert.

`product_reviews`: `review` becomes optional at the API; the column stays
NOT NULL and stores `''` when omitted (no schema change). `star` is 1–5.

`GuestMergeService::USER_OWNED_TABLES` gains `product_reviews`: a guest who
rated through the link and later claims the account keeps the reviews.

### 2. Signed link

`App\Support\ReviewLink` (pattern: `App\Support\PaymentLink`):

- `token(int $orderId)`: the first 32 hex characters of
  `hash_hmac('sha256', 'order-review|' . $orderId, APP_KEY)` (128 bits).
- `url(Order $order)`: `{APP_URL}/rate/{id}/{token}`.
- `open(int $orderId, string $token): ?Order` returns the order only when
  the token matches (`hash_equals`), the order is active, status Delivered,
  not a till sale, and `delivered_at` is within the last 60 days. Anything
  else is a 404.

### 3. API

All under `/api/frontend`.

Public, token-guarded (no `auth:sanctum`):

- `GET  /rate/{order}/{token}` → `throttle:30,1,review-link`. Returns order
  serial, the customer's first name, and the lines: product id, name, slug,
  thumbnail, variation names, and `my_review` (id, star, review, images) or
  null. Nothing else about the order or the customer.
- `POST /rate/{order}/{token}` → `throttle:10,1,review-link-store`. Body
  `product_id`, `star` (1–5), `review` (optional, ≤5000), `images[]` (≤5,
  jpg/png/webp ≤2 MB). Refused unless `product_id` is a line of that order.
  Creates the review as the order's customer, or updates star/text if one
  exists (photos only on creation through this route). Returns the review.

Signed-in (`auth:sanctum`, existing group `product-review`):

- `GET /product-review/pending` — the signed-in customer's delivered-but-
  unrated items: product id, name, slug, thumbnail, order id, serial, date
  delivered; one entry per product (latest order wins), newest first,
  capped at 20.
- Existing `POST /product-review` and update: `star` rule `between:1,5`,
  `review` `nullable|string|max:5000`. Unchanged otherwise.

Product page: `SimpleProductDetailsResource` gains `can_review` (signed-in,
received on a delivered order, no review yet) and `my_review` (id, star) or
null. Both are false/null for anonymous visitors, so the anonymous cached
copy is unchanged.

Order status messages (`Order*NotificationBuilder`): `{name}`, `{order}` and
`{link}` are substituted in all six status templates through one small
helper shared with the reminder. Existing templates contain none, so nothing
changes until the owner edits them. So that the owner knows the placeholders
exist, the admin Notification Alert page shows one small line under each
message box of the order status rows and the reminder row: "You can use
{name}, {order} and {link}."

### 4. Reminder job

`php artisan reviews:remind`, hourly in `routes/console.php`
(`withoutOverlapping`) and in `ScheduleFallback` (3600 s). Runs outside
10:00–21:00 in the site's timezone (the app timezone, set from Settings →
Site) do nothing, so nobody is woken by a reminder; the candidates simply
wait for the next daytime run. Each daytime run:

1. Candidates: `status = Delivered`, `active = YES`, not a till sale,
   `delivered_at` between now−14 days and now−3 days,
   `review_reminder_sent_at IS NULL`, no `return_and_refunds` row, customer
   row exists and is active.
2. Per candidate, skip (and stamp `review_reminder_sent_at`, so it is never
   re-examined) when every product on the order already has a review by that
   customer.
3. Otherwise stamp `review_reminder_sent_at = now()` first, then send through
   the switched-on channels using the template row, with `{name}` (first
   word of the customer's name), `{order}` (serial), `{link}`
   (`ReviewLink::url`). SMS goes through the configured gateway exactly as
   the status SMS does; email through `OrderMail` with the subject "How are
   you liking order #{serial}?" instead of the generic "Order Notification";
   push through the existing FCM path. Each channel is skipped when the
   customer lacks the address.
4. Prints how many were sent and skipped. `--dry-run` lists candidates
   without sending or stamping.

### 5. Storefront

One shared component, `RateProductComponent` (props: product summary,
existing review or null, a `submit` function the parent supplies). States:

- **Unrated:** product thumbnail + name, five large outline stars, caption
  "Tap a star to rate". Tapping a star fills the stars, reveals a textarea
  (placeholder "Anything you'd like to add? (optional)"), up to five photo
  slots, and a Submit button. Submit disabled until a star is chosen.
- **Rated:** filled stars, the first line of the text if any, "Edit" link
  that reopens the form prefilled (star and text; photos add/remove via
  the existing endpoints when signed in; on the link page edit covers star
  and text only).
- **Saved:** a brief "Thanks for your review" tick, then the Rated state.

Where it appears:

- **Order details** (`/account/order-details/:id`), status Delivered: one
  `RateProductComponent` under each line, replacing the two router-links.
  Two lines of the same product (two variations) share one review, so both
  show the same state and saving on one updates the other.
- **Account overview**: a card "Waiting for your review" above the order
  history table, listing the pending items (from `/product-review/pending`)
  each with a `RateProductComponent`; hidden when the list is empty.
- **Product page**: when `can_review`, a card near the reviews tab heading
  "You bought this — rate it" with the component; when `my_review`, the
  card shows the rating with Edit. Anonymous visitors see nothing new.
- **Rate page** (`/rate/:order/:token`, public, `noindex`): a slim page
  with the shop header, "Hi {first name}, how are you liking order
  #{serial}?", one `RateProductComponent` per line (uses the token routes
  for save), a "Done" link to the home page. Invalid or expired token: a
  friendly "This link has expired" with a login link.
- **Existing write/edit review pages**: keep their routes; body becomes the
  component; after saving, go back to the page the customer came from
  (`router.back()`; when the page was opened directly and there is nowhere
  to go back to, Order History as today).

Copy goes into `resources/js/languages/{en,bn,ar}.json` under existing
sections (`label`, `button`, `message`).

### 6. Tests

PHPUnit (`tests/Feature`):

- `ReviewLinkTest`: token validity (wrong token 404, not-delivered 404,
  older than 60 days 404, till sale 404); GET exposes products and nothing
  personal; POST stores the review under the order's customer; a product
  not on the order is refused; a second POST for the same product updates
  rather than duplicates; photos accepted on creation; throttle bucket
  names present (covered by `ThrottleBucketsTest` automatically).
- `ReviewReminderTest`: eligibility window (2 days: no; 3 days: yes;
  15 days: no), one reminder per order, fully-reviewed orders are stamped
  and skipped, till sales and returned orders skipped, channel switches
  honoured (SMS off → nothing sent), placeholders filled, `--dry-run`
  stamps nothing, orders without `delivered_at` never qualify.
- `OrderDeliveredStampTest`: `delivered_at` set once on the first save with
  status Delivered through `changeStatus`, not changed by later saves.
- `CustomerDataTest` additions: star 0 refused, star-only review accepted,
  `/product-review/pending` lists only delivered-and-unrated products and
  only the caller's.
- `StorefrontNotFoundTest` picks up `/rate/:order/:token` from the router
  file; `StorefrontPaths` adds `rate` as a private tree.

Node (`tests/js`): `RateProductComponent` starts with no star, enables
Submit only after a star, sends `images[]` only for new files, and the
write-review page no longer defaults to 1 star.

### 7. Deploy

Migration (`php artisan migrate --force`) adds the two columns and the
Notification Alert row. The scheduler already runs on the server (cron since
2026-09-26, `ScheduleFallback` behind it). Post-deploy checks: Settings →
Notification Alert shows "Review Reminder Message" with SMS and email on;
`php artisan reviews:remind --dry-run` prints zero candidates (nothing has a
`delivered_at` yet); a product page and an order page still load for a
signed-in customer.

## Left to the builder

- Exact Tailwind classes and the star glyph (the storefront already uses
  `lab-fill-star` and the `starRating` component on the product page).
- How `OrderMail`'s markdown renders a bare URL (CommonMark GFM autolinks;
  if it does not, wrap the link as a markdown link in the mail body).
- Whether the reminder command stamps inside a transaction per order or
  simply updates then sends (either is acceptable; sending must never
  precede the stamp).
- Query shape for the pending list (a `Stock` → `orders` join grouped by
  product is the obvious one).
