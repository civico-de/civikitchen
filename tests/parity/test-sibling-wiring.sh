#!/usr/bin/env bash
# Sibling-wiring suite: every stack-booting job of the shared extension CI
# reaches the private-dependency steps and layers their override.
set -euo pipefail

cd "$(dirname "$0")/../.."
CHECK="tests/parity/sibling-wiring.php"
fail() { echo "FAIL: $*" >&2; exit 1; }

php "$CHECK" .github/workflows/extension-ci.yml .github/workflows/playwright-e2e.yml \
  || fail "a stack-booting job is not wired up for sibling_repo / composer_install"

out=$(php "$CHECK" tests/parity/fixtures/workflow.sibling-unwired.yml 2>&1) \
  && fail "checker passed a workflow whose booting job has no sibling wiring"
grep -q "'boots'" <<<"$out" \
  || fail "checker failed but did not name job 'boots' (got: $out)"
grep -q "'execs'" <<<"$out" \
  && fail "checker flagged a job that only execs into an existing stack"

out=$(php "$CHECK" tests/parity/fixtures/workflow.sibling-bespoke.yml 2>&1) \
  && fail "checker passed a workflow that checks the sibling out itself"
grep -q "'bespoke'" <<<"$out" \
  || fail "checker failed but did not name job 'bespoke' (got: $out)"

# The same bespoke checkout with a comment that names the action it does not
# use: the gate reads the steps' `uses:`, so the comment changes nothing.
out=$(php "$CHECK" tests/parity/fixtures/workflow.sibling-comment-bait.yml 2>&1) \
  && fail "checker passed a bespoke checkout carrying a private-deps comment"
grep -q "'bait'" <<<"$out" \
  || fail "checker failed but did not name job 'bait' (got: $out)"

# The sibling builds read civikitchen.yaml through the checkout's toolbelt and
# run on the Node the job passes; a narrow checkout or no node_version fails.
out=$(php "$CHECK" tests/parity/fixtures/workflow.sibling-build-unwired.yml 2>&1) \
  && fail "checker passed a private-deps job without the sibling-build wiring"
grep -q "'narrow' checks civikitchen out without toolbelt/bin" <<<"$out" \
  || fail "checker did not name the narrow checkout (got: $out)"
grep -q "'narrow' runs the private-dependency steps without node_version" <<<"$out" \
  || fail "checker did not name the missing node_version (got: $out)"

# stack-up takes the override among its `overrides`; a comment naming it is not wiring.
out=$(php "$CHECK" tests/parity/fixtures/workflow.stack-actions.yml 2>&1) \
  && fail "checker passed a stack-up without the sibling override"
grep -q "'unwired' runs stack-up without the sibling override" <<<"$out" \
  || fail "checker did not name job 'unwired' (got: $out)"
for job in wired leak late; do
  grep -q "'$job'" <<<"$out" && fail "checker flagged job '$job', whose stack-up layers the override"
done

# A booting job that skips the private-deps steps on its inputs never stages the
# release pins its civikitchen.yaml declares.
out=$(php "$CHECK" tests/parity/fixtures/workflow.sibling-gated.yml 2>&1) \
  && fail "checker passed a booting job whose private-deps step is gated by if:"
grep -q "'gated' gates the private-dependency steps with if:" <<<"$out" \
  || fail "checker did not name job 'gated' (got: $out)"

echo "sibling wiring suite OK"
