#!/usr/bin/env bash
set -Eeuo pipefail

# Accounts production installer for a fresh Ubuntu 26.04 LTS host.
# Designed to run directly from curl, so prompts read from the controlling TTY.

readonly REPO_URL="https://github.com/smeird/Accounts.git"
readonly REPO_BRANCH="main"
readonly INSTALL_DIR="/var/www/newaccounts"
readonly DB_NAME="accounts"
readonly DB_USER="accounts_app"
readonly APP_USER="newaccounts"
readonly APP_STATE="/var/lib/newaccounts"
readonly FPM_POOL="/etc/php/8.5/fpm/pool.d/newaccounts.conf"
readonly FPM_SOCKET="/run/php/php8.5-fpm-newaccounts.sock"
readonly SITE_CONF="/etc/nginx/sites-available/newaccounts"
readonly ENABLED_SITE="/etc/nginx/sites-enabled/newaccounts"
readonly CACHE_CONF="/etc/nginx/snippets/accounts-frontend-cache.conf"
readonly RENEWAL_HOOK="/etc/letsencrypt/renewal-hooks/deploy/reload-accounts-nginx"
readonly ACME_ROOT="/var/lib/letsencrypt"
readonly LOG_FILE="/var/log/accounts-installer.log"
readonly MIN_FREE_KB=2097152

CURRENT_PHASE="startup checks"
STAGING_DIR=""
DB_CREATED=0
DB_ROLE_CREATED=0
INSTALL_MOVED=0
APP_USER_CREATED=0
WEB_CONFIG_STARTED=0
TTY_PATH="/dev/tty"

log() {
    printf '[Accounts] %s\n' "$*" | tee -a "$LOG_FILE"
}

fail() {
    printf '[Accounts] ERROR: %s\n' "$*" >&2
    exit 1
}

cleanup_on_error() {
    local exit_code=$?
    if (( exit_code == 0 )); then
        return
    fi

    set +e
    if (( WEB_CONFIG_STARTED == 1 )); then
        rm -f "$ENABLED_SITE" "$SITE_CONF" "$CACHE_CONF" "$RENEWAL_HOOK"
        nginx -t >>"$LOG_FILE" 2>&1 && systemctl reload nginx >>"$LOG_FILE" 2>&1
        if [[ -f "$FPM_POOL" ]]; then
            rm -f "$FPM_POOL"
            systemctl reload php8.5-fpm >>"$LOG_FILE" 2>&1
        fi
    fi
    if (( INSTALL_MOVED == 1 )) && [[ -d "$INSTALL_DIR/.git" ]]; then
        find "$INSTALL_DIR" -mindepth 1 -delete >/dev/null 2>&1
        rmdir "$INSTALL_DIR" >/dev/null 2>&1
    fi
    if (( DB_CREATED == 1 )); then
        runuser -u postgres -- dropdb --if-exists "$DB_NAME" >/dev/null 2>&1
    fi
    if (( DB_ROLE_CREATED == 1 )); then
        runuser -u postgres -- dropuser --if-exists "$DB_USER" >/dev/null 2>&1
    fi
    if [[ -n "$STAGING_DIR" && -d "$STAGING_DIR" && "$STAGING_DIR" == /var/www/.newaccounts-install.* ]]; then
        find "$STAGING_DIR" -mindepth 1 -delete >/dev/null 2>&1
        rmdir "$STAGING_DIR" >/dev/null 2>&1
    fi

    if (( APP_USER_CREATED == 1 )); then
        if [[ -d "$APP_STATE" ]]; then
            find "$APP_STATE" -mindepth 1 -delete >/dev/null 2>&1
            rmdir "$APP_STATE" >/dev/null 2>&1
        fi
        userdel "$APP_USER" >/dev/null 2>&1
    fi

    printf '\n[Accounts] Installation stopped during: %s\n' "$CURRENT_PHASE" >&2
    printf '[Accounts] The application was not enabled over HTTP. Review %s, correct the problem, and rerun the same curl command.\n' "$LOG_FILE" >&2
    exit "$exit_code"
}
trap cleanup_on_error EXIT

is_valid_domain() {
    local domain=${1:-}
    [[ ${#domain} -le 253 ]] || return 1
    [[ "$domain" == *.* ]] || return 1
    [[ "$domain" =~ ^([A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?$ ]]
}

is_valid_email() {
    local email=${1:-}
    [[ "$email" =~ ^[^[:space:]@]+@[^[:space:]@]+\.[^[:space:]@]+$ ]]
}

is_valid_admin() {
    local username=${1:-}
    [[ "$username" =~ ^[A-Za-z0-9_.-]{1,100}$ ]]
}

is_valid_password() {
    local password=${1:-}
    (( ${#password} >= 12 )) && [[ "$password" != *$'\n'* && "$password" != *$'\r'* ]]
}

passwords_match() {
    [[ ${1:-} == "${2:-}" ]]
}

self_test() {
    local failures=0
    is_valid_domain "accounts.example.com" || failures=$((failures + 1))
    ! is_valid_domain "localhost" || failures=$((failures + 1))
    ! is_valid_domain "bad_domain.example" || failures=$((failures + 1))
    is_valid_email "admin@example.com" || failures=$((failures + 1))
    ! is_valid_email "admin.example.com" || failures=$((failures + 1))
    is_valid_admin "finance-admin" || failures=$((failures + 1))
    ! is_valid_admin "finance admin" || failures=$((failures + 1))
    is_valid_password "twelve-chars!" || failures=$((failures + 1))
    ! is_valid_password "too-short" || failures=$((failures + 1))
    passwords_match "matching-password" "matching-password" || failures=$((failures + 1))
    ! passwords_match "matching-password" "different-password" || failures=$((failures + 1))
    if (( failures > 0 )); then
        printf 'Installer self-test failed: %d assertion(s)\n' "$failures" >&2
        return 1
    fi
    printf 'Installer self-test passed.\n'
}

if [[ ${1:-} == "--self-test" ]]; then
    trap - EXIT
    self_test
    exit
fi

prompt_value() {
    local prompt=$1 result
    printf '%s' "$prompt" >"$TTY_PATH"
    IFS= read -r result <"$TTY_PATH"
    printf '%s' "$result"
}

prompt_secret() {
    local prompt=$1 result
    printf '%s' "$prompt" >"$TTY_PATH"
    IFS= read -r -s result <"$TTY_PATH"
    printf '\n' >"$TTY_PATH"
    printf '%s' "$result"
}

require_confirmation() {
    local answer
    answer=$(prompt_value "$1 [type YES]: ")
    [[ "$answer" == "YES" ]] || fail "Confirmation was not provided. No application data was created."
}

write_file() {
    local path=$1 mode=$2 content=$3 temp
    temp=$(mktemp)
    printf '%s\n' "$content" >"$temp"
    install -o root -g root -m "$mode" "$temp" "$path"
    rm -f "$temp"
}

if (( EUID != 0 )); then
    fail "Run as root: curl -fsSL https://raw.githubusercontent.com/smeird/Accounts/main/deploy.sh | sudo bash"
fi

umask 077
touch "$LOG_FILE"
chmod 600 "$LOG_FILE"
[[ -r "$TTY_PATH" && -w "$TTY_PATH" ]] || fail "An interactive terminal is required. Run the curl command from SSH or a local terminal."
exec 9>/run/lock/accounts-installer.lock
flock -n 9 || fail "Another Accounts installation is running."
[[ ! -e "$INSTALL_DIR" && ! -L "$INSTALL_DIR" ]] || fail "$INSTALL_DIR already exists. Preserve or remove it manually after confirming it contains no needed data."

CURRENT_PHASE="platform validation"
[[ -r /etc/os-release ]] || fail "Cannot identify the operating system."
# shellcheck disable=SC1091
source /etc/os-release
[[ ${ID:-} == "ubuntu" && ${VERSION_ID:-} == "26.04" ]] || fail "Ubuntu 26.04 LTS is required."
for path in "$APP_STATE" "$SITE_CONF" "$ENABLED_SITE" "$CACHE_CONF" "$FPM_POOL" "$RENEWAL_HOOK"; do
    [[ ! -e "$path" && ! -L "$path" ]] || fail "$path already exists. Use the existing-installation guide."
done
if id "$APP_USER" >/dev/null 2>&1 || getent group "$APP_USER" >/dev/null; then
    fail "The $APP_USER runtime user or group already exists. Use the existing-installation guide."
fi
FREE_KB=$(df -Pk /var | awk 'NR==2 {print $4}')
[[ "$FREE_KB" =~ ^[0-9]+$ ]] || fail "Could not determine free disk space under /var."
(( FREE_KB >= MIN_FREE_KB )) || fail "At least 2 GiB of free space under /var is required."

CURRENT_PHASE="interactive configuration"
while true; do
    DOMAIN=$(prompt_value "Public domain (for example accounts.example.com): ")
    DOMAIN=${DOMAIN,,}
    is_valid_domain "$DOMAIN" && break
    printf 'Enter a fully qualified DNS hostname, not an IP address or localhost.\n' >"$TTY_PATH"
done
while true; do
    CERT_EMAIL=$(prompt_value "Let’s Encrypt contact email: ")
    is_valid_email "$CERT_EMAIL" && break
    printf 'Enter a valid email address.\n' >"$TTY_PATH"
done
while true; do
    ADMIN_USER=$(prompt_value "Initial administrator username: ")
    is_valid_admin "$ADMIN_USER" && break
    printf 'Use 1-100 letters, numbers, dots, underscores, or hyphens.\n' >"$TTY_PATH"
done
while true; do
    ADMIN_PASS=$(prompt_secret "Initial administrator password (minimum 12 characters): ")
    is_valid_password "$ADMIN_PASS" || { printf 'The password must contain at least 12 characters.\n' >"$TTY_PATH"; continue; }
    ADMIN_PASS_CONFIRM=$(prompt_secret "Confirm administrator password: ")
    passwords_match "$ADMIN_PASS" "$ADMIN_PASS_CONFIRM" && break
    printf 'Passwords did not match. Try again.\n' >"$TTY_PATH"
done
unset ADMIN_PASS_CONFIRM
printf '\nBefore continuing, ensure:\n  - %s resolves publicly to this connection\n  - TCP ports 80 and 443 reach this host\n  - SSH access is working\n\n' "$DOMAIN" >"$TTY_PATH"
require_confirmation "DNS and inbound ports are ready"

CURRENT_PHASE="network preflight"
curl -fsSI --connect-timeout 10 https://github.com/ >/dev/null || fail "GitHub is unreachable over HTTPS."
curl -fsS --connect-timeout 10 https://acme-v02.api.letsencrypt.org/directory >/dev/null || fail "Let’s Encrypt is unreachable over HTTPS."

CURRENT_PHASE="operating-system packages"
log "Installing Ubuntu packages."
export DEBIAN_FRONTEND=noninteractive
apt-get update >>"$LOG_FILE" 2>&1
apt-get install -y \
    nginx postgresql postgresql-client git curl ca-certificates openssl certbot \
    php8.5-fpm php8.5-cli php8.5-pgsql php8.5-curl php8.5-mbstring php8.5-zip php8.5-xml \
    >>"$LOG_FILE" 2>&1
systemctl enable --now nginx php8.5-fpm postgresql >>"$LOG_FILE" 2>&1

CURRENT_PHASE="TLS certificate"
install -d -o root -g root -m 0755 "$ACME_ROOT" "$ACME_ROOT/.well-known" "$ACME_ROOT/.well-known/acme-challenge"
WEB_CONFIG_STARTED=1
write_file "$SITE_CONF" 0644 "server {
    listen 80;
    listen [::]:80;
    server_name ${DOMAIN};
    location ^~ /.well-known/acme-challenge/ {
        root ${ACME_ROOT};
        try_files \$uri =404;
    }
    location / { return 503; }
}"
ln -s "$SITE_CONF" "$ENABLED_SITE"
nginx -t >>"$LOG_FILE" 2>&1
systemctl reload nginx
log "Requesting the HTTPS certificate for $DOMAIN."
certbot certonly --webroot -w "$ACME_ROOT" -d "$DOMAIN" \
    --email "$CERT_EMAIL" --agree-tos --no-eff-email --non-interactive \
    >>"$LOG_FILE" 2>&1 || fail "Let’s Encrypt validation failed. The application remains unavailable; verify DNS and ports 80/443."
write_file "$RENEWAL_HOOK" 0755 '#!/bin/sh
nginx -t && systemctl reload nginx'

CURRENT_PHASE="database provisioning"
if runuser -u postgres -- psql -Atqc "SELECT datname FROM pg_database WHERE datname='${DB_NAME}'" | grep -qx "$DB_NAME"; then
    fail "Database '$DB_NAME' already exists. It has not been modified."
fi
if runuser -u postgres -- psql -Atqc "SELECT rolname FROM pg_roles WHERE rolname='${DB_USER}'" | grep -qx "$DB_USER"; then
    fail "Database role '$DB_USER' already exists. It has not been modified."
fi
DB_PASS=$(openssl rand -hex 24)
printf "CREATE ROLE %s LOGIN PASSWORD '%s';\n" "$DB_USER" "$DB_PASS" | \
    runuser -u postgres -- psql -v ON_ERROR_STOP=1 >>"$LOG_FILE" 2>&1
DB_ROLE_CREATED=1
runuser -u postgres -- createdb --owner="$DB_USER" "$DB_NAME" >>"$LOG_FILE" 2>&1
DB_CREATED=1

CURRENT_PHASE="application checkout"
useradd --system --user-group --no-create-home --home-dir "$APP_STATE" --shell /usr/sbin/nologin "$APP_USER"
APP_USER_CREATED=1
install -d -o "$APP_USER" -g "$APP_USER" -m 0700 "$APP_STATE" "$APP_STATE/sessions"
STAGING_DIR=$(mktemp -d /var/www/.newaccounts-install.XXXXXX)
chown "$APP_USER":www-data "$STAGING_DIR"
(umask 022; runuser -u "$APP_USER" -- git clone --branch "$REPO_BRANCH" --single-branch "$REPO_URL" "$STAGING_DIR") >>"$LOG_FILE" 2>&1
[[ ! -e "$STAGING_DIR/.env" ]] || fail "The repository unexpectedly contains a .env file."
unset DB_DSN
export DB_HOST=localhost DB_PORT=5432 DB_NAME DB_USER DB_PASS DB_SSLMODE=prefer
php8.5 "$STAGING_DIR/php_backend/create_tables.php" >>"$LOG_FILE" 2>&1
export ADMIN_USER ADMIN_PASS
php8.5 -r 'require $argv[1]; User::create(getenv("ADMIN_USER"), getenv("ADMIN_PASS"));' \
    "$STAGING_DIR/php_backend/models/User.php" >>"$LOG_FILE" 2>&1
unset ADMIN_PASS
install -d -o "$APP_USER" -g "$APP_USER" -m 0750 "$STAGING_DIR/php_backend/uploads"
chmod 0750 "$STAGING_DIR"
[[ -z $(runuser -u "$APP_USER" -- git -C "$STAGING_DIR" status --porcelain --untracked-files=normal) ]] || fail "The new checkout is unexpectedly dirty."

CURRENT_PHASE="Nginx and PHP-FPM configuration"
write_file "$FPM_POOL" 0600 "[newaccounts]
user = ${APP_USER}
group = ${APP_USER}
listen = ${FPM_SOCKET}
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 4
clear_env = yes
security.limit_extensions = .php
env[DB_DSN] = \"pgsql:host=localhost;port=5432;dbname=${DB_NAME};sslmode=prefer\"
env[DB_USER] = ${DB_USER}
env[DB_PASS] = ${DB_PASS}
env[PASSKEY_ORIGIN] = https://${DOMAIN}
env[PASSKEY_RP_ID] = ${DOMAIN}
php_admin_value[upload_max_filesize] = 128M
php_admin_value[post_max_size] = 132M
php_admin_value[memory_limit] = 256M
php_admin_value[max_execution_time] = 120
php_admin_value[session.save_path] = ${APP_STATE}/sessions
php_admin_flag[session.cookie_httponly] = on
php_admin_flag[session.cookie_secure] = on
php_admin_value[session.cookie_samesite] = Lax
php_admin_flag[expose_php] = off"
php-fpm8.5 -t >>"$LOG_FILE" 2>&1
systemctl reload php8.5-fpm

install -o root -g root -m 0644 "$STAGING_DIR/scripts/nginx-frontend-cache.conf" "$CACHE_CONF"
write_file "$SITE_CONF" 0644 "server {
    listen 80;
    listen [::]:80;
    server_name ${DOMAIN};
    location ^~ /.well-known/acme-challenge/ {
        root ${ACME_ROOT};
        try_files \$uri =404;
    }
    location / { return 301 https://${DOMAIN}\$request_uri; }
}

server {
    listen 443 ssl;
    listen [::]:443 ssl;
    server_name ${DOMAIN};
    root ${INSTALL_DIR};
    client_max_body_size 132m;
    server_tokens off;
    ssl_certificate /etc/letsencrypt/live/${DOMAIN}/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/${DOMAIN}/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    add_header Strict-Transport-Security \"max-age=31536000\" always;
    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options SAMEORIGIN always;
    add_header Referrer-Policy strict-origin-when-cross-origin always;

    location = / { rewrite ^ /index.php last; }
    location ~ /\. { return 404; }

    location ~ ^/(?:index|logout|settings|users|frontend/menu|php_backend/public/[a-z0-9_]+)\.php\$ {
        try_files \$uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        fastcgi_pass unix:${FPM_SOCKET};
        fastcgi_read_timeout 125s;
        fastcgi_hide_header Cache-Control;
        add_header Cache-Control \"no-store, no-cache, must-revalidate, max-age=0\" always;
        add_header Strict-Transport-Security \"max-age=31536000\" always;
        add_header X-Content-Type-Options nosniff always;
        add_header X-Frame-Options SAMEORIGIN always;
        add_header Referrer-Policy strict-origin-when-cross-origin always;
    }
    location ~* \.php(?:/|\$) { return 404; }

    include ${CACHE_CONF};
    location /frontend/ { try_files \$uri =404; }
    location ~ ^/favicon\.(?:png|svg)\$ { try_files \$uri =404; }
    location / { return 404; }
}"

nginx -t >>"$LOG_FILE" 2>&1
mv -T "$STAGING_DIR" "$INSTALL_DIR"
STAGING_DIR=""
INSTALL_MOVED=1
systemctl reload nginx

CURRENT_PHASE="installation verification"
[[ $(php8.5 -r 'echo PHP_VERSION_ID;') -ge 80500 ]] || fail "PHP 8.5 is not active."
for module in pdo_pgsql curl mbstring zip xml openssl json session; do
    php8.5 -m | grep -Eiq "^${module}$" || fail "Required PHP module is missing: $module"
done
PGPASSWORD="$DB_PASS" psql -h localhost -U "$DB_USER" -d "$DB_NAME" -Atqc \
    "SELECT 1 FROM users WHERE username='${ADMIN_USER}' LIMIT 1" | grep -qx 1 \
    || fail "The initial user or database connection could not be verified."
runuser -u "$APP_USER" -- git -C "$INSTALL_DIR" fetch --prune origin "$REPO_BRANCH" >>"$LOG_FILE" 2>&1
[[ -z $(runuser -u "$APP_USER" -- git -C "$INSTALL_DIR" status --porcelain --untracked-files=normal) ]] \
    || fail "The deployed checkout is dirty, so in-app updates would be blocked."

HTTPS_HEADERS=$(curl -fsSI --resolve "${DOMAIN}:443:127.0.0.1" "https://${DOMAIN}/")
grep -Eiq '^HTTP/.* 200' <<<"$HTTPS_HEADERS" || fail "The HTTPS login page did not return HTTP 200."
grep -Eiq '^set-cookie:.*secure' <<<"$HTTPS_HEADERS" || fail "The login page did not issue a secure session cookie."
grep -Eiq '^cache-control:.*no-store' <<<"$HTTPS_HEADERS" || fail "The login page can be cached."
HTML_HEADERS=$(curl -fsSI --resolve "${DOMAIN}:443:127.0.0.1" "https://${DOMAIN}/frontend/index.html")
grep -Eiq '^cache-control:.*no-store' <<<"$HTML_HEADERS" || fail "The frontend page shell can be cached."
for asset in frontend/js/menu.js sw.js frontend/manifest.webmanifest; do
    ASSET_HEADERS=$(curl -fsSI --resolve "${DOMAIN}:443:127.0.0.1" "https://${DOMAIN}/${asset}")
    grep -Eiq '^cache-control:.*must-revalidate' <<<"$ASSET_HEADERS" || fail "$asset is missing its cache policy."
done
grep -Eiq '^content-type: application/manifest\+json' <<<"$ASSET_HEADERS" || fail "Nginx is serving the wrong manifest content type."
HTTP_HEADERS=$(curl -sSI --resolve "${DOMAIN}:80:127.0.0.1" "http://${DOMAIN}/")
grep -Eiq '^location: https://' <<<"$HTTP_HEADERS" || fail "HTTP is not redirecting to HTTPS."
API_STATUS=$(curl -sS -o /dev/null -w '%{http_code}' --resolve "${DOMAIN}:443:127.0.0.1" "https://${DOMAIN}/php_backend/public/current_user.php")
[[ "$API_STATUS" == "401" ]] || fail "The unauthenticated API check returned HTTP $API_STATUS instead of 401."
certbot renew --dry-run >>"$LOG_FILE" 2>&1 || fail "Certificate renewal dry-run failed."
systemctl enable --now certbot.timer >>"$LOG_FILE" 2>&1
for service in nginx php8.5-fpm postgresql; do
    systemctl is-active --quiet "$service" || fail "$service is not active."
done

COMMIT=$(runuser -u "$APP_USER" -- git -C "$INSTALL_DIR" rev-parse --short=7 HEAD)
trap - EXIT
printf '\nAccounts installation complete.\n'
printf 'URL: https://%s/\n' "$DOMAIN"
printf 'Administrator: %s\n' "$ADMIN_USER"
printf 'Installed commit: %s\n' "$COMMIT"
printf 'Installer log: %s (contains no submitted passwords)\n' "$LOG_FILE"
printf 'Next: sign in, check Database Health, and store a backup securely off-device.\n'
if [[ -f /var/run/reboot-required ]]; then
    printf 'A system reboot is required: sudo reboot\n'
fi
