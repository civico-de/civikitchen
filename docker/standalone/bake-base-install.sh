#!/bin/bash
# Image build only: install CiviCRM once with the entrypoint's defaults against
# a throwaway MariaDB and dump the result, which the entrypoint restores in its place.
#
# Usage (as root, in the base-install build stage): bake-base-install.sh <out-dir>
set -euo pipefail

OUT="${1:?usage: bake-base-install.sh <out-dir>}"

ck_as_web() { runuser -u www-data -- "$@"; }
export CIVICRM_DB_HOST=127.0.0.1 CIVICRM_DB_PORT=3306 CIVICRM_DB_NAME=civicrm
export CIVICRM_DB_USER=civicrm CIVICRM_DB_PASSWORD=civicrm
export CIVIKITCHEN_SITE_URL=http://localhost
unset CIVIKITCHEN_COMPONENTS CIVIKITCHEN_DEFAULT_LOCALE
. /usr/local/share/civikitchen/provision.sh
. /usr/local/share/civikitchen/core-install.sh

service mariadb start >/dev/null
mariadb -e "CREATE DATABASE civicrm; CREATE USER 'civicrm'@'%' IDENTIFIED BY 'civicrm';
    GRANT ALL PRIVILEGES ON civicrm.* TO 'civicrm'@'%'; SET GLOBAL log_bin_trust_function_creators = 1;"

ck_core_install

# Tables and rows only: triggers and routines carry their creator, and the
# entrypoint rebuilds them as the site's own database user. The install canary
# takes the server's default collation, so the entrypoint lets core create it.
mkdir -p "${OUT}"
mariadb-dump --single-transaction --skip-triggers --no-tablespaces --skip-dump-date \
    --ignore-table=civicrm.civicrm_install_canary civicrm \
    | zstd -q -19 -o "${OUT}/base-install.sql.zst"
echo "baked base install: $(stat -c %s "${OUT}/base-install.sql.zst") bytes"

service mariadb stop >/dev/null
