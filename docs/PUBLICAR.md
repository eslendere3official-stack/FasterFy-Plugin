# Publicar una versión

FasterFy sale de un solo código en dos archivos. `bin/build-zip.sh` crea los dos:

| Archivo | Para qué | Contenido |
|---|---|---|
| `dist/fasterfy.zip` | WordPress.org | Todo menos `includes/Pro/` y `admin/js/fasterfy-pro.js` |
| `dist/fasterfy-premium.zip` | Freemius | Todo |

Lo que se quita de la gratuita está en la línea `@fs_premium_only` de `fasterfy.php`.
Freemius usa esa misma línea para generar su propia versión gratuita.

## Qué incluye cada versión

| | Gratuita | Pro |
|---|---|---|
| Optimizar y revertir toda la biblioteca, y optimizar al subir | ✓ | ✓ |
| Textos con IA en las imágenes que se elijan | ✓ | ✓ |
| Textos con IA en toda la biblioteca y al subir | | ✓ |
| IA incluida, sin clave (5.000, 15.000 o 40.000 imágenes al año) | | ✓ |
| Renombrar archivos para SEO | | ✓ |
| Moderación de contenido, exclusiones y temperatura | | ✓ |

En la versión gratuita cada cliente usa su propia clave de IA, sin límites:
WordPress.org no permite cuotas ni funciones bloqueadas en la versión gratuita.

## Conectar Freemius (una sola vez)

1. En `fasterfy.php`, rellena `FASTERFY_FREEMIUS_ID` y `FASTERFY_FREEMIUS_PUBLIC_KEY`
   (`pk_…`). La clave secreta (`sk_…`) nunca va en el código.
2. En Freemius, el producto usa los identificadores `fasterfy` (gratuita) y
   `fasterfy-premium` (Pro), y estos planes con pago anual en dólares:

   | Plan | Licencia | Precio al año |
   |---|---|---|
   | Free | | $0 |
   | Pro | 1 sitio | $49 |
   | Pro | 5 sitios | $99 |
   | Agency | 25 sitios | $199 |

3. En `readme.txt`, añade Freemius a «External services».

## Encender la IA incluida (una sola vez)

Sigue `service/README.md` y pon la dirección del servicio en `FASTERFY_SERVICE_URL`, en
`fasterfy.php`. Mientras esté vacía, la Pro pide una clave de IA, igual que la gratuita.

Mientras falten esos datos, la versión Pro funciona **sin pedir licencia**. Sirve para
probar, no para publicar; `bin/build-zip.sh` lo avisa.

## Cada versión

1. Cambia la versión en `fasterfy.php` (dos veces) y en `readme.txt`, y anota los
   cambios en `readme.txt` y `CHANGELOG.md`.
2. Si cambiaste textos, ejecuta `bin/i18n.sh`.
3. Ejecuta `bin/build-zip.sh` y sube cada archivo a su sitio.
