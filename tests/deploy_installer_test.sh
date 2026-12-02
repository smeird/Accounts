#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
INSTALLER="$ROOT_DIR/deploy.sh"
FAILURES=0

assert_contains() {
    local needle=$1
    if ! grep -Fq -- "$needle" "$INSTALLER"; then
        printf 'FAIL: installer is missing required text: %s\n' "$needle" >&2
        FAILURES=$((FAILURES + 1))
    fi
}

assert_not_contains() {
    local needle=$1
    if grep -Fq -- "$needle" "$INSTALLER"; then
        printf 'FAIL: installer contains forbidden text: %s\n' "$needle" >&2
        FAILURES=$((FAILURES + 1))
    fi
}

bash -n "$INSTALLER"
bash "$INSTALLER" --self-test

assert_contains 'readonly INSTALL_DIR="/var/www/newaccounts"'
assert_contains 'readonly FPM_POOL="/etc/php/8.5/fpm/pool.d/newaccounts.conf"'
assert_contains 'readonly FPM_SOCKET="/run/php/php8.5-fpm-newaccounts.sock"'
assert_contains 'nginx postgresql postgresql-client'
assert_contains 'php8.5-fpm php8.5-cli php8.5-pgsql'
assert_contains 'env[DB_DSN] ='
assert_contains 'pdo_pgsql'
assert_contains 'env[PASSKEY_ORIGIN] = https://${DOMAIN}'
assert_contains 'location ^~ /.well-known/acme-challenge/'
assert_contains 'return 301 https://${DOMAIN}\$request_uri'
assert_contains 'fastcgi_pass unix:${FPM_SOCKET}'
assert_contains 'php-fpm8.5 -t'
assert_contains 'nginx -t'
assert_contains 'nginx-frontend-cache.conf'
assert_contains 'certbot renew --dry-run'
assert_contains 'status --porcelain --untracked-files=normal'
assert_not_contains 'cat > .env'
assert_not_contains 'DB_PASS=replace'

if ! grep -Fq 'php_backend/uploads/' "$ROOT_DIR/.gitignore"; then
    printf 'FAIL: runtime uploads are not ignored by Git.\n' >&2
    FAILURES=$((FAILURES + 1))
fi

if (( EUID != 0 )); then
    ROOT_OUTPUT=$(bash "$INSTALLER" 2>&1 || true)
    if [[ "$ROOT_OUTPUT" != *"Run as root"* ]]; then
        printf 'FAIL: non-root execution was not rejected before provisioning.\n' >&2
        FAILURES=$((FAILURES + 1))
    fi
fi

if (( FAILURES > 0 )); then
    printf 'Installer regression tests failed: %d\n' "$FAILURES" >&2
    exit 1
fi

printf 'Installer regression tests passed.\n'
