# DO NOT DEPLOY: superseded by suglow-BABY-CARE-2026-11-19.zip, which carries all of it. Deploy that zip instead (see DEPLOY-BABY-CARE-2026-11-19.md).

# Deploy: POS receipt - discount printed with a minus (2026-11-19)

One zip: `suglow-POS-DISCOUNT-SIGN-2026-11-19.zip`, the whole website code.

It is built on `suglow-BLOG-SET-2026-11-19.zip`, which the site serves today
(bundle `app-DOSQVO_c.js`, the 20 blog articles are published). Deploy only
this zip, and never an older zip after it. New bundle: `app-MS604Ze_.js`.
**No migration.**

## What was wrong (owner's screenshot, 19 Nov)

Subtotal 1400.00, Discount 8.10, Adjustment +0.10, Total 1392.00. The sum is
right (1400 − 8.10 = 1391.90, + 0.10 = 1392), but the discount had no sign
while the adjustment had "+", so the receipt read as if the discount was
added.

## What changes

The discount is printed as "−8.10" on the till, the receipt after a sale, the
POS order page and its printed receipt (the SMS receipt page already had it).
Nothing in the arithmetic or the stored figures changes.


The commands were removed: this zip is in old-releases-do-not-deploy/. Deploy suglow-BABY-CARE-2026-11-19.zip instead; the POS check below still applies after that deploy.

    curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1

Should print `build/assets/app-MS604Ze_.js`. Then in the POS (Ctrl+Shift+R),
a sale with a discount shows "Discount −৳8.10" above "Adjustment +৳0.10".
