#!/usr/bin/env bash
# Fails when production PHP of the plugin contains forbidden SQL or functions (T-02, FR-02-05,
# TC-02-09, T-08). Scans every file except dev-only/, which never ships (see build_release.sh).
set -euo pipefail
TARGET="${1:-$(cd "$(dirname "$0")/.." && pwd)/include/plugins/ai-bridge}"
fail=0
refuse() { # message, pattern, further arguments for grep
  local message="$1" pattern="$2"; shift 2
  if grep -rnE --include='*.php' --exclude-dir=dev-only "$@" -- "$pattern" "$TARGET"; then
    echo "$message" >&2
    fail=1
  fi
}
# Words that no text or name in the plugin needs. Changes go through osTicket's own classes.
refuse "forbidden SQL in production code" \
  "\b(DROP[[:space:]]+(TABLE|DATABASE|SCHEMA|INDEX|VIEW)|TRUNCATE|ALTER[[:space:]]+TABLE|DELETE[[:space:]]+FROM|INSERT[[:space:]]+(IGNORE[[:space:]]+)?INTO|REPLACE[[:space:]]+INTO|LOAD_FILE|INTO[[:space:]]+(OUTFILE|DUMPFILE))\b" -i
refuse "forbidden SQL in production code" "\bUPDATE[[:space:]]+['\"\`A-Z_a-z]+.*\bSET\b|['\"]UPDATE[[:space:]]"
refuse "forbidden function in production code" \
  "(^|[^A-Za-z0-9_>:\$])(eval|exec|shell_exec|system|passthru|popen|proc_open|pcntl_exec|unserialize|assert|create_function|extract)[[:space:]]*\(" -i
# lib/db.php refuses everything but SELECT; nothing else may talk to the database directly.
refuse "database access outside lib/db.php" "\bdb_(query|input|real_escape|fetch|result|prepare|autocommit)|mysqli" -i --exclude=db.php
[ "$fail" -eq 0 ] || exit 1
echo "php safety: ok"
