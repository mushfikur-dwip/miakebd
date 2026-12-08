# Product Add validation and error reporting update

Upload `suglow-PRODUCT-ADD-FIX-2026-10-22.zip` into `~/domains/suglow.com/public_html`, then paste:

```bash
cd ~/domains/suglow.com/public_html &&
php artisan down --retry=60 &&
unzip -o suglow-PRODUCT-ADD-FIX-2026-10-22.zip &&
bash scripts/deploy-update.sh
```

This application-only ZIP preserves the installed Composer packages, Composer manifests, `.env`, storage and uploads. It includes the current application and built assets, including the earlier blog-video update. The deployment script applies any pending migrations and refreshes caches. There is no new dependency or database migration for this product form fix.

## What the screenshots prove

`POST /api/admin/product` returned HTTP 422. The highlighted Axios `send()` line is where the request was sent, not the reason the server rejected it. The separate tracking endpoint's 422 is a different request. The screenshots do not contain the product request payload or response body, so the exact production field or exception is still unverified.

## Reproduced and fixed

- A deleted product still reserves its SKU through the database's unique index. Validation now checks that same rule and reports a SKU field error instead of a generic database error.
- Missing category, barcode and unit IDs now produce field errors before a foreign-key failure.
- Tax validation now checks the actual `tax_id` array and its IDs. Previously the rule checked a literal `tax_id[]` field while the form submitted `tax_id`, allowing invalid tax data into the service.
- All field errors appear together at the top of the form. Save failure automatically scrolls to this summary; clicking a message opens its field. Nested tax errors are included.
- The product's entered data survives failure. Server/network failures also get a persistent message instead of relying only on the browser console or a disappearing toast.
- Repeated Save clicks cannot issue duplicate concurrent requests. Closing/resetting the drawer is disabled while Save is pending, and finishing lookup requests cannot hide the save overlay.

Required selections, price checks and uniqueness protections remain in effect. Invalid product data is not saved by bypassing validation.

## Verification and live check

Integration tests create real products through the admin endpoint with both EAN-13 and UPC-A barcodes, selected taxes, media files and the normal response resource. They also verify edits, rejected duplicate SKUs, invalid selections and preservation of an existing product when an edit fails. Test database/media storage are isolated from live or local working data.

After deploying, refresh the admin page and retry Add Product. If Save is still rejected, the red **Product was not saved** summary now displays the actual reason and keeps all entered values. A successful live retry is still required to verify resolution of the particular failure shown in the screenshots; that failure could not be reproduced from the images alone.
