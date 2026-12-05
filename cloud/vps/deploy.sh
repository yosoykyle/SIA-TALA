#!/usr/bin/env bash
# Update TALA on the VPS to the latest code on main.
#
# Run as the app user from anywhere:
#   sudo -u tala bash /var/www/tala/cloud/vps/deploy.sh
#
# provision.sh calls it once with --first-install, which also loads the fixed
# roles/permissions and the Philippine address list.
set -euo pipefail

APP_DIR="/var/www/tala"
SOLVER_VENV="/home/tala/solver-venv"
BRANCH="${BRANCH:-main}"
FIRST_INSTALL=false
[ "${1:-}" = "--first-install" ] && FIRST_INSTALL=true

step() { printf '\n\033[1;32m==> %s\033[0m\n' "$1"; }

[ "$(id -un)" = "tala" ] || { echo "Run as the tala user: sudo -u tala bash $0"; exit 1; }
cd "$APP_DIR"

if [ "$FIRST_INSTALL" = false ]; then
  step "Maintenance mode on (visitors see a short 'be right back' page)"
  php artisan down --retry=60 || true
  # Bring the site back even if a later step fails.
  trap 'php artisan up >/dev/null 2>&1 || true' EXIT

  step "Get the latest code"
  PREVIOUS="$(git rev-parse --short HEAD)"
  git fetch --prune origin "$BRANCH"
  git merge --ff-only "origin/$BRANCH"
  echo "Updated ${PREVIOUS} -> $(git rev-parse --short HEAD). Note ${PREVIOUS} in case you need to roll back (see the guide)."
fi

step "PHP dependencies"
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader

step "Build CSS/JS assets"
npm ci --no-audit --no-fund
npm run build

step "Database changes"
php artisan migrate --force

if [ "$FIRST_INSTALL" = true ]; then
  step "Fixed roles, permissions and starter content"
  php artisan db:seed --force
  step "Philippine address list for the application form"
  php artisan tala:psgc:import || echo "Address import failed; run 'php artisan tala:psgc:import' again later."
fi

step "Caches and storage link"
php artisan storage:link --force
php artisan optimize

step "Solver dependencies"
"$SOLVER_VENV/bin/pip" install --quiet -r cloud/scheduler-solver/requirements.txt

if [ "$FIRST_INSTALL" = false ]; then
  step "Restart background processes"
  php artisan queue:restart
  sudo /usr/bin/supervisorctl restart tala-solver
  php artisan up
  trap - EXIT
fi

step "Done"
