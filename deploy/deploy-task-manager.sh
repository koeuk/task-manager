#!/bin/bash
# Deploys ticklist.site from GitHub master. Run by the GitHub Actions deploy job
# (its SSH key can run only this script) or by hand as root.
# Installed on the server at /usr/local/bin/deploy-task-manager.sh (root, 755).
# This copy is for reference: after editing it, copy it to the server again.
set -euo pipefail
exec 9>/var/lock/deploy-task-manager.lock
flock 9   # one deploy at a time

APP=/srv/task-manager
LOG=/var/log/deploy-task-manager.log
exec > >(tee -a "$LOG") 2>&1
echo "=== deploy $(date -Is)"

cd "$APP"
before=$(git rev-parse HEAD)
git pull --ff-only origin master   # refuses if the server copy has local changes
after=$(git rev-parse HEAD)
echo "commit: ${before:0:7} -> ${after:0:7}"
changed() { git diff --quiet "$before" "$after" -- "$@" && return 1 || return 0; }

as_app() { su -s /bin/bash taskmanager -c "export PATH=/opt/node-v22.23.5-linux-x64/bin:\$PATH; set -e; $1"; }

if changed backend/composer.lock; then
  as_app "cd $APP/backend && composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader"
fi
as_app "cd $APP/backend && php artisan migrate --force && php artisan config:cache && php artisan route:cache && php artisan cache:clear"

if changed frontend/package-lock.json; then
  as_app "cd $APP/frontend && npm ci"
fi
as_app "cd $APP/frontend && npm run build"

systemctl reload php8.4-fpm
echo "=== done ${after:0:7}"
