#!/usr/bin/env bash
# The release excludes dev-only/ and .github/, and forbidden SQL and functions are caught.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

archive="$(bash "$ROOT/scripts/build_release.sh" "$TMP/dist" 2>/dev/null)"
listing="$(tar -tzf "$archive")"
for required in ai-bridge/plugin.php ai-bridge/api/ ai-bridge/lib/ ai-bridge/LICENSE ai-bridge/README.md; do
  grep -q "^$required" <<<"$listing" || { echo "release archive FAIL: missing $required"; exit 1; }
done
if grep -qE 'dev-only|\.github' <<<"$listing"; then echo "release archive FAIL: dev-only/ or .github/ in release"; exit 1; fi
( cd "$(dirname "$archive")" && sha256sum -c --quiet "$(basename "$archive").sha256" ) \
  || { echo "release archive FAIL: checksum file missing or wrong"; exit 1; }
grep -q "GNU GENERAL PUBLIC LICENSE" < <(tar -xzOf "$archive" ai-bridge/LICENSE) \
  || { echo "release archive FAIL: LICENSE in release is not GPL-2.0"; exit 1; }
echo "release archive PASS"

bash "$ROOT/scripts/check_php_safety.sh" >/dev/null || { echo "PHP safety FAIL: clean tree rejected"; exit 1; }
bad_sql=(
  "api/endpoints.php|// DROP TABLE ost_ticket"
  "lib/notes.php|\$sql = 'DELETE FROM '.TICKET_TABLE;"
  "class.AiBridgePlugin.php|db_query('DROP DATABASE osticket');"
  "config.php|db_query('TRUNCATE ost_user');"
  "lib/db.php|\$sql = 'DELETE FROM '.TABLE_PREFIX.'ticket';"
  "lib/db.php|\$sql = 'INSERT INTO ' . TICKET_TABLE;"
  "lib/db.php|\$sql = 'UPDATE ' . TICKET_TABLE . ' SET staff_id = 1';"
  "lib/tickets.php|db_query('SELECT 1');"
  "lib/tickets.php|\$x = new mysqli('host');"
  "lib/tickets.php|mysqli_query(\$link, 'SELECT 1');"
  "lib/text.php|eval(\$text);"
  "lib/text.php|\$x = unserialize(\$text);"
  "api/router.php|exec('id');"
  "api/router.php|\$x = shell_exec (\$path);"
)
for case in "${bad_sql[@]}"; do
  rm -rf "$TMP/ai-bridge"; cp -r "$ROOT/include/plugins/ai-bridge" "$TMP/ai-bridge"
  printf '\n%s\n' "${case#*|}" >> "$TMP/ai-bridge/${case%%|*}"
  if bash "$ROOT/scripts/check_php_safety.sh" "$TMP/ai-bridge" >/dev/null 2>&1; then
    echo "PHP safety FAIL: not caught: $case"; exit 1
  fi
done
# The setup script follows the same rules, and ships only in the installer's package.
bash "$ROOT/scripts/check_php_safety.sh" "$ROOT/installer" >/dev/null || { echo "PHP safety FAIL: installer rejected"; exit 1; }
if grep -q 'setup.php' <<<"$listing"; then echo "release archive FAIL: the setup script is in the plugin"; exit 1; fi
echo "PHP safety PASS"
