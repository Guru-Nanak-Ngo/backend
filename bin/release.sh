#!/usr/bin/env bash
#
# Release phase for Guru Nanak HMS backend.
# Runs once per deploy, before new web/worker processes start.
# Safe to re-run: every step is idempotent.
#
#   bash bin/release.sh            # normal release
#   SEED_DEMO=true bash bin/release.sh   # also seed demo users (never in production)
#
set -euo pipefail

cd "$(dirname "$0")/.."

log() { printf '\n\033[1;34m▶ %s\033[0m\n' "$*"; }

if [[ -z "${APP_KEY:-}" ]] && ! grep -q '^APP_KEY=base64:' .env 2>/dev/null; then
    echo "APP_KEY is not set. Run 'php artisan key:generate --show' and add it to the environment." >&2
    exit 1
fi

log "Clearing stale caches"
php artisan optimize:clear

log "Running database migrations"
php artisan migrate --force

log "Syncing roles & permissions from config/rbac.php"
php artisan rbac:sync

if [[ "${SEED_DEMO:-false}" == "true" ]]; then
    if [[ "${APP_ENV:-production}" == "production" ]]; then
        echo "Refusing to seed demo data with APP_ENV=production." >&2
        exit 1
    fi
    log "Seeding demo data"
    php artisan db:seed --force
fi

log "Linking storage"
php artisan storage:link --force >/dev/null 2>&1 || true

log "Caching config, routes, views and events"
php artisan optimize

log "Signalling queue workers to restart after the current job"
php artisan queue:restart

log "Release complete"
