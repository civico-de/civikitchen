#!/usr/bin/env bash
# The template's JS and TS files land in extensions, whose ckfmt checks them
# against the oxfmt baseline; a template file that fails it fails every consumer.
set -euo pipefail

root=$(cd "$(dirname "$0")/../.." && pwd)
cd "$root"
mapfile -t files < <(git ls-files -- scaffold/template | grep -E '\.(js|mjs|cjs|ts|mts|cts|jsx|tsx)$')
if [ "${#files[@]}" -eq 0 ]; then
  echo "test-template-format: no JS or TS file under scaffold/template; the selection is broken" >&2
  exit 1
fi
toolbelt/oxfmt/node_modules/.bin/oxfmt --check -c toolbelt/oxfmt/oxfmtrc.json "${files[@]}"
echo "ok: ${#files[@]} template file(s) pass the oxfmt baseline"
