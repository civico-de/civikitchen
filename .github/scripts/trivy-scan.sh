#!/usr/bin/env bash
# The trivy run over $IMAGE_REF for $PLATFORM that fails on fixable
# HIGH/CRITICAL CVEs, exceptions in trivyignore.yaml.
# package_manager's test fixtures are fake Drupal sites whose installed.json
# names old packages that are not there.
set -euo pipefail

"$RUNNER_TEMP/trivy" image \
  --image-src remote \
  --platform "$PLATFORM" \
  --scanners vuln \
  --ignore-unfixed \
  --severity HIGH,CRITICAL \
  --ignorefile trivyignore.yaml \
  --skip-dirs '**/core/modules/package_manager/tests/fixtures' \
  --exit-code 1 \
  --no-progress \
  --skip-version-check \
  --disable-telemetry \
  "$IMAGE_REF"
