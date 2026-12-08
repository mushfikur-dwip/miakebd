#!/usr/bin/env bash
# Run after merging the update ZIP into an existing Suglow installation.
set -Eeuo pipefail

cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.."
for required in .env artisan vendor/autoload.php public/build/manifest.json storage/installed; do
    if [[ ! -f "$required" ]]; then
        printf 'Missing %s. This release updates an existing installation.\n' "$required" >&2
        exit 1
    fi
done
command -v php >/dev/null
command -v composer >/dev/null
php -r 'exit(PHP_VERSION_ID >= 80200 ? 0 : 1);'

trap 'printf "Deployment failed. Fix the reported error, then rerun bash scripts/deploy.sh. The site may be in maintenance mode.\n" >&2' ERR

# Check the real CLI platform before changing vendor/ or entering maintenance.
# config.platform in composer.json only controls dependency resolution.
composer check-platform-reqs --lock --no-dev
php artisan down --retry=60
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev
php artisan optimize:clear
php artisan migrate --force
# Runtime code still uses env(); config:cache/optimize would change its behavior.
php artisan route:cache
php artisan view:cache
php artisan sitemap:generate
php artisan up
printf 'Deployment complete. Check the homepage, product search and checkout.\n'
