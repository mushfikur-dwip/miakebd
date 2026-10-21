#!/usr/bin/env bash
# Update application files while retaining the server's installed packages.
set -Eeuo pipefail

cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.."
for required in .env artisan composer.json vendor/autoload.php public/build/manifest.json storage/installed; do
    if [[ ! -f "$required" ]]; then
        printf 'Missing %s. This ZIP updates an existing working installation.\n' "$required" >&2
        exit 1
    fi
done
command -v php >/dev/null
command -v composer >/dev/null
php -r 'if (PHP_VERSION_ID < 80200) { fwrite(STDERR, "PHP 8.2 or newer is required.\n"); exit(1); }'

trap 'printf "Update stopped. Fix the command error and rerun bash scripts/deploy-update.sh.\n" >&2' ERR

php artisan down --retry=60
# This regenerates autoload files from installed packages; it does not resolve
# dependencies, install packages or use the release lockfile as an install plan.
composer dump-autoload --no-scripts --no-plugins --no-interaction
php artisan optimize:clear
php artisan migrate --force
php artisan route:cache
php artisan view:cache
php artisan up
printf 'Update complete. Check the homepage introduction and Shop by Brand > Show More.\n'
