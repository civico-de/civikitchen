#!/usr/bin/env bash
# Trivy-offline suite: every trivy scan passes --skip-version-check and
# --disable-telemetry; trivy 0.72 calls check.trivy.dev unless both are set.
set -euo pipefail

cd "$(dirname "$0")/../.."
fail() { echo "FAIL: $*" >&2; exit 1; }

# check <file>: prints the line of each installed-trivy fs|image call lacking a flag.
check() {
  awk -v f="$1" '
    function done_call() {
      if (open && (!(call ~ /--skip-version-check/) || !(call ~ /--disable-telemetry/))) { print f ":" start; bad = 1 }
      open = 0; call = ""
    }
    /\/trivy" (fs|image) / { done_call(); open = 1; start = NR }
    open { call = call $0 "\n"; if ($0 !~ /\\[[:space:]]*$/) done_call() }
    END { done_call(); exit bad }
  ' "$1"
}

found=0
while IFS= read -r f; do
  found=$((found + 1))
  check "$f" >/dev/null || fail "$f runs trivy without --skip-version-check and --disable-telemetry: $(check "$f")"
done < <(git grep -lE '/trivy" (fs|image) ' -- ':(exclude)*.md' ':(exclude)tests/**')
[ "$found" -ge 3 ] || fail "expected at least 3 files that run trivy, found $found"

fixture=$(mktemp)
trap '/bin/rm -f "$fixture"' EXIT
cat >"$fixture" <<'FIXTURE'
"$RUNNER_TEMP/trivy" image \
  --skip-version-check \
  "$IMAGE_REF"
"$RUNNER_TEMP/trivy" fs \
  --skip-version-check \
  --disable-telemetry \
  .
FIXTURE
out=$(check "$fixture") && fail "checker passed a trivy call without --disable-telemetry"
[ "$out" = "$fixture:1" ] || fail "checker named the wrong call (got: $out)"

echo "trivy-offline suite OK"
