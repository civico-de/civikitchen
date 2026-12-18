#!/usr/bin/env bash
# The browser job's override step publishes no port and points the site URLs at
# http://localhost, over the template CI compose or the CMS example. Needs Node, jq and
# the docker CLI, not a daemon.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
workflow="$root/.github/workflows/extension-ci.yml"
template="$root/scaffold/template/extension/.docker/docker-compose.ci.yml"
cms="$root/examples/ci/docker-compose.ci-cms.yml"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
fail() { echo "FAIL: $*" >&2; exit 1; }
value() { php "$root/tests/parity/workflow-value.php" "$workflow" "$@"; }
step() { php "$root/tests/parity/workflow-step.php" "$workflow" playwright "$1"; }

# An isolated workspace CLI can resolve a different core than the hoisted one.
install_cli() {
  local modules="$work/image/$1/node_modules"
  mkdir -p "$modules/.bin" "$modules/@playwright/test" "$modules/playwright/node_modules/playwright-core"
  touch "$modules/@playwright/test/cli.js"
  ln -s ../@playwright/test/cli.js "$modules/.bin/playwright"
  echo '{"name":"playwright"}' > "$modules/playwright/package.json"
  printf '{"version":"%s"}\n' "$2" > "$modules/playwright/node_modules/playwright-core/package.json"
}
resolve_core() { (cd "$work/image" && node "$root/toolbelt/playwright/resolve-core.cjs"); }
mkdir -p "$work/image/node_modules/playwright-core"
echo '{"version":"1.58.0"}' > "$work/image/node_modules/playwright-core/package.json"
[ "$(resolve_core | jq -r .version)" = 1.58.0 ] || fail "core-only install"
install_cli packages/ui 1.59.1
[ "$(resolve_core | jq -r .version)" = 1.59.1 ] || fail "workspace CLI uses the wrong browser"
install_cli . 1.59.1
[ "$(resolve_core | jq -r .version)" = 1.59.1 ] || fail "matching CLIs refused"
install_cli packages/other 1.60.0
if resolve_core > /dev/null 2> "$work/error"; then
  fail "multiple CLI versions accepted"
fi
grep -q 'multiple Playwright versions' "$work/error" || fail "unexpected version error"

# --- the override step as written, with the runner's temp dir and GITHUB_ENV ---
step 'Compose override — no published port, create the demo user' > "$work/override.sh"
: > "$work/github_env"
RUNNER_TEMP="$work" GITHUB_ENV="$work/github_env" \
  bash --noprofile --norc -eo pipefail "$work/override.sh" || fail "the override step failed"
exported() { sed -n "s/^$1=//p" "$work/github_env"; }
[ "$(exported CIVICRM_BASE_URL)" = http://localhost ] || fail "CIVICRM_BASE_URL: '$(exported CIVICRM_BASE_URL)'"
# tests/e2e/lib.sh falls back to the published port, and there is none.
[ "$(exported BASE_URL)" = http://localhost ] || fail "BASE_URL: '$(exported BASE_URL)'"
override=$(exported CK_PW_OVERRIDE)
[ "$override" = "$work/civikitchen-playwright-override.yml" ] || fail "CK_PW_OVERRIDE: '$override'"

# --- merged over a CI compose, as `up` sees it --------------------------------
for base in "$template" "$cms"; do
  json=$(DOCKER_HOST=unix:///nonexistent docker compose -f "$base" -f "$override" config --format json) \
    || fail "compose rejects $base plus the override"
  [ "$(jq -c '.services.app.ports // []' <<<"$json")" = "[]" ] || fail "over $base, app publishes $(jq -c '.services.app.ports' <<<"$json")"
  site_url=$(jq -r '.services.app.environment.CIVIKITCHEN_SITE_URL' <<<"$json")
  [ "$site_url" = http://localhost ] || fail "over $base, CIVIKITCHEN_SITE_URL is '$site_url', the suite opens http://localhost"
  [ "$(jq -r '.services.app.environment.CIVIKITCHEN_DEMO_USER' <<<"$json")" = admin ] || fail "over $base, no demo user"
done

# --- the wiring around the step ------------------------------------------------
steps=$(value jobs playwright steps)
# A step's own env outranks GITHUB_ENV and would send the suite elsewhere.
own_url=$(jq -c '[.[] | select((.env // {}) | has("CIVICRM_BASE_URL") or has("BASE_URL")) | .name]' <<<"$steps")
[ "$own_url" = "[]" ] || fail "steps that set their own CIVICRM_BASE_URL: $own_url"
# ck playwright is checked out on every run, with the Dockerfile it builds from.
ck=$(value jobs playwright env CK)
[ "$ck" = '${{ github.workspace }}/.civikitchen-siblings/ci/toolbelt/bin/ck' ] || fail "CK: '$ck'"
checkout=$(jq -c '[.[] | select(.with.path? == ".civikitchen-siblings/ci")]' <<<"$steps")
[ "$(jq 'length' <<<"$checkout")" = 1 ] || fail "no single civikitchen checkout at .civikitchen-siblings/ci"
[ "$(jq -r '.[0].if // ""' <<<"$checkout")" = "" ] || fail "the civikitchen checkout is conditional: $(jq -r '.[0].if' <<<"$checkout")"
for path in toolbelt/bin toolbelt/lib toolbelt/playwright; do
  jq -e --arg path "$path" '.[0].with["sparse-checkout"] | split("\n") | index($path)' <<<"$checkout" > /dev/null \
    || fail "the civikitchen checkout lacks $path"
done

# Fakes that log their arguments: docker answers `compose ps -q app`, php stands in for ck.
mkdir "$work/bin"
cat > "$work/bin/docker" <<'SH'
#!/bin/sh
printf 'docker %s\n' "$*" >> "$CALL_LOG"
case "$*" in *' ps -q app') echo f00dcafe ;; esac
SH
cat > "$work/bin/php" <<'SH'
#!/bin/sh
printf 'php %s\n' "$*" >> "$CALL_LOG"
SH
chmod +x "$work/bin/docker" "$work/bin/php"
run_step() {
  : > "$work/calls.log"
  (cd "$work/project" && PATH="$work/bin:$PATH" CALL_LOG="$work/calls.log" CK=/ck CK_COMPOSE_FILE=compose.ci.yml \
    CK_USE_BUN="$2" bash --noprofile --norc -eo pipefail "$work/$1") || fail "$1 failed (bun: $2)"
  cat "$work/calls.log"
}

# The suite runs in the app container's netns, with the repo's package manager.
mkdir "$work/project"
echo '{"scripts": {"test:e2e": "playwright test"}}' > "$work/project/package.json"
step 'Playwright (npm run test:e2e / bun run test:e2e)' > "$work/suite.sh"
for bun in false true; do
  manager=npm
  if [ "$bun" = true ]; then manager=bun; fi
  calls=$(run_step suite.sh "$bun")
  expected="docker compose -f compose.ci.yml ps -q app"$'\n'"php /ck playwright --network container:f00dcafe $manager run test:e2e"
  [ "$calls" = "$expected" ] || fail "with bun $bun, the suite step runs:"$'\n'"$calls"
done
step 'Build the declared release output (bun run build)' > "$work/build.sh"
[ "$(run_step build.sh true)" = "php /ck playwright bun run build" ] || fail "the build step runs: $(cat "$work/calls.log")"

# The app container serves the checkout: the image's tree lands there on every run, before the build.
copy='Copy the JS dependencies into the checkout'
step "$copy" > "$work/copy.sh"
[ "$(run_step copy.sh false)" = "php /ck playwright --copy-dependencies" ] || fail "the copy step runs: $(cat "$work/calls.log")"
[ "$(jq -r --arg name "$copy" '.[] | select(.name == $name) | .if // ""' <<<"$steps")" = "" ] || fail "the copy step is conditional"
order=$(jq -c --arg name "$copy" '[.[].name] | [index($name), index("Build the declared release output (bun run build)")]' <<<"$steps")
jq -e '.[0] < .[1]' <<<"$order" > /dev/null || fail "the copy step does not run before the build: $order"
# ck playwright masks an existing node_modules with a tmpfs: the step refuses instead of copying into it.
mkdir "$work/project/node_modules"
if (cd "$work/project" && PATH="$work/bin:$PATH" CALL_LOG="$work/calls.log" CK=/ck bash --noprofile --norc -eo pipefail "$work/copy.sh" 2> /dev/null); then
  fail "the copy step ran over an existing node_modules"
fi
rmdir "$work/project/node_modules"

# A package.json without test:e2e fails the step before anything starts.
echo '{"scripts": {}}' > "$work/project/package.json"
if (cd "$work/project" && PATH="$work/bin:$PATH" CALL_LOG="$work/calls.log" CK=/ck CK_COMPOSE_FILE=compose.ci.yml CK_USE_BUN=false \
  bash --noprofile --norc -eo pipefail "$work/suite.sh" 2> /dev/null); then
  fail "the suite step passed without a test:e2e script"
fi

# The boot layers the override, a sibling one after it, and the seed store;
# stack-up itself is covered by test-stack-actions.sh.
start=$(value jobs playwright steps 'Start CiviCRM stack')
[ "$(jq -r '.uses' <<<"$start")" = ./.civikitchen-siblings/ci/.github/actions/stack-up ] || fail "the start step is not stack-up"
[ "$(jq -r '.with.overrides' <<<"$start")" = $'${{ env.CK_PW_OVERRIDE }}\n${{ steps.deps.outputs.sibling_override }}' ] \
  || fail "the start step layers: $(jq -r '.with.overrides' <<<"$start")"
[ "$(jq -r '.with.seed_store' <<<"$start")" = true ] || fail "the start step mounts no seed store"

echo "playwright network suite OK"
