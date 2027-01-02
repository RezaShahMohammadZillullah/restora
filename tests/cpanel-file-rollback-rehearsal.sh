#!/usr/bin/env bash
set -euo pipefail
ROOT="$(mktemp -d)"
trap 'rm -rf "$ROOT"' EXIT
LIVE="$ROOT/restora"
mkdir -p "$LIVE/app" "$LIVE/public" "$LIVE/private/storage" "$LIVE/database"
printf 'release-before\\n' > "$LIVE/app/release.txt"
printf 'index-before\\n' > "$LIVE/public/index.php"
printf 'private-config-before\\n' > "$LIVE/private/config.php"
printf 'stored-data-before\\n' > "$LIVE/private/storage/marker.txt"
printf 'schema-before\\n' > "$LIVE/database/schema.sql"
(
  cd "$ROOT"
  zip -qr restora-pre-release.zip restora
)
# Simulate a failed release that changed code, private config and runtime files.
printf 'release-after\\n' > "$LIVE/app/release.txt"
printf 'private-config-after\\n' > "$LIVE/private/config.php"
printf 'new-data\\n' > "$LIVE/private/storage/new.txt"
mv "$LIVE" "$ROOT/restora.failed"
mkdir "$LIVE"
unzip -q "$ROOT/restora-pre-release.zip" -d "$ROOT"
for expected in \
  'release-before' \
  'index-before' \
  'private-config-before' \
  'stored-data-before' \
  'schema-before'; do
  case "$expected" in
    release-before) file="$LIVE/app/release.txt" ;;
    index-before) file="$LIVE/public/index.php" ;;
    private-config-before) file="$LIVE/private/config.php" ;;
    stored-data-before) file="$LIVE/private/storage/marker.txt" ;;
    schema-before) file="$LIVE/database/schema.sql" ;;
  esac
  grep -Fxq "$expected" "$file" || { echo "Rollback rehearsal failed: $file" >&2; exit 1; }
done
test ! -e "$LIVE/private/storage/new.txt"
echo "cPanel file rollback rehearsal passed."
