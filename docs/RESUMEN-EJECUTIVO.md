# FasterFy — Resumen Ejecutivo del Proyecto

> Documento de vista rápida para entender el estado actual, arquitectura y próximos pasos del proyecto.
> Última actualización: v1.3.0 (22 de diciembre de 2026).

## 🎯 Visión del Producto

**FasterFy** es un plugin de WordPress para optimización automática de medios con IA multimodal.

- **Conversión de formatos**: JPG → WebP/AVIF, compresión PNG, sanitización SVG
- **IA generativa**: Alt text, títulos SEO, descripciones y renombrado semántico
- **Arquitectura no destructiva**: Respaldo automático + rollback con 1 clic
- **Procesamiento por lotes**: Interfaz SPA moderna, sin dependencia de WP-Cron

## 📊 Estado del Proyecto

### Versión Actual: **1.3.0**

**Completado (100% funcional):**
- ✅ Motor de conversión WebP/AVIF con compresión PNG real (PNG_ALL_FILTERS)
- ✅ Integración IA multimodal (compatible OpenAI/Gemini/Anthropic)
- ✅ Sistema de colas con reintentos y throttling
- ✅ Panel SPA con identidad visual FasterFy (#1F1F1F / #33EE33)
- ✅ Dashboard de rendimiento: KPIs, gráficos animados, comparativas
- ✅ Selección múltiple y acciones masivas unificadas
- ✅ Vistas: lista, cuadrícula y detalle por imagen
- ✅ Interfaz Simple/Avanzada
- ✅ Versión gratuita y versión Pro desde el mismo código
- ✅ Inglés como idioma base y español
- ✅ Sistema de rollback no destructivo
- ✅ Lock de concurrencia + presupuesto de tiempo
- ✅ Kit legal SaaS (Términos, Privacidad, divulgación IA) en EN + ES

**En producción del cliente:**
- Plugin probado en sitios reales con bibliotecas de cientos de imágenes
- IA configurada con Google Gemini (capa gratuita) via endpoint OpenAI-compatible

## 🏗️ Arquitectura Técnica

### Stack
- **Backend**: PHP 8+, PSR-4 autoloading propio
- **Frontend**: SPA vanilla JavaScript (sin frameworks de build)
- **Imagen**: Imagick (preferido) / GD (fallback)
- **IA**: Proveedor abstracción (implementado: OpenAI-compatible)
- **BD**: Tablas propias + postmeta de WordPress

### Componentes Clave
```
includes/
├── Core.php              # Contenedor de servicios y arranque
├── Settings.php          # Opciones (cifra API key)
├── Logger.php            # Logging en tabla propia
├── Processors/           # Motor de imagen (JPEG/PNG/SVG)
├── Media/                # Escáner, respaldos, interceptor
├── Queue/                # Sistema de colas (conducido por navegador)
├── AI/                   # Manager, providers, moderación
├── Rest/                 # API REST fasterfy/v1
└── Admin/                # Panel de administración
```

### Decisiones de Diseño

1. **IA lee JPEG, no AVIF**: Los modelos de visión no soportan AVIF → se envía copia JPEG temporal
2. **Lotes vía navegador**: Fiable en cualquier hosting, no requiere WP-Cron
3. **No destructivo**: Original siempre respaldado antes de procesar
4. **Concurrencia controlada**: Lock con auto-expiración previene conflictos
5. **Presupuesto de tiempo**: ~20s por tick para evitar timeouts de PHP

## 💼 Modelo de Negocio

### Versión gratuita + Pro por suscripción anual

**Mercados objetivo:** Estados Unidos (principal) y América Latina (secundario).

| Plan | Precio al año (USD) | Sitios |
|---|---|---|
| Gratuita (WordPress.org) | $0 | Sin límite |
| Pro | $49 | 1 |
| Pro | $99 | 5 |
| Agency | $199 | 25 |

Los planes de pago incluyen la IA: 5.000, 15.000 y 40.000 imágenes al año. Freemius maneja cobros,
licencias y actualizaciones. Detalle en `docs/ESTRATEGIA-COMERCIAL.md`.

## 📋 Backlog Priorizado

### 🔴 Alta Prioridad (pre-lanzamiento)
1. **Conectar Freemius** (ID del producto y clave pública)
2. **Publicar documentación legal final** (revisar con abogado)
3. **Enviar la versión gratuita a WordPress.org**

### 🟡 Media Prioridad (producto)
- Informe de ahorro descargable (CSV/PDF)
- Reset de reintentos de IA desde UI
- "Seleccionar todo (página)" en galería
- "Revertir todo" global con confirmación
- Integración real PageSpeed/Core Web Vitals

### 🟢 Baja Prioridad (endurecimiento técnico)
- Backoff exponencial ante 429 de IA
- Cachear conteos del escáner (bibliotecas grandes)
- Guardas de memoria para imágenes enormes
- Auto-purga de respaldos + chequeo de disco
- Refresco automático del nonce en lotes largos
- Detección de plugins en conflicto
- Soporte/validación de Multisite

## 🛡️ Resiliencia y Escalabilidad

**Mitigaciones implementadas:**
- ✅ Lock de concurrencia con auto-expiración
- ✅ Presupuesto de tiempo por tick (~20s)
- ✅ Reintentos automáticos (hasta 3) para IA
- ✅ Throttling configurable
- ✅ Liberación de memoria por imagen
- ✅ Captura de errores por ítem (no rompe el lote)

**Escenarios cubiertos:**
- Timeouts de PHP (max_execution_time)
- Concurrencia (dos pestañas/procesos a la vez)
- Rate limits de proveedores de IA (429)
- Imágenes corruptas o formatos raros
- Cierre de pestaña a mitad de lote

**Pendientes de implementar:**
- Backoff inteligente ante 429
- Cacheo de conteos (BD pesadas)
- Validación previa de memoria/dimensiones
- Gestión automática de espacio en disco

Ver detalles completos en `docs/RESILIENCE.md`.

## 📚 Documentación del Proyecto

### Archivos Clave

| Archivo | Propósito |
|---------|-----------|
| `CONTEXT.md` | Arquitectura, decisiones, negocio, backlog completo |
| `docs/PROGRESS.md` | Historial de versiones y estado funcional |
| `docs/RESILIENCE.md` | Escenarios de fallo y plan de prevención |
| `docs/RESUMEN-EJECUTIVO.md` | Este documento (vista rápida) |
| `readme.txt` | Changelog detallado y descripción para WordPress.org |
| `legal/` | Plantillas legales (Términos, Privacidad, IA) EN + ES |
| `landing/HANDOFF.md` | Contexto de la landing page (sesión paralela) |

### Changelog Reciente (v1.0.10 → v1.0.17)

**v1.0.10** — Compresión PNG real (PNG_ALL_FILTERS)  
**v1.0.11** — IA lee JPEG en lugar de AVIF  
**v1.0.12** — Acciones masivas unificadas (selección múltiple)  
**v1.0.13** — Identidad visual FasterFy (#1F1F1F / #33EE33)  
**v1.0.14** — Panel a pantalla completa (100vh, sin doble scroll)  
**v1.0.15** — Corrección de hovers y bordes  
**v1.0.16** — Vista de detalle por imagen, orden por tipo  
**v1.0.17** — Dashboard de rendimiento rediseñado (KPIs, donut, comparativas)

## 🔄 Cómo Retomar el Proyecto

El proyecto es **portable** y no depende de la memoria del chat.

**Para continuar en una nueva sesión:**
1. Conectar/clonar repo `EslenderE3/FasterFy-Plugin`
2. Leer en orden:
   - `docs/RESUMEN-EJECUTIVO.md` (este archivo)
   - `CONTEXT.md` (arquitectura detallada)
   - `docs/PROGRESS.md` (estado funcional)
3. Continuar desarrollo según prioridades del backlog

**Trabajo en paralelo:**
- Sesión del **plugin**: raíz + `includes/` + `admin/` + `docs/` + `legal/`
- Sesión de la **landing**: solo carpeta `landing/`
- Coordinación: hacer `pull` antes de cambios grandes

## 🎓 Aprendizajes Clave del Proyecto

1. **IA multimodal tiene limitaciones**: No todos los modelos soportan todos los formatos (ej: AVIF)
2. **WordPress hosting es heterogéneo**: Diseñar para el denominador común (timeouts cortos, memoria limitada)
3. **Legal es crítico en SaaS**: Preparar desde el inicio, no al final
4. **Internacionalización no es opcional**: Mercado principal requiere inglés
5. **Lotes vía navegador > WP-Cron**: Más fiable, funciona en todos los hostings
6. **No destructivo da confianza**: Los usuarios valoran poder revertir

## 📞 Próximos Pasos Inmediatos

1. Crear el producto y los planes en Freemius y conectarlos (`docs/PUBLICAR.md`).
2. Probar una compra y una licencia reales antes de publicar Pro.
3. Definir la oferta de fundador para la lista de espera.
