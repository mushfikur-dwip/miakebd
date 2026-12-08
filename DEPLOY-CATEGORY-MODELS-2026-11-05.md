# Suglow category pictures with models — 5 November 2026

Archive: `suglow-CATEGORY-MODELS-2026-11-05.zip`, built on `suglow-TRUST-PAGES-V2-2026-11-03.zip`. That zip is what is live now (bundle `app-DT08dneY.js`).

It replaces `suglow-CATEGORY-ART-2026-11-03.zip`, which had the product-only pictures, was never deployed, and is renamed `.SUPERSEDED-do-not-deploy.zip`. Every zip is the whole codebase and the last one deployed wins: deploy this one, and do not deploy TRUST-PAGES-V2, BANNER-FIT, CATEGORY-ART or any older zip after it.

No migrations, no new Composer packages, no front-end change (the bundle stays `app-DT08dneY.js`).

## What changes

- **13 new category pictures** in `public/images/art/categories/<slug>.jpg`, Higgsfield model photos in the Shajgoj manner:
  - one South Asian model per category, waist-up, using the product held large by her face;
  - Men Care uses a young man, and Baby Care a mother with her baby;
  - blush studio backdrop, modest styling, no text (the tile prints the name);
  - Mask and Lip Care get a picture for the first time;
  - 1200x1200 JPEG, 109-181 KB.
  - Research: `docs/audits/2026-11-03-category-image-research.md`.
- **`php artisan categories:attach-art`** (`app/Console/Commands/AttachCategoryArt.php`) attaches them by slug, exactly like an admin upload, so staff can still change any picture in Admin → Categories.
  - Without `--replace` it only fills empty categories. With `--replace` it swaps out the old blue banners.
  - Running it again is a no-op: each picture remembers its file hash.
  - It clears the category caches and the public API cache.
- **Square thumbnails** (`app/Models/ProductCategory.php`): thumb 400x400 and cover 720x720, centre-cropped.
  - The old `->width(252)->height(183)` let the height win, so every homepage tile was 183px tall and blurry on phones, and the cover was upscaled to 1440px.
  - This only affects pictures attached or uploaded after the deploy, so run the command after unzipping.
- `tests/Feature/AttachCategoryArtTest.php`: 10 tests, including real 400x400 / 720x720 conversions and all 13 shipped files being 1200x1200 JPEG under 200 KB.

## Deploy on the existing server

One click:

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-CATEGORY-MODELS-2026-11-05.zip && rm suglow-CATEGORY-MODELS-2026-11-05.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache && php artisan categories:attach-art --replace ; php artisan up
```

Line by line:

```
cd ~/domains/suglow.com/public_html
php artisan down --retry=60
unzip -o suglow-CATEGORY-MODELS-2026-11-05.zip
rm suglow-CATEGORY-MODELS-2026-11-05.zip
composer dump-autoload
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan categories:attach-art --replace --dry-run
php artisan categories:attach-art --replace
php artisan up
```

The `--dry-run` line is optional. It prints the table without changing anything: 11 rows "would be replaced", plus mask and lip-care "would be attached".

## After deploy

1. The `categories:attach-art --replace` table shows 13 rows, `replaced` or `attached`, and ends with "13 category picture(s) attached." A row saying "no picture for this slug" means that category's slug was renamed in the admin.
2. Mask now has a picture:
   ```
   curl -s -A "Mozilla/5.0" https://suglow.com/product-category/mask | grep -o 'og:image" content="[^"]*'
   ```
   It should end in `mask-cover.jpg` (before the deploy it was the default `cover.png`).
3. Open the homepage on a phone: "Browse by categories" shows the model photos, sharp, with no baked-in names.
4. Running `php artisan categories:attach-art --replace` again prints "already has this picture" 13 times and attaches nothing.
