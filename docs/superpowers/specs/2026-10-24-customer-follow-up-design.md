# Customer follow-up page — design

Date: 2026-10-24. Status: approved by the owner on 2026-10-24 (with Excel
export added).

## Intent

The owner wants to see which saved customers have stopped buying, call them,
send them an SMS from the site, and keep a note of each call. Today the only
views are the Customers list (name, email, phone, status) and the dashboard's
all-time "top customers"; there is no "last bought" anywhere, and the SMS
tool (Customer Message) can only message every customer at once.

The owner's own rule for the lists: the 7-day list is everyone who has bought
before but not in the last 7 days; the 14-day and 30-day lists likewise.
So the 7-day list contains the 14-day and 30-day people too; the "days since"
column, sorted longest-gap first, is how they tell them apart.

## Goals

- One admin page, **Customer Follow-up**, with four groups: not bought in
  7 / 14 / 30 days, and "regular" (bought twice or more in the last 30 days).
- Every row: name, phone with tap-to-call and WhatsApp links, last purchase
  date, days since, number of purchases, total spent, last note (date + text),
  last SMS date.
- Notes: from a row, open the customer's note history and add a note
  (what was said, how they were reached).
- SMS: a button on the page sends the owner to Customer Message with the
  current group pre-selected; Customer Message gains a group picker, and the
  campaign history shows which group a campaign went to.
- Online orders and POS sales both count as purchases, by one shared rule.
- Excel export of the current group (the owner asked for it at approval):
  the same rows and columns as the table, every page, in the file-export
  pattern the Customers page uses (`CustomerExport`, `Excel::download`).

## Non-goals

- PDF export (the page prints with the existing print button).
- Sending an SMS to one customer from the row (Customer Message with a
  group covers the bulk case; a single SMS is the owner's phone).
- Editing or deleting notes. A wrong note gets a correcting note.
- Automatic reminders or scheduled SMS.
- Anything on the storefront; customers never see any of this.

## Anti-goals

- Calling the same person three times because they sit in all three lists:
  the days column and the last-note column must make that obvious.
- SMS going to the "Walking Customer" or to staff accounts.
- Slowing the Customers page or the dashboard: this page has its own query.

## Constraints

- Laravel 12 + Vue 3 admin SPA; admin menu and permissions live in DB tables
  (`menus`, `permissions`), so a new page needs a data-patch migration for
  existing installs plus seeder rows for fresh ones (pattern:
  `2026_09_27_000002_add_cash_calculation_permission_and_menu.php`).
- No new composer packages (the host lacks ext-sodium).
- Every admin endpoint sits behind `EnsureStaff` and a `permission:` middleware
  (`tests/Feature/AdminAccessTest.php`).
- Tests run on in-memory sqlite: the aggregate query must work on both MySQL
  and sqlite (no MySQL-only date functions; compute cut-off dates in PHP).
- Hand-off is a verified zip plus a Bengali deploy note; this one needs
  `php artisan migrate --force` in the deploy block.

## What exists today (what the change touches)

- Customers are `users` with the Customer role: web accounts (`is_guest` NO)
  and POS-saved customers (`is_guest` YES, created by `CustomerService::
  storePosCustomer`). Both appear in the admin Customers list.
- Every sale is an `orders` row with `user_id`; POS sales are
  `order_type = OrderType::POS`. `Order::scopeCountedAsSale()` (paid and not
  cancelled/rejected) is what the sales reports use. Online cash-on-delivery
  orders stay unpaid until delivery; abandoned checkouts are `active = NO`.
- The seeded "Walking Customer" (`username = default-customer`) takes unnamed
  POS sales; `PosOrderSmsNotificationBuilder` already skips it by username.
- Customer Message (`SmsCampaignController`, `SmsCampaignService`,
  `CustomerMessageComponent.vue`, store `smsCampaign`) creates a campaign
  with a frozen recipient list from `recipientQuery()` (every customer with a
  phone), then sends in batches. Recipients keep `user_id`, so "last SMS to
  this customer" can be read from `sms_campaign_recipients`.
- Admin page conventions: `db-card` layout, `TableLimitComponent`,
  pagination components, `FilterComponent` slide-down, labels in
  `resources/js/languages/en.json` (and `bn.json`, `ar.json`), a Vuex module
  per page, a route module registered in `resources/js/router/index.js`.

## Approaches considered

1. **A separate Customer Follow-up page** — own API and query, four group
   tabs, notes from the row, "SMS this group" button into Customer Message.
   Trade-off: a new page, API, store module and a notes table.
2. **Extend the Customers page** — add last-purchase columns and a "not bought
   in N days" filter to the existing list; notes on the customer detail page.
   Trade-off: fewer files, but the list is already the all-purpose customer
   admin (email, wallet, addresses), the regular tab and note history do not
   fit, and every note means opening the detail page.
3. A dashboard widget with counts and the top lapsed customers — dropped:
   it cannot carry notes or the call list.

The owner picked 1 (after first choosing 2, then switching back): the page is
for daily use, and call + note + SMS must sit on one screen.

## Design

### The purchase rule (shared)

A new `Order::scopePurchase()` says what counts as the customer having
bought something:

- `order_type = POS`: `payment_status = PAID` (a till sale is paid at once);
- otherwise (delivery / pick-up): `active = YES` (a real placed order, not an
  abandoned checkout);
- and in both cases `status` not in `CANCELED`, `REJECTED`.

A pending or confirmed online order counts: the customer is buying. This is
deliberately looser than `scopeCountedAsSale()` (which needs PAID for every
order) because cash-on-delivery orders are paid only on delivery. The date of
a purchase is `order_datetime`.

### Who is in scope

`users` with the Customer role, `status = ACTIVE`, excluding
`username = default-customer`. Guests (POS-saved) are in. A customer with no
phone still shows (they can be emailed or looked up) but is skipped by the
SMS audience as today.

### One person, several rows (added at the final review)

Guest checkout creates a new `is_guest` user for every guest order, with the
shopper's country code and phone, and only merges them when the shopper
claims the account by OTP. So one person can own several user rows. The
follow-up page therefore works per **person**, not per row:

- person key = `(COALESCE(country_code, ''), phone)` for in-scope users with a
  phone; a user without a phone is a person on their own;
- the row shown (and returned for SMS) is the person's newest in-scope row;
- purchases, notes and the last SMS are counted across all the person's rows;
- exact match only: a legacy "017…" without a country code and "+880 17…" stay
  two people (accepted).

Without this, a repeat guest buyer with an old row would be listed — and sent a
paid "we miss you" SMS — as lapsed although they bought two days ago.

### Groups

With `today` = start of today in the app timezone and cut-offs computed in
PHP:

| Group | Rule |
| --- | --- |
| `lapsed_7` | at least one purchase; last purchase before `today − 7 days` and on or after `today − 14 days` |
| `lapsed_14` | last purchase before `today − 14 days` and on or after `today − 30 days` |
| `lapsed_30` | last purchase before `today − 30 days` |
| `regular` | two or more purchases on or after `today − 30 days` |

The three lapsed groups are buckets, not nested lists (owner, 2026-10-29: "do
not repeat one number at all"): a person is in exactly one of them. The first
release nested them (the 7-day list held the 14- and 30-day people too) and
the owner found the repeats unusable for calling.

"Never bought" (saved but no purchase) is not a tab; the summary shows its
count so the owner knows how many saved customers have never bought.

Sorting: by default lapsed groups by last purchase ascending (longest gap
first), regular by purchases-in-30-days descending then last purchase
descending. The page also offers a sort choice (`sort` = `gap` | `spent` |
`purchases`, owner's request 2026-10-29) that applies to every tab and to the
Excel export; every order ends on `users.id`.

### Query shape

One aggregate per person (see above), as a left-joined subquery on `orders`
filtered by the purchase rule and grouped by the person's representative id: `last_purchase_at`
(`MAX(order_datetime)`), `purchase_count`, `purchase_total` (`SUM(total)`),
`recent_count` (purchases on or after the 30-day cut-off, as a conditional
sum). Group filters are `WHERE` clauses on those columns. Last note and last
SMS are loaded for the page's rows only (two small queries over every user id of each listed person),
not joined into the aggregate.

Name/phone search as on the Customers page (`name LIKE`, and
`CONCAT(country_code, phone) LIKE`), pagination with `per_page`.

### API (all under `/api/admin/customer-follow-up`, permission `customers`)

Guarded by the existing `customers` permission, like Customer Message:
whoever may see the customer list may follow it up. No new permission row.

| Method | Path | Returns |
| --- | --- | --- |
| GET | `/` | paginated rows for `group` (+ `search`, `per_page`, `page`) |
| GET | `/summary` | counts for the four groups and `never_bought` |
| GET | `/notes/{customer}` | the customer's notes, newest first, with the author |
| POST | `/notes/{customer}` | add a note `{note, channel}`; returns the note |
| GET | `/export` | `.xlsx` of every row in `group` (+ `search`), same columns as the table |

Row fields: `id`, `name`, `phone`, `country_code`, `is_guest`,
`last_purchase_at` (date), `days_since`, `purchase_count`, `purchase_total`
(formatted currency), `last_note` (`{note, channel, created_at, by}` or
null), `last_sms_at` (send time (`updated_at`) of the last campaign SMS marked SENT to any of
the person's user ids, or null), `dial` (the number as digits in international form,
`8801709786330`, by the same rule `SmsCampaignService::normalisePhone()`
uses: country code digits + local number with its leading zeros dropped;
lift that rule into a small shared helper). The client builds
`tel:+<dial>` and `https://wa.me/<dial>` from it; it never re-derives the
number from the raw phone.

### Notes table

`customer_follow_up_notes`: `id`, `user_id` (the customer, FK users, cascade
delete), `author_id` (staff user, FK users, null on delete), `channel`
(tinyint: 1 call, 2 WhatsApp, 3 SMS, 4 other; default call), `note`
(text, 1–1000 chars), timestamps. Index on `(user_id, created_at)`.

### SMS audience

- `sms_campaigns.audience` (string, nullable, default null = everyone)
  stores which group a campaign went to: `all`, `lapsed_7`, `lapsed_14`,
  `lapsed_30`, `regular`.
- `SmsCampaignService::recipientQuery(?string $audience)` restricts to the
  group's customer ids for anything but `all`; `audienceSize()`, `create()`
  and the controller's `audience` / `store` take the parameter;
  `SmsCampaignRequest` validates it against the list.
- `CustomerMessageComponent.vue` gets a group select above the message; it
  reads `?audience=` from the route on mount, refreshes the recipient count
  when the select changes, sends `audience` with the campaign, and the
  history table shows the group name.
- The follow-up page's "Send SMS to this group" button is a router link to
  Customer Message with `audience` set to the active group.

### Page

Route `/admin/customer-follow-up` (name `admin.customerFollowUp`,
`permissionUrl: customers`), menu row "Customer Follow-up" in the Customers
section next to Customer Message, icon `lab lab-line-customers` (check the
glyph exists in `iconly.css` first; see memory on missing glyphs).

Layout, top to bottom, inside the usual `db-card`:

- Title, and the four group tabs with their counts as badges
  (`7 days · 41`, `14 days · 27`, `30 days · 12`, `Regular · 19`); a muted
  line "Never bought: 58".
- A row with the search box (name or phone), the per-page selector, print,
  and the "Send SMS to this group" button.
- The table: Customer (name, guest/web mark) · Phone (number, a call icon
  linking `tel:`, a WhatsApp icon linking `wa.me`) · Last purchase · Days ·
  Purchases · Spent · Last note · Last SMS · Action (note button).
- Pagination as on other lists.

Note modal (`FollowUpNoteModal`): the customer's name and phone at the top,
a channel choice (Call / WhatsApp / SMS / Other), a textarea, Save; below
it the history list (date, channel, author, text). Saving refreshes the row's
last-note cell without reloading the whole list.

Phones: the table scrolls horizontally as other admin tables do; the tab row
wraps.

Labels in `en.json` / `bn.json` / `ar.json` under `menu.customer_follow_up`,
`label.*` (new keys), `button.*`.

### Tests

- `tests/Feature/CustomerFollowUpTest.php` (RefreshDatabase, sqlite): a POS
  paid sale counts, an online active order counts (pending too), a cancelled
  order and an abandoned checkout do not; the Walking Customer, staff and
  inactive customers are out; lapsed groups nest correctly; regular needs two
  purchases in 30 days; summary counts; sort order; name/phone search; notes
  create + list + validation; a customer token gets 403 (EnsureStaff).
- `tests/Feature/SmsCampaignAudienceTest.php` (or inside the existing
  campaign test): audience size and the frozen recipient list follow the
  group; `audience` is stored and returned; an unknown audience is 422.
- Menu migration: on a seeded database the row exists once; on an empty
  `permissions` table it does nothing (the `migrate:fresh --seed` rule).
- Existing `AdminAccessTest`, `RouteActionsTest` and the storefront path
  test keep passing (the new admin route is under `/admin`, not storefront).

### Deploy

Full-tree zip as usual, plus `php artisan migrate --force` (three
migrations: notes table, `sms_campaigns.audience`, menu row). Post-deploy
checks: the menu entry shows, `/api/admin/customer-follow-up/summary`
returns counts, Customer Message shows the group select.

## Decisions made for the owner (to check while reading)

- Reuse the `customers` permission rather than add one (same as Customer
  Message).
- Pending online orders count as purchases; inactive (blocked) customers are
  left out of every group.
- "Regular" means two or more purchases in the last 30 days.
- Excel export is in (owner's call at approval); PDF stays out.
- Note channels: Call, WhatsApp, SMS, Other. Notes cannot be edited or
  deleted.
- "Never bought" is a count, not a list.
- The SMS audience does not skip people who were messaged recently; the
  page's "last SMS" column and Customer Message's recipient count are the
  owner's guard against double-sending. (An automatic "not within 7 days"
  rule would silently shrink a send.)
- "Today" is midnight in `config('app.timezone')` (the shop's TIMEZONE),
  so the day boundaries match the sales reports.
- Builder check (read as the builder, 2026-10-24): the open points were the
  WhatsApp number format, which SMS counts as "last SMS", the timezone and
  the double-send rule - all settled above; nothing left that only the owner
  can answer.

## Left to the builder

- Exact Tailwind classes and icon choices, matching the Customers page.
- The precise conditional-sum expression that works on both MySQL and sqlite
  (`SUM(CASE WHEN order_datetime >= ? THEN 1 ELSE 0 END)`).
- Whether the summary counts come from one grouped query or four counts.
- Vuex module shape (`customerFollowUp`): lists, summary, notes actions.
