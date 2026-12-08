# Website orders take stock from a packing branch — plan (2026-11-10)

Follow-up to `2026-11-10-manual-online-orders.md`. Owner's decisions in chat:

- Website delivery orders should take stock from a packing branch, like staff-entered orders.
- When the packing branch is short of an item the shop holds elsewhere: **take it from the packing
  branch anyway** — it goes below zero and the line is billed beyond stock until a transfer is
  recorded. The website keeps selling what the shop holds in total.
- **The packing branch is back-office only**: the customer never sees it (storefront, account
  order page, SMS, email). Everything about it lives in the admin.

## Design

- Setting `stock_setup.online_packing_outlet_id` (`App\Support\OnlinePacking`), chosen on the Stock
  page ("Website delivery orders take stock from: [branch | whole shop, as before]"),
  `POST api/admin/stock/online-packing`, permission `stock`, no PIN (it cannot open overselling).
  An unset or inactive branch = today's behaviour (unassigned pool).
- `OnlinePacking::assign(Order)`: just before a website DELIVERY order's provisional lines start
  counting, lines with no branch get the packing branch. Pick-up orders (own branch), till sales
  and staff-entered orders (chosen branch) are left alone. `orders.outlet_id` stays null, so who
  can see the order (BranchAccess) does not change.
- Called at every commit point: `Cashondelivery::success`, `PaymentService::payment`,
  `FrontendOrderService` (wallet), `PaymentController::successful` (wallet backstop).
- `StockGuard::settle($changes, $refuse, $shopWide = true)` for those points: the refusal (switch
  on) is judged on the whole shop's total; beyond-stock marking and the down-to-last alert on the
  branch.
- Admin only: `OrderDetailsResource` `packed_at_name` (manual: its branch; website delivery: the
  branch on its lines), and `branch` / `branch_name` now admin-only too. Order page shows "Packed
  at"; Telegram "New Online Order" shows "Packed at".

## Tasks

1. `OnlinePackingTest` (failing first): setting endpoints; COD order from the packing branch; none
   set = pool; short branch goes through at -1 with beyond_stock; whole shop short refused; pick-up
   unchanged; online payment; cancel returns to the branch; customer API carries no branch for
   website and staff-entered orders; admin API names it; Telegram line.
2. `OnlinePacking`, `StockGuard` flag, the four commit points, resource, Telegram, setting endpoint.
3. Stock page bar + store action; order page "Packed at"; labels en/bn/ar (text insertion — the
   language files carry duplicate keys); JS compile/icon/label test.
4. Release from a clean copy of `suglow-MANUAL-ORDERS-2026-11-10.zip` + only these files (two other
   sessions — attendance, cookies pop-up — have unfinished work in the tree); full PHPUnit + npm
   test there; make-zip; verify; hand-off.
