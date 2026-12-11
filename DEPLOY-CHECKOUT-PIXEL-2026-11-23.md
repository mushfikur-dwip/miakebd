# DO NOT DEPLOY: replaced by suglow-INCOMPLETE-ORDERS-2026-11-23.zip, which contains all of CHECKOUT-PIXEL. Deploy that zip instead; deploying this one after it would remove Incomplete Orders.

# Deploy the Suglow checkout and Pixel fixes

This update is for the existing Suglow Laravel installation. It includes the built storefront, the order notification changes, and two migrations. Its PHP and frontend dependency manifests match the Jewellery release.

## Deploy

Take a current hosting backup of the application files and database. Upload `suglow-CHECKOUT-PIXEL-2026-11-23.zip` and `suglow-CHECKOUT-PIXEL-2026-11-23.zip.sha256` to your SSH home directory (`~`).

Paste this block into the hosting terminal.

(commands removed: this zip is retired, see the header)

The extraction preserves the live generated `public/llms.txt`. The update script refreshes Composer's autoloader, clears Laravel caches, runs pending migrations, rebuilds the route and view caches, and brings the shop online.

## Verify

In the hosting terminal, run the following commands. Both migration names should be marked as run. The last command checks that the homepage serves the expected frontend build.

(commands removed: this zip is retired, see the header)

## If a step fails

If the checksum fails, upload the ZIP and checksum again. If extraction or a later step fails after maintenance mode starts, correct the reported error and rerun the deployment block. If file restoration is needed, use the pre-deployment backup and account for any orders received since it was taken. The ad-event data migration holds identifiable unsent drafts. Events already reported to Meta keep their existing history.
