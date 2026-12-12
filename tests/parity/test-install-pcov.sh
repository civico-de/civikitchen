#!/usr/bin/env bash
set -euo pipefail
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
cat > "$work/curl" <<'SH'
#!/bin/sh
printf 'corrupt package' > pcov.tgz
SH
cat > "$work/pecl" <<'SH'
#!/bin/sh
touch "$MARKER"
SH
chmod +x "$work/curl" "$work/pecl"
if PATH="$work:$PATH" MARKER="$work/installed" sh docker/runtime/install-pcov.sh > "$work/log" 2>&1; then
  echo "accepted corrupt pcov package" >&2
  exit 1
fi
grep -q 'pcov.tgz: FAILED' "$work/log"
test ! -e "$work/installed"
echo 'pcov: corrupt archive refused before pecl'
