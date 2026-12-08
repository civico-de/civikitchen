#!/usr/bin/env bash
# Point each moving tag given as an argument at $IMAGE_PREFIX@$DIGEST, the
# candidate digest merge-manifest.yml resolved, never a re-read of the candidate tag.
set -euo pipefail

[[ "${DIGEST:-}" =~ ^sha256:[a-f0-9]{64}$ ]] \
  || { echo "no resolved digest to promote (got: '${DIGEST:-}')" >&2; exit 1; }
[ "$#" -gt 0 ] || { echo "usage: promote-digest.sh <tag>..." >&2; exit 2; }

tags=()
for t in "$@"; do tags+=(-t "${IMAGE_PREFIX}:${t}"); done
echo "promoting ${IMAGE_PREFIX}@${DIGEST} as $*"
docker buildx imagetools create --prefer-index=false "${tags[@]}" "${IMAGE_PREFIX}@${DIGEST}"
