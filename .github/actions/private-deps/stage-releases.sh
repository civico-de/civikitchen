#!/usr/bin/env bash
# Stage the archives that policy.extension_sources pins by `release:` into CK_DEPS,
# each verified against its SHA-256, for the stack's CK_DEP_ARCHIVE_DIR.
#
#   stage-releases.sh               read the pins of CK_WORKING_DIRECTORY, of that
#                                   directory at each ref in CK_PIN_REFS, and of
#                                   CK_SIBLING_DIRS; CK_EXT_KEY and the siblings'
#                                   keys are skipped, their mounts serve them
#   stage-releases.sh <pins-file>   stage the `key repo tag asset sha256` lines given
#
# Downloads with GH_TOKEN; writes `dir=` to GITHUB_OUTPUT when it staged an archive.
set -euo pipefail
set -f
cd "${GITHUB_WORKSPACE:-.}"

ci_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
ckconform="$ci_root/toolbelt/bin/ckconform"
work="$(mktemp -d)"
trap '/bin/rm -rf "$work"' EXIT
pins="$work/pins"
: > "$pins"
mounted=" "

parser_ready=""
read_pins() {
  local dir="$1"
  [ -f "$dir/civikitchen.yaml" ] || return 0
  if [ -z "$parser_ready" ]; then
    [ -f "$ckconform" ] \
      || { echo "release pins: $ckconform is missing — check civikitchen out with toolbelt/ and packages/ beside .github/actions" >&2; exit 1; }
    composer install --no-dev --no-interaction --no-progress --classmap-authoritative \
      --working-dir="$ci_root"
    parser_ready=1
  fi
  (cd "$dir" && php "$ckconform" --policy extension_release) >> "$pins" \
    || { echo "$dir: its civikitchen.yaml could not be read by this civikitchen version (the reason is above)" >&2; exit 1; }
}

if [ $# -gt 0 ]; then
  cp "$1" "$pins"
else
  wd="${CK_WORKING_DIRECTORY:-.}"
  read_pins "$wd"
  mounted="$mounted${CK_EXT_KEY:-} "
  n=0
  for ref in ${CK_PIN_REFS:-}; do
    n=$((n + 1))
    mkdir -p "$work/ref-$n"
    if (cd "$wd" && git cat-file -e "$ref:./civikitchen.yaml" 2>/dev/null); then
      (cd "$wd" && git show "$ref:./civikitchen.yaml") > "$work/ref-$n/civikitchen.yaml"
      read_pins "$work/ref-$n"
    fi
  done
  for dir in ${CK_SIBLING_DIRS:-}; do
    read_pins "$dir"
    # The checkout step names each directory after the sibling's key.
    mounted="$mounted${dir##*/} "
  done
fi

mkdir -p "$CK_DEPS"
staged=0
while read -r key repo tag asset digest _; do
  [ -n "$key" ] || continue
  case "$mounted" in
    *" $key "*)
      echo "$key is mounted; its release pin is not staged"
      continue
      ;;
  esac
  # Two extensions may pin the same release; one asset name with two digests cannot both install.
  if [ -e "$CK_DEPS/$asset" ]; then
    if printf '%s  %s\n' "$digest" "$CK_DEPS/$asset" | sha256sum --check --status; then
      continue
    fi
    echo "$asset is pinned with two different digests — pin one release in every civikitchen.yaml" >&2
    exit 1
  fi
  gh release download "$tag" --repo "$repo" --pattern "$asset" --dir "$CK_DEPS" \
    || { echo "could not download $asset from $repo $tag — for a private repository the app has to be installed on it and listed in composer_app_repositories" >&2; exit 1; }
  printf '%s  %s\n' "$digest" "$CK_DEPS/$asset" | sha256sum --check --status \
    || { echo "checksum mismatch for the pinned $key release $tag" >&2; exit 1; }
  echo "staged $key from $repo $tag"
  staged=$((staged + 1))
done < <(sed 's/ -- .*$//' "$pins" | sort -u)

if [ "$staged" -gt 0 ] && [ -n "${GITHUB_OUTPUT:-}" ]; then
  echo "dir=$CK_DEPS" >> "$GITHUB_OUTPUT"
fi
