#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT="${1:-$ROOT/dist}"
VERSION="$(git -C "$ROOT" rev-parse --short HEAD 2>/dev/null || printf 'source')"
mkdir -p "$OUT"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

mkdir -p "$STAGE/restora"
git -C "$ROOT" archive --format=tar HEAD | tar -xf - -C "$STAGE/restora"
mkdir -p "$STAGE/restora/cpanel"
cp "$ROOT/cpanel/INSTALL.txt" "$STAGE/restora/cpanel/INSTALL.txt"
cp "$ROOT/cpanel/RESTORE.txt" "$STAGE/restora/cpanel/RESTORE.txt"
cp "$ROOT/cpanel/backup.php" "$STAGE/restora/cpanel/backup.php"
cp "$ROOT/cpanel/restore.php" "$STAGE/restora/cpanel/restore.php"

# Do not package local config, runtime storage, test dumps, or repository metadata.
rm -f "$STAGE/restora/app/config.php"
rm -rf "$STAGE/restora/storage" "$STAGE/restora/dist" "$STAGE/restora/.git"
find "$STAGE/restora" -type f \( -name '*.log' -o -name '*.sql.gz' -o -name '.env' \) -delete

(
  cd "$STAGE"
  zip -qr "$OUT/restora-$VERSION-cpanel.zip" restora
)
unzip -t "$OUT/restora-$VERSION-cpanel.zip"
printf 'Built %s\n' "$OUT/restora-$VERSION-cpanel.zip"
