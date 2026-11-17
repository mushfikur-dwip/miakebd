# Online Orders list: Accept / Reject / Cancel, parcel status, Steadfast fraud check (2026-11-17)

Owner's request (with a screenshot of Admin -> Online Orders): "add order accept
and reject button here and parcel current status also add cancel option after
accept and steedfast fraud check also visable here can you make plan then
execute that".

## What the owner gets

On every row of the Online Orders list:

1. **Pending order:** an **Accept** button (green) and a **Reject** button (red,
   asks for a reason). Accepting books the parcel with Steadfast exactly as the
   order page does today (delivery orders, Steadfast switched on).
2. **Confirmed / On the way order:** a **Cancel** button (asks for a reason).
   When the parcel is already booked with Steadfast the box says so: the
   website cannot cancel a parcel at Steadfast (their API has no cancel call),
   so it must be cancelled in the Steadfast panel too. The same Cancel button
   is added to the order page, whose status box had no way to cancel.
3. **Parcel column:** the parcel's current Steadfast status (In review,
   Pending, On hold, Delivered, Cancelled ...), the consignment number linking
   to Steadfast tracking, a small refresh button; "Not booked" with Steadfast's
   reason when it refused; a "Send" button for a confirmed order that was never
   sent; a red "Cancel at Steadfast" line for a cancelled order whose parcel is
   still live there.
4. **Courier record under the customer name:** the customer's Steadfast record
   by phone, e.g. "9/24 delivered (38%)", green 80%+, amber 50-79%, red below
   50%, grey "No courier history" for a new number; "N fraud reports" in red.
   Pending orders are checked by themselves when the list opens (one at a
   time); any other row has a "Check" link. Results are kept for 24 hours.

All of it appears only while Steadfast is switched on (Settings -> Steadfast
Courier) - the promise of the Steadfast release ("nothing is sent to Steadfast
before that") stays true. Accept/Reject/Cancel work with Steadfast off.

## Steadfast API used (unverified against the live API - no keys here)

- `GET /fraud_check/{phone}` (Steadfast's own Laravel package):
  `{"total_parcels":24,"total_delivered":9,"total_cancelled":15,"total_fraud_reports":[]}`.
  Read case-insensitively and inside a nested `data` (a community fix reports
  `Total_parcels`). If it is refused, `GET /fraud_check/score/{phone}` (newer,
  per an unofficial SDK): `delivery_ratio`, `cancellation_ratio`, `total_reports`.
- `GET /status_by_cid/{consignment_id}` (or `/status_by_invoice/{invoice}` for a
  parcel known only by invoice): `{"status":200,"delivery_status":"in_review"}`.
  Values: pending, delivered_approval_pending, partial_delivered_approval_pending,
  cancelled_approval_pending, unknown_approval_pending, delivered,
  partial_delivered, cancelled, hold, in_review, unknown. Final: delivered,
  partial_delivered, cancelled.

## Server

- Migration `2026_11_17_000001`: `steadfast_parcels.delivery_status` (string 40,
  null) + `status_checked_at` (timestamp, null). Booking stores the
  consignment's own `status` (in_review) as the first delivery status.
- Migration `2026_11_17_000002`: table `steadfast_fraud_checks` (phone unique,
  total / delivered / cancelled nullable ints, success_ratio nullable decimal,
  reports int, checked_at).
- `SteadfastCourier`: `refreshStatus(parcel)`, `fraudCheck(order, fresh)`,
  `row(order)` (the list's `courier` block), `preload(orders)` (one query each
  for parcels and fraud checks of the page). Never throws.
- `OnlineOrderController`:
  - `index`: preloads the courier data; `OrderDetailsResource` adds `courier`
    on the list GET only.
  - `GET  online-order/fraud-check/{order}` (`?fresh=1`), throttle
    `60,1,steadfast-fraud`.
  - `POST online-order/steadfast-status/{order}`, throttle
    `60,1,steadfast-status`.
  - `changeStatus` guard (admin online orders only): Reject only a pending
    order; Cancel only a pending / confirmed / on-the-way order (so a second
    Reject or Cancel never refunds twice). The new Accept buttons send
    `expected_status` (the status the screen showed); an order changed on
    another screen meanwhile is refused. Reason stays required (OrderService
    already enforces it).
  - *Changed during the build:* the first version also refused every move
    out of Cancelled / Rejected. `MonthlyFiguresTest` pins that an admin can
    take a cancellation back (stock is taken again), so that stays possible
    through the API; only a stale screen's Accept is refused.
- Command `steadfast:sync-status` every 30 minutes: booked parcels not in a
  final state, sent in the last 45 days, not checked for 25 minutes, at most
  150 a run. (Cron is live on the server; see ScheduleFallback.)
- Owner's yes (same day, "Yes, add it"): Steadfast's final `delivered` makes
  a Confirmed / On the way order Delivered through `OrderService::changeStatus`
  (delivered_at, cashback, review reminder, customer message), once, on the
  step to delivered (`SteadfastCourier::markDelivered`, called from
  `refreshParcel`). Not for delivered_approval_pending / partial_delivered;
  payment status untouched. The refresh endpoint answers `order_status` so the
  row / page follow without a reload.

## Screens

- `resources/js/services/steadfastCourier.js`: pure helpers (status label key,
  final?, fraud level/colour, ratio text) + `tests/js/steadfastCourier.test.js`.
- `OnlineOrderStatusModalComponent.vue`: one reason box for Reject and Cancel,
  used by the list and the order page.
- `SteadfastFraudBadgeComponent.vue`, `SteadfastParcelCellComponent.vue`.
- `OnlineOrderListComponent.vue`: Parcel column, badge under the customer,
  action buttons, auto-check of pending rows, list reload after an action on
  the same page.
- `OnlineOrderShowComponent.vue`: Cancel button beside the status box, parcel
  status line in the Steadfast card; the Accept box no longer says "You will
  not be able to cancel the order!" (`appService.acceptOnlineOrder`).
- Language keys in en / bn / ar (`steadfast.*`, `online_order_actions.*`),
  inserted as text (the files repeat keys - never JSON round-trip them).
- Icons: Font Awesome only (several Iconly glyphs render blank).

## Tests

- `tests/Feature/OnlineOrderListActionsTest.php`: list courier block (on/off),
  fraud check call + cache + fresh + fallback + casing + bad phone + off,
  status refresh + command (stale only, final skipped), booking stores
  in_review, changeStatus guards (reject confirmed 422, cancel confirmed OK and
  needs reason, cancel delivered 422, reopen cancelled 422), permissions.
- Whole PHPUnit suite, `npm test`, browser harness of the list and order page
  with a mocked API (fixtures from a PHPUnit probe).

## Release

Built on the newest zip in the project root (`suglow-PRICE-SHEET-WISHLIST-2026-11-16.zip`)
in a clean copy; needs `php artisan migrate --force` (two migrations) after a
phpMyAdmin export. Deploy note `DEPLOY-ORDER-ACTIONS-2026-11-17.md`.
