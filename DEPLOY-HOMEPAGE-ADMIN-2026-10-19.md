# Editable homepage introduction

Deploy `suglow-HOMEPAGE-ADMIN-2026-10-19.zip` to the existing Suglow installation.
This archive includes the PHP 8.3.35 dependency correction from the previous
release and the rebuilt frontend for the new homepage controls.

After deployment, open **Admin > Settings > Site > Homepage introduction**.
Edit **Homepage label**, **Homepage heading**, and **Homepage description**,
then click **Save**. These control the three lines above the homepage slider.
Leaving a field blank restores its original text. English, Bengali and Arabic
admin labels are included. Text is rendered as plain text, and description line
breaks are preserved.

Existing installations keep their current homepage text until these fields are
edited. The settings use the existing settings table; no new database migration
is required for this feature.

Upload the ZIP beside `artisan`. Sodium must be enabled for website and terminal
PHP as described in `DEPLOY-PHP83-FIX-2026-10-19.md`. Run:

```bash
cd ~/domains/suglow.com/public_html &&
php --ri sodium &&
php artisan down --retry=60 &&
unzip -o suglow-HOMEPAGE-ADMIN-2026-10-19.zip &&
bash scripts/deploy.sh &&
rm suglow-HOMEPAGE-ADMIN-2026-10-19.zip
```

The deployment script installs the locked dependencies, clears caches, applies
any pending application migrations, caches routes/views, generates the sitemap
and brings the site online. Do not run installation seeders or `composer update`
on the server. The archive excludes `.env`, storage, uploads and dependencies.

Check the homepage after saving the new text, then reload it to verify persistence.
See `DEPLOY-REVIEW.md` for general rollback guidance.
