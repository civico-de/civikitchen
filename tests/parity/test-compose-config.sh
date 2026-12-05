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
# The dev stack publishes no host port: the proxy routes each service by a name
# of its own, to a port the service names. Router names end in -app, -mail or
# -pma, so the app of a stack "x-mail" and the maildev of "x" differ.
dev=$(DOCKER_HOST=unix:///nonexistent docker compose -p myext -f scaffold/template/extension/.docker/docker-compose.yml --profile pma config --format json)
routed=$(jq -c '[.services[] | select(.ports) | "ports"] + [.services | to_entries[] | select(.value.labels["traefik.enable"]) | .key as $s | .value.labels
  | [$s, .["civikitchen.url"], (to_entries | map(select(.key | endswith(".rule")) | .key + "=" + .value) | join(",")), (to_entries | map(select(.key | endswith(".server.port")) | .key + "=" + .value) | join(","))]]' <<<"$dev")
want='[["app","http://myext.localhost","traefik.http.routers.myext-app.rule=Host(`myext.localhost`)","traefik.http.services.myext-app.loadbalancer.server.port=80"],["maildev","http://mail.myext.localhost","traefik.http.routers.myext-mail.rule=Host(`mail.myext.localhost`)","traefik.http.services.myext-mail.loadbalancer.server.port=1080"],["phpmyadmin","http://pma.myext.localhost","traefik.http.routers.myext-pma.rule=Host(`pma.myext.localhost`)","traefik.http.services.myext-pma.loadbalancer.server.port=80"]]'
if [[ "$routed" != "$want" ]]; then
  echo "FAIL: the dev stack's routed services are $routed" >&2
  rc=1
fi
if [[ "$(jq -r '.services.app.environment.CIVIKITCHEN_SITE_URL' <<<"$dev")" != http://myext.localhost ]]; then
  echo "FAIL: the dev stack's site URL is not the name the proxy routes" >&2
  rc=1
fi
# The preview keeps the app image and gives MariaDB and seed snapshots their own storage.
preview=$(DOCKER_HOST=unix:///nonexistent docker compose -p preview-myext -f scaffold/template/extension/.docker/docker-compose.yml -f scaffold/preview/compose.yml config --format json)
jq -e --arg image "$(jq -r '.services.app.image' <<<"$dev")" '
  .services.app.image == $image and
  .services.app.labels["civikitchen.url"] == "http://preview-myext.localhost" and
  .services.app.environment.CK_SEED_STORE == "/var/lib/civikitchen/snapshots/preview-myext" and
  [.services.db.volumes[] | select(.target == "/var/lib/mysql") | .source] == ["db-data"] and
  .volumes["db-data"].name == "preview-myext_db-data"
' <<<"$preview" >/dev/null || { echo "FAIL: the preview did not keep its image and isolate its state" >&2; rc=1; }
[[ "$rc" -eq 0 ]] || exit 1
echo "compose config: ok"
