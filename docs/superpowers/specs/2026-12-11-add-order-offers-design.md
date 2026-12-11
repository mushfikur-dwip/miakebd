# Add Order: % discount, campaign prices, coupons, delivery rule (2026-12-11)

## Why

Owner, 2026-12-11, with a photo of Online Orders -> Add Order: "ai khan a pos ar discount moto % jeno
thake / site a kuno promotion thakle auto jeno add kora jay, delivary charge ta jeno system onujaye auto
hoy address ar maddome". Staff typing a chat order should give the same deal the website gives, without
working it out by hand, and say "10%" the way they do at the till.

Already true before this change: item prices come from the catalogue with the product offer / Price
Sheet special price (`OrderPriceGuard::cataloguePrice`), and the delivery charge follows District +
Thana (`OrderTotals::deliveryCharge`). Missing: % discount, campaign-page prices, coupons, and a visible
reason for the delivery charge.

## Approaches

1. **Server decides, page shows (chosen).** The quote works out the campaign price and the best coupon;
   Place Order re-checks both, as it already does for prices. One place for the rules, an open stale page
   cannot hand out an expired or used-up coupon.
2. Page decides from the public coupon / campaign lists. Rejected: the server must check anyway, so the
   rules would live twice and drift.
3. Staff type a coupon code by hand. Rejected: the owner asked for it to be automatic.

Owner approved the approach and the design below ("Yes, build it").

## Design

- **% discount.** A % / ৳ switch beside the Discount box. % = share of the items subtotal (the till's
  rule), rounded to paisa; the order saves the taka figure in `orders.discount` as before. Over 100% is
  refused on the page. (My call: the switch remembers the last choice on that device; first use is ৳, so
  nobody who types taka today gets a surprise.)
- **Campaign price.** A product WITHOUT sellable variations that is in a running campaign
  (`Campaign::running()`) is priced at the lowest `campaign_products.special_price`, only when that is
  above 0 and below the catalogue price. The line carries the campaign name and the catalogue price (shown
  crossed out). Variation lines never (the storefront adds campaign products whole, never a variation).
- **Coupon.** Quote input `coupon_id`: absent/null = pick the best, 0 = none, N = that coupon. The quote
  answers `coupon` (applied: id, code, name, amount) and `coupons` (every coupon inside its dates, each
  with `amount` and `usable` + a `reason` code: `minimum_order`, `limit`). Best = biggest amount among the
  usable ones (tie: lowest id). Amount = `OrderTotals::couponDiscount($coupon, $subtotal)` rounded.
  Usable = inside dates, `minimum_order <= subtotal`, uses on THIS PHONE (every customer row on it,
  `customersOn`) below `limit_per_user`. Guest rows may use coupons here (the phone check does the job
  the website's account rule does). The page shows a Coupon row with a select: the coupons with their
  amounts and "No coupon"; the best is preselected until staff choose.
- **Store.** `coupon_id` (int, 0/absent = none - so a page open from before the deploy keeps working).
  For N > 0 the coupon row is locked, re-checked (dates, minimum, limit) with the same messages as the
  website, the amount recomputed. `orders.discount = coupon + staff discount`, refused when above the
  subtotal. An `order_coupons` row (order, coupon, customer, coupon amount) counts toward the limit.
  The total check stays: anything that moved shows "total changed" and the fresh figures.
- **Delivery rule.** `OrderTotals::deliveryRule()` returns the charge plus which rule matched
  (`thana` area / `district` area / `default` / `flat` / `product` / `none`) and the area's name;
  `deliveryCharge()` becomes a wrapper, so the website is untouched. The quote answers
  `shipping_rule {kind, area}`; the page shows "Delivery charge · Dhaka", "· Other areas", or "Choose
  District and Thana". Picking another District or Thana (or a saved address) clears the hand edit, so the
  charge follows the address again.

## Not changed

Website checkout, the POS till, Coupons / Campaigns admin pages, receipts. No migration (`order_coupons`
exists).

## Left to the builder

Wording of the new labels (en/bn), exact layout inside the summary card, test split.
