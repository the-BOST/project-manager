#!/usr/bin/env bash
# Vérifie (php -l + tests) puis construit dist/gestion-projet-vX.Y.Z.zip.
# Variable PHP pour choisir l'interpréteur (ex. PHP="php -d extension=…/pdo_sqlite.so").
set -euo pipefail
cd "$(dirname "$0")"
PHP=${PHP:-php}
VERSION=$(tr -d '[:space:]' < VERSION)

echo "== php -l"
find public src bin tests -name '*.php' -print0 | while IFS= read -r -d '' f; do
  $PHP -l "$f" > /dev/null || { echo "Erreur de syntaxe : $f"; exit 1; }
done

echo "== tests"
$PHP tests/run.php

echo "== zip"
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/gestion-projet/data" dist
cp -a public src bin migrations docs examples tests install.sh make-release.sh VERSION "$tmp/gestion-projet/"
touch "$tmp/gestion-projet/data/.keep"
find "$tmp" \( -name '*.sqlite' -o -name '*.sqlite-wal' -o -name '*.sqlite-shm' -o -name '.git' \) -prune -exec rm -rf {} +
out="dist/gestion-projet-v$VERSION.zip"
rm -f "$out"
(cd "$tmp" && zip -qr - gestion-projet) > "$out"
echo "OK : $out"
