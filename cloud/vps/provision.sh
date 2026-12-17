#!/usr/bin/env bash
# One-time setup of a fresh Ubuntu 24.04 VPS for TALA (web app, database,
# queue worker, scheduled tasks and the CP-SAT solver on one server).
#
# Run as root, once, right after buying the VPS:
#   sudo DOMAIN=sis.example.edu.ph LETSENCRYPT_EMAIL=you@example.com bash provision.sh
#
# Safe to run again: each step skips work that is already done.
# If SSH listens on a port other than 22, also pass SSH_PORT=<port> or the
# firewall step will lock you out.
# Guide: 00_Project_Documents/developer-guides/vps-deployment.md
set -euo pipefail

DOMAIN="${DOMAIN:?Set DOMAIN, for example DOMAIN=sis.example.edu.ph}"
LETSENCRYPT_EMAIL="${LETSENCRYPT_EMAIL:?Set LETSENCRYPT_EMAIL so certificate expiry notices reach you}"
REPO_URL="${REPO_URL:-https://github.com/yosoykyle/SIA-TALA.git}"
BRANCH="${BRANCH:-main}"
APP_USER="tala"
APP_DIR="/var/www/tala"
SOLVER_VENV="/home/${APP_USER}/solver-venv"
PHP_VERSION="8.3"
SECRETS_FILE="/root/tala-secrets.txt"
VPS_DIR="${APP_DIR}/cloud/vps"

step() { printf '\n\033[1;32m==> %s\033[0m\n' "$1"; }
as_app() { sudo -u "$APP_USER" -H bash -c "cd '$APP_DIR' && $1"; }

[ "$(id -u)" -eq 0 ] || { echo "Run as root (sudo)."; exit 1; }
. /etc/os-release
[ "${VERSION_ID:-}" = "24.04" ] || echo "Warning: written for Ubuntu 24.04, found ${PRETTY_NAME:-unknown}. Continuing."

step "1/12 System updates and base tools"
export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get upgrade -yq
apt-get install -yq ca-certificates curl gnupg git unzip cron ufw fail2ban supervisor nginx \
  mysql-server certbot python3-certbot-nginx python3-venv python3-pip rclone

step "2/12 PHP ${PHP_VERSION} (Ubuntu packages) and Composer"
apt-get install -yq "php${PHP_VERSION}-fpm" "php${PHP_VERSION}-cli" "php${PHP_VERSION}-mysql" \
  "php${PHP_VERSION}-mbstring" "php${PHP_VERSION}-xml" "php${PHP_VERSION}-intl" "php${PHP_VERSION}-zip" \
  "php${PHP_VERSION}-curl" "php${PHP_VERSION}-bcmath" "php${PHP_VERSION}-gd" "php${PHP_VERSION}-opcache" composer
systemctl enable --now cron mysql nginx supervisor "php${PHP_VERSION}-fpm"

step "3/12 Node.js 22 (needed only to build the CSS/JS assets)"
if ! command -v node >/dev/null || [ "$(node -p 'process.versions.node.split(".")[0]')" -lt 22 ]; then
  install -d -m 0755 /etc/apt/keyrings
  curl -fsSL https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key | gpg --dearmor --yes -o /etc/apt/keyrings/nodesource.gpg
  echo "deb [signed-by=/etc/apt/keyrings/nodesource.gpg] https://deb.nodesource.com/node_22.x nodistro main" > /etc/apt/sources.list.d/nodesource.list
  apt-get update -q
  apt-get install -yq nodejs
fi

step "4/12 Swap file (keeps the asset build from running out of memory)"
if ! swapon --show | grep -q /swapfile; then
  [ -f /swapfile ] || { fallocate -l 2G /swapfile && chmod 600 /swapfile && mkswap /swapfile >/dev/null; }
  if swapon /swapfile; then
    grep -q '^/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
  else
    echo "Warning: this server does not allow a swap file; continuing without one."
  fi
fi

step "5/12 Firewall: only SSH, HTTP and HTTPS are reachable"
ufw allow "${SSH_PORT:-22}/tcp"
ufw allow 80/tcp
ufw allow 443/tcp
ufw --force enable
systemctl enable --now fail2ban

step "6/12 App user '${APP_USER}' and code checkout"
id "$APP_USER" >/dev/null 2>&1 || adduser --disabled-password --gecos "TALA app" "$APP_USER"
install -d -o "$APP_USER" -g "$APP_USER" -m 0755 "$APP_DIR"
if [ ! -d "$APP_DIR/.git" ]; then
  sudo -u "$APP_USER" -H git clone --branch "$BRANCH" "$REPO_URL" "$APP_DIR"
fi

step "7/12 MySQL database and user"
# TALA's migrations create triggers. With MySQL 8's default binary logging, a
# non-admin user may only do that when this setting is on.
if [ ! -f /etc/mysql/mysql.conf.d/tala.cnf ]; then
  printf '[mysqld]\nlog_bin_trust_function_creators = 1\n' > /etc/mysql/mysql.conf.d/tala.cnf
  systemctl restart mysql
fi
touch "$SECRETS_FILE" && chmod 600 "$SECRETS_FILE"
DB_PASSWORD="$(grep '^DB_PASSWORD=' "$SECRETS_FILE" | cut -d= -f2- || true)"
if [ -z "$DB_PASSWORD" ]; then
  DB_PASSWORD="$(openssl rand -base64 32 | tr -dc 'A-Za-z0-9' | head -c 32)"
  echo "DB_PASSWORD=${DB_PASSWORD}" >> "$SECRETS_FILE"
fi
mysql <<SQL
CREATE DATABASE IF NOT EXISTS tala CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'tala'@'localhost' IDENTIFIED BY '${DB_PASSWORD}';
ALTER USER 'tala'@'localhost' IDENTIFIED BY '${DB_PASSWORD}';
GRANT ALL PRIVILEGES ON tala.* TO 'tala'@'localhost';
FLUSH PRIVILEGES;
SQL

step "8/12 Production .env (created once; edit mail settings afterwards)"
if [ ! -f "$APP_DIR/.env" ]; then
  sudo -u "$APP_USER" cp "$APP_DIR/.env.example" "$APP_DIR/.env"
  set_env() {
    local key="$1" value="$2"
    if grep -q "^${key}=" "$APP_DIR/.env"; then
      sed -i "s|^${key}=.*|${key}=${value}|" "$APP_DIR/.env"
    else
      echo "${key}=${value}" >> "$APP_DIR/.env"
    fi
  }
  set_env APP_ENV production
  set_env APP_DEBUG false
  set_env APP_URL "https://${DOMAIN}"
  set_env LOG_STACK daily
  set_env LOG_DAILY_DAYS 14
  set_env LOG_LEVEL warning
  set_env DB_DATABASE tala
  set_env DB_USERNAME tala
  set_env DB_PASSWORD "$DB_PASSWORD"
  set_env SESSION_SECURE_COOKIE true
  # Loopback local_http is supported in production because LocalHttpSchedulingSolverClient enforces 127.0.0.1/localhost/::1.
  set_env TALA_SCHEDULING_SOLVER_DRIVER local_http
  set_env TALA_SCHEDULING_SOLVER_URL http://127.0.0.1:8080
  chmod 640 "$APP_DIR/.env"
  chown "$APP_USER:$APP_USER" "$APP_DIR/.env"
  as_app "composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader && php artisan key:generate --force"
fi

step "9/12 PHP-FPM pool running as '${APP_USER}' (upload limit 20 MB)"
cat > "/etc/php/${PHP_VERSION}/fpm/conf.d/99-tala.ini" <<INI
expose_php = Off
INI
cat > "/etc/php/${PHP_VERSION}/cli/conf.d/99-tala.ini" <<INI
expose_php = Off
INI
cat > "/etc/php/${PHP_VERSION}/fpm/pool.d/tala.conf" <<CONF
[tala]
user = ${APP_USER}
group = ${APP_USER}
listen = /run/php/tala.sock
listen.owner = www-data
listen.group = www-data
pm = dynamic
pm.max_children = 12
pm.start_servers = 3
pm.min_spare_servers = 2
pm.max_spare_servers = 5
pm.max_requests = 500
php_admin_value[upload_max_filesize] = 20M
php_admin_value[post_max_size] = 25M
php_admin_value[memory_limit] = 256M
php_admin_value[max_execution_time] = 120
CONF
systemctl restart "php${PHP_VERSION}-fpm"

step "10/12 Nginx site for ${DOMAIN}"
sed "s|__DOMAIN__|${DOMAIN}|g" "$VPS_DIR/nginx-tala.conf" > /etc/nginx/sites-available/tala
ln -sf /etc/nginx/sites-available/tala /etc/nginx/sites-enabled/tala
rm -f /etc/nginx/sites-enabled/default
nginx -t
systemctl reload nginx

step "11/12 Solver environment, background processes and scheduled tasks"
if [ ! -x "$SOLVER_VENV/bin/gunicorn" ]; then
  sudo -u "$APP_USER" -H python3 -m venv "$SOLVER_VENV"
fi
sudo -u "$APP_USER" -H "$SOLVER_VENV/bin/pip" install --quiet -r "$APP_DIR/cloud/scheduler-solver/requirements.txt"
cp "$VPS_DIR/supervisor-tala.conf" /etc/supervisor/conf.d/tala.conf
install -o root -g root -m 0750 "$VPS_DIR/backup.sh" /usr/local/sbin/tala-backup
cat > /etc/cron.d/tala <<CRON
* * * * * ${APP_USER} cd ${APP_DIR} && php artisan schedule:run >> /dev/null 2>&1
0 */6 * * * root /usr/local/sbin/tala-backup >> /var/log/tala-backup.log 2>&1
CRON
chmod 644 /etc/cron.d/tala
# Lets deploy.sh restart the solver and nothing else.
cat > /etc/sudoers.d/tala-deploy <<SUDO
${APP_USER} ALL=(root) NOPASSWD: /usr/bin/supervisorctl restart tala-solver
SUDO
chmod 440 /etc/sudoers.d/tala-deploy
visudo -cf /etc/sudoers.d/tala-deploy

step "First build: dependencies, assets, database tables, roles"
as_app "bash cloud/vps/deploy.sh --first-install"
supervisorctl reread
supervisorctl update
supervisorctl start all || true

step "12/12 HTTPS certificate"
if certbot --nginx -d "$DOMAIN" --non-interactive --agree-tos -m "$LETSENCRYPT_EMAIL" --redirect; then
  echo "HTTPS is active for https://${DOMAIN}"
else
  echo "Certificate failed. Usually the domain does not point to this server yet."
  echo "Fix the DNS A record, wait a few minutes, then run:"
  echo "  certbot --nginx -d ${DOMAIN} -m ${LETSENCRYPT_EMAIL} --agree-tos --redirect"
fi

cat <<DONE

TALA is installed at ${APP_DIR}.
The database password is in ${SECRETS_FILE} (root only).

Next steps (see the guide):
  1. Edit ${APP_DIR}/.env mail settings (MAIL_*), then run: sudo -u ${APP_USER} bash ${APP_DIR}/cloud/vps/deploy.sh
  2. Create the first administrator:
       sudo -u ${APP_USER} php ${APP_DIR}/artisan tala:create-system-admin you@school.edu.ph
  3. Open https://${DOMAIN}/admin, sign in, and set up two-factor.
  4. Configure Cloudflare R2 client-side encrypted off-host backups via 'sudo rclone config' and /etc/default/tala-backup.
DONE
