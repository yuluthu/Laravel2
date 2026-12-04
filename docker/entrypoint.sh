#!/bin/sh
set -e

# The config, route and view caches read the runtime environment, so they are
# built when the container starts rather than when the image is built.
php artisan optimize

exec "$@"
