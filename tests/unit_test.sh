#!/usr/bin/env bash
# The unit tests, with PHP of this computer or else in Docker. The folder is mounted read-only.
set -euo pipefail
cd "$(dirname "$0")/.."
if command -v php >/dev/null 2>&1; then
  exec php tests/unit/run.php
fi
folder="$(pwd -W 2>/dev/null || pwd)"  # Git Bash: Docker needs a Windows path
MSYS_NO_PATHCONV=1 exec docker run --rm --network none -v "$folder:/bridge:ro" -w /bridge php:8.2-cli php tests/unit/run.php
