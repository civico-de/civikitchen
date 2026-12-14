#!/usr/bin/env bash
# ckup installs vendor/ as the calling user, starts the proxy (CK_PROXY=0 leaves
# it out), runs docker compose up -d and prints the addresses the services ask
# the proxy for. Fake docker records the calls.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
work="$(mktemp -d)"
trap '/bin/rm -rf "$work"' EXIT
mkdir -p "$work/bin" "$work/repo/.docker/sub"
fail() { echo "FAIL: $*" >&2; exit 1; }

: > "$work/repo/.docker/docker-compose.yml"
cat > "$work/bin/docker" <<'FAKE'
#!/usr/bin/env bash
printf '%s|%s\n' "$PWD" "$*" >> "$DOCKER_LOG"
if [[ "$*" == *"-f - "* ]]; then cat >> "$DOCKER_LOG"; fi
printf '%s|%s\n' "${CIVIKITCHEN_IMAGE:-}" "$*" >> "$IMAGE_LOG"
if [[ "$*" == "compose ps --format"* ]]; then printf '%s\n' ${FAKE_URLS:-}; fi
if [[ "${DOCKER_FAIL_RUN:-}" == 1 && "$2" == run ]]; then exit 1; fi
[[ "${DOCKER_FAIL_PROXY:-}" != 1 || "$*" != *"scaffold/proxy/docker-compose.yml up -d --wait" ]]
FAKE
chmod +x "$work/bin/docker"
export PATH="$work/bin:$PATH" DOCKER_LOG="$work/docker.log" IMAGE_LOG="$work/image.log"
unset CIVIKITCHEN_IMAGE
# The real ckconform of this checkout reads civikitchen.yaml, on the host.
cat > "$work/bin/policy" <<FAKE
#!/usr/bin/env bash
exec php "$root/toolbelt/bin/ckconform" --policy civicrm
FAKE
chmod +x "$work/bin/policy"
export CK_POLICY_READ="$work/bin/policy"
# From a subdirectory: the repo is found upwards, the proxy starts before the
# stack under its own project name whatever COMPOSE_PROJECT_NAME says, compose
# runs in .docker with the arguments passed through, and no .env is written.
ps='compose ps --format {{.Label "civikitchen.url"}}'
out="$(cd "$work/repo/.docker/sub" && COMPOSE_PROJECT_NAME=other FAKE_URLS="http://repo.localhost http://mail.repo.localhost" "$root/scaffold/ckup" --build)"
[[ ! -e "$work/repo/.docker/.env" ]] || fail "ckup wrote .docker/.env: $(cat "$work/repo/.docker/.env")"
expected="$work/repo/.docker|compose run --rm --no-deps -T -u $(id -u):$(id -g) -e HOME=/tmp --entrypoint sh app -c exec ck internal composer-install /var/www/html/ext/*/
$work/repo/.docker|compose -p civikitchen-proxy -f $root/scaffold/proxy/docker-compose.yml up -d --wait
$work/repo/.docker|compose up -d --build
$work/repo/.docker|$ps"
[[ "$(cat "$DOCKER_LOG")" == "$expected" ]] || fail "unexpected docker calls: $(cat "$DOCKER_LOG")"
grep -qx 'ckup: http://mail.repo.localhost http://repo.localhost ' <<<"$out" || fail "no address line: $out"

# A stack without routed services says so instead of naming an address.
out="$(cd "$work/repo" && "$root/scaffold/ckup")"
grep -q 'no service carries a civikitchen.url label' <<<"$out" || fail "an address for a stack that asks for none: $out"

# CK_PROXY=0 starts the stack without the proxy.
: > "$DOCKER_LOG"
(cd "$work/repo" && CK_PROXY=0 "$root/scaffold/ckup" >/dev/null)
! grep -q 'scaffold/proxy' "$DOCKER_LOG" || fail "CK_PROXY=0 started the proxy: $(cat "$DOCKER_LOG")"
grep -q '|compose up -d$' "$DOCKER_LOG" || fail "CK_PROXY=0 did not start the stack"

# A proxy that does not come up stops ckup before the stack starts.
: > "$DOCKER_LOG"
if out="$(cd "$work/repo" && DOCKER_FAIL_PROXY=1 "$root/scaffold/ckup" 2>&1)"; then fail "a failed proxy must fail ckup"; fi
grep -q 'host networking and port 80' <<<"$out" || fail "no reason for the failed proxy: $out"
! grep -q '|compose up -d$' "$DOCKER_LOG" || fail "the stack must not start without the proxy"

# A failing composer install stops before the stack starts.
: > "$DOCKER_LOG"
if (cd "$work/repo" && DOCKER_FAIL_RUN=1 "$root/scaffold/ckup" >/dev/null 2>&1); then fail "a failed composer install must fail ckup"; fi
! grep -q 'compose up' "$DOCKER_LOG" || fail "the stack must not start after a failed composer install"

# Without policy.civicrm the compose file's default image stays: nothing exported.
grep -q '^|compose up' "$IMAGE_LOG" || fail "an image was exported without policy.civicrm: $(cat "$IMAGE_LOG")"

# policy.civicrm picks the image CI runs, for the composer install and the stack.
: > "$IMAGE_LOG"
printf 'version: 1\npolicy:\n  civicrm: "6.17"\n' > "$work/repo/civikitchen.yaml"
out="$(cd "$work/repo" && "$root/scaffold/ckup")"
[[ "$(cut -d'|' -f1 "$IMAGE_LOG" | sort -u)" == ghcr.io/civico-de/civikitchen:standalone-6.17 ]] \
  || fail "policy.civicrm must set the image of every compose call: $(cat "$IMAGE_LOG")"
grep -q 'image ghcr.io/civico-de/civikitchen:standalone-6.17 (policy.civicrm 6.17)' <<<"$out" || fail "no image line: $out"

# An image set in the environment or in .docker/.env wins over the policy.
: > "$IMAGE_LOG"
(cd "$work/repo" && CIVIKITCHEN_IMAGE=ghcr.io/acme/img:1 "$root/scaffold/ckup" >/dev/null)
[[ "$(cut -d'|' -f1 "$IMAGE_LOG" | sort -u)" == ghcr.io/acme/img:1 ]] || fail "environment image overridden: $(cat "$IMAGE_LOG")"
: > "$IMAGE_LOG"
printf 'CIVIKITCHEN_IMAGE=ghcr.io/acme/img:2\n' >> "$work/repo/.docker/.env"
(cd "$work/repo" && "$root/scaffold/ckup" >/dev/null)
grep -q '^|compose up' "$IMAGE_LOG" || fail ".env image overridden by the policy: $(cat "$IMAGE_LOG")"
sed -i.bak '/^CIVIKITCHEN_IMAGE=/d' "$work/repo/.docker/.env"

# A policy.civicrm that is no minor stops before compose runs.
: > "$DOCKER_LOG"
printf 'version: 1\npolicy:\n  civicrm: latest\n' > "$work/repo/civikitchen.yaml"
if (cd "$work/repo" && "$root/scaffold/ckup" >/dev/null 2>&1); then fail "an invalid policy.civicrm must fail ckup"; fi
[[ ! -s "$DOCKER_LOG" ]] || fail "compose must not run with an invalid policy.civicrm"
/bin/rm "$work/repo/civikitchen.yaml"

# In a linked worktree the main repository's git directory is mounted at its own
# path, so git in the container sees the checkout; a plain checkout gets nothing extra.
git -C "$work" init -q main
git -C "$work/main" -c user.name=t -c user.email=t@example.org -c commit.gpgsign=false commit -q --allow-empty -m init
git -C "$work/main" worktree add -q "$work/wt" 2>/dev/null
mkdir -p "$work/wt/.docker" "$work/main/.docker"
: > "$work/wt/.docker/docker-compose.yml"
: > "$work/main/.docker/docker-compose.yml"
common="$(cd "$work/main/.git" && pwd -P)"
: > "$DOCKER_LOG"
(cd "$work/wt" && CK_PROXY=0 "$root/scaffold/ckup" >/dev/null)
grep -q '|compose -f docker-compose.yml -f - up -d$' "$DOCKER_LOG" || fail "a worktree's stack got no git mount: $(cat "$DOCKER_LOG")"
grep -qF "      - \"$common:$common\"" "$DOCKER_LOG" || fail "the worktree's git directory is not mounted at its path: $(cat "$DOCKER_LOG")"
: > "$DOCKER_LOG"
(cd "$work/main" && CK_PROXY=0 "$root/scaffold/ckup" >/dev/null)
grep -q '|compose up -d$' "$DOCKER_LOG" || fail "a plain checkout must start without extra files: $(cat "$DOCKER_LOG")"
# The worktree's own compose override, or COMPOSE_FILE, still applies beside the git mount.
: > "$work/wt/.docker/docker-compose.override.yml"
: > "$DOCKER_LOG"
(cd "$work/wt" && CK_PROXY=0 "$root/scaffold/ckup" >/dev/null)
grep -q '|compose -f docker-compose.yml -f docker-compose.override.yml -f - up -d$' "$DOCKER_LOG" || fail "the override was dropped in a worktree: $(cat "$DOCKER_LOG")"
printf 'COMPOSE_FILE=docker-compose.yml:extra.yml\n' > "$work/wt/.docker/.env"
: > "$DOCKER_LOG"
(cd "$work/wt" && CK_PROXY=0 "$root/scaffold/ckup" >/dev/null)
grep -q '|compose -f docker-compose.yml -f extra.yml -f - up -d$' "$DOCKER_LOG" || fail "COMPOSE_FILE from .env was dropped in a worktree: $(cat "$DOCKER_LOG")"
/bin/rm "$work/wt/.docker/.env" "$work/wt/.docker/docker-compose.override.yml"

# Outside a repo: a clear error, no compose call.
: > "$DOCKER_LOG"
if (cd "$work" && "$root/scaffold/ckup" 2>/dev/null); then fail "no compose file must fail"; fi
[[ ! -s "$DOCKER_LOG" ]] || fail "compose must not run without a compose file"

echo "ckup: ok"
