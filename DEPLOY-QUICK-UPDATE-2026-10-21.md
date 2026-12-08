# Suglow existing-dependencies update

Upload `suglow-QUICK-UPDATE-2026-10-21.zip` beside `artisan` in the existing
application, then run:

```bash
cd ~/domains/suglow.com/public_html &&
php artisan down --retry=60 &&
unzip -o suglow-QUICK-UPDATE-2026-10-21.zip &&
bash scripts/deploy-update.sh &&
rm suglow-QUICK-UPDATE-2026-10-21.zip
```

This uses the existing server dependencies. The ZIP contains application files,
source and the compiled frontend, including the homepage text controls and the
brand directory. It excludes Composer and npm manifests/lockfiles, vendor,
node_modules, storage, uploads, .env and the dependency-install deployment script.

The update script runs `composer dump-autoload --no-scripts --no-plugins
--no-interaction` to regenerate autoload files using installed packages, followed
by the normal cache, migration, route/view cache and application-up commands.
It does not run `composer install`, `composer update`, a new lockfile platform
check, or a Sodium precheck. No new dependencies are needed for the homepage or
brand-directory changes. This is an update for a working installation, not a
fresh installation or a replacement for an absent/broken vendor directory.

After deployment:

- Admin > Settings > Site > Homepage introduction edits the three homepage lines.
- Shop by Brand > Show More opens all brands; each brand opens its own products.
- Check a direct refresh of `/brands` and the normal cart/login flow.

Use `scripts/deploy-update.sh` for this ZIP. The older `scripts/deploy.sh` on the
server belongs to the full dependency-install workflow and is not replaced here.
If an update command fails, resolve that error and rerun the update script. The
archive is removed only after success.
