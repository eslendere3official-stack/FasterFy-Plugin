#!/usr/bin/env bash
# Crea dist/fasterfy.zip con lo que necesita WordPress y nada más.
set -euo pipefail
cd "$(dirname "$0")/.."
rm -rf dist && mkdir -p dist/fasterfy
cp -r admin includes languages fasterfy.php uninstall.php readme.txt CHANGELOG.md dist/fasterfy/
find dist/fasterfy -name '.*' -type f -delete
( cd dist && zip -qrX fasterfy.zip fasterfy && rm -r fasterfy )
echo "dist/fasterfy.zip"
