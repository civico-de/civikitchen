#!/usr/bin/env bash
# Private-deps release staging: the extension's and siblings' `release:` pins are
# downloaded and verified, a key mounted as a sibling is not, a wrong digest fails.
# `gh` and `composer` are stubbed; civikitchen.yaml is read by the real ckconform.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
script="$root/.github/actions/private-deps/stage-releases.sh"
work="$(mktemp -d)"
trap '/bin/rm -rf "$work"' EXIT
fail() { echo "FAIL: $*" >&2; exit 1; }

# The "published" assets `gh release download` copies from.
mkdir -p "$work/bin" "$work/assets" "$work/ws/.civikitchen-siblings/widget"
echo greeter > "$work/assets/greeter-1.0.0.zip"
echo ledger > "$work/assets/ledger-2.0.0.zip"
echo widget > "$work/assets/widget-0.3.0.zip"
digest() { sha256sum "$work/assets/$1" | cut -d' ' -f1; }
cat > "$work/bin/gh" <<'STUB'
#!/usr/bin/env bash
# gh release download <tag> --repo <repo> --pattern <asset> --dir <dir>
echo "$*" >> "$CK_CALLS"
cp "$CK_ASSETS/$7" "$9/"
STUB
printf '#!/usr/bin/env bash\nexit 0\n' > "$work/bin/composer"
chmod +x "$work/bin/gh" "$work/bin/composer"

pin() { # key asset sha256
  printf '    - key: %s\n      version: "*"\n      release:\n        repository: example-org/%s\n        tag: v1\n        asset: %s\n      sha256: %s\n      reason: private repository\n' \
    "$1" "$1" "$2" "$3"
}
policy() { # dir, then pin lines
  local dir="$1"; shift
  { printf 'version: 1\npolicy:\n  extension_sources:\n'; printf '%s\n' "$@"; } > "$dir/civikitchen.yaml"
}

run() {
  : > "$work/calls"
  : > "$work/output"
  /bin/rm -rf "$work/deps"
  PATH="$work/bin:$PATH" CK_CALLS="$work/calls" CK_ASSETS="$work/assets" GITHUB_WORKSPACE="$work/ws" \
    GITHUB_OUTPUT="$work/output" CK_DEPS="$work/deps" CK_WORKING_DIRECTORY=. \
    bash "$script" "$@" > "$work/out" 2>&1
}

# The extension pins greeter and widget; widget is mounted as a sibling, which pins ledger.
policy "$work/ws" "$(pin greeter greeter-1.0.0.zip "$(digest greeter-1.0.0.zip)")" \
  "$(pin widget widget-0.3.0.zip "$(digest widget-0.3.0.zip)")"
policy "$work/ws/.civikitchen-siblings/widget" "$(pin ledger ledger-2.0.0.zip "$(digest ledger-2.0.0.zip)")"
CK_SIBLING_DIRS=.civikitchen-siblings/widget run || { cat "$work/out" >&2; fail "staging failed"; }
[ -f "$work/deps/greeter-1.0.0.zip" ] || fail "the extension's own pin was not staged"
[ -f "$work/deps/ledger-2.0.0.zip" ] || fail "a sibling's pin was not staged"
[ ! -e "$work/deps/widget-0.3.0.zip" ] || fail "a key mounted as a sibling was staged"
grep -q 'widget is mounted; its release pin is not staged' "$work/out" || fail "the skipped pin is not named; got: $(cat "$work/out")"
grep -qx "dir=$work/deps" "$work/output" || fail "no dir= output after staging; got: $(cat "$work/output")"

# Without a sibling, its key is staged like any other pin.
CK_SIBLING_DIRS='' run || { cat "$work/out" >&2; fail "staging without siblings failed"; }
[ -f "$work/deps/widget-0.3.0.zip" ] || fail "an unmounted pinned key was not staged"

# A sibling pinning the extension under test gets the mount, not a download.
CK_EXT_KEY=greeter CK_SIBLING_DIRS='' run || { cat "$work/out" >&2; fail "staging with an ext key failed"; }
[ ! -e "$work/deps/greeter-1.0.0.zip" ] || fail "the extension under test was staged"

# A digest that does not match the release fails the step and names the key.
policy "$work/ws" "$(pin greeter greeter-1.0.0.zip "$(printf '0%.0s' {1..64})")"
if CK_SIBLING_DIRS='' run; then fail "a checksum mismatch must fail the step"; fi
grep -q 'checksum mismatch for the pinned greeter release' "$work/out" \
  || fail "the mismatch must name the key; got: $(cat "$work/out")"

# One asset pinned with two digests cannot both install.
policy "$work/ws" "$(pin greeter greeter-1.0.0.zip "$(digest greeter-1.0.0.zip)")"
policy "$work/ws/.civikitchen-siblings/widget" "$(pin greeter greeter-1.0.0.zip "$(digest ledger-2.0.0.zip)")"
if CK_SIBLING_DIRS=.civikitchen-siblings/widget run; then fail "two digests for one asset must fail the step"; fi
grep -q 'greeter-1.0.0.zip is pinned with two different digests' "$work/out" \
  || fail "the conflict must name the asset; got: $(cat "$work/out")"

# The same pin in two extensions is downloaded once.
policy "$work/ws/.civikitchen-siblings/widget" "$(pin greeter greeter-1.0.0.zip "$(digest greeter-1.0.0.zip)")"
CK_SIBLING_DIRS=.civikitchen-siblings/widget run || { cat "$work/out" >&2; fail "a shared pin failed"; }
[ "$(wc -l < "$work/calls")" -eq 1 ] || fail "a shared pin was downloaded more than once: $(cat "$work/calls")"

# No pin: nothing downloaded, no dir= for the override.
printf 'version: 1\npolicy:\n  license: MIT\n' > "$work/ws/civikitchen.yaml"
/bin/rm "$work/ws/.civikitchen-siblings/widget/civikitchen.yaml"
CK_SIBLING_DIRS=.civikitchen-siblings/widget run || { cat "$work/out" >&2; fail "staging without pins failed"; }
[ ! -s "$work/calls" ] || fail "something was downloaded without a pin: $(cat "$work/calls")"
[ ! -s "$work/output" ] || fail "dir= written without a staged archive: $(cat "$work/output")"

# A job booting the previous release stages that release's pins too.
git -C "$work/ws" init -q
policy "$work/ws" "$(pin ledger ledger-2.0.0.zip "$(digest ledger-2.0.0.zip)")"
git -C "$work/ws" add civikitchen.yaml
git -C "$work/ws" -c user.name=ck -c user.email=ck@example.org commit -qm prev
git -C "$work/ws" tag v0.1.0
policy "$work/ws" "$(pin greeter greeter-1.0.0.zip "$(digest greeter-1.0.0.zip)")"
CK_PIN_REFS=v0.1.0 CK_SIBLING_DIRS='' run || { cat "$work/out" >&2; fail "staging with a pin ref failed"; }
[ -f "$work/deps/greeter-1.0.0.zip" ] || fail "the checked-out pin was not staged beside the ref's"
[ -f "$work/deps/ledger-2.0.0.zip" ] || fail "the pin of the previous release was not staged"

# The release workflow hands over its conflict-checked pins file.
printf 'ledger example-org/ledger v1 ledger-2.0.0.zip %s\n' "$(digest ledger-2.0.0.zip)" > "$work/pins.txt"
run "$work/pins.txt" || { cat "$work/out" >&2; fail "staging from a pins file failed"; }
[ -f "$work/deps/ledger-2.0.0.zip" ] || fail "the pins file's release was not staged"

echo "stage releases suite OK"
