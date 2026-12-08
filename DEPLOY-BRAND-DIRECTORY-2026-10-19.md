# Brand directory update

Deploy `suglow-BRAND-DIRECTORY-2026-10-19.zip` to the existing Suglow installation.
The homepage **Shop by Brand > Show More** now opens `/brands`, which displays
all active brands instead of the all-products page. Brands are listed by name
and can be searched. Selecting a brand opens that brand's product listing; an
**All brands** link returns to the directory. Brands without a logo retain their
initials, and legacy brands without a slug use their existing brand-ID filter.

Direct visits and browser refreshes at `/brands` are supported. Inactive and
placeholder brands remain hidden. No database migration is added for this feature.

The ZIP also includes the earlier editable homepage introduction and the PHP
8.3.35 dependency correction. See `DEPLOY-HOMEPAGE-ADMIN-2026-10-19.md` and
`DEPLOY-PHP83-FIX-2026-10-19.md` for those settings and hosting requirements.

Upload the ZIP beside `artisan`, then run:

```bash
cd ~/domains/suglow.com/public_html &&
php --ri sodium &&
php artisan down --retry=60 &&
unzip -o suglow-BRAND-DIRECTORY-2026-10-19.zip &&
bash scripts/deploy.sh &&
rm suglow-BRAND-DIRECTORY-2026-10-19.zip
```

The frontend is already built. Deployment installs the locked production
dependencies, checks platform requirements, clears caches, applies pending
application migrations, caches routes/views, generates the sitemap, and brings
the site online. Existing `.env`, storage, uploads and database files are excluded.

After deployment, check **Show More**, a brand beyond the first 16, brand search,
the selected brand's products, the **All brands** return link, and a direct
refresh of `/brands`. See `DEPLOY-REVIEW.md` for rollback guidance.
