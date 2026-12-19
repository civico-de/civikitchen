#!/bin/bash
# The standalone image's baked base install: a restored site matches a real
# `cv core:install` table for table, and every condition the restore cannot
# meet falls back to installing.
#
# Usage:
#   bash tests/images/base-install-test.sh <image>
#   CK_DATABASE_IMAGE=mysql:8.0 bash tests/images/base-install-test.sh <image>
set -euo pipefail
. "$(dirname "$0")/lib.sh"

IMAGE="${1:?usage: base-install-test.sh <image>}"
DATABASE_IMAGE="${CK_DATABASE_IMAGE:-mariadb:11.4}"
SRC="$(cd "$(dirname "$0")/../.." && pwd)"
# Inside the checkout, never $TMPDIR: on macOS the Docker VM sees only $HOME.
WORK="${SRC}/.cache/base-install-$$"
mkdir -p "${WORK}"
RAW="$(echo "${IMAGE}-${DATABASE_IMAGE}" | tr -c 'a-z0-9' '-')"
SLUG="bitest-$(echo "${RAW}" | cut -c1-32)$(echo "${RAW}" | cksum | cut -d' ' -f1)"
NET="${SLUG}-net"
HEALTH_TIMEOUT=600

cleanup() {
    docker ps -aq --filter "name=^${SLUG}-" | xargs -r docker rm -fv >/dev/null 2>&1 || true
    docker network rm "${NET}" >/dev/null 2>&1 || true
    docker volume rm "${SLUG}-private" >/dev/null 2>&1 || true
    rm -rf "${WORK}"
}
trap cleanup EXIT

# Over TCP: the entrypoint's temporary init server answers on the socket only.
root_sql() { # <db container> <sql>
    docker exec "$1" sh -c 'command -v mariadb >/dev/null && exec mariadb -h127.0.0.1 -uroot -proot -N -e "$1" || exec mysql -h127.0.0.1 -uroot -proot -N -e "$1"' sh "$2"
}

# boot <leg> [docker run args...]: a fresh database and site; the log lands in
# ${WORK}/<leg>.log. BOOT_SEED is SQL run in the database before the site starts.
boot() {
    local leg=$1 rc=0 waited=0
    shift
    docker run -d --name "${SLUG}-${leg}-db" --network "${NET}" --network-alias "${leg}-db" \
        --tmpfs /var/lib/mysql \
        -e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=civicrm \
        -e MYSQL_USER=civicrm -e MYSQL_PASSWORD=civicrm \
        "${DATABASE_IMAGE}" >/dev/null
    if [ -n "${BOOT_SEED:-}" ]; then
        until root_sql "${SLUG}-${leg}-db" "USE civicrm" 2>/dev/null; do
            [ "${waited}" -lt 120 ] || { echo "!! ${leg}: the database did not come up"; docker logs --tail 20 "${SLUG}-${leg}-db"; return 1; }
            sleep 2
            waited=$((waited + 2))
        done
        # Once: a seed that applied in part cannot be repeated.
        root_sql "${SLUG}-${leg}-db" "USE civicrm; ${BOOT_SEED}" || { echo "!! ${leg}: could not seed the database"; return 1; }
    fi
    docker run -d --name "${SLUG}-${leg}-app" --network "${NET}" \
        -e CIVICRM_AUTO_INSTALL=1 -e CIVICRM_DB_HOST="${leg}-db" \
        -e CIVIKITCHEN_SITE_URL=http://localhost \
        "$@" "${IMAGE}" >/dev/null
    wait_healthy "${SLUG}-${leg}-app" "${HEALTH_TIMEOUT}" || rc=1
    docker logs "${SLUG}-${leg}-app" > "${WORK}/${leg}.log" 2>&1 || true
    return "${rc}"
}

# The tables, columns, indexes, triggers, routines and exact row counts of one database.
fingerprint() { # <db container> <database>
    local db=$2 counts
    root_sql "$1" "SELECT table_name, engine, table_collation FROM information_schema.tables WHERE table_schema = '${db}' ORDER BY 1;
        SELECT table_name, column_name, ordinal_position, column_type, is_nullable, column_default, extra, collation_name FROM information_schema.columns WHERE table_schema = '${db}' ORDER BY 1, 3;
        SELECT table_name, index_name, seq_in_index, column_name, non_unique FROM information_schema.statistics WHERE table_schema = '${db}' ORDER BY 1, 2, 3;
        SELECT trigger_name, event_object_table, action_timing, event_manipulation, action_statement FROM information_schema.triggers WHERE trigger_schema = '${db}' ORDER BY 1;
        SELECT routine_name, routine_type, routine_definition FROM information_schema.routines WHERE routine_schema = '${db}' ORDER BY 1;"
    counts=$(root_sql "$1" "SET SESSION group_concat_max_len = 1000000; SELECT GROUP_CONCAT(CONCAT('SELECT ''', table_name, ''', COUNT(*) FROM \`${db}\`.\`', table_name, '\`') ORDER BY table_name SEPARATOR ' UNION ALL ') FROM information_schema.tables WHERE table_schema = '${db}' AND table_type = 'BASE TABLE'")
    root_sql "$1" "${counts}"
}

echo "==> base-install-test ${IMAGE} database=${DATABASE_IMAGE}"
docker network create "${NET}" >/dev/null
check "the image carries the baked install" \
    "docker run --rm --entrypoint '' '${IMAGE}' zstd -tq /usr/local/share/civikitchen/base-install.sql.zst"

# 1) The default boot restores; CIVIKITCHEN_BASE_DUMP=0 installs. On another
# server the default boot installs and says why.
boot restored || fail=1
if ! root_sql "${SLUG}-restored-db" 'SELECT VERSION()' | grep -q MariaDB; then
    check "a server other than MariaDB installs" \
        "grep -qF 'instead of restoring the baked base install: the database server is not MariaDB' '${WORK}/restored.log'"
    verdict "${IMAGE} on ${DATABASE_IMAGE}"
    exit 0
fi
boot installed -e CIVIKITCHEN_BASE_DUMP=0 || fail=1
check "the default boot restores the baked install" "grep -qF 'Restoring the baked base install' '${WORK}/restored.log'"
check "CIVIKITCHEN_BASE_DUMP=0 installs" \
    "! grep -qF 'Restoring the baked base install' '${WORK}/installed.log' && grep -qF 'Running cv core:install' '${WORK}/installed.log'"

# 2) Both sites are the same, in the main and in the headless test database.
for db in civicrm civicrm_test; do
    fingerprint "${SLUG}-restored-db" "${db}" > "${WORK}/restored-${db}.txt"
    fingerprint "${SLUG}-installed-db" "${db}" > "${WORK}/installed-${db}.txt"
    check "${db}: schema, triggers, routines and row counts match a real install ($(grep -c . "${WORK}/installed-${db}.txt") lines)" \
        "[ -s '${WORK}/installed-${db}.txt' ] && diff -u '${WORK}/installed-${db}.txt' '${WORK}/restored-${db}.txt' > '${WORK}/${db}.diff'"
    if [ -s "${WORK}/${db}.diff" ]; then head -40 "${WORK}/${db}.diff"; fi
done

# 2b) A restore that stopped halfway is discarded and done again on the next start.
BOOT_SEED='CREATE TABLE civikitchen_base_install_pending (id INT); CREATE TABLE civicrm_contact (id INT); CREATE FUNCTION civicrm_strip_non_numeric(input VARCHAR(255)) RETURNS VARCHAR(255) DETERMINISTIC RETURN input;' \
    boot unfinished || fail=1
fingerprint "${SLUG}-unfinished-db" civicrm > "${WORK}/unfinished-civicrm.txt"
check "an unfinished restore is discarded" "grep -qF 'Discarding an unfinished restore' '${WORK}/unfinished.log'"
check "the redone restore matches a real install" \
    "diff -u '${WORK}/installed-civicrm.txt' '${WORK}/unfinished-civicrm.txt' > '${WORK}/unfinished.diff'"
if [ -s "${WORK}/unfinished.diff" ]; then head -40 "${WORK}/unfinished.diff"; fi
docker rm -fv "${SLUG}-unfinished-app" "${SLUG}-unfinished-db" >/dev/null

# 2b') The same with CIVIKITCHEN_BASE_DUMP=0 and private/ on a volume: the install
# replaces the restore and clears its pending file for good.
docker run --rm -v "${SLUG}-private:/var/www/html/private" --entrypoint '' "${IMAGE}" \
    touch /var/www/html/private/.civikitchen-base-install-pending
BOOT_SEED='CREATE TABLE civikitchen_base_install_pending (id INT); CREATE TABLE civicrm_contact (id INT);' \
    boot fallback -e CIVIKITCHEN_BASE_DUMP=0 -v "${SLUG}-private:/var/www/html/private" || fail=1
check "an unfinished restore is discarded before an install" \
    "grep -qF 'Discarding an unfinished restore' '${WORK}/fallback.log' && ! grep -qF 'Restoring the baked base install' '${WORK}/fallback.log'"
check "the install clears the pending file" \
    "docker exec '${SLUG}-fallback-app' test ! -e /var/www/html/private/.civikitchen-base-install-pending"
docker rm -fv "${SLUG}-fallback-app" "${SLUG}-fallback-db" >/dev/null

# 2c) A container that stopped after writing the settings, before the restore's
# last step, starts the restore over: the state of that moment, then a restart.
docker exec -u www-data "${SLUG}-restored-app" sh -c 'cd /var/www/html/private && rm -f .civikitchen-provisioned .civikitchen-configured && touch .civikitchen-base-install-pending'
root_sql "${SLUG}-restored-db" 'CREATE TABLE civicrm.civikitchen_base_install_pending (id INT)'
docker restart "${SLUG}-restored-app" >/dev/null
wait_healthy "${SLUG}-restored-app" "${HEALTH_TIMEOUT}" || fail=1
docker logs "${SLUG}-restored-app" > "${WORK}/restarted.log" 2>&1 || true
fingerprint "${SLUG}-restored-db" civicrm > "${WORK}/restarted-civicrm.txt"
check "a restart inside the restore starts it over" \
    "grep -qF 'stopped while restoring the baked base install' '${WORK}/restarted.log' && grep -qF 'Discarding an unfinished restore' '${WORK}/restarted.log'"
check "the restore after the restart matches a real install" \
    "diff -u '${WORK}/installed-civicrm.txt' '${WORK}/restarted-civicrm.txt' > '${WORK}/restarted.diff'"
if [ -s "${WORK}/restarted.diff" ]; then head -40 "${WORK}/restarted.diff"; fi

# 3) The restored site works.
code=$(docker exec "${SLUG}-restored-app" curl -s -o /dev/null -w '%{http_code}' -L http://localhost/ 2>/dev/null || echo 000)
check "the restored site serves HTTP 200 (got ${code})" "[ '${code}' = 200 ]"
types=$(docker exec -u www-data "${SLUG}-restored-app" cv ev 'echo \Civi\Api4\FinancialType::get(FALSE)->selectRowCount()->execute()->count();' 2>/dev/null | tr -d '[:space:]"' || true)
check "APIv4 answers on the restored site (financial types: ${types:-none})" "[ '${types:-0}' -gt 0 ]"
docker rm -fv "${SLUG}-restored-app" "${SLUG}-restored-db" "${SLUG}-installed-app" "${SLUG}-installed-db" >/dev/null

# 4) Each condition the baked install does not meet installs and says why.
# A single file stands for a directory of a core checkout mounted over the image's.
docker run --rm --entrypoint '' "${IMAGE}" cat /var/www/html/core/CRM/Core/Config.php > "${WORK}/Config.php"
boot components -e CIVIKITCHEN_COMPONENTS=CiviContribute || fail=1
boot core -v "${WORK}/Config.php:/var/www/html/core/CRM/Core/Config.php:ro" || fail=1
check "other components install" "grep -qF 'instead of restoring the baked base install: CIVIKITCHEN_COMPONENTS differs' '${WORK}/components.log'"
check "a mount inside core installs" "grep -qF 'instead of restoring the baked base install: core is not the one the image was built with (/var/www/html/core/CRM/Core/Config.php is mounted)' '${WORK}/core.log'"
# The core check runs before any database access, so it needs no site.
above=$(docker run --rm --tmpfs /var/www/html --entrypoint bash "${IMAGE}" \
    -c '. /usr/local/share/civikitchen/core-install.sh; ck_base_install_unusable' 2>&1 || true)
check "a mount above core installs (${above:-no reason})" "[ '${above}' = 'core is not the one the image was built with (/var/www/html is mounted)' ]"
BOOT_SEED='CREATE FUNCTION acme_answer() RETURNS INT DETERMINISTIC RETURN 42;' boot routine || fail=1
check "a database holding only a routine installs" "grep -qF 'instead of restoring the baked base install: the database is not empty' '${WORK}/routine.log'"

verdict "${IMAGE} on ${DATABASE_IMAGE}"
