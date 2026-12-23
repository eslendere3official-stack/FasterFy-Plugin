#!/usr/bin/env bash
# Actualiza las traducciones. Requiere WP-CLI (https://wp-cli.org).
# 1) Ejecútalo tras cambiar textos. 2) Traduce lo nuevo en el .po. 3) Repítelo.
set -euo pipefail
cd "$(dirname "$0")/.."
wp="${WP_CLI:-wp}"
"$wp" i18n make-pot . languages/fasterfy.pot --domain=fasterfy --slug=fasterfy --exclude=vendor,tests,landing,legal,docs,dist,build,service
"$wp" i18n update-po languages/fasterfy.pot languages
rm -f languages/*.json
"$wp" i18n make-mo languages
"$wp" i18n make-json languages
