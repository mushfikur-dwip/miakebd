# Hero banner, Buy Now and Product Add update (SHOP-FIX, 2026-10-22)

ZIP: `suglow-SHOP-FIX-2026-10-22.zip`, application-only: app, config, routes, lang, database, resources, public assets and `scripts/deploy-update.sh`. It keeps the server's installed `vendor/`, Composer manifests, `.env`, storage and uploads. No new Composer package. JS build `app-5phUlDht.js`, CSS `app-0YGGdEtP.css`.

**Already live.** Checked after the 17:42 rebuild on 22 Oct 2026: suglow.com serves `app-5phUlDht.js` and `/api/admin/product` answers 401 with a JSON Accept header (routes cached). So the 12:25 copy of this zip was deployed earlier in the day. The rebuilt zip differs from it only in this note; every other shipped file is byte-identical. No re-deploy is needed; only the remaining checks below.

## What this release carried beyond the previous deploy

The deploy before it (LOGIN-LOCK, 22 Oct 00:49) was built on purpose without two other sessions' work. This release was the first to carry them:

- **Blog video** (admin video editor, public embed, VideoObject schema) with ONE migration: a nullable `videos` JSON column on `blog_posts`. `bash scripts/deploy-update.sh` runs `php artisan migrate --force`, so if that script was used the column exists; confirm with check 3 below. Running the migration again is safe: an applied migration is skipped.
- **Product Add fix** (tax, category, barcode and unit validation, duplicate-SKU message, errors kept on the form).

## Changes in this release

- **Hero banner:** the image stays inside its frame even when older global image styles remain cached (a cached `.swiper-slide img` rule used to force banners square with object-fit contain, so only a bottom strip survived the clipping). Desktop banners keep their wide shape; dedicated phone banners use their 2:1 shape when every slide supplies one. Swiper 12's injected navigation SVG is turned off, so each arrow shows once. Arrows are real buttons with labels. A finished request with no banners leaves no blank section.
- **Buy Now:** desktop and sticky mobile controls add the selected quantity and variation to the existing cart, then open checkout. Cart stock and purchase limits still apply; a failed addition never navigates. Repeated clicks cannot create concurrent additions. Add to Cart stays on the product page. A failed variation lookup keeps the selection so the customer can retry.
- **Product gallery:** the same duplicate navigation icon removed.
- **Product Add:** correct tax-array validation; category, barcode and unit IDs validated before saving. Deleted products' SKUs are still reserved by the database; duplicate attempts now produce a useful field error. Save failures keep every entered value and list all field errors at the top of the form; clicking an error focuses its field. Duplicate Save requests and closing the drawer during a pending Save are prevented.

## Verification

- JS: 119/119 (`npm test`), including 7 hero and 9 Buy Now tests.
- PHPUnit full suite: 687 tests, 7372 assertions, all passing (in-memory sqlite, config uncached).
- Vite production build; rebuilt once more and the manifest hash was identical, so the bundle in the zip is the current source and the one now live.
- Zip: no backslash paths, no `.env`, `storage/` or `vendor/`; every shipped source and build file byte-identical to the working tree (`scripts/test-release.ps1` plus an independent central-directory check).
- Live storefront (other session, 17:36, see `docs/releases/2026-10-22-shop-fix-verification.md`): hero image and frame both 1120 x 398 px on desktop, 366 x 130 px at 390 px wide, no duplicate arrow SVG; Buy Now with quantity 2 reached `/checkout/checkout` with the right line and totals; no page errors.
- Earlier in the session: headless Chrome showed the product controls fit 320, 390, 768 and 1440 px; the hero test reproduced the square-image CSS failure and verified the corrected image fills its frame before and after carousel setup.

## Checks still to do

1. Build live (expect `build/assets/app-5phUlDht.js`, as seen after 17:42 on 22 Oct):
   ```
   curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
   ```
2. Routes cached (expect 401; 404 means `route:cache` did not run):
   ```
   curl -s -o /dev/null -w '%{http_code}' -H "Accept: application/json" https://suglow.com/api/admin/product; echo
   ```
3. Blog-video migration applied (on the server; expect the videos line marked Ran; if it says Pending, run `php artisan migrate --force` after a phpMyAdmin export):
   ```
   php artisan migrate:status | grep add_videos
   ```
4. In the browser after Ctrl+Shift+R: homepage banner fills its frame on phone and desktop with one icon per arrow. Product page: pick a quantity (and a variation where required), press Buy Now; checkout shows that item, quantity and price and existing cart lines remain. Admin, Products, Add: retry the save that failed; a rejection now shows the red "Product was not saved" panel with the real field message and keeps the form. Admin, Blog, edit a post: Videos, Add video.

## Re-deploy (SSH), only if the live build ever differs

One line, after uploading the zip to `~/domains/suglow.com/public_html`:

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o -q suglow-SHOP-FIX-2026-10-22.zip && rm suglow-SHOP-FIX-2026-10-22.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache ; php artisan up ; ls public/build/assets/app-5phUlDht.js
```

The final `; php artisan up` is deliberately not `&&`: the site comes back even if a middle step fails. The last command prints the file name when the new build is in place; "No such file" means it is not.

One by one:

```
cd ~/domains/suglow.com/public_html
php artisan down --retry=60
unzip -o -q suglow-SHOP-FIX-2026-10-22.zip
rm suglow-SHOP-FIX-2026-10-22.zip
composer dump-autoload
php artisan optimize:clear
php artisan migrate --force
php artisan route:cache
php artisan view:cache
php artisan up
ls public/build/assets/app-5phUlDht.js
```

`bash scripts/deploy-update.sh` (inside the zip) runs these same steps. Do not run `bash scripts/deploy.sh`: its `composer install` needs the sodium extension, which this host's CLI lacks. Never run `config:cache`, `optimize` or `storage:link` on the server, and never extract with the cPanel File Manager.

## Product-save evidence and limit

The supplied screenshots show HTTP 422 from `POST /api/admin/product`, but not its response body or submitted values. The highlighted Axios `send()` line is where the request was sent; the separate tracking endpoint's error is unrelated. The exact reason for that particular production rejection has not been verified. Local endpoint tests reproduce and cover invalid tax data, stale selected IDs and a deleted product's reserved SKU, and create and edit valid products through the real admin endpoint with EAN-13 and UPC-A barcodes, taxes and media. The updated form makes any remaining server-specific rejection visible without losing the entered data. An authenticated admin retry on the live site is still needed to confirm the screenshot's particular failure is resolved.
