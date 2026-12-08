# Suglow deployment ZIP - 2026-10-19

Upload `suglow-UPDATE-2026-10-19.zip` beside `artisan` in the existing application.
Keep a backup of the current application and database before deployment.

Run in SSH or cPanel Terminal:

```bash
cd ~/domains/suglow.com/public_html &&
php artisan down --retry=60 &&
unzip -o suglow-UPDATE-2026-10-19.zip &&
bash scripts/deploy.sh &&
rm suglow-UPDATE-2026-10-19.zip
```

The included deployment script installs the locked production dependencies with
`composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction`,
clears application caches, applies pending migrations, caches routes and views,
generates the sitemap, and brings the site back online. PHP 8.2+ and Composer
are required. The frontend is already built; Node is unnecessary on the server.

The dependency lockfile has changed, so `composer dump-autoload` alone is
insufficient for this release. If a command fails, resolve its error and rerun
`bash scripts/deploy.sh`; the ZIP is removed only after successful deployment.
Avoid `php artisan config:cache` and `php artisan optimize`, because application
code currently reads environment values outside configuration files.

The archive excludes `.env`, `storage/`, `public/storage/`, generated feeds,
database files, dependency directories, runtime caches and existing server
rewrite rules. It includes the current source, shared assets, frontend build,
locked dependency manifests and a per-file SHA-256 release manifest. The build
`.htaccess` uses UTF-8 without a BOM and enables immutable caching for hashed
assets. Archive entry paths use forward slashes.

After deployment, check the homepage, login, product search, cart and checkout.
Verify cache headers using the actual hashed JavaScript filename:

```bash
ASSET=$(php -r '$m=json_decode(file_get_contents("public/build/manifest.json"), true); echo $m["resources/js/app.js"]["file"];')
curl -fsSI "https://suglow.com/build/$ASSET" | grep -i cache-control
```

Expected header: `public, max-age=31536000, immutable`. If the response still has
`no-store`, inspect the hosting cache settings and LiteSpeed header overrides.
See `DEPLOY-REVIEW.md` for rollback guidance.

Local release checks: the production frontend build and all 41 JavaScript tests
passed. The ZIP validator checks portable paths, excluded files, every packaged
checksum, and all assets/imports referenced by Vite. PHP tests were not rerun for
this packaging task because PHP was unavailable on the shell path.
