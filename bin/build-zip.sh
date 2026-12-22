#!/usr/bin/env bash
# Crea los dos archivos instalables:
#   dist/fasterfy.zip          versión gratuita (WordPress.org), sin el código Pro
#   dist/fasterfy-premium.zip  versión Pro, la que se sube a Freemius
set -euo pipefail
cd "$(dirname "$0")/.."
sdk_version=2.13.5
sdk=build/freemius-$sdk_version

rm -rf dist && mkdir -p dist/fasterfy-premium
cp -r admin includes languages fasterfy.php readme.txt CHANGELOG.md dist/fasterfy-premium/

# El SDK de Freemius solo hace falta cuando el producto está configurado.
if grep -q "FASTERFY_FREEMIUS_ID', ''" fasterfy.php; then
	echo "AVISO: falta el producto de Freemius en fasterfy.php. La versión Pro no pedirá licencia: no la publiques."
else
	if [ ! -f "$sdk/start.php" ]; then
		rm -rf "$sdk"
		git -c advice.detachedHead=false clone -q --depth 1 --branch "$sdk_version" https://github.com/Freemius/wordpress-sdk "$sdk"
	fi
	mkdir -p dist/fasterfy-premium/vendor/freemius
	cp -r "$sdk" dist/fasterfy-premium/vendor/freemius/wordpress-sdk
	rm -rf dist/fasterfy-premium/vendor/freemius/wordpress-sdk/{.git,.github}
fi
find dist -name '.*' -type f -delete

# Versión gratuita: todo menos lo que marca @fs_premium_only en fasterfy.php.
cp -r dist/fasterfy-premium dist/fasterfy
sed -n 's/^ \* @fs_premium_only //p' fasterfy.php | tr ',' '\n' | while read -r path; do
	rm -r "dist/fasterfy/${path#/}"
done

cd dist
for name in fasterfy fasterfy-premium; do
	zip -qrX "$name.zip" "$name" && rm -r "$name"
	echo "dist/$name.zip"
done
