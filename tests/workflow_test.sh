#!/usr/bin/env bash
# Every CI job has a time limit, no checkout keeps the access token, and the job "all-checks"
# waits for every other job of its file. A release is published only after every check, by a job that
# runs nothing of this repository.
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

# Prints what is wrong with a release: the one job that may write must wait for every other job, and
# get only files that were built before. Each other job may only read.
unsafe_release() {
  awk '
    function end_job() { if (job != "" && writes) { writers++; writer = job; if (code) print job ": may write and uses the repository or an unknown command"; needed = list } writes = code = 0; list = "" }
    { sub(/\r$/, "") }
    /^[^ #]/ { end_job(); job = ""; in_jobs = ($0 ~ /^jobs:/); in_rights = ($0 ~ /^permissions:/) }
    in_rights && /write/ { print "every job may write" }
    in_jobs && /^  [A-Za-z0-9_-]+:/ { end_job(); job = $1; sub(/:$/, "", job); jobs[job] = 1 }
    /^    needs:/ { list = $0; gsub(/^    needs:|[\[\],]/, " ", list) }
    /^    [a-z-]+:/ { job_rights = ($1 == "permissions:") }
    job_rights && /write/ { writes = 1 }
    /^      - uses: / && !/actions\/download-artifact@/ { code = 1 }
    /^        uses: / && !/actions\/download-artifact@/ { code = 1 }
    /^(      - |        )run:/ && (!/run: gh release create / || /[;&|`]|\$\(/) { code = 1 }
    /release_evidence\.py --root / { evidence = 1 }
    /build_release\.sh/ && !/bash -n/ && !evidence { early = 1 }
    /php -l$/ { syntax = 1 }
    /php tests\/unit\/run\.php/ { unit = 1 }
    END {
      end_job()
      if (writers != 1) print "jobs that may write: " writers + 0
      n = split(needed, names, " "); for (i = 1; i <= n; i++) waits[names[i]] = 1
      for (j in jobs) if (j != writer && !(j in waits)) print "does not wait for " j
      if (!syntax) print "no syntax check"
      if (!unit) print "no unit tests"
      if (!evidence || early) print "builds without asking for the slow tests"
    }
  ' "$1"
}

php_versions() { sed -n 's/^ *php: *\(\[.*\]\).*/\1/p' "$1"; }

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

release="$ROOT/.github/workflows/release.yml"
[ -z "$(unsafe_release "$release")" ] || { echo "workflows FAIL: release: $(unsafe_release "$release")"; exit 1; }
[ -n "$(php_versions "$release")" ] && [ "$(php_versions "$release")" = "$(php_versions "$ci")" ] \
  || { echo "workflows FAIL: the release is not checked with the PHP versions of php-ci"; exit 1; }
spoiled() { # expected finding, sed command that takes a protection out
  sed "$2" "$release" > "$TMP/release.yml"
  cmp -s "$release" "$TMP/release.yml" && { echo "workflows FAIL: nothing was changed by: $2"; exit 1; }
  unsafe_release "$TMP/release.yml" | grep -q "$1" || { echo "workflows FAIL: not found: $1"; exit 1; }
}
spoiled "no syntax check" '/php -l$/d'
spoiled "no unit tests" '/php tests\/unit\/run\.php/d'
spoiled "without asking for the slow tests" '/release_evidence\.py --root/d'
spoiled "jobs that may write: 2" '0,/^    runs-on: /s//    permissions: {contents: write}\n    runs-on: /'
spoiled "jobs that may write: 2" '0,/^    runs-on: /s//    permissions:\n      contents: "write"\n    runs-on: /'
spoiled "does not wait for check" 's/needs: \[check, build\]/needs: [build]/'
spoiled "may write and uses" 's/- run: gh release create/- run: bash scripts\/build_release.sh; gh release create/'
spoiled "may write and uses" 's/\(- run: gh release create .*\)/\1 \&\& php tests.php/'
spoiled "may write and uses" 's/uses: actions\/download-artifact@/uses: actions\/checkout@/'
spoiled "every job may write" '0,/contents: read/s//contents: write/'
spoiled "jobs that may write: 2" '0,/^    runs-on: /s//    permissions: write-all\n    runs-on: /'
echo "workflows PASS"
