#!/usr/bin/env bash
# Apt-cache-key suite: every stage that runs `apt-get upgrade` ADDs the Debian
# archive indexes first, so a cached build still picks up a security release.
set -euo pipefail

cd "$(dirname "$0")/../.."
fail() { echo "FAIL: $*" >&2; exit 1; }

# check <Dockerfile>: prints each upgrade line whose stage lacks one of the index ADDs.
check() {
  awk -v f="$1" '
    /^FROM /            { sec = 0; main = 0 }
    /^ADD https:\/\/deb\.debian\.org\/debian-security\/dists\/[a-z]+-security\/InRelease / { sec = 1 }
    /^ADD https:\/\/deb\.debian\.org\/debian\/dists\/[a-z]+\/InRelease / { main = 1 }
    /apt-get upgrade/   { if (!sec || !main) { print f ":" NR; bad = 1 } }
    END                 { exit bad }
  ' "$1"
}

found=0
while IFS= read -r f; do
  grep -q 'apt-get upgrade' "$f" || continue
  found=$((found + 1))
  check "$f" >/dev/null || fail "$f upgrades apt packages without keying the layer on the archive indexes"
done < <(git ls-files -- ':(glob)**/Dockerfile' ':(glob)**/Dockerfile.*' ':(glob)**/*.Dockerfile')
[ "$found" -ge 3 ] || fail "expected at least 3 Dockerfiles with apt-get upgrade, found $found"

fixture=$(mktemp)
trap '/bin/rm -f "$fixture"' EXIT
printf '%s\n' 'FROM debian:bookworm' \
  'ADD https://deb.debian.org/debian-security/dists/bookworm-security/InRelease /tmp/a' \
  'ADD https://deb.debian.org/debian/dists/bookworm/InRelease /tmp/b' \
  'FROM debian:bookworm AS second' \
  'RUN apt-get update && apt-get upgrade -y' >"$fixture"
out=$(check "$fixture") && fail "checker passed an upgrade in a stage without the index ADDs"
[ "$out" = "$fixture:5" ] || fail "checker named the wrong line (got: $out)"

echo "apt-cache-key suite OK"
