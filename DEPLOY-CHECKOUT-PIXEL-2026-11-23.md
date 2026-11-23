# Deploy the Suglow checkout and Pixel fixes

This update is for the existing Suglow Laravel installation. It includes the built storefront, the order notification changes, and two migrations. Its PHP and frontend dependency manifests match the Jewellery release.

## Deploy

Take a current hosting backup of the application files and database. Upload `suglow-CHECKOUT-PIXEL-2026-11-23.zip` and `suglow-CHECKOUT-PIXEL-2026-11-23.zip.sha256` to your SSH home directory (`~`).

Paste this block into the hosting terminal.

```bash
(
  set -e
  cd "$HOME"
  release=suglow-CHECKOUT-PIXEL-2026-11-23.zip
  sha256sum -c "$release.sha256"
  unzip -tq "$release"
  cd "$HOME/domains/suglow.com/public_html"
  test -f .env && test -f artisan && test -f vendor/autoload.php && test -f storage/installed || { echo "Existing Suglow installation not found"; exit 1; }
  composer check-platform-reqs --no-dev
  php artisan down --retry=60
  unzip -oq "$HOME/$release" -x public/llms.txt
  bash scripts/deploy-update.sh
)
```

The extraction preserves the live generated `public/llms.txt`. The update script refreshes Composer's autoloader, clears Laravel caches, runs pending migrations, rebuilds the route and view caches, and brings the shop online.

## Verify

In the hosting terminal, run the following commands. Both migration names should be marked as run. The last command checks that the homepage serves the expected frontend build.

```bash
cd "$HOME/domains/suglow.com/public_html"
php artisan migrate:status | grep -E 'create_placed_order_notifications_table|hold_unconfirmed_ad_purchases'
curl -fsSL https://suglow.com/ | grep -Fq 'app-DFbXdF9S.js' && echo 'Updated storefront is live'
```

## If a step fails

If the checksum fails, upload the ZIP and checksum again. If extraction or a later step fails after maintenance mode starts, correct the reported error and rerun the deployment block. If file restoration is needed, use the pre-deployment backup and account for any orders received since it was taken. The ad-event data migration holds identifiable unsent drafts. Events already reported to Meta keep their existing history.
