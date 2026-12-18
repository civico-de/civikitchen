# shellcheck shell=bash
# Standalone core install, sourced by the entrypoint and by the image build
# that bakes the base install. Expects ck_as_web and the CIVICRM_DB_* defaults.

# All standard components; an empty CIVIKITCHEN_COMPONENTS keeps cv's core-only default.
CK_DEFAULT_COMPONENTS="CiviEvent,CiviContribute,CiviMember,CiviMail,CiviPledge,CiviCase,CiviReport,CiviCampaign"
# The baked install.
CK_BASE_INSTALL=/usr/local/share/civikitchen/base-install.sql.zst
# Exist from the start of a restore until its last step has passed: a table for
# a new container, a file beside the settings for a restarted one.
CK_BASE_INSTALL_PENDING=civikitchen_base_install_pending
CK_BASE_INSTALL_PENDING_FILE=/var/www/html/private/.civikitchen-base-install-pending

# Database client as the app user; the password goes through the environment, not argv.
ck_app_mysql() {
    MYSQL_PWD="${CIVICRM_DB_PASSWORD}" mysql -h "${CIVICRM_DB_HOST}" -P "${CIVICRM_DB_PORT}" \
        -u "${CIVICRM_DB_USER}" "$@"
}

# `cv core:install` against CIVICRM_DB_*. -K keeps the tables a database
# already holds, so over a restored base install it writes only the settings file.
ck_core_install() {
    local db_url="mysql://${CIVICRM_DB_USER}:${CIVICRM_DB_PASSWORD}@${CIVICRM_DB_HOST}:${CIVICRM_DB_PORT}/${CIVICRM_DB_NAME}"
    local components="${CIVIKITCHEN_COMPONENTS-${CK_DEFAULT_COMPONENTS}}"
    local opts=()
    if [[ -n "${components}" ]]; then
        opts+=(--comp="${components}")
    fi
    # A default locale installs the site in that language: seed labels are
    # translated, machine names stay English. [civicrm.l10n] is private/l10n.
    if [[ -n "${CIVIKITCHEN_DEFAULT_LOCALE:-}" ]]; then
        ck_locales_before_install /var/www/html/core /var/www/html/private/l10n
        opts+=(--lang="${CIVIKITCHEN_DEFAULT_LOCALE}")
    fi
    echo "[civikitchen] Running cv core:install (cmsBaseUrl=${CIVIKITCHEN_SITE_URL}${components:+, components=${components}}${CIVIKITCHEN_DEFAULT_LOCALE:+, lang=${CIVIKITCHEN_DEFAULT_LOCALE}})..."
    ck_as_web cv core:install -n -K --url="${CIVIKITCHEN_SITE_URL}" --db="${db_url}" "${opts[@]}"
}

# Why the baked install cannot stand in for `cv core:install` here; prints
# nothing when it can.
ck_base_install_unusable() {
    local mounted version objects
    if [[ ! -f "${CK_BASE_INSTALL}" ]]; then
        echo "this image has no baked base install"
        return
    fi
    # Mount points are field 5 of mountinfo; core, anything in it and every
    # directory above it but the root count.
    mounted="$(awk '$5 ~ "^/var(/www(/html(/core(/.*)?)?)?)?$" { print $5; exit }' /proc/self/mountinfo)"
    if [[ -n "${mounted}" ]]; then
        echo "core is not the one the image was built with (${mounted} is mounted)"
        return
    fi
    if [[ "${CIVIKITCHEN_COMPONENTS-${CK_DEFAULT_COMPONENTS}}" != "${CK_DEFAULT_COMPONENTS}" ]]; then
        echo "CIVIKITCHEN_COMPONENTS differs from the default components"
        return
    fi
    if [[ -n "${CIVIKITCHEN_DEFAULT_LOCALE:-}" ]]; then
        echo "CIVIKITCHEN_DEFAULT_LOCALE is set"
        return
    fi
    if ! version="$(ck_app_mysql -N -e 'SELECT VERSION()' 2>/dev/null)"; then
        echo "the database version could not be read"
        return
    fi
    if [[ "${version}" != *MariaDB* ]]; then
        echo "the database server is not MariaDB (${version})"
        return
    fi
    objects="$(ck_app_mysql -N -e "SELECT IF(COUNT(*) = 0, 'absent',
        (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '${CIVICRM_DB_NAME}')
        + (SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema = '${CIVICRM_DB_NAME}'))
        FROM information_schema.schemata WHERE schema_name = '${CIVICRM_DB_NAME}'" 2>/dev/null || echo unknown)"
    if [[ "${objects}" == absent ]]; then
        echo "the database ${CIVICRM_DB_NAME} does not exist yet"
        return
    fi
    if [[ "${objects}" != 0 ]]; then
        echo "the database is not empty (${objects} tables and routines)"
        return
    fi
}

# A restore that did not reach its end leaves its pending marker behind; its
# tables and routines are dropped so this start begins from an empty database.
ck_discard_unfinished_restore() {
    local pending drops
    rm -f "${CK_BASE_INSTALL_PENDING_FILE}"
    pending="$(ck_app_mysql -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '${CIVICRM_DB_NAME}' AND table_name = '${CK_BASE_INSTALL_PENDING}'" 2>/dev/null || echo 0)"
    if [[ "${pending}" != 1 ]]; then
        return 0
    fi
    echo "[civikitchen] Discarding an unfinished restore of the baked base install in ${CIVICRM_DB_NAME}..."
    drops="$(ck_app_mysql -N -e "SET SESSION group_concat_max_len = 1000000;
        SELECT CONCAT_WS(' ',
          (SELECT CONCAT('DROP TABLE ', GROUP_CONCAT(CONCAT('\`', table_name, '\`')), ';') FROM information_schema.tables WHERE table_schema = '${CIVICRM_DB_NAME}'),
          (SELECT GROUP_CONCAT(CONCAT('DROP ', routine_type, ' \`', routine_name, '\`;') SEPARATOR ' ') FROM information_schema.routines WHERE routine_schema = '${CIVICRM_DB_NAME}'))")" || return 1
    ck_app_mysql "${CIVICRM_DB_NAME}" -e "SET FOREIGN_KEY_CHECKS = 0; ${drops}"
}

# Load the baked tables and data into CIVICRM_DB_NAME. The dump holds no
# triggers or routines: they carry their creator, so the site rebuilds them.
ck_restore_base_install() {
    echo "[civikitchen] Restoring the baked base install into ${CIVICRM_DB_NAME}..."
    ck_as_web touch "${CK_BASE_INSTALL_PENDING_FILE}" || return 1
    ck_app_mysql "${CIVICRM_DB_NAME}" -e "CREATE TABLE \`${CK_BASE_INSTALL_PENDING}\` (id INT)" || return 1
    if ! (set -o pipefail; zstd -dcq "${CK_BASE_INSTALL}" | ck_app_mysql "${CIVICRM_DB_NAME}"); then
        echo "[civikitchen] ERROR: could not load ${CK_BASE_INSTALL} into ${CIVICRM_DB_NAME}; the next start discards it and tries again, CIVIKITCHEN_BASE_DUMP=0 installs instead" >&2
        return 1
    fi
}

# What the dump leaves to the target server, created as the app user: triggers,
# the SQL functions they call, and core's install canary. Then the restore is done.
ck_finish_base_install() {
    ck_as_web cv ev 'Civi::service("sql_triggers")->rebuild(NULL, TRUE);
        if (class_exists("Civi\\Core\\InstallationCanary")) { Civi\Core\InstallationCanary::check(new Civi\Core\Event\SystemInstallEvent()); }' \
        && ck_app_mysql "${CIVICRM_DB_NAME}" -e "DROP TABLE \`${CK_BASE_INSTALL_PENDING}\`" \
        && rm -f "${CK_BASE_INSTALL_PENDING_FILE}"
}
