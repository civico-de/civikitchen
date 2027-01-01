#!/bin/bash
# Applies the core patches in <patch-dir> to a CiviCRM core tree, in name order.
# A patch the release already contains is skipped; a mismatch warns and leaves core untouched.
# A `Since: X.Y.Z` header skips a patch on a core older than that version,
# a `Fixed-In: X.Y.Z` header on that version and later ones.
#
# Usage: apply-core-patches.sh <core-dir> <patch-dir>
set -euo pipefail

core="${1:?usage: apply-core-patches.sh <core-dir> <patch-dir>}"
patches="${2:?usage: apply-core-patches.sh <core-dir> <patch-dir>}"
[ -d "${core}" ] || { echo "apply-core-patches: no core directory ${core}" >&2; exit 1; }

# The image copies this script and the toolbelt it needs in their checkout layout.
# shellcheck source=../../toolbelt/lib/ckcommon.sh
. "$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)/toolbelt/lib/ckcommon.sh"

# Prints a CiviCRM version (6.19.1, 6.20.beta1, 6.21.alpha1) as five sortable
# numbers; a pre-release sorts before the X.Y.0 it leads to.
version_key() {
    local stage
    if [[ "$1" =~ ^([0-9]+)\.([0-9]+)\.([0-9]+)$ ]]; then
        echo "${BASH_REMATCH[1]} ${BASH_REMATCH[2]} ${BASH_REMATCH[3]} 3 0"
    elif [[ "$1" =~ ^([0-9]+)\.([0-9]+)\.(alpha|beta|rc)([0-9]+)$ ]]; then
        case "${BASH_REMATCH[3]}" in alpha) stage=0 ;; beta) stage=1 ;; rc) stage=2 ;; esac
        echo "${BASH_REMATCH[1]} ${BASH_REMATCH[2]} 0 ${stage} ${BASH_REMATCH[4]}"
    else
        return 1
    fi
}

# True when version $1 is older than version $2.
version_lt() {
    local -a a b
    local i
    read -ra a <<<"$(version_key "$1")"
    read -ra b <<<"$(version_key "$2")"
    for i in 0 1 2 3 4; do
        [ "${a[i]}" -lt "${b[i]}" ] && return 0
        [ "${a[i]}" -gt "${b[i]}" ] && return 1
    done
    return 1
}

# Only exit 1 means a hunk did not match. Other errors invalidate the check.
dry_run() {
    local status
    patch -d "${core}" -p1 "$1" --dry-run -s < "${file}" >/dev/null 2>&1 && return 0
    status=$?
    [ "$status" -eq 1 ] && return 1
    echo "apply-core-patches: cannot check ${name} (patch exited $status)" >&2
    exit "$status"
}

core_version=""
for file in "${patches}"/*.patch; do
    [ -e "${file}" ] || continue
    name="$(basename "${file}")"
    grep -q '^Upstream: https://' "${file}" \
        || { echo "apply-core-patches: ${name} names no Upstream: link" >&2; exit 1; }
    since="$(sed -n 's/^Since: *//p' "${file}" | head -n 1)"
    fixed_in="$(sed -n 's/^Fixed-In: *//p' "${file}" | head -n 1)"
    for header in "Since: ${since}" "Fixed-In: ${fixed_in}"; do
        [ -n "${header#*: }" ] || continue
        version_key "${header#*: }" >/dev/null \
            || { echo "apply-core-patches: ${name} has an invalid ${header}" >&2; exit 1; }
    done
    if [ -n "${since}${fixed_in}" ] && [ -z "${core_version}" ]; then
        core_version="$(ck_xml_field "${core}/xml/version.xml" version_no)" \
            || { echo "apply-core-patches: cannot read ${core}/xml/version.xml" >&2; exit 1; }
        version_key "${core_version}" >/dev/null \
            || { echo "apply-core-patches: no valid <version_no> in ${core}/xml/version.xml" >&2; exit 1; }
    fi
    if [ -n "${since}" ] && version_lt "${core_version}" "${since}"; then
        echo "not-applicable ${name} (core ${core_version} < ${since})"
        continue
    fi
    if [ -n "${fixed_in}" ] && ! version_lt "${core_version}" "${fixed_in}"; then
        echo "fixed-upstream ${name} (core ${core_version} >= ${fixed_in})"
        continue
    fi
    if dry_run --forward; then
        patch -d "${core}" -p1 --forward -s < "${file}"
        echo "applied ${name}"
    elif dry_run --reverse; then
        echo "contained ${name}"
    else
        echo "apply-core-patches: warning: skipping ${name} (core mismatch)" >&2
        echo "skipped-mismatch ${name}"
    fi
done
