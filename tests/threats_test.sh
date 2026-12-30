#!/usr/bin/env bash
# docs/threats.md: every line names tests, or says "No test"; the tests of this repository exist.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

all_exist() { # the last column: one or more names, separated by ", "
  local rest="$1, " one file
  while [ -n "$rest" ]; do
    one="${rest%%, *}"; rest="${rest#*, }"
    [[ "$one" =~ ^adapter-osticket:\ \`test_[a-z0-9_]+\`$ ]] && continue
    one="${one//\`/}"; file="${one%%::*}"
    [ -n "$file" ] && [ -f "$ROOT/$file" ] || return 1
    [ "$one" = "$file" ] || grep -qF "'${one#*::}' => " "$ROOT/$file" || return 1
  done
}

wrong() { # file: prints each line of the table whose last column proves nothing
  { grep '^| ' "$1" || true; } | tail -n +3 | tr -d '\r' | while IFS= read -r line; do
    proof="${line% |}"; proof="${proof##*| }"
    case "$proof" in "No test"*) continue ;; esac
    all_exist "$proof" || echo "$line"
  done
}

found="$(wrong "$ROOT/docs/threats.md")"
[ -z "$found" ] || { echo "threats FAIL: no such test: $found"; exit 1; }
[ "$(grep -c '^| ' "$ROOT/docs/threats.md")" -gt 5 ] || { echo "threats FAIL: no table"; exit 1; }
for proof in "" "\`tests/unit/run.php::no such test\`" "\`tests/no.sh\`" "\`tests/release_test.sh\`, \`tests/no.sh\`" \
  "adapter-osticket: \`test_x\`,\`tests/no.sh\`"; do
  printf '| a | b |\n| - | - |\n| x | %s |\n' "$proof" > "$TMP/bad.md"
  [ -n "$(wrong "$TMP/bad.md")" ] || { echo "threats FAIL: not noticed: $proof"; exit 1; }
done
echo "threats PASS"
