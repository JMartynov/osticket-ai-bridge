#!/usr/bin/env bash
# docs/threats.md: every line names a test, or says "No test"; the tests of this repository exist.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

wrong() { # file: prints each line of the table whose last column proves nothing
  { grep '^| ' "$1" || true; } | tail -n +3 | tr -d '\r' | while IFS= read -r line; do
    proof="${line% |}"; proof="${proof##*| }"
    case "$proof" in
      "No test"*|"adapter-osticket: \`test_"*) continue ;;
    esac
    proof="${proof//\`/}"; file="${proof%%::*}"
    [ -n "$file" ] && [ -f "$ROOT/$file" ] || { echo "$line"; continue; }
    if [ "$proof" != "$file" ]; then grep -qF "'${proof#*::}' => " "$ROOT/$file" || echo "$line"; fi
  done
}

found="$(wrong "$ROOT/docs/threats.md")"
[ -z "$found" ] || { echo "threats FAIL: no such test: $found"; exit 1; }
[ "$(grep -c '^| ' "$ROOT/docs/threats.md")" -gt 5 ] || { echo "threats FAIL: no table"; exit 1; }
for proof in "" "\`tests/unit/run.php::no such test\`" "\`tests/no.sh\`"; do
  printf '| a | b |\n| - | - |\n| x | %s |\n' "$proof" > "$TMP/bad.md"
  [ -n "$(wrong "$TMP/bad.md")" ] || { echo "threats FAIL: not noticed: $proof"; exit 1; }
done
echo "threats PASS"
