#!/bin/sh
set -eu
: "${APP_KEY:?A persistent APP_KEY must be supplied through the runtime secret}"
# Writable volumes can start empty. No migrations or key generation at pod startup.
mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
php artisan config:cache --no-interaction
exec "$@"
