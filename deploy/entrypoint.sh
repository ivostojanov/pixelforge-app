#!/bin/sh
set -e

# Cache config, routes, views and events from the container's environment.
php artisan optimize >/dev/null

exec "$@"
