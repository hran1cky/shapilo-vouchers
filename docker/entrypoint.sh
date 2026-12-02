#!/bin/sh
set -e

# Prvé spustenie po `git clone`: .env, závislosti, APP_KEY.
[ -f .env ] || cp .env.example .env
[ -f vendor/autoload.php ] || composer install --no-interaction --prefer-dist --no-progress
grep -q '^APP_KEY=base64:' .env || php artisan key:generate --force

# Migrácie + idempotentný seeder (demo obchody s pevnými lokálnymi kľúčmi).
php artisan migrate --force
php artisan db:seed --force

exec "$@"
