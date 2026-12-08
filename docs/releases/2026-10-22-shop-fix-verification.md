# Shop fix release verification — 22 October 2026

Release: `suglow-SHOP-FIX-2026-10-22.zip`

- 2,258 entries, 11,736,813 bytes.
- SHA-256: `67C0E71885A92B330714BDCEC3757088157CD073539E76BE69191C8CC566E4B9`.
- Every packaged file matches its release manifest and the current workspace. Vite dependencies are present. No `.env`, storage, installed dependencies or dependency manifests are included.
- All previously requested implementation work is included: admin homepage text, brand directory, blog video embeds and aspect ratios, blog structured video metadata, product validation/error reporting, hero layout and Buy Now.
- The Shajgoj comparison is recorded separately in `docs/audits/2026-10-21-shajgoj-feature-comparison.md`. Its suggested future features were recommendations, not part of this implementation.

## Live public checks

The public homepage serves the release's `app-5phUlDht.js` build. These checks used a fresh browser session; no order, account or product was created.

- **Hero:** the loaded desktop image and its frame both measure 1120 × 397.86px. The phone image measures 366 × 130.02px at a 390px viewport, without horizontal overflow. No duplicate navigation SVG is present.
- **Brands:** homepage **Show More** opens `/brands`, showing **All Brands** and 86 brand links. Searching for Enchanteur and selecting it opens `/brand/enchanteur` and an Enchanteur product listing.
- **Buy Now:** on `/product/enchanteur-perfumed-body-lotion-250ml-charming`, selecting quantity 2 and pressing **Buy Now** opens `/checkout/checkout`. The cart contains product 3382, quantity 2, unit price 1,290 BDT and line total 2,580 BDT. The delivery-details form and **Continue to payment** button render. The test stopped before entering customer details or submitting an order.
- No page JavaScript errors or failing Suglow API responses were recorded in these flows.

## Local checks

- 54 targeted PHP tests / 621 assertions passed for product saving and related behavior.
- All 119 JavaScript tests passed.
- Production build and release integrity checks passed.
- Chrome checked product controls at 320, 390, 768 and 1440px widths.
- Legacy CSS reproduced the clipped hero image; corrected scoped CSS fixes it before and after Swiper initialization. Carousel navigation, phone images, a single slide and an empty result were checked.

## Remaining live verification

The exact production Product Add rejection from the original screenshots cannot be identified without its response or an authenticated admin retry. Valid product creation and editing pass the local endpoint tests. The new form retains failed input and displays the actual server/field errors. An authenticated admin save still needs confirmation; public storefront checks do not establish that result.

## Deploy command

The latest build is already visible publicly. For a future re-deploy, upload the ZIP first and use:

```bash
cd ~/domains/suglow.com/public_html &&
php artisan down --retry=60 &&
unzip -o suglow-SHOP-FIX-2026-10-22.zip &&
bash scripts/deploy-update.sh
```
