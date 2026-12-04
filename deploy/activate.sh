#!/usr/bin/env bash
# Runs on the server for each deploy (from .github/workflows/deploy.yml):
#   activate.sh <deploy path> <release name>
#
# Layout under the deploy path:
#   releases/<sha>/  one folder per deploy; the newest five are kept
#   shared/.env      production settings, written by hand once
#   shared/storage/  uploads, logs and sessions, kept across deploys
#   current          symlink to the live release; Apache serves current/public
set -euo pipefail

base=${1%/}
release="$base/releases/$2"
shared="$base/shared"

if [ ! -f "$shared/.env" ]; then
    echo "Missing $shared/.env: create it first (see deploy/README.md)." >&2
    exit 1
fi

mkdir -p "$shared/storage/app/public" "$shared/storage/framework/cache/data" \
    "$shared/storage/framework/sessions" "$shared/storage/framework/views" \
    "$shared/storage/logs"

cd "$release"
rm -rf storage
ln -s "$shared/storage" storage
ln -sfn "$shared/.env" .env

# --force: a re-run job deploys into the same release folder, where the link exists.
php artisan storage:link --force
# A failed migration stops here, and the old release stays live.
php artisan migrate --force
php artisan optimize

# Swap the live release in one step, so no request sees a half-switched site.
ln -sfn "$release" "$base/current.new"
mv -Tf "$base/current.new" "$base/current"

# PHP-FPM caches where the current symlink points for up to two minutes; a
# graceful reload makes it pick up the new release now. Needs the sudo rule
# in deploy/README.md.
sudo -n /usr/bin/systemctl reload php8.4-fpm

# The reverb service restarts it on exit, and it comes back on the new release.
php artisan reverb:restart

cd "$base/releases"
ls -1t | tail -n +6 | { grep -vxF "$2" || true; } | xargs -r rm -rf
