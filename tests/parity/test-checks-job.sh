#!/usr/bin/env bash
# Checks-job suite: the scans in the shared extension CI report although an
# earlier check failed; the broken copies prove the checker catches misses.
set -euo pipefail

cd "$(dirname "$0")/../.."
CHECK="tests/parity/checks-job.php"
WORKFLOW=".github/workflows/extension-ci.yml"
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
fail() { echo "FAIL: $*" >&2; exit 1; }

php "$CHECK" "$WORKFLOW" || fail "a scan is skipped when an earlier check fails"

# broken <sed expression> <expected message>
broken() {
  sed "$1" "$WORKFLOW" > "$work/workflow.yml"
  if cmp -s "$WORKFLOW" "$work/workflow.yml"; then fail "the edit '$1' changed nothing"; fi
  if out=$(php "$CHECK" "$work/workflow.yml" 2>&1); then fail "checker passed '$1'"; fi
  grep -qF "$2" <<<"$out" || fail "checker did not report '$2' (got: $out)"
}
broken "/if: .*steps\.install-trivy\.outcome/d" "does not run whenever 'install-trivy' succeeded"
broken "/if: .*steps\.toolbelt\.outcome/d" "does not run whenever 'toolbelt' succeeded"
broken "/id: install-osv$/d" "has no earlier step with the id 'install-osv'"
broken "s/name: Scan repository source for secrets (trivy)/name: Renamed/" "is missing"

echo "checks job suite OK"
