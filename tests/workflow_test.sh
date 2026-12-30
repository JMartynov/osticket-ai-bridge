#!/usr/bin/env bash
# Every CI job has a time limit, and no checkout keeps the access token.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

# Prints what is wrong in one workflow file; nothing if all is well. Reads the layout of this
# repository: jobs are indented by two spaces, their keys by four, steps by six.
problems() {
  awk '
    function end_step() { if (checkout && !safe) print job ": a checkout keeps the token"; checkout = safe = 0 }
    function end_job() { end_step(); if (job != "" && !limit) print job ": no time limit"; limit = 0 }
    { sub(/\r$/, "") }
    /^[^ #]/ { end_job(); job = ""; in_jobs = ($0 ~ /^jobs:/) }
    in_jobs && /^  [A-Za-z0-9_-]+:/ { end_job(); job = $1; sub(/:$/, "", job) }
    /^    timeout-minutes: [0-9]+ *$/ { limit = 1 }
    /^      - / { end_step() }
    /uses: actions\/checkout@/ { checkout = 1 }
    /^          persist-credentials: false *$/ { safe = 1 }
    END { end_job() }
  ' "$1"
}

expect() { # what the test shows, expected text, file
  [ "$(problems "$3")" = "$2" ] || { echo "workflows FAIL: $1: $(problems "$3")"; exit 1; }
}

for file in "$ROOT"/.github/workflows/*.yml; do
  expect "$(basename "$file")" "" "$file"
  sed '0,/^    timeout-minutes:/{/^    timeout-minutes:/d}' "$file" > "$TMP/limit.yml"
  problems "$TMP/limit.yml" | grep -q "no time limit" || { echo "workflows FAIL: a missing limit is not found"; exit 1; }
  sed '0,/persist-credentials:/{/persist-credentials:/d}' "$file" > "$TMP/token.yml"
  problems "$TMP/token.yml" | grep -q "keeps the token" || { echo "workflows FAIL: a kept token is not found"; exit 1; }
done
echo "workflows PASS"
