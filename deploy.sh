#!/usr/bin/env bash
#
# Deploys the latest main on the server. Run by GitHub Actions over SSH after every push
# (.github/workflows/deploy.yml); can also be run by hand on the server:  bash deploy.sh
#
# Override these with environment variables if the server's paths differ.
set -euo pipefail

APP_PATH="${APP_PATH:-$(cd "$(dirname "$0")" && pwd)}"
BRANCH="${BRANCH:-main}"
PHP_BIN="${PHP_BIN:-php}"
COMPOSER_BIN="${COMPOSER_BIN:-composer}"

cd "$APP_PATH"
echo "→ Deploying ${BRANCH} in ${APP_PATH}"

# 1. Code: fast-forward only, so a server-side edit stops the deploy instead of being lost.
git fetch origin "$BRANCH"
git checkout "$BRANCH"
git pull --ff-only origin "$BRANCH"

# 2. PHP packages (production only).
"$COMPOSER_BIN" install --no-dev --prefer-dist --optimize-autoloader --no-interaction

# 3. Database + caches. Requests keep being served; migrations run with --force (production).
"$PHP_BIN" artisan migrate --force
# School-portal demo school; does nothing unless PORTAL_DEMO_PASSWORD is set in .env.
"$PHP_BIN" artisan db:seed --class=PortalDemoSchoolSeeder --force
"$PHP_BIN" artisan storage:link 2>/dev/null || true
"$PHP_BIN" artisan optimize:clear
"$PHP_BIN" artisan optimize

echo "✓ Deployed $(git rev-parse --short HEAD): $(git log -1 --pretty=%s)"
