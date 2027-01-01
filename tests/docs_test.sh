#!/usr/bin/env bash
# The documents name every address, setting, command, option and error code that the source has.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
PLUGIN="$ROOT/include/plugins/ai-bridge"
PROGRAM="$ROOT/installer/program.php"

endpoints() { # "### GET /tickets/{id}", as the headings of api.md
  sed -n "s/^ *array('\(\/[^']*\)', '[a-z-]*', '\([A-Z]*\)', self::.*/### \2 \1/p" "$PLUGIN/api/endpoints.php"
}
settings() { # `reading_key`, without the headings of the page
  sed -n "s/^ *'\([a-z_]*\)' => \$this->\(text\|tick\)(.*/\`\1\`/p" "$PLUGIN/config.php"
}
commands() { # `new-code`
  sed -n "/^\$commands = array(/,/;/p" "$PROGRAM" | grep -o "'[a-z-]*' =>" | sed "s/'\(.*\)' =>/\`\1\`/"
}
options() { # `--allow
  sed -n "s/.* const \(WITH_VALUE\|SWITCHES\) = array(\(.*\));/\2/p" "$PROGRAM" | grep -o "[a-z-]*[a-z]" | sed 's/^/`--/'
}
codes() { # `NOT_FOUND`
  sed -n "s/^ *'\([A-Z_]*\)' => array([0-9].*/\`\1\`/p" "$PLUGIN/lib/api_error.php"
}

missing() { # file, lowest number of names; the names come in: prints each one that the file lacks
  local count=0 name
  while IFS= read -r name; do
    count=$((count + 1))
    grep -qF -- "$name" "$1" || echo "$name"
  done
  [ "$count" -ge "$2" ] || echo "only $count names were found in the source"
}

check() { # file, names, lowest number
  found="$("$2" | missing "$ROOT/docs/$1" "$3")"
  [ -z "$found" ] || { echo "docs FAIL: docs/$1 lacks: $found"; exit 1; }
}

check api.md endpoints 20
check configuration.md settings 17
check cli.md commands 5
check cli.md options 6
check errors.md codes 17

# A document that lacks one name is noticed, and so is a list that the source no longer has in this form.
for names in endpoints settings commands options codes; do
  "$names" | sed 1d > "$TMP/short.md"
  [ -n "$("$names" | missing "$TMP/short.md" 1)" ] || { echo "docs FAIL: not noticed: $names"; exit 1; }
done
[ -n "$(missing "$TMP/short.md" 1 < /dev/null)" ] || { echo "docs FAIL: an empty list was not noticed"; exit 1; }
echo "docs PASS"
