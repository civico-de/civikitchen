#!/usr/bin/env bash
# The managed .civikitchen/vendor-assets.ts stages the files package.json
# declares under civikitchen.vendor, with their licenses, and refuses anything
# it cannot prove is the pinned package. Runs on the Node the toolchain pins;
# CK_VENDOR_ASSETS_RUNTIME=bun runs it the way extension builds do.
set -euo pipefail

root=$(cd "$(dirname "$0")/../.." && pwd)
script="$root/scaffold/template/extension/.civikitchen/vendor-assets.ts"
work=$(cd "$(mktemp -d)" && pwd -P)
trap '/bin/rm -rf "$work"' EXIT

fixture() {
  local dir="$work/$1"
  mkdir -p "$dir/.civikitchen" "$dir/node_modules/@acme/widget/dist/css" "$dir/node_modules/@acme/widget/node_modules/inner" "$dir/node_modules/helper"
  cp "$script" "$dir/.civikitchen/"
  cat > "$dir/package.json" <<'JSON'
{"dependencies": {"@acme/widget": "2.1.0"}, "civikitchen": {"vendor": {"@acme/widget": ["dist/widget.min.js", "dist/css/widget.css"]}}}
JSON
  echo '{"name": "@acme/widget", "version": "2.1.0", "license": "MIT", "dependencies": {"helper": "^1.0.0", "inner": "1.2.0"}}' > "$dir/node_modules/@acme/widget/package.json"
  echo 'widget();' > "$dir/node_modules/@acme/widget/dist/widget.min.js"
  echo '.widget {}' > "$dir/node_modules/@acme/widget/dist/css/widget.css"
  echo 'MIT License, Acme' > "$dir/node_modules/@acme/widget/LICENSE"
  echo '{"name": "helper", "version": "1.0.0", "license": "ISC"}' > "$dir/node_modules/helper/package.json"
  echo 'ISC License, helper' > "$dir/node_modules/helper/license.md"
  echo '{"name": "inner", "version": "1.2.0", "license": "MIT", "dependencies": {"shared": "1.0.0"}}' > "$dir/node_modules/@acme/widget/node_modules/inner/package.json"
  # Node resolves inner's dependency in widget's node_modules, an ancestor, before the root's other version.
  mkdir -p "$dir/node_modules/@acme/widget/node_modules/shared" "$dir/node_modules/shared"
  echo '{"name": "shared", "version": "1.0.0", "license": "MIT"}' > "$dir/node_modules/@acme/widget/node_modules/shared/package.json"
  echo 'shared one' > "$dir/node_modules/@acme/widget/node_modules/shared/LICENSE"
  echo '{"name": "shared", "version": "2.0.0", "license": "MIT"}' > "$dir/node_modules/shared/package.json"
  echo 'shared two' > "$dir/node_modules/shared/LICENSE"
  printf '%s\n' "$dir"
}

stage() {
  (cd "$1" && "${CK_VENDOR_ASSETS_RUNTIME:-node}" .civikitchen/vendor-assets.ts)
}

refused() {
  local dir=$1 expected=$2 out
  if out=$(stage "$dir" 2>&1); then
    echo "vendor-assets accepted a fixture that must fail with: $expected" >&2
    exit 1
  fi
  grep -qF -- "$expected" <<<"$out" || { echo "expected '$expected', got: $out" >&2; exit 1; }
  test ! -e "$dir/dist/vendor/@acme/widget/dist/widget.min.js" || { echo "a refused run left a staged copy: $expected" >&2; exit 1; }
}

# The declared files keep their path below dist/vendor/<package>/; the package's
# license and the licenses of its runtime dependency tree, nested ones included, sit beside them.
ok=$(fixture ok)
mkdir -p "$ok/dist/vendor/@acme/widget"
echo stale > "$ok/dist/vendor/@acme/widget/stale.js"
stage "$ok" > "$work/ok.log" 2>&1
staged="$ok/dist/vendor/@acme/widget"
cmp "$staged/dist/widget.min.js" "$ok/node_modules/@acme/widget/dist/widget.min.js"
cmp "$staged/dist/css/widget.css" "$ok/node_modules/@acme/widget/dist/css/widget.css"
cmp "$staged/LICENSE" "$ok/node_modules/@acme/widget/LICENSE"
test ! -e "$staged/stale.js" || { echo "a file from an earlier run survived the restage" >&2; exit 1; }
grep -q '^helper 1.0.0 (ISC)$' "$staged/THIRD-PARTY-LICENSES"
grep -q '^ISC License, helper$' "$staged/THIRD-PARTY-LICENSES"
grep -q '^inner 1.2.0 (MIT)$' "$staged/THIRD-PARTY-LICENSES"
grep -q 'ships no license text; its package.json declares: MIT' "$staged/THIRD-PARTY-LICENSES"
grep -q '^shared 1.0.0 (MIT)$' "$staged/THIRD-PARTY-LICENSES"
grep -q '^shared one$' "$staged/THIRD-PARTY-LICENSES"
! grep -q 'shared 2.0.0\|shared two' "$staged/THIRD-PARTY-LICENSES" || { echo "the root's shared was recorded instead of the resolved one" >&2; exit 1; }
grep -q 'note: inner 1.2.0 ships no license file' "$work/ok.log"
grep -q 'staged @acme/widget 2.1.0 in dist/vendor/@acme/widget' "$work/ok.log"
test "$(find "$staged" -type f | wc -l)" -eq 4

# A tree in a parent directory resolves as Node finds it; ck playwright hides the
# project's own node_modules and serves its image's tree from /node_modules.
parent=$(fixture parent)
mkdir "$parent/ext" && mv "$parent/.civikitchen" "$parent/package.json" "$parent/ext/" && mkdir "$parent/ext/node_modules"
stage "$parent/ext" > "$work/parent.log" 2>&1 || { cat "$work/parent.log" >&2; exit 1; }
cmp "$parent/ext/dist/vendor/@acme/widget/dist/widget.min.js" "$parent/node_modules/@acme/widget/dist/widget.min.js"
grep -q '^shared 1.0.0 (MIT)$' "$parent/ext/dist/vendor/@acme/widget/THIRD-PARTY-LICENSES"

# A range pin, an install that is not the pinned version, a file the package
# lacks, a path leaving the package and a package without a license all stop the build.
dir=$(fixture range)
sed -i.bak 's/"@acme\/widget": "2.1.0"}, "civikitchen"/"@acme\/widget": "^2.1.0"}, "civikitchen"/' "$dir/package.json"
refused "$dir" '@acme/widget needs an exact version in package.json dependencies'

dir=$(fixture drift)
sed -i.bak 's/"version": "2.1.0"/"version": "2.0.9"/' "$dir/node_modules/@acme/widget/package.json"
refused "$dir" 'node_modules holds @acme/widget 2.0.9, package.json pins 2.1.0'

dir=$(fixture missing)
/bin/rm "$dir/node_modules/@acme/widget/dist/css/widget.css"
refused "$dir" '@acme/widget 2.1.0 has no file dist/css/widget.css'

for path in '../../../etc/passwd' '/etc/passwd' 'dist/./widget.min.js'; do
  dir=$(fixture "unsafe-${#path}")
  WIDGET_PATH=$path node -e '
    const fs = require("node:fs");
    const file = process.argv[1];
    const manifest = JSON.parse(fs.readFileSync(file, "utf8"));
    manifest.civikitchen.vendor["@acme/widget"] = [process.env.WIDGET_PATH];
    fs.writeFileSync(file, JSON.stringify(manifest));' "$dir/package.json"
  refused "$dir" 'civikitchen.vendor.@acme/widget must list files relative to the package'
done

dir=$(fixture directory)
sed -i.bak 's#"dist/css/widget.css"#"dist/css"#' "$dir/package.json"
refused "$dir" '@acme/widget 2.1.0 has no file dist/css'

dir=$(fixture unlicensed)
/bin/rm "$dir/node_modules/@acme/widget/LICENSE"
refused "$dir" '@acme/widget 2.1.0 ships no license file to stage'

dir=$(fixture uninstalled)
/bin/rm -r "$dir/node_modules/@acme"
refused "$dir" "@acme/widget, a dependency of $dir, is not installed; run bun install --frozen-lockfile"

dir=$(fixture unresolved)
/bin/rm -r "$dir/node_modules/@acme/widget/node_modules/shared" "$dir/node_modules/shared"
refused "$dir" 'shared, a dependency of'

# A package that fails leaves every package as it was, including one declared before it.
dir=$(fixture second)
mkdir -p "$dir/node_modules/first"
echo '{"name": "first", "version": "1.0.0", "license": "MIT"}' > "$dir/node_modules/first/package.json"
echo 'first();' > "$dir/node_modules/first/first.js"
echo 'MIT first' > "$dir/node_modules/first/LICENSE"
cat > "$dir/package.json" <<'JSON'
{"dependencies": {"first": "1.0.0", "@acme/widget": "2.1.0"}, "civikitchen": {"vendor": {"first": ["first.js"], "@acme/widget": ["dist/absent.js"]}}}
JSON
refused "$dir" '@acme/widget 2.1.0 has no file dist/absent.js'
test ! -e "$dir/dist/vendor/first" || { echo "a failed run staged the package before the failing one" >&2; exit 1; }

echo "vendor-assets: ok"
