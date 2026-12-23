# FasterFy — Estrategia Comercial y Precios

> **Punto de restauración comercial.** Si retomas este proyecto desde otra
> cuenta o sesión de Kiro, lee este archivo para entender la estrategia de
> negocio, el modelo de precios y el plan de salida al mercado sin depender
> de la memoria del chat. Complementa a `CONTEXT.md` (arquitectura + negocio
> a alto nivel) y a `landing/` (implementación de la landing de pre-lanzamiento).
>
> Última actualización: 22 de diciembre de 2026.

---

## 1. Resumen ejecutivo

FasterFy es un plugin de WordPress que combina **optimización técnica de
imágenes** (WebP/AVIF, compresión PNG, sanitización SVG) con **generación de
metadatos SEO/accesibilidad vía IA multimodal** (alt text, títulos,
descripciones, renombrado semántico), todo con **arquitectura no destructiva**
(respaldo + rollback en 1 clic).

Estrategia decidida: **versión gratuita en WordPress.org** y **FasterFy Pro por
suscripción anual**, vendida con Freemius. Pro cobra por funciones y número de
sitios. No hay créditos de IA: cada cliente conecta la clave de su propio
proveedor y le paga a él. Mercado primario: **Estados Unidos**. Mercado
secundario: **LATAM**.

---

## 2. Análisis de mercado y competencia

No existe un competidor que haga exactamente lo mismo (optimización +
metadatos IA + rollback en un solo plugin). Los competidores están divididos
en dos categorías, y FasterFy se posiciona como el punto medio entre ambas:

### 2a. Optimización técnica de imágenes (sin IA)
- **ShortPixel** — plan gratuito (100 imágenes/mes) y plan "Unlimited" a
  **$9.99/mes** (o $99.90/año); también vende créditos de un solo pago que no
  caducan, útiles para librerías grandes de una sola vez.
  ([shortpixel.com/pricing](https://shortpixel.com/pricing), [shortpixel.com/blog](https://shortpixel.com/blog/all-you-can-optimize-new-unlimited-plan-pricing-structure-changes/))
- **Imagify** — gratis hasta 20MB/mes; plan "Growth" ~$4.99–5.99/mes; plan
  "Infinite"/ilimitado ~$9.99/mes.
  ([imagify.io/pricing](https://imagify.io/pricing/), [wordpress.org/plugins/imagify](https://wordpress.org/plugins/imagify/))
- **WP Smush Pro (WPMU DEV)** — desde ~$15/mes (facturado anual, con
  descuentos agresivos el primer año); incluye CDN y backup, planes escalan
  hasta ~$50/mes con más sitios y almacenamiento.
  ([wpmudev.com/project/wp-smush-pro](http://wpmudev.com/project/wp-smush-pro))

**Conclusión**: la optimización técnica "pura" tiene un techo de precio bajo
(~$5–10/mes) porque es un commodity. Smush cobra más ($15–50) pero lo justifica
con CDN + backup + multisite, no con la optimización en sí.

### 2b. Alt text / SEO generado por IA (sin optimización de imagen)
- **AltText.ai** — planes desde ~$5/mes hasta $19+/mes según créditos
  (1 crédito = 1 imagen procesada); plugin gratuito con 25 créditos de regalo.
  ([alttext.ai/pricing](https://alttext.ai/pricing), [alttext.ai/solutions/wordpress](https://alttext.ai/solutions/wordpress))

**Conclusión**: el mercado ya paga $5–19/mes **solo por texto generado por IA**,
sin ningún tipo de optimización de imagen.

### 2c. Dónde queda FasterFy
FasterFy vende **ambas cosas en un solo plugin, con rollback no destructivo**
como diferenciador de confianza (ningún competidor lo ofrece con la misma
fuerza). Comprar por separado un optimizador (~$10/mes) + una herramienta de
alt text (~$15/mes) costaría **~$25/mes**. FasterFy Pro cuesta $49 al año por
sitio, más lo que el cliente consuma en su proveedor de IA.

### 2d. Revisión del 22 de diciembre de 2026
- **Media File Renamer Pro** (renombrado de archivos): $39, $49 y $59 al año
  para 1, 5 y 20 sitios. Es la referencia más cercana al modelo de FasterFy.
  ([meowapps.com](https://meowapps.com/products/media-file-renamer-pro/))
- **Imagify**: Growth a $5.99/mes ($4.99 con pago anual) e Infinite a $11.99/mes
  ($9.99 con pago anual). ([imagify.io/pricing](https://imagify.io/pricing/))
- **AltText.ai**: de $5 a $229 al mes, por créditos.
  ([alttext.ai/pricing](https://alttext.ai/pricing))

---

## 3. Propuesta de valor (mensaje comercial)

- **"Deja de optimizar imágenes de WordPress a mano."** Un solo plugin
  convierte, comprime y describe (SEO + accesibilidad) toda la biblioteca de
  medios automáticamente.
- **Sin riesgo**: todo cambio es reversible con 1 clic (nadie más lo ofrece
  con este nivel de simplicidad).
- **Funciona en cualquier hosting**: lotes conducidos por el navegador, sin
  depender de WP-Cron ni de servidores dedicados.
- **Doble ahorro**: rendimiento (Core Web Vitals, hosting) + tiempo humano
  (SEO/accesibilidad automatizada) + cumplimiento (WCAG/ADA en EE.UU., un
  argumento de venta fuerte para agencias que atienden clientes en EE.UU.).

---

## 4. Segmentos de cliente (ICP)

| Segmento | Necesidad principal | Plan objetivo |
|---|---|---|
| **Blogs/creadores individuales** | Optimizar sin saber de tecnología | Gratuita |
| **PyMEs / e-commerce (WooCommerce)** | Velocidad de sitio + SEO de producto | Pro (1 o 5 sitios) |
| **Agencias / freelancers** | Gestionar decenas de sitios de clientes | Agency |
| **Sitios con foco en accesibilidad/cumplimiento (EE.UU.)** | Alt text WCAG/ADA a escala | Pro / Agency |

---

## 5. Precios (decididos el 22 de diciembre de 2026)

| Plan | Precio al año (USD) | Sitios | Para quién |
|---|---|---|---|
| **Gratuita** | $0 | Sin límite | Sitios personales y para conocer el producto |
| **Pro** | $49 | 1 | Sitios profesionales y PyMEs |
| **Pro** | $99 | 5 | Quien lleva varios sitios |
| **Agency** | $199 | 25 | Agencias y freelancers |

Los tres planes de pago tienen las mismas funciones; solo cambia el número de sitios.

### Funciones

| Función | Gratuita | Pro y Agency |
|---|---|---|
| Conversión WebP/AVIF y compresión PNG en toda la biblioteca y al subir | ✅ | ✅ |
| Sanitización SVG | ✅ | ✅ |
| Rollback no destructivo | ✅ | ✅ |
| Textos con IA en las imágenes que se elijan | ✅ | ✅ |
| Textos con IA en toda la biblioteca y al subir | ❌ | ✅ |
| Renombrado semántico | ❌ | ✅ |
| Moderación, exclusiones y temperatura | ❌ | ✅ |

WordPress.org no permite cuotas ni funciones bloqueadas en la versión gratuita
(directriz 5), así que el código de Pro no va dentro de ella. Ver `docs/PUBLICAR.md`.

### Oferta de fundador (pendiente de decidir)
La landing promete un precio especial de lanzamiento a la lista de espera. Falta
decidir de cuánto es y si se mantiene en las renovaciones. Hay que fijarlo antes
de escribirle a la lista.

### Precios por región (LATAM)
El precio de lista es en USD. Un descuento por poder de compra se puede evaluar
más adelante; no es prioritario para el lanzamiento.

---

## 6. Costos

- **IA**: incluida en los planes de pago (decidido el 23 de diciembre de 2026). Cupo
  anual: 5.000 imágenes (1 sitio), 15.000 (5 sitios) y 40.000 (25 sitios). Costo estimado
  por cada 1.000 imágenes: $0.35 con OpenAI (gpt-6-luna) y $1.15 con Google (Gemini
  Flash-Lite, de respaldo). En el peor caso, un cliente que agote su cupo cuesta unos $6,
  $17 o $46 al año. La versión gratuita usa la clave del cliente.
- **Servidor de la IA**: $5 al mes en Cloudflare (`service/`).
- **Freemius**: 6.1% (3.8% de base más 2.3% por ser WordPress) + $0.50 por venta,
  más la comisión de la pasarela de pago, sin costo mensual
  ([freemius.com/wordpress/pricing](https://freemius.com/wordpress/pricing/)).

| Precio | Queda tras Freemius | Queda aprox. con una pasarela del 3.5% (supuesto) |
|---|---|---|
| $49 | $45.51 | $43.80 |
| $99 | $92.46 | $89.00 |
| $199 | $186.36 | $179.40 |

El soporte es el costo principal que queda por medir. Los montos no incluyen los
impuestos sobre la renta del dueño.

---

## 7. Estrategia de salida al mercado (Go-to-Market)

### Fase 0 — Pre-lanzamiento (EN CURSO)
- Landing de captura de waitlist ya construida (`landing/`). No muestra precios en esta fase.
- Objetivo: acumular lista de espera + validar interés antes de invertir en
  licenciamiento.

### Fase 1 — Lanzamiento de la versión gratuita en WordPress.org
- Publicar la versión gratuita en el directorio oficial → canal de
  adquisición gratuito más importante para plugins de WordPress (descubrimiento
  orgánico, reseñas, SEO del propio directorio).
- Objetivo de esta fase: **instalaciones y reseñas**, no ingresos.

### Fase 2 — Venta de Pro y Agency
- Conectar Freemius (sección 8) y publicar los planes de la sección 5.
- Presentar Pro dentro del panel sin bloquear nada de la versión gratuita.
- Email a la waitlist con la oferta de fundador.

### Fase 3 — Canal de agencias
- Programa de afiliados/referidos para agencias (comisión recurrente por
  cliente Agency referido).
- Presencia en foros/comunidades de agencias WordPress (Facebook groups,
  WPMRR, Advanced WordPress).

### Fase 4 — Contenido y SEO
- Comparativas directas: "FasterFy vs Smush", "FasterFy vs ShortPixel",
  "Cómo cumplir WCAG/ADA con alt text automático" — apuntando a EE.UU.
  (cumplimiento de accesibilidad es un tema legal activo allí).
- Casos de uso con métricas reales (Core Web Vitals antes/después) usando el
  propio dashboard de rendimiento del plugin como prueba social.

### Fase 5 — Adquisición pagada (opcional, post-validación)
- Google Ads sobre términos de intención alta ("webp converter wordpress",
  "alt text generator plugin").
- Solo después de confirmar LTV/CAC positivo con canales orgánicos.

---

## 8. Plataforma de licencias y cobro: Freemius (decidido)

Freemius maneja licencias, pagos, suscripciones y actualizaciones, y actúa como
*Merchant of Record*: calcula, cobra y declara el impuesto a las ventas y el IVA
en las jurisdicciones donde opera
([freemius.com/tax-compliance](https://freemius.com/tax-compliance/)).

Se descartó Lemon Squeezy porque cierra el 31 de marzo de 2027
([aviso oficial](https://www.lemonsqueezy.com/blog/2026-update)).

El plugin ya está preparado. Faltan el ID del producto y la clave pública; los
pasos están en `docs/PUBLICAR.md`.

---

## 9. Backlog comercial (pendiente, priorizado)

### 🔴 Bloqueante para vender
1. Crear el producto y los planes en Freemius y conectarlos (`docs/PUBLICAR.md`).
2. Revisar Términos/Privacidad con abogado antes de publicar (`legal/`).
3. Definir la oferta de fundador (sección 5).
4. Definir la política de reembolso y cancelación.

### 🟡 Importante, no bloqueante
5. Página de comparación vs. competidores (contenido de Fase 4).
6. Programa de afiliados para agencias.
7. Descuento regional LATAM (PPP) vía cupones.

### 🟢 Deseable
8. Contador social en la landing, solo con cifras reales.
9. Integración con CRM/email marketing con doble opt-in (ya en backlog de `landing/HANDOFF.md`).

---

## 10. Cómo queda constatada esta estrategia en el repositorio

- **Este archivo** (`docs/ESTRATEGIA-COMERCIAL.md`) es la fuente única de
  verdad de precios y estrategia comercial.
- Enlazado desde `CONTEXT.md` (sección de modelo de negocio), `README.md`
  (sección "Business Model") y `DOCUMENTACION.md` (índice maestro).
- La landing no muestra precios durante el pre-lanzamiento. Cuando los muestre,
  deben coincidir con la sección 5 y con los planes de Freemius.
- Cualquier cambio a esta estrategia debe registrarse aquí y, si aplica, en
  `docs/PROGRESS.md` (historial) para mantener trazabilidad.

## 11. Cómo retomar esto desde otra cuenta/sesión de Kiro

1. Asegura acceso al repo `EslenderE3/FasterFy-Plugin`.
2. Lee, en este orden: `docs/RESUMEN-EJECUTIVO.md` → `CONTEXT.md` →
   **este archivo** → `landing/HANDOFF.md`.
3. Pide: *"Lee docs/ESTRATEGIA-COMERCIAL.md y ayúdame a [avanzar la
   integración de licencias / ajustar precios / preparar el lanzamiento]"*.

---

## Fuentes consultadas (julio de 2026; revisión en diciembre de 2026)

- ShortPixel — planes y precios: [shortpixel.com/pricing](https://shortpixel.com/pricing) · [shortpixel.com/blog (comparativa de costos)](https://shortpixel.com/blog/cost-comparison-image-optimization/)
- Imagify — planes y precios: [imagify.io/pricing](https://imagify.io/pricing/) · [wordpress.org/plugins/imagify](https://wordpress.org/plugins/imagify/)
- WP Smush Pro (WPMU DEV) — planes y precios: [wpmudev.com/project/wp-smush-pro](http://wpmudev.com/project/wp-smush-pro)
- AltText.ai — planes y precios: [alttext.ai/pricing](https://alttext.ai/pricing) · [alttext.ai/solutions/wordpress](https://alttext.ai/solutions/wordpress)

*Nota: contenido de estas fuentes fue reformulado y resumido; no se reproduce
texto textual más allá de cifras de precio públicas.*
