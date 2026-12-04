#!/usr/bin/env bash
# CookiePal WHMCS end-to-end harness. One command, from this folder:
#   ./run.sh           dry run (no CookiePal calls)
#   ./run.sh --live    the full set against CookiePal staging (dev-agency-api.cookiepal.io)
# Settings come from the environment or from .env next to this file (copy .env.example). None is printed.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
if [ -r "$HERE/.env" ]; then
  set -a
  # shellcheck disable=SC1091
  . "$HERE/.env"
  set +a
fi
: "${WHMCS_ADMIN_USER:=admin}"
: "${WHMCS_URL:=http://localhost:8080}"
: "${MAILPIT_URL:=http://localhost:8025}"
: "${WHMCS_COMPOSE_DIR:=$HERE/../local-whmcs}"
: "${COOKIEPAL_STG_API_KEY:=}"
export WHMCS_ADMIN_USER WHMCS_URL MAILPIT_URL WHMCS_COMPOSE_DIR COOKIEPAL_STG_API_KEY
if [ "${1:-}" = "--live" ]; then
  [ -n "$COOKIEPAL_STG_API_KEY" ] || { echo "--live needs COOKIEPAL_STG_API_KEY (environment or .env)" >&2; exit 2; }
  [ -n "${E2E_EMAIL_TEMPLATE:-}" ] || {
    echo "--live needs E2E_EMAIL_TEMPLATE, a mailbox you own, e.g. you+whmcsqa-{run}-{n}@example.org" >&2; exit 2; }
fi
[ -d "$HERE/node_modules/playwright" ] || { echo "Run 'npm install && npx playwright install chromium' in $HERE first" >&2; exit 2; }
docker compose --project-directory "$WHMCS_COMPOSE_DIR" ps --status running --services 2>/dev/null | grep -qx whmcs \
  || { echo "The local WHMCS is not running (in $WHMCS_COMPOSE_DIR: docker compose up -d)" >&2; exit 2; }
exec node "$HERE/run.mjs" "$@"
