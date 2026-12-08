# Product, brand, category SEO + GEO + agent readiness (SEO-GEO, 2026-10-23)

ZIP: `suglow-SEO-GEO-V2-2026-10-23.zip`, application-only (app, config, routes, lang, database, resources, public assets, `scripts/deploy-update.sh`). Keeps the server's `vendor/`, Composer manifests, `.env`, storage and uploads. No new Composer package. New JS build `app-udsesgko.js`.

**V2 (same day):** the product fact table no longer lists the price and the delivery charge (the page shows the price beside the gallery; the questions state the delivery charge). Same build, same migrations. If V1 is already live, deploy V2 with the same commands; `migrate --force` then changes nothing and the content run need not be repeated.

**Two migrations ship** (both additive): `product_seos.generated_at`, and `products.seo_type` + `products.seo_concerns`. Export the database from phpMyAdmin before `migrate --force`.

**Also in this zip, from other sessions working in the same folder today:** the finished HOME-LAYOUT change (text strip under the hero, slimmer fixed banner, Swiper layout safety in `app.css`) and the phone header's call + social icon cluster (`FrontendNavBarComponent.vue`). Their own notes (`DEPLOY-HOME-LAYOUT-2026-10-23.md`) expected to ship with this release.

## What changes for shoppers, Google and AI engines

- **Every product page** now has an about block, a fact table (brand, category, type, size, origin, barcode, stock, returns) and five to seven questions with answers (price, authenticity, cash on delivery, stock, size/origin, how to use this kind of product). The same words are in the page's FAQPage markup, in the HTML a crawler reads, and in the Product Details tab. Product markup gains `additionalProperty`, `countryOfOrigin` and a brand `@id` that joins the brand page. "Rated NaN stars" is gone.
- **Generated SEO text** (`php artisan seo:generate`, daily at 02:20): title, three-block description and keywords for every product nobody wrote SEO for, from the product name and live facts. It never touches a row written in the admin SEO editor or imported from the spreadsheet (those have `generated_at` null), and it refreshes its own rows when prices change.
- **Brand assignment** (`php artisan brands:backfill`): attaches products to the brand their name states, with aliases (Cera Ve, Dot and Key, POND'S). Creates a brand row only from a known list. Run once after deploy; its dry run lists the names it could not match.
- **New landing pages** `/product-type/{slug}` (serum, face wash, toner, body lotion, shampoo, lipstick, perfume ...) and `/concern/{slug}` (acne, brightening, anti-aging, hydration, oil control, soothing, hair fall, dandruff). Published only with three or more products; never for a topic that already has a category page (sunscreen, moisturizer, mask). In the sitemap, llms.txt, IndexNow, the footer ("Shop by type"), category and brand pages, and product fact tables.
- **Crawler content is real HTML** inside the app container instead of `<noscript>`, so readability-style extractors and AI agents read it. Visitors may see the plain text for a moment before the app draws.
- **Agents:** `public/feeds/products.jsonl` (OpenAI product feed format; brand required) beside the RSS feed; `llms.txt` gains type and concern sections and brand intros written in admin; `robots.txt` carries `Content-Signal: search=yes, ai-input=yes, ai-train=yes` in every group.

## Verification

- PHPUnit full suite: 794 tests, 8,252 assertions, all passing (sqlite, config uncached). JS: 162/162.
- New suites: SeoGenerateTest, BrandBackfillTest, ProductSeoContentTest, PrerenderTest, CollectionPageTest, AgentFeedTest, RobotsContentSignalTest, ProductTypesTest, BrandMatcherTest, ProductNameFactsTest, productSeoBlocks and collectionNavigation JS tests.
- Vite production build; zip verified with `scripts/test-release.ps1` and an independent central-directory check (no backslash paths, every shipped file identical to the tree).

## Deploy (SSH), one line

Upload the zip to `~/domains/suglow.com/public_html`, export the database in phpMyAdmin, then paste once:

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o -q suglow-SEO-GEO-V2-2026-10-23.zip && rm suglow-SEO-GEO-V2-2026-10-23.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache ; php artisan up ; ls public/build/assets/app-udsesgko.js
```

The final `; php artisan up` is deliberately not `&&`: the site comes back even if a middle step fails. The last command prints the file name when the new build is in place.

## Deploy (SSH), one by one

```
cd ~/domains/suglow.com/public_html
php artisan down --retry=60
unzip -o -q suglow-SEO-GEO-V2-2026-10-23.zip
rm suglow-SEO-GEO-V2-2026-10-23.zip
composer dump-autoload
php artisan optimize:clear
php artisan migrate --force
php artisan route:cache
php artisan view:cache
php artisan up
ls public/build/assets/app-udsesgko.js
```

Do not run `bash scripts/deploy.sh` (its `composer install` needs sodium, which this host lacks). Never `config:cache`, `optimize` or `storage:link` on the server; never extract with the cPanel File Manager.

## The content run (after the site is up)

Review each dry run before the real one. The dry runs write nothing.

```
php artisan brands:backfill --dry-run
php artisan brands:backfill
php artisan seo:generate --dry-run
php artisan seo:generate
php artisan seo:llms
php artisan sitemap:generate
php artisan feeds:products
php artisan indexnow:submit --all
```

What to look at in the dry runs: `brands:backfill` prints a table of brand → product count (a wrong brand shows up as one odd line) and the first 30 names it could not match; `seo:generate` prints counts and three sample titles and descriptions.

## Checks after deploying

1. New build live (expect `build/assets/app-udsesgko.js`):
   ```
   curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
   ```
2. Routes cached (expect 401; 404 means `route:cache` did not run):
   ```
   curl -s -o /dev/null -w '%{http_code}' -H "Accept: application/json" https://suglow.com/api/admin/product; echo
   ```
3. Migrations applied (on the server; both lines marked Ran):
   ```
   php artisan migrate:status | grep -E "generated_at|seo_type"
   ```
4. After the content run: a type page answers and the agent feed exists (expect 200 and a JSON line):
   ```
   curl -s -o /dev/null -w '%{http_code}' https://suglow.com/product-type/serum; echo
   curl -s https://suglow.com/feeds/products.jsonl | head -c 300; echo
   curl -s https://suglow.com/llms.txt | grep -c "## Product types"
   curl -s https://suglow.com/robots.txt | grep -c "Content-Signal"
   ```
5. In the browser after Ctrl+Shift+R: open any product that had no description before; the Product Details tab shows an about paragraph, a fact table and "Frequently asked questions". The footer shows "Shop by type". A category page lists "Shop ... by type" under its products.
6. Layout shift: run PageSpeed Insights on a product, a brand and a category page. CLS must stay under 0.1. If it does not, the pre-mount block is the cause: revert `resources/views/master.blade.php` to the previous release's copy and redeploy; everything else stands.

## For the owner (from the dry runs and the audit)

- Brand names the matcher could not read: the `brands:backfill --dry-run` list. Add missing brands to `App\Support\BrandMatcher::KNOWN` or fix the product name, then rerun.
- The unit "Pics" shows on many products ("Available: (100) Pics"); rename it in admin to "Pcs" or "Pieces".
- About 60% of newer products have no photo; they stay out of both feeds until a photo is uploaded.
- Brand pages with one or two products stay indexed; after the backfill most will hold more.
