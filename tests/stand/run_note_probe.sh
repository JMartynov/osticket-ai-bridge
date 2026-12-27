#!/usr/bin/env bash
# SPDX-License-Identifier: GPL-2.0-only
# Runs note_probe.php in a running local stand of adapter-osticket (docker/stand.py up <version>).
set -euo pipefail
version="${1:?usage: run_note_probe.sh <version, for example 1.18.5>}"
container="saf-ost-${version//./-}-osticket-1"
docker exec -i "$container" php < "$(dirname "$0")/note_probe.php"
