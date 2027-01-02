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

# Never package production secrets, runtime data, logs, or repository metadata.
rm -f "$STAGE/restora/app/config.php"
rm -rf "$STAGE/restora/storage" "$STAGE/restora/dist" "$STAGE/restora/.git"
find "$STAGE/restora" -type f \( -name '*.log' -o -name '*.sql.gz' -o -name '.env' \) -delete

PACKAGE="$OUT/restora-$VERSION-cpanel.zip"
(
  cd "$STAGE"
  zip -qr "$PACKAGE" restora
)
unzip -t "$PACKAGE"
CONTENTS="$(unzip -Z1 "$PACKAGE")"
for required in restora/public/install.php restora/app/bootstrap.php restora/database/schema.sql restora/cpanel/INSTALL.txt restora/cpanel/RESTORE.txt; do
  grep -Fxq "$required" <<<"$CONTENTS" || { echo "Missing required package file: $required" >&2; exit 1; }
done
if grep -Eq '(^|/)(private/config\.php|storage/|\.env$|\.git/)' <<<"$CONTENTS"; then
  echo "Sensitive or runtime content found in package." >&2
  exit 1
fi
(
  cd "$OUT"
  sha256sum "$(basename "$PACKAGE")" > "$(basename "$PACKAGE").sha256"
)
printf 'Built and checked %s\n' "$PACKAGE"
