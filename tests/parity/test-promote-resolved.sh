#!/usr/bin/env bash
# Promote-resolved suite: every promote job of the image pipelines publishes the
# resolved digests of its own tested candidates, scanned but not gated by the scan.
set -euo pipefail

cd "$(dirname "$0")/../.."
CHECK="tests/parity/promote-resolved.php"
fail() { echo "FAIL: $*" >&2; exit 1; }

php "$CHECK" .github/workflows/build-dev-images.yml .github/workflows/build-cms-images.yml \
  .github/workflows/build-demo-images.yml \
  || fail "a promote job breaks the promote rules"

out=$(php "$CHECK" tests/parity/fixtures/workflow.promote-unresolved.yml 2>&1) \
  && fail "checker passed the broken fixture"
for job in promote-unresolved promote-waits-for-scan promote-waits-transitively promote-other-family \
           promote-indirect-merge promote-not-a-merge promote-unscanned promote-scan-other-digests \
           promote-other-package promote-always promote-not-cancelled promote-candidate-tag \
           promote-wider-matrix; do
  grep -q "'${job}'" <<<"$out" || fail "checker did not name job '${job}' (got: $out)"
done
grep -q "'promote-resolved'" <<<"$out" && fail "checker flagged job 'promote-resolved', which promotes its own resolved digests"

echo "promote-resolved suite OK"
