#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Runs tests/integration/connector.php in a disposable Nextcloud, reusing the
# core's containers. Needs Docker and two checkouts:
#   LIBREFINANCE_CORE_DIR  LibreFinance core
#   LF_NEXTCLOUD_SOURCE    nextcloud/server, with submodules
# Optional: LF_TEST_DATABASE (pgsql, sqlite, mariadb or mysql).
set -euo pipefail

export LF_MERCADOPAGO_SOURCE="$(cd "$(dirname "$0")/../.." && pwd)"
core="$(realpath "${LIBREFINANCE_CORE_DIR:?}")"
export LF_NEXTCLOUD_SOURCE="$(realpath "${LF_NEXTCLOUD_SOURCE:?}")"
database="${LF_TEST_DATABASE:-pgsql}"
case "$database" in
  pgsql) driver=pgsql host=db ;;
  mariadb|mysql) driver=mysql host="$database" ;;
  sqlite) driver=sqlite host='' ;;
  *) echo "Unsupported database: $database" >&2; exit 2 ;;
esac

export LF_TEST_PASSWORD="$(openssl rand -hex 24)"
export LF_TEST_DB_ROOT_PASSWORD="$(openssl rand -hex 24)"
export LF_TEST_USER_PASS="$(openssl rand -hex 24)"
export COMPOSE_PROJECT_NAME="lf-mercadopago-$database"

compose() {
  local profile=()
  if [ "$driver" = mysql ]; then profile=(--profile "$database"); fi
  docker compose "${profile[@]}" -f "$core/tests/ci/compose.yml" \
    -f "$LF_MERCADOPAGO_SOURCE/tests/ci/compose.yml" "$@"
}
www() { compose exec -T --user www-data nextcloud "$@"; }

config="$core/tests/ci/.runtime-config"
if [ -e "$config/config.php" ]; then
  echo "$config/config.php exists: another lab is using this core checkout" >&2
  exit 75
fi
cleanup() {
  rc=$?
  if [ "$rc" -ne 0 ]; then
    compose ps -a || true
    compose logs --tail 40 nextcloud || true
    compose exec -T nextcloud tail -n 5 /var/www/html/data/nextcloud.log || true
  fi
  compose exec -T --user root nextcloud chown -R "$(id -u):$(id -g)" /var/www/html/config || true
  compose down --volumes --remove-orphans || true
  rm -f "$config/config.php"
  exit "$rc"
}
trap cleanup EXIT

# Mount points: the server source is read-only inside the container.
mkdir -p "$config" "$LF_NEXTCLOUD_SOURCE/data" \
  "$LF_NEXTCLOUD_SOURCE"/custom_apps/librefinance{,_fieldtest,_mercadopago}
cp "$LF_NEXTCLOUD_SOURCE"/config/{config.sample.php,.htaccess,CAN_INSTALL} "$config/"

compose up -d --wait
compose exec -T --user root nextcloud sh -c '
  chown -R www-data:www-data config data
  install -d -o www-data -g www-data -m 0700 "$LIBREFINANCE_MERCADOPAGO_SECRETS_DIR"'

install=(--database "$driver" --database-name nextcloud --data-dir /var/www/html/data
  --admin-user synthetictestadmin --admin-pass "$(openssl rand -hex 24)")
if [ "$driver" != sqlite ]; then
  install+=(--database-host "$host" --database-user nextcloud --database-pass "$LF_TEST_PASSWORD")
fi
www php occ maintenance:install "${install[@]}"
www php -r '
require "config/config.php";
$CONFIG["appstoreenabled"] = false;
$CONFIG["apps_paths"] = [
  ["path" => "/var/www/html/apps", "url" => "/apps", "writable" => false],
  ["path" => "/var/www/html/custom_apps", "url" => "/custom_apps", "writable" => true],
];
file_put_contents("config/config.php", "<?php\n\$CONFIG = " . var_export($CONFIG, true) . ";\n");'

www php occ app:enable librefinance
www php occ app:enable librefinance_mercadopago
www php occ status
for user in lfmaintestA lfmaintestB; do
  compose exec -T --user www-data -e OC_PASS="$LF_TEST_USER_PASS" nextcloud php occ user:add --password-from-env "$user"
done

output="$(compose exec -T --user www-data -e LF_TEST_USER_PASS="$LF_TEST_USER_PASS" \
  -e LF_BASE_URL=http://127.0.0.1/index.php/apps/librefinance/api \
  nextcloud php custom_apps/librefinance_mercadopago/tests/integration/connector.php 2>&1)" || { echo "$output"; exit 1; }
echo "$output"
# Nextcloud can end an aborted script with exit code 0: require the completion line.
grep -Eq '^ALL CHECKS PASSED: [1-9][0-9]*$' <<< "$output"
