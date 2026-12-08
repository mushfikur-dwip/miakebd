# Suglow update release: 2026-10-19

Use `suglow-BRAND-DIRECTORY-2026-10-19.zip` to update the existing Laravel installation.
See `DEPLOY-BRAND-DIRECTORY-2026-10-19.md` for the brand directory and navigation.
This replaces the earlier release whose lockfile included PHP 8.4-only packages.
The ZIP includes application source, locked dependency manifests, frontend
build and shared assets. It excludes `.env`, uploaded media, `storage/`,
`public/storage`, generated feeds, database files, `vendor/`, `node_modules/`,
`public/hot`, the generated Firebase service worker, bootstrap caches and the
server's existing rewrite rules.

## Deploy through SSH or cPanel Terminal

Back up the database, `.env`, application files and uploaded media first.
Upload the ZIP to the application root, beside `artisan` and `.env`.
This server path comes from the existing deployment guide; adjust it if needed.

```bash
cd ~/domains/suglow.com/public_html &&
php --ri sodium &&
php artisan down --retry=60 &&
unzip -o suglow-BRAND-DIRECTORY-2026-10-19.zip &&
bash scripts/deploy.sh
```

Extraction merges files into the current installation. Preserve the existing
`.env`, `APP_KEY`, `storage/`, `public/storage` and server rewrite rules.
The lockfile targets the server's PHP 8.3.35. Enable the native Sodium extension
for both terminal and website PHP in the hosting panel. Check the terminal with
`php --ri sodium`; contact the host if Sodium is unavailable. Node is unnecessary because
the compiled frontend is included. Composer must have network access to install
the updated locked dependencies. Do not use `composer update` on the server.

The script runs these commands and stops if any fails:

```bash
composer check-platform-reqs --lock --no-dev
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev
php artisan optimize:clear
php artisan migrate --force
php artisan route:cache
php artisan view:cache
php artisan sitemap:generate
php artisan up
```

Do not run `php artisan config:cache` or `php artisan optimize`: existing
application code still reads environment values outside configuration files.
Do not run `migrate:fresh` or installation seeders against the live database.

## Verify

Check the homepage at desktop and phone widths, images, product/category
navigation, a search containing `&` or Bengali, cart quantity controls, coupons,
delivery totals, login and checkout. Check Mollie in its sandbox if enabled.
Real SMS, push delivery and payment settlement require the configured services.

If deployment fails, the script leaves the site in maintenance mode. Correct
the reported error and rerun it. If a rollback is necessary, restore the previous
application files, `composer.json`, `composer.lock` and `public/build`, then run
`composer install --no-dev --prefer-dist --optimize-autoloader`,
`php artisan optimize:clear` and `php artisan up`. Keep uploaded media and `.env`.
Review newly applied migrations before any database rollback.

## Rebuild the release on Windows

```powershell
npm.cmd ci
npm.cmd test
npm.cmd run build
php vendor/bin/phpunit --no-progress
& ./make-zip.ps1 -Name BRAND-DIRECTORY-2026-10-19 -Extra @('DEPLOY-BRAND-DIRECTORY-2026-10-19.md', 'DEPLOY-HOMEPAGE-ADMIN-2026-10-19.md', 'DEPLOY-PHP83-FIX-2026-10-19.md')
powershell -NoProfile -ExecutionPolicy Bypass -File scripts/test-release.ps1 -Archive suglow-BRAND-DIRECTORY-2026-10-19.zip
```

`RELEASE-MANIFEST.json` records every packaged file's size and SHA-256 hash.
The validator checks portable ZIP paths, excluded runtime files, checksums and
all assets/imports referenced by the frontend build manifest.
