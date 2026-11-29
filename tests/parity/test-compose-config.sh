#!/usr/bin/env bash
# Every shipped compose file passes `docker compose config` and names an existing
# build context and Dockerfile. Needs the docker CLI only.
set -euo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$root"
rc=0
files=$(git ls-files | grep -E '(^|/)docker-compose[^/]*\.ya?ml$')
# A file another one includes is a fragment: it is checked through its includer.
fragments=$(while IFS= read -r file; do
  php tests/parity/workflow-value.php "$file" include 2>/dev/null | jq -r --arg dir "$(dirname "$file")" '.[] | $dir + "/" + .'
done <<<"$files")
while IFS= read -r file; do
  grep -qxF "$file" <<<"$fragments" && continue
  if ! json=$(DOCKER_HOST=unix:///nonexistent docker compose -f "$file" config --format json 2>&1); then
    echo "FAIL: $file: $json" >&2
    rc=1
    continue
  fi
  while IFS=$'\t' read -r service context dockerfile; do
    if [[ ! -d "$context" ]]; then
      echo "FAIL: $file: $service: build context $context does not exist" >&2
      rc=1
    elif [[ ! -f "$context/$dockerfile" ]]; then
      echo "FAIL: $file: $service: $dockerfile not found in $context" >&2
      rc=1
    fi
  done < <(jq -r '.services | to_entries[] | select(.value.build) | [.key, .value.build.context, (.value.build.dockerfile // "Dockerfile")] | @tsv' <<<"$json")
done <<<"$files"

# ck ab --browser extends the template's browser service (StandaloneStack::sidecars()).
sidecars=scaffold/template/extension/.docker/docker-compose.sidecars.yml
stack=$(mktemp)
trap '/bin/rm -f "$stack"' EXIT
printf '{"name":"ck-ab","services":{"app":{"image":"x:1"},"db":{"image":"x:1"},"browser":{"extends":{"file":"%s","service":"browser"}}}}' "$root/$sidecars" > "$stack"
if ! browser=$(DOCKER_HOST=unix:///nonexistent docker compose -f "$stack" --profile browser config --format json 2>&1 | jq -c '.services.browser | {image, network_mode}'); then
  echo "FAIL: a stack cannot extend the browser of $sidecars: $browser" >&2
  rc=1
elif [[ "$browser" != '{"image":"'"$(php tests/parity/workflow-value.php "$sidecars" services browser image)"'","network_mode":"service:app"}' ]]; then
  echo "FAIL: the extended browser is $browser" >&2
  rc=1
fi
[[ "$rc" -eq 0 ]] || exit 1
echo "compose config: ok"
