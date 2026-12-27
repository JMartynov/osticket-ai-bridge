#!/usr/bin/env bash
# Builds the release archive of the osTicket plugin (T-02, EC-02-03).
# dev-only/ and dot-files are always excluded; the GPL-2.0 LICENSE and README ship inside the archive.
# Writes <archive>.sha256, prints the checksum line to stderr and the archive path to stdout.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
OUT="${1:-$ROOT/dist}"
VERSION="$(sed -n "s/.*'version' => '\([^']*\)'.*/\1/p" "$ROOT/include/plugins/ai-bridge/plugin.php")"
[ -n "$VERSION" ] || { echo "cannot read version from plugin.php" >&2; exit 1; }
mkdir -p "$OUT"
OUT="$(cd "$OUT" && pwd)"
ARCHIVE="$OUT/ai-bridge-${VERSION}.tar.gz"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

cp -R "$ROOT/include/plugins/ai-bridge" "$STAGE/ai-bridge"
rm -rf "$STAGE/ai-bridge/dev-only"
find "$STAGE/ai-bridge" -name '.*' -prune -exec rm -rf {} +
cp "$ROOT/LICENSE" "$STAGE/ai-bridge/LICENSE"
cp "$ROOT/README.md" "$STAGE/ai-bridge/README.md"
tar -C "$STAGE" -czf "$ARCHIVE" ai-bridge

listing="$(tar -tzf "$ARCHIVE")"
if grep -q 'dev-only' <<<"$listing"; then
  echo "release contains dev-only/" >&2
  rm -f "$ARCHIVE"
  exit 1
fi
grep -qx 'ai-bridge/LICENSE' <<<"$listing" || { echo "release lacks LICENSE" >&2; rm -f "$ARCHIVE"; exit 1; }

( cd "$OUT" && sha256sum "$(basename "$ARCHIVE")" > "$(basename "$ARCHIVE").sha256" )
cat "$ARCHIVE.sha256" >&2
echo "$ARCHIVE"
