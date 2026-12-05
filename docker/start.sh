#!/usr/bin/env bash
# Runs on every container start: listen on Render's $PORT, cache config, migrate, seed, serve.
set -e
cd /var/www/html

if [ -z "${APP_KEY}" ]; then
  echo "APP_KEY is missing. Generate one with: php artisan key:generate --show" >&2
  exit 1
fi

# Render provides the public URL; use it for APP_URL unless one was set.
if [ -z "${APP_URL}" ] && [ -n "${RENDER_EXTERNAL_URL}" ]; then
  export APP_URL="${RENDER_EXTERNAL_URL}"
fi

PORT="${PORT:-10000}"
sed -i "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:[0-9]*>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

php artisan storage:link --force >/dev/null 2>&1 || true
php artisan optimize

# Safe to run on every start: migrations only add what is missing; the seeders never
# overwrite existing data (demo data is skipped once it exists).
php artisan migrate --force
if ! php artisan db:seed --force; then
  echo "WARNING: seeding failed (see the error above). The API will still start." >&2
fi

# Creates the owner if missing; with OWNER_RESET_PASSWORD=true also resets their password.
php artisan kalemon:sync-owner || echo "WARNING: owner sync failed (see above)." >&2

exec apache2-foreground
