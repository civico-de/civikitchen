#!/usr/bin/env bash
# scaffold/ck: the container it hands ck to, through a fake docker that runs the
# command on the host, so ck playwright really executes behind it.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)"
work="$(cd "$(mktemp -d)" && pwd -P)"
trap '/bin/rm -rf "$work"' EXIT

fail() { echo "ck wrapper: $*" >&2; exit 1; }

mkdir -p "$work/bin"
cat > "$work/bin/docker" <<'EOF'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "$FAKE_DOCKER_LOG"
case "$1 $2" in
  "image inspect") [[ -z "${FAKE_IMAGE_MISSING:-}" || "$3" != civikitchen-ck:* ]] ;;
  "run --rm")
    # ck playwright's probe of the socket's group.
    if [[ " $* " == *" --entrypoint stat "* ]]; then echo 991; exit 0; fi
    # The wrapper's container: run its command here, where every mount sits at its own path.
    for ((i = 1; i <= $#; i++)); do
      if [[ "${!i}" == civikitchen-ck:* ]]; then exec "${@:i+1}"; fi
    done
    ;;
esac
EOF
chmod +x "$work/bin/docker"
export PATH="$work/bin:$PATH" FAKE_DOCKER_LOG="$work/docker.log"

# Refused before Docker: other ck commands belong in the dev stack.
if "$root/scaffold/ck" > /dev/null 2>&1; then fail "a bare ck must fail"; fi
if "$root/scaffold/ck" lint > /dev/null 2> "$work/err"; then fail "ck lint must fail"; fi
grep -qF 'ckx ck lint' "$work/err" || fail "no pointer to ckx: $(cat "$work/err")"
"$root/scaffold/ck" --help | grep -qF 'ck playwright npm run test:e2e' || fail "--help prints no usage"
# The usage is the header comment, whole: its last line is not a command.
[ "$("$root/scaffold/ck" --help | tail -n 1)" = 'Every other ck command runs in the dev stack: ckx ck <command>.' ] \
  || fail "--help does not end with the header's last line"
test ! -e "$FAKE_DOCKER_LOG" || fail "a refused command reached Docker"

# Every host command of the usage goes to ck in the container.
for command in preview demo ab run bisect; do
  "$root/scaffold/ck" --help | grep -qE "^  .*ck $command " || fail "--help names no ck $command"
  : > "$FAKE_DOCKER_LOG"
  (cd "$root" && "$root/scaffold/ck" "$command" --help) > /dev/null || fail "ck $command is refused"
  grep -qE "^run .*civikitchen-ck:[0-9]+ php $root/toolbelt/bin/ck $command --help$" "$FAKE_DOCKER_LOG" \
    || fail "ck $command did not reach ck in the container: $(cat "$FAKE_DOCKER_LOG")"
done
rm -f "$FAKE_DOCKER_LOG"

# A project outside $HOME: home, checkout and work tree are mounted at their own paths.
mkdir -p "$work/home" "$work/tree/.git" "$work/tree/e2e"
printf '{}\n' > "$work/tree/e2e/package.json"
printf '{}\n' > "$work/tree/e2e/package-lock.json"
(cd "$work/tree/e2e" && HOME="$work/home" FAKE_IMAGE_MISSING=1 CK_USER=0:0 CK_PROBE=1 DOCKER_HOST=tcp://elsewhere:2375 \
  LANG=C.UTF-8 LC_ALL=C.UTF-8 "$root/scaffold/ck" playwright npm run test:e2e) > /dev/null
log="$(cat "$FAKE_DOCKER_LOG")"
[[ "$log" == *"build --target toolchain -f $root/docker/cli/Dockerfile -t civikitchen-ck:"*" $root"* ]] \
  || fail "a missing image is not built: $log"
wrapper="$(grep -E '^run .* civikitchen-ck:' "$FAKE_DOCKER_LOG" | grep -vF -- '--entrypoint stat')"
for expected in "-v $work/home:$work/home" "-v $root:$root" "-v $work/tree:$work/tree" "-w $work/tree/e2e" \
    "-e CK_USER=$(id -u):$(id -g)" "-e HOME=/tmp" "-e CK_PROBE" "php $root/toolbelt/bin/ck playwright npm run test:e2e"; do
  [[ "$wrapper" == *" $expected"* ]] || fail "the container lacks '$expected': $wrapper"
done
for unexpected in "-u" "--group-add" "-e CK_USER" "-e PATH" "-e DOCKER_HOST" "-e LANG" "-e LC_ALL" "-t"; do
  [[ "$wrapper " != *" $unexpected "* ]] || fail "the container gets '$unexpected': $wrapper"
done
grep -qE "^run .* -v $work/tree:$work/tree .*civikitchen-playwright:[0-9a-f]{12} npm run test:e2e$" "$FAKE_DOCKER_LOG" \
  || fail "ck playwright did not run behind the wrapper: $log"

# Preview accepts sibling checkouts outside the current work tree and home.
mkdir -p "$work/other extension"
: > "$FAKE_DOCKER_LOG"
(cd "$work/tree" && HOME="$work/home" "$root/scaffold/ck" preview "$work/other extension") >/dev/null 2>&1 && fail "an empty preview checkout was accepted"
grep -qF -- "-v $work/other extension:$work/other extension " "$FAKE_DOCKER_LOG" || fail "the preview checkout was not mounted"

# Inside $HOME the work tree needs no mount of its own, and a built image is reused.
: > "$FAKE_DOCKER_LOG"
(cd "$work/tree/e2e" && HOME="$work" "$root/scaffold/ck" playwright npm run test:e2e) > /dev/null
! grep -qF 'build ' "$FAKE_DOCKER_LOG" || fail "an existing image is rebuilt"
wrapper="$(grep -E '^run .* civikitchen-ck:' "$FAKE_DOCKER_LOG" | grep -vF -- '--entrypoint stat')"
[[ "$wrapper" != *"-v $work/tree:"* ]] || fail "a work tree inside \$HOME is mounted twice: $wrapper"

# ck make runs make itself in the container, not ck.
printf '#!/bin/sh\necho "make $*"\n' > "$work/bin/make"
chmod +x "$work/bin/make"
: > "$FAKE_DOCKER_LOG"
out="$(cd "$root" && "$root/scaffold/ck" make test lint)"
[ "$out" = "make test lint" ] || fail "ck make ran '$out', not make test lint"
grep -qE "^run .* -w $root .*civikitchen-ck:[0-9]+ make test lint$" "$FAKE_DOCKER_LOG" \
  || fail "ck make is not make in the container: $(cat "$FAKE_DOCKER_LOG")"

# One docker CLI for both images.
cli() { sed -n 's/^FROM \(docker:[^ ]*-cli\).*/\1/p' "$1"; }
[ -n "$(cli "$root/docker/cli/Dockerfile")" ] || fail "docker/cli/Dockerfile pins no docker CLI"
[ "$(cli "$root/docker/cli/Dockerfile")" = "$(cli "$root/toolbelt/playwright/Dockerfile")" ] \
  || fail "docker/cli/Dockerfile and toolbelt/playwright/Dockerfile pin different docker CLIs"

grep -qxF 'COPY toolbelt/playwright/ /opt/civikitchen/toolbelt/playwright/' "$root/docker/cli/Dockerfile" \
  || fail "the packaged CLI lacks the Playwright image inputs"

echo "ck wrapper: ok"
