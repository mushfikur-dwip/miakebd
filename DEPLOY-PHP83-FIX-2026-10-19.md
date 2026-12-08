# Suglow PHP 8.3 deployment correction - 2026-10-19

Use `suglow-PHP83-FIX-2026-10-19.zip` instead of the earlier UPDATE or REVIEW ZIP.
This release pins Composer dependency resolution to the server's PHP 8.3.35 and
replaces six incompatible Symfony 8.1 packages with compatible Symfony 7.4
versions. Future dependency updates inherit that PHP target from `composer.json`.

Sodium is a separate PHP extension required by the Vonage JWT dependency. Enable
`sodium` in the hosting PHP extension settings for both the website and terminal
PHP. A ZIP cannot install a hosting extension. Verify terminal PHP before starting:

```bash
php -v
php --ri sodium
```

If Sodium remains unavailable, ask the hosting provider to enable it for the
PHP executable used by Composer and for the website's PHP runtime. Do not bypass
platform checks or run `composer update` on the live server.

Upload the new ZIP beside `artisan`, then run:

```bash
cd ~/domains/suglow.com/public_html &&
php --ri sodium &&
php artisan down --retry=60 &&
unzip -o suglow-PHP83-FIX-2026-10-19.zip &&
bash scripts/deploy.sh &&
rm suglow-PHP83-FIX-2026-10-19.zip
```

The deployment script checks real platform requirements against the lockfile
before installing dependencies, installs the locked production packages, checks
the installed platform requirements again, clears caches, applies migrations,
caches routes and views, generates the sitemap and brings the site online. If
deployment fails, resolve the reported error and rerun `bash scripts/deploy.sh`.
An earlier failure after entering maintenance may have left the site offline;
the successful deployment script ends with `php artisan up`.

The archive preserves the server's `.env`, uploads, storage, database files and
rewrite rules. It includes the current source and rebuilt frontend. Entry paths
use forward slashes, and `public/build/.htaccess` is UTF-8 without a BOM. The
release manifest records the size and SHA-256 hash of each packaged file.

See `DEPLOY-REVIEW.md` for application checks and rollback guidance.

Validation: Composer found no locked dependency blocking PHP 8.3.35, and the
production installation dry run passed. All 560 PHP tests (4,479 assertions)
passed using local PHP 8.4.24; a PHP 8.3 runtime test was not available locally.
All 41 JavaScript tests and the production frontend build passed. Composer's
dependency audit reported no security vulnerability advisories. Existing
manifest warnings about pinned/unbounded version constraints remain.

Official references:

- Composer platform configuration: https://getcomposer.org/doc/06-config.md#platform
- Actual platform checks: https://getcomposer.org/doc/03-cli.md#check-platform-reqs
- Sodium installation: https://www.php.net/manual/en/sodium.installation.php
