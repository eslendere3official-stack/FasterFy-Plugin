# Servicio de IA incluida

Pone la IA de los planes de pago de FasterFy, para que el cliente no tenga que
conseguir una clave. Es un [Cloudflare Worker](https://developers.cloudflare.com/workers/)
con una base de datos D1. No forma parte de los archivos instalables del plugin.

Por cada imagen:

1. El plugin envía una copia reducida, firmada con el secreto que Freemius dio a ese sitio.
2. El servicio comprueba la licencia en Freemius (la recuerda una hora).
3. Descuenta una imagen del cupo anual de la licencia, común a todos sus sitios.
4. Pide los textos a OpenAI y, si falla, a Google. Si fallan los dos, devuelve la imagen al cupo.

Guarda el número de licencia, su vencimiento, el secreto de cada sitio y cuántas
imágenes van. No guarda ni registra las imágenes ni los textos.

## Cupos

`IMAGES_PER_YEAR` en `wrangler.toml`, según los sitios que permite la licencia:
5.000 (1 sitio), 15.000 (5 sitios) y 40.000 (25 sitios). El cupo empieza de cero
cuando la licencia se renueva.

## Ponerlo en marcha (una sola vez)

Hace falta una cuenta de Cloudflare, una de OpenAI con saldo, una de Google AI
Studio con facturación y el producto creado en Freemius.

```bash
cd service
npx wrangler login
npx wrangler d1 create fasterfy-ai        # copia el database_id en wrangler.toml
npx wrangler d1 execute fasterfy-ai --remote --file schema.sql
npx wrangler secret put FREEMIUS_TOKEN    # Freemius → Settings → API & Keys
npx wrangler secret put OPENAI_KEY
npx wrangler secret put GOOGLE_KEY
npx wrangler deploy
```

Rellena `FREEMIUS_PRODUCT` en `wrangler.toml` antes del último paso. Después pon la
dirección del servicio en `FASTERFY_SERVICE_URL`, en `fasterfy.php`.

Pon un límite de gasto mensual en OpenAI y en Google: es el tope si algo se
descontrola.

## Pruebas

`npm test`, sin instalar nada (Node 22 o posterior).
