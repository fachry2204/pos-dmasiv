#!/usr/bin/env bash
# Deploys the latest commit of DEPLOY_BRANCH to APP_DIR.
# Called by github-webhook.php in the background; can also be run by hand.
set -euo pipefail

: "${APP_DIR:?APP_DIR must be set}"
: "${DEPLOY_BRANCH:=main}"
PHP_BIN="${PHP_BIN:-php}"
COMPOSER_BIN="${COMPOSER_BIN:-composer}"
NPM_BIN="${NPM_BIN:-npm}"

cd "$APP_DIR"
echo "[deploy] $(date -Is) start: branch=${DEPLOY_BRANCH}"

git fetch --prune origin "$DEPLOY_BRANCH"
PREVIOUS=$(git rev-parse HEAD)
git reset --hard "origin/${DEPLOY_BRANCH}"
TARGET=$(git rev-parse HEAD)
echo "[deploy] ${PREVIOUS:0:7} -> ${TARGET:0:7}"

"$COMPOSER_BIN" install --no-dev --optimize-autoloader --no-interaction --no-progress
"$NPM_BIN" ci --no-audit --no-fund
"$NPM_BIN" run build

"$PHP_BIN" artisan down --retry=30 || true
trap '"$PHP_BIN" artisan up || true' EXIT
"$PHP_BIN" artisan migrate --force
"$PHP_BIN" artisan config:cache
"$PHP_BIN" artisan route:cache
"$PHP_BIN" artisan view:cache
"$PHP_BIN" artisan storage:link --force >/dev/null 2>&1 || true
"$PHP_BIN" artisan up

echo "[deploy] $(date -Is) done: ${TARGET:0:7}"
