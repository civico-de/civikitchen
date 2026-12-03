#!/usr/bin/env bash
# ckl10n: what update extracts and merges, and every finding check reports.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
tool="$root/toolbelt/bin/ckl10n"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

ext="$work/ext"
mkdir -p "$ext/Civi" "$ext/ang/greeter" "$ext/tests/phpunit" "$ext/managed" "$ext/vendor/acme" \
  "$ext/sub/Civi"
cat > "$ext/info.xml" <<'XML'
<?xml version="1.0"?>
<extension key="org.example.greeter" type="module">
  <file>greeter</file>
  <name>Greeter</name>
</extension>
XML
cat > "$ext/Civi/Greeter.php" <<'PHP'
<?php
use CRM_Greeter_ExtensionUtil as E;
function greeter_labels(): array {
  return [E::ts('Hello %1', [1 => 'x']), E::ts(
    'Wrapped over lines'
  ), E::ts('Open', ['context' => 'menu']), E::ts('100% done'),
    E::ts('%count file', ['plural' => '%count files', 'count' => 2])];
}
PHP
printf '<?php\nE::ts("Umlaut path");\n' > "$ext/Civi/Über.php"
cat > "$ext/managed/Menu.mgd.php" <<'PHP'
<?php
use CRM_Greeter_ExtensionUtil as E;
return [['name' => 'n', 'entity' => 'Navigation', 'params' => ['values' => ['label' => E::ts('Greetings')]]]];
PHP
cat > "$ext/managed/Mail.mgd.php" <<'PHP'
<?php
return [['name' => 'm', 'entity' => 'MessageTemplate', 'params' => ['values' => [
  'msg_html' => <<<'TPL'
    {crmScope extensionKey='greeter'}<p>{ts}Dear member{/ts}</p>{/crmScope}
    TPL,
]]]];
PHP
cat > "$ext/ang/afformGreeter.aff.html" <<'HTML'
<af-form ctrl="afform">
  <p>{{:: ts('Say hello') }}</p>
  <button class="af-button btn">Send</button>
</af-form>
HTML
cat > "$ext/ang/greeter/menu.html" <<'HTML'
<button title="{{:: ts('Open') }}"><span><i class="crm-i fa-gear"></i></span></button>
HTML
printf '<?php\nE::ts("Only in a test");\n' > "$ext/tests/phpunit/GreeterTest.php"
printf '<?php\nE::ts("Vendored");\n' > "$ext/vendor/acme/lib.php"
printf '<?xml version="1.0"?>\n<extension key="org.example.sub" type="module"><file>sub</file></extension>\n' \
  > "$ext/sub/info.xml"
printf '<?php\nE::ts("Nested extension");\n' > "$ext/sub/Civi/Sub.php"
git -C "$ext" init -q

run() {
  # $1 = expected exit code, rest = arguments
  local want="$1"; shift
  set +e
  (cd "$ext" && "$tool" "$@") >"$work/out" 2>&1
  local got=$?
  set -e
  if [ "$got" -ne "$want" ]; then
    echo "ckl10n $*: exit $got, expected $want" >&2; cat "$work/out" >&2; exit 1
  fi
}
has() {
  grep -qF -- "$1" "$work/out" || { echo "missing in output: $1" >&2; cat "$work/out" >&2; exit 1; }
}
hasnt() {
  if grep -qF -- "$1" "$work/out"; then echo "unexpected in output: $1" >&2; cat "$work/out" >&2; exit 1; fi
}

po="$ext/l10n/de_DE/LC_MESSAGES/greeter.po"
mo="$ext/l10n/de_DE/LC_MESSAGES/greeter.mo"

run 0 check
has "nothing to check"
run 2 update
has "name the locale"
run 2 update de
has "not a locale"

run 0 update de_DE
[ -f "$po" ] && [ -f "$mo" ] || { echo "update did not write greeter.po and greeter.mo" >&2; exit 1; }
run 1 check
has "untranslated:"
for s in "Hello %1" "Wrapped over lines" "Greetings" "Say hello" "Open" "[menu] Open" "100% done" \
    "%count file" "Umlaut path" "Dear member"; do
  has "    $s"
done
# Only ts() counts in a layout, and nothing from tests, vendor/ or a nested extension.
for s in "Send" "fa-gear" "Only in a test" "Vendored" "Nested extension"; do hasnt "    $s"; done

# $1 = "Hello %1" translation, $2 = flag line before "Open", $3 = plural form 1
write_po() {
  cat > "$po" <<PO
msgid ""
msgstr ""
"Content-Type: text/plain; charset=UTF-8\n"
"Language: de\n"
"Plural-Forms: nplurals=2; plural=(n != 1);\n"

msgid "Hello %1"
msgstr "$1"

msgid "Wrapped over lines"
msgstr "Über Zeilen umbrochen"

msgid "Greetings"
msgstr "Grüße"

msgid "Say hello"
msgstr "Sag hallo"

${2:-}msgid "Open"
msgstr "Öffnen"

msgctxt "menu"
msgid "Open"
msgstr "Aufklappen"

msgid "100% done"
msgstr "vollständig erledigt"

msgid "%count file"
msgid_plural "%count files"
msgstr[0] "eine Datei"
msgstr[1] "${3-%count Dateien}"

msgid "Umlaut path"
msgstr "Umlaut-Pfad"

msgid "Dear member"
msgstr "Liebes Mitglied"
PO
}

write_po "Hallo %1"
run 1 check
has "does not match"
run 0 update de_DE
run 0 check
has "complete: 10 strings"
hasnt "placeholders differ"

write_po "Hallo"
run 0 update de_DE
run 1 check
has "placeholders differ:"
has "Hello %1"

write_po "Hallo %1" "" "Dateien"
run 0 update de_DE
run 1 check
has "placeholders differ:"
has "%count file"

write_po "Hallo %1" "" ""
run 0 update de_DE
run 1 check
has "plural forms left empty:"
has "%count file (form 1)"

write_po "Hallo %1" "#, fuzzy
"
run 0 update de_DE
run 1 check
has "fuzzy:"
has "    Open"

write_po "Hallo %1"
printf 'msgid "Broken\n' >> "$po"
run 1 check
has "msgfmt rejects the catalog"

write_po "Hallo %1"
run 0 update de_DE
printf '<?php\nE::ts("Brand new");\n' > "$ext/Civi/New.php"
run 1 check
has "not in the catalog"
has "    Brand new"
rm "$ext/Civi/New.php"

rm "$ext/ang/greeter/menu.html"
run 1 check
has "in no source"
has "    Open"
run 0 update de_DE
run 0 check
has "complete: 9 strings"

rm "$mo"
run 1 check
has "greeter.mo is missing"

echo "ckl10n suite OK"
