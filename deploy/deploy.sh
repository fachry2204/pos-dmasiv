#!/usr/bin/env bash
# Deploys the latest commit of DEPLOY_BRANCH to APP_DIR.
#
# Steps: backup database -> fetch and reset code -> production dependencies ->
# frontend build -> maintenance mode -> migrate -> caches -> queue restart ->
# health check -> back online. If anything fails after the code changed, the
# previous commit is restored automatically and the app is brought back up.
#
# Database migrations are not reversed automatically. The backup taken in step 1
# is the way back if a migration itself must be undone (see deploy/README.md).
set -euo pipefail

: "${APP_DIR:?APP_DIR must be set}"
: "${DEPLOY_BRANCH:=main}"
: "${DEPLOY_BACKUP_KEEP:=10}"
: "${DEPLOY_SEED_ROLES:=0}"
PHP_BIN="${PHP_BIN:-php}"
COMPOSER_BIN="${COMPOSER_BIN:-composer}"
NPM_BIN="${NPM_BIN:-npm}"
BACKUP_DIR="${APP_DIR}/storage/backups"

cd "$APP_DIR"
log() { echo "[deploy] $(date -Is) $*"; }

# Read one key from .env without executing it.
env_value() { grep -E "^$1=" .env 2>/dev/null | tail -n1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//" || true; }

PREVIOUS=$(git rev-parse HEAD)
CODE_CHANGED=0
MIGRATED=0
IS_DOWN=0

restore_previous() {
    log "ROLLBACK: restoring ${PREVIOUS:0:7}"
    git reset --hard "$PREVIOUS" || true
    "$COMPOSER_BIN" install --no-dev --optimize-autoloader --no-interaction --no-progress || true
    "$NPM_BIN" ci --no-audit --no-fund >/dev/null 2>&1 && "$NPM_BIN" run build >/dev/null 2>&1 || true
    "$PHP_BIN" artisan config:clear >/dev/null 2>&1 || true
    "$PHP_BIN" artisan up >/dev/null 2>&1 || true
    log "ROLLBACK: app back online on previous code"
}

on_error() {
    local status=$?
    log "FAILED with status ${status}"
    if [ "$CODE_CHANGED" = 1 ]; then
        if [ "$MIGRATED" = 1 ]; then
            log "NOTE: migrations ran in this deploy. Code rolled back, schema was not. Check deploy/README.md before serving traffic."
        fi
        restore_previous
    elif [ "$IS_DOWN" = 1 ]; then
        "$PHP_BIN" artisan up >/dev/null 2>&1 || true
    fi
    exit "$status"
}
trap on_error ERR

log "start: branch=${DEPLOY_BRANCH} current=${PREVIOUS:0:7}"

# 1. Database backup (MySQL/MariaDB only). Keeps the newest DEPLOY_BACKUP_KEEP files.
if [ "$(env_value DB_CONNECTION)" = "mysql" ] || [ "$(env_value DB_CONNECTION)" = "mariadb" ]; then
    mkdir -p "$BACKUP_DIR"
    DB_NAME=$(env_value DB_DATABASE)
    BACKUP_FILE="${BACKUP_DIR}/$(date +%Y%m%d-%H%M%S)-${PREVIOUS:0:7}.sql.gz"
    MYSQL_PWD="$(env_value DB_PASSWORD)" mysqldump \
        --host="$(env_value DB_HOST)" --port="$(env_value DB_PORT)" --user="$(env_value DB_USERNAME)" \
        --single-transaction --quick --routines --triggers "$DB_NAME" | gzip > "$BACKUP_FILE"
    log "database backup: ${BACKUP_FILE}"
    ls -1t "${BACKUP_DIR}"/*.sql.gz 2>/dev/null | tail -n +$((DEPLOY_BACKUP_KEEP + 1)) | xargs -r rm -f
else
    log "database backup skipped (DB_CONNECTION is not mysql)"
fi

# 2. Code
git fetch --prune origin "$DEPLOY_BRANCH"
git reset --hard "origin/${DEPLOY_BRANCH}"
CODE_CHANGED=1
TARGET=$(git rev-parse HEAD)
log "code: ${PREVIOUS:0:7} -> ${TARGET:0:7}"

# 3. Dependencies and frontend
"$COMPOSER_BIN" install --no-dev --optimize-autoloader --no-interaction --no-progress
"$NPM_BIN" ci --no-audit --no-fund
"$NPM_BIN" run build

# 4. Switch with maintenance mode
"$PHP_BIN" artisan down --retry=30 --refresh=15 || true
IS_DOWN=1
"$PHP_BIN" artisan migrate --force
MIGRATED=1
if [ "$DEPLOY_SEED_ROLES" = "1" ]; then
    "$PHP_BIN" artisan db:seed --class="Database\\Seeders\\RolesAndPermissionsSeeder" --force
fi
"$PHP_BIN" artisan storage:link --force >/dev/null 2>&1 || true
"$PHP_BIN" artisan optimize:clear
"$PHP_BIN" artisan config:cache
"$PHP_BIN" artisan route:cache
"$PHP_BIN" artisan view:cache
"$PHP_BIN" artisan queue:restart || true
chmod -R ug+rwX storage bootstrap/cache 2>/dev/null || true

# 5. Health check before serving traffic
APP_URL_VALUE=$(env_value APP_URL)
if [ -n "$APP_URL_VALUE" ]; then
    HEALTH_URL="${APP_URL_VALUE%/}/api/health"
    for attempt in 1 2 3 4 5; do
        if curl -fsS --max-time 10 "$HEALTH_URL" >/dev/null; then
            log "health check ok: ${HEALTH_URL}"
            break
        fi
        if [ "$attempt" = 5 ]; then
            log "health check failed: ${HEALTH_URL}"
            false
        fi
        sleep 3
    done
fi

# 6. Back online
"$PHP_BIN" artisan up
IS_DOWN=0
trap - ERR
log "done: ${TARGET:0:7}"
