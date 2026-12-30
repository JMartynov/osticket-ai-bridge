#!/usr/bin/env bash
# Every CI job has a time limit, no checkout keeps the access token, and the job "all-checks"
# waits for every other job of its file.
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

# Prints the jobs that can fail while "all-checks" stays green.
left_out() {
  awk '
    { sub(/\r$/, "") }
    /^[^ #]/ { in_jobs = ($0 ~ /^jobs:/) }
    in_jobs && /^  [A-Za-z0-9_-]+:/ { job = $1; sub(/:$/, "", job); if (job != "all-checks") jobs[job] = 1 }
    job == "all-checks" && /^    needs: \[.*\] *$/ { list = $0; gsub(/.*\[|\].*|,/, " ", list); n = split(list, names, " "); for (i = 1; i <= n; i++) needed[names[i]] = 1 }
    job == "all-checks" && /^    if: always\(\) *$/ { always = 1 }
    job == "all-checks" && index($0, "| jq -e \047length > 0 and all(.[]; .result == \"success\")\047") { strict = 1 }
    END { if (!strict) print "all-checks: does not ask for success"; if (!always) print "all-checks: no always()"; for (j in jobs) if (!(j in needed)) print j }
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
ci="$ROOT/.github/workflows/php-ci.yml"
[ -z "$(left_out "$ci")" ] || { echo "workflows FAIL: all-checks leaves out: $(left_out "$ci")"; exit 1; }
sed 's/^    needs: \[lint, /    needs: [/' "$ci" > "$TMP/needs.yml"
[ "$(left_out "$TMP/needs.yml")" = "lint" ] || { echo "workflows FAIL: a job left out is not found"; exit 1; }
sed '/^    if: always()/d' "$ci" > "$TMP/always.yml"
left_out "$TMP/always.yml" | grep -q "no always" || { echo "workflows FAIL: a missing always() is not found"; exit 1; }
sed 's/== "success"/!= "failure"/' "$ci" > "$TMP/strict.yml"
left_out "$TMP/strict.yml" | grep -q "ask for success" || { echo "workflows FAIL: a loose result is not found"; exit 1; }
echo "workflows PASS"
