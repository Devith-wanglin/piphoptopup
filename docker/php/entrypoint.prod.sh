#!/bin/sh
# The settings come from the environment of the container, so they are only known now and not during the build.
set -e

php artisan config:cache
php artisan route:cache

exec "$@"
