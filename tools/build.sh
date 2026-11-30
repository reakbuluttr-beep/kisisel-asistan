#!/usr/bin/env bash
# Kurulum/güncelleme paketi üretir: dist/vexa-asistan-vX.Y.Z.zip
# Aynı zip hem ilk kurulumda hostinge açılır hem de uygulama içinden güncelleme olarak yüklenir.
set -euo pipefail
cd "$(dirname "$0")/.."
VERSION=$(sed -n "s/^return '\([0-9.]*\)';/\1/p" app/version.php)
[ -n "$VERSION" ] || { echo "Sürüm okunamadı"; exit 1; }
# service worker sürümünü eşitle (önbellek yenilensin)
sed -i "s/^const VERSION = '.*';/const VERSION = '$VERSION';/" sw.js
for f in $(git ls-files '*.php'); do php -l "$f" >/dev/null; done
mkdir -p dist
OUT="dist/vexa-asistan-v$VERSION.zip"
rm -f "$OUT"
STAGE=$(mktemp -d)
git ls-files | grep -vE '^(tools/|\.gitignore$|README\.md$)' | while read -r f; do
  mkdir -p "$STAGE/$(dirname "$f")"; cp "$f" "$STAGE/$f"
done
cp sw.js "$STAGE/sw.js"
printf '{"app":"vexa-asistan","version":"%s"}\n' "$VERSION" > "$STAGE/vexa-package.json"
(cd "$STAGE" && zip -qr -X "$OLDPWD/$OUT" .)
rm -rf "$STAGE"
echo "$OUT"
