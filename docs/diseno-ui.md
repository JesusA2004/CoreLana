# CoreLana — Sistema de diseño UI/UX

> Estado: especificación (fase de investigación). No hay código aún. Este documento manda sobre cualquier
> decisión visual en `resources/js` y en las futuras apps Expo. Idioma de UI: español (México).
> Stack fijo: Laravel 13 + Inertia v3 + Vue 3.5 `<script setup>` + TS estricto + Tailwind v4 + shadcn-vue
> (reka-ui) + @lucide/vue + vue-sonner + @vueuse/core + Vite. Mapas: MapLibre GL JS 6.x.

---

## 1. Principios de diseño

1. **El número es el héroe.** Montos, saldos, días de atraso y folios se leen antes que cualquier
   decoración. Cifras en numerales tabulares, alineadas a la derecha, con signo y moneda explícitos.
   Nada compite con el número: sin degradados, sin ilustraciones dentro de pantallas operativas.
2. **Densidad con jerarquía, no con ruido.** Los usuarios pasan 8–10 h en la app. Preferimos mostrar
   40 filas legibles a 10 tarjetas "bonitas". La jerarquía se logra con peso tipográfico, color de
   texto (3 niveles) y alineación — no con bordes, sombras ni cajas anidadas.
3. **Teclado primero, mouse bienvenido, toque contemplado.** Toda acción frecuente tiene atajo; la
   caja (POS) es operable sin mouse. Mobile (cobradores) es pulgar-primero con objetivos ≥ 44 px.
4. **El contexto siempre visible.** Empresa → sucursal → nodo → caja aparece fijo en la barra superior.
   Una operación financiera nunca ocurre en un contexto ambiguo. El color de acento del contexto (cinta
   de 2 px) cambia en ambientes no productivos (pruebas = ámbar) para evitar errores.
5. **Estados honestos.** Cada operación sensible expone su estado real: *borrador → enviando → procesado
   / rechazado / duplicado detectado*. Nunca mostramos "éxito" optimista para dinero. Optimismo
   solo para acciones reversibles y sin efecto contable (marcar favorito, ordenar columnas).
6. **Movimiento que explica, nunca que entretiene.** La animación indica origen, destino y causalidad
   (un panel sale del registro que lo abrió). Si no explica algo, no existe. En caja, cero esperas
   por animación.
7. **Una sola gramática.** Mismo patrón para filtrar, para ver detalle (panel lateral), para confirmar
   y para auditar en todos los módulos. Aprender Cartera = saber usar Tesorería.

### Por qué no se verá como plantilla de IA
- **Sidebar petróleo permanente** (derivado del fondo de la marca `#0f2a2e`) en modo claro y oscuro:
  identidad inmediata sin logotipo gigante. Las plantillas usan sidebar gris/blanco.
- **Neutros teñidos** hacia el teal (croma 0.004–0.025, matiz ~200), no grises puros `oklch(x 0 0)` de shadcn.
- **Tipografía con carácter técnico** (IBM Plex Sans + Plex Mono para claves/folios) en vez de Inter/Geist.
- **Sin tarjetas con sombra por defecto**: superficies planas separadas por filetes de 1 px y espaciado;
  la elevación se reserva para lo que flota (popovers, paneles, diálogos).
- **Sin gradientes violeta, sin glassmorphism, sin emojis, sin ilustraciones 3D, sin "hero" en
  pantallas internas.** El único gráfico decorativo permitido es el monograma CL.
- **Semántica financiera propia** (positivo/negativo/vencido/pendiente/revertido) en lugar de
  success/warning/error genéricos.
- Microdetalles que delatan diseño intencional: separador fino entre miles con `tnum`, códigos de
  cuenta contable en mono, fechas relativas con tooltip absoluto, folios copiables al clic.

---

## 2. Identidad visual

### 2.1 Marca
Monograma **"CL"** (C abierta + L) en teal `#5eead4` sobre petróleo `#0f2a2e`.
- Token `--marca` = `oklch(0.885 0.11 180)` (≈ `#7ef1dc`, ajuste perceptual del `#5eead4`) y
  `--marca-fondo` = `oklch(0.27 0.04 205)` (≈ `#082c30` / `#0f2a2e`).
- El teal brillante **solo** se usa sobre fondos oscuros (sidebar, modo oscuro, splash, recibo digital).
  En modo claro el primario es un teal profundo con contraste AA sobre blanco.
- Zona de respeto del monograma: 25 % de su lado. Tamaño mínimo 20 px (favicon 16 px versión simplificada).

### 2.2 Paleta (OKLCH, tokens para `@theme` de Tailwind v4)

Contrastes calculados con la fórmula WCAG 2.x convirtiendo OKLCH → sRGB. Fondo claro de referencia
`--background` = `oklch(0.985 0.004 195)` (#f7fbfb); tarjeta `#ffffff`. Fondo oscuro
`oklch(0.175 0.022 205)` (#041315); tarjeta oscura `oklch(0.21 0.024 205)`.

| Rol | Claro (OKLCH) | Hex aprox. | Contraste s/ fondo · tarjeta | Oscuro (OKLCH) | Hex aprox. | Contraste s/ fondo · tarjeta |
|---|---|---|---|---|---|---|
| `foreground` | 0.22 0.025 210 | #0b1e21 | 16.5 · 17.2 | 0.95 0.008 195 | #e9f0f0 | 16.4 · 15.3 |
| `muted-foreground` | 0.50 0.02 210 | #57676a | 5.7 · 6.0 | 0.72 0.018 200 | #98a8a9 | 7.7 · 7.2 |
| `primary` (teal) | 0.46 0.085 190 | #006762 | 6.5 · 6.8 | 0.86 0.11 180 | #76e9d4 | 12.9 · 12.0 |
| `positivo` (abono, ingreso, al corriente) | 0.50 0.13 150 | #137738 | 5.4 · 5.7 | 0.80 0.15 152 | #69d98d | 10.7 · 10.0 |
| `negativo` (cargo, egreso, faltante) | 0.53 0.19 25 | #c2272d | 5.6 · 5.8 | 0.74 0.15 22 | #fb817f | 7.7 · 7.2 |
| `vencido` (mora, atraso) | 0.52 0.20 15 | #c01242 | 5.9 · 6.1 | 0.72 0.17 12 | #fb7188 | 7.0 · 6.6 |
| `pendiente` (por autorizar, en tránsito) | 0.52 0.12 70 | #945a00 | 5.4 · 5.6 | 0.83 0.14 80 | #f7bc50 | 11.1 · 10.3 |
| `revertido` (cancelado, reversa contable) | 0.50 0.14 300 | #714ca6 | 6.1 · 6.4 | 0.76 0.11 300 | #bca1ed | 8.5 · 7.9 |
| `info` (neutro informativo, enlaces) | 0.52 0.14 250 | #116bb5 | 5.3 · 5.5 | 0.76 0.11 245 | #72b8f2 | 8.9 · 8.3 |

Todos ≥ 4.5:1 (texto normal AA). Texto sobre `primary`: claro `oklch(0.99 0 0)` → 6.6:1; oscuro
`oklch(0.22 0.04 205)` → 11.7:1.

**Superficies y bordes**

| Token | Claro | Oscuro | Nota |
|---|---|---|---|
| `background` | 0.985 0.004 195 | 0.175 0.022 205 | lienzo |
| `card` / `popover` | 1 0 0 | 0.21 0.024 205 | superficies |
| `muted` / `secondary` | 0.965 0.006 200 | 0.245 0.022 205 | fondos de fila seleccionada, chips |
| `border` | 0.90 0.008 200 | 0.30 0.02 205 | filetes decorativos (no requieren 3:1) |
| `input` | 0.62 0.015 205 | 0.48 0.02 205 | borde de controles: 3.6:1 (≥ 3:1 WCAG 1.4.11) |
| `ring` | = `primary` | = `primary` | foco, 2 px + offset 2 px |
| `sidebar` | 0.27 0.04 205 | 0.15 0.025 205 | **siempre petróleo** |
| `sidebar-foreground` | 0.93 0.01 195 (12.1:1) | igual | |
| `sidebar-muted` | 0.74 0.025 195 (6.5:1) | igual | etiquetas de grupo |
| `sidebar-primary` | = `--marca` (11.0:1) | igual | ítem activo + barra 3 px |
| `ambiente-pruebas` | 0.80 0.15 80 | igual | cinta superior en no-producción |

**Fondos tenues de estado** (para badges y filas): mismo matiz y croma/3, L = 0.96 (claro) o 0.27 (oscuro).
El texto del badge usa el color sólido del rol; el contraste se mantiene ≥ 4.5:1 porque el fondo tenue
es casi igual al lienzo.

**Reglas de semántica financiera**
- Positivo/negativo **nunca solo por color** (WCAG 1.4.1): siempre signo (`+` / `−` con U+2212) o
  columna Cargo/Abono. En contabilidad se usa convención contable: negativos entre paréntesis opcional
  por preferencia de usuario.
- `vencido` ≠ `negativo`: vencido es un **estado** (badge + ícono reloj), negativo es un **sentido** del
  importe. Un crédito vencido con saldo a favor se ve con badge vencido y monto neutro.
- `revertido`: monto tachado (`line-through`) + badge "Revertido" + enlace al movimiento de reversa.
- Brand teal ≠ positivo: positivo es verde matiz 150, la marca es matiz 180–190; la diferencia es
  perceptible y además el positivo siempre lleva signo.

**Paleta de gráficas** (categórica, 6 series, validada para daltonismo deuteranopia con separación de
luminosidad): teal 0.62 0.11 190 · azul 0.58 0.14 255 · ámbar 0.75 0.14 75 · uva 0.55 0.15 305 ·
salvia 0.68 0.08 140 · arcilla 0.60 0.12 40. Secuencial: rampa teal L 0.95→0.35. Divergente
(variaciones): negativo ↔ neutro 0.92 ↔ positivo. Reservar rojo/verde puros para semántica, nunca
como serie categórica.

### 2.3 Tipografía

| Uso | Fuente | Licencia | Distribución | Notas |
|---|---|---|---|---|
| UI y cifras | **IBM Plex Sans** (variable) | SIL OFL 1.1 | `@fontsource-variable/ibm-plex-sans` autoalojada | `font-variant-numeric: tabular-nums` en cifras; excelente soporte de acentos y ñ |
| Claves, folios, CLABE, cuentas contables, código | **IBM Plex Mono** | SIL OFL 1.1 | `@fontsource/ibm-plex-mono` 400/500 | evita confusión 0/O, 1/l |
| Landing comercial (solo titulares) | **Instrument Serif** | SIL OFL 1.1 | autoalojada | contraste editorial solo en marketing, nunca en la app |

Se elimina Instrument Sans de Bunny Fonts (CDN externo) → todo autoalojado (privacidad y operación offline del PWA de cobranza).

**Escala** (rem base 16 px, en modo compacto base efectiva 14 px para tablas):

| Token | Tamaño / interlineado | Peso | Uso |
|---|---|---|---|
| `text-cifra-xl` | 32/36 | 600, `tnum` | KPI principal, total en caja |
| `text-cifra-lg` | 24/30 | 600, `tnum` | saldo en encabezado de crédito |
| `text-titulo` | 20/28 | 600 | título de página |
| `text-subtitulo` | 16/24 | 600 | secciones |
| `text-base` | 14/20 | 400 | cuerpo, formularios |
| `text-tabla` | 13/18 | 400 (cifras 500) | celdas en modo compacto |
| `text-meta` | 12/16 | 500, `uppercase` tracking 0.04em | encabezados de columna, etiquetas |

Reglas: máximo 2 pesos por pantalla (400/600) + 500 para cifras. Cifras con `tnum` + `slashed-zero` en mono.
Montos: `$1,234,567.89 MXN` → símbolo de moneda en peso 400 y color `muted`, enteros en 600, centavos en 400.

### 2.4 Espaciado y densidad
Base 4 px. Escala usada: 4, 8, 12, 16, 24, 32, 48. Prohibidos valores arbitrarios (`p-[13px]`).

| Elemento | Cómodo (default) | Compacto (preferencia de usuario, `data-densidad="compacta"`) |
|---|---|---|
| Fila de tabla | 44 px | 32 px |
| Control (input/botón) | 36 px | 30 px |
| Padding de celda | 12 × 16 | 6 × 10 |
| Gap entre secciones | 24 px | 16 px |
| POS / mobile | 48–56 px fijo (no afectado por densidad) | — |

La densidad se implementa como variables CSS (`--altura-fila`, `--altura-control`) en `:root[data-densidad]`;
se persiste por usuario en backend.

### 2.5 Radio, elevación, bordes
- Radio: `--radius: 0.5rem` (8 px) controles y paneles; `sm` 4 px badges/chips; `full` solo avatares y
  toggles. Nada de 16–24 px "burbuja".
- Elevación (3 niveles, sombras con tinte petróleo, no negro puro):
  - `e0` plano (default para todo lo que está en el flujo).
  - `e1` popover/menú/tooltip: `0 4px 12px -2px oklch(0.27 0.04 205 / 0.12), 0 0 0 1px var(--border)`.
  - `e2` sheet/diálogo: `0 16px 40px -8px oklch(0.27 0.04 205 / 0.22)`.
  - En oscuro la elevación se expresa subiendo L de la superficie (+0.03 por nivel), no con sombra.
- Fondo de overlay: `oklch(0.15 0.03 205 / 0.45)`, sin `backdrop-blur` (costo de GPU en equipos de sucursal).

### 2.6 Iconografía
- `@lucide/vue`, trazo 1.75 px (tamaño 16 en tablas, 18 en navegación, 20 en POS/mobile).
- Iconos siempre acompañan texto en navegación; iconos sueltos solo con `aria-label` + tooltip.
- Mapa de iconos semánticos fijo (en `lib/iconos.ts`): cliente `UserRound`, crédito `Landmark`,
  pago `HandCoins`, caja `Store`/`Calculator`, vencido `Clock3`, revertido `Undo2`, aprobación
  `ShieldCheck`, geocerca `MapPinned`, póliza `BookOpenCheck`.

---

## 3. Sistema de movimiento

### 3.1 Tokens

| Token | Valor | Uso |
|---|---|---|
| `--dur-instant` | 80 ms | hover, press, cambio de color |
| `--dur-rapida` | 140 ms | tooltips, menús, chips, checkbox |
| `--dur-media` | 220 ms | sheets laterales, diálogos, acordeones |
| `--dur-lenta` | 320 ms | transiciones de página (cross-fade), reordenamiento de layout |
| `--ease-salida` | `cubic-bezier(0.16, 1, 0.3, 1)` | elementos que entran (desacelera) |
| `--ease-entrada` | `cubic-bezier(0.7, 0, 0.84, 0)` | elementos que salen (≈ 70 % de la duración de entrada) |
| `--ease-estandar` | `cubic-bezier(0.2, 0, 0, 1)` | cambios in-situ |
| `--resorte-suave` | spring stiffness 380, damping 32 | solo drag & drop (kanban de cobranza, reorden de columnas) |

Nunca > 400 ms en la app. La landing puede usar hasta 700 ms en reveals de scroll.

### 3.2 Qué se anima
- Apertura/cierre de sheets, diálogos, popovers, command palette (opacidad + desplazamiento 8 px / escala 0.98).
- Panel de detalle que se origina en la fila (la fila queda resaltada `muted` mientras el panel está abierto).
- Inserción/eliminación de filas en listas cortas (≤ 50 elementos visibles) — FLIP con AutoAnimate.
- Skeleton → contenido: cross-fade 140 ms, sin "shimmer" agresivo (pulso de opacidad 0.6↔1, 1.6 s).
- Feedback de botón: press (`scale 0.98`, 80 ms), estado procesando (spinner aparece tras 300 ms de espera para no parpadear).
- Marcadores de mapa: aparición escalonada ≤ 200 ms total; seguimiento de cobrador interpolado.
- Gráficas: entrada única de 300 ms al montar; **sin** reanimar en cada refresco.

### 3.3 Qué NO se anima (reglas duras)
- **Montos**: prohibido el "count-up" o tween numérico en saldos, totales de caja, arqueos o pólizas.
  Un número animado muestra valores intermedios que nunca existieron. Cambio de valor = sustitución
  instantánea + resaltado de fondo 600 ms (`pendiente` tenue → transparente) para señalar que cambió.
  Excepción: landing comercial (cifras de marketing, no operativas).
- **POS/caja**: ninguna animación bloquea input. El foco regresa al campo de monto en el mismo frame;
  el recibo aparece sin transición de entrada. Toasts no tapan el teclado numérico.
- Ninguna transición retrasa la confirmación de una operación ni el foco del siguiente campo.
- Sin parallax, sin autoplay, sin animaciones en bucle salvo indicadores de progreso.
- Sin animar `width/height/top/left`; solo `transform` y `opacity` (y `grid-template-rows` para acordeones).

### 3.4 Movimiento reducido
- `prefers-reduced-motion: reduce` **y** preferencia de usuario en perfil ("Reducir movimiento") →
  `data-movimiento="reducido"`: todas las duraciones a 0 ms salvo cambios de opacidad (≤ 100 ms),
  sin desplazamientos, sin FLIP, mapas sin `flyTo` (usar `jumpTo`), spinners se sustituyen por texto "Procesando…".
- Implementación: tokens CSS se sobreescriben en `@media (prefers-reduced-motion: reduce)`; motion-v
  usa `MotionConfig reducedMotion="user"`; composable `useMovimientoReducido()` (usa `usePreferredReducedMotion` de VueUse + preferencia de perfil).

### 3.5 Biblioteca recomendada
1. **CSS + `<Transition>` de Vue + `tw-animate-css`** (ya instalado) para el 80 % de casos (overlays de reka-ui ya exponen `data-state`).
2. **`@formkit/auto-animate`** (MIT, ~3 KB gz) para inserción/eliminación/reorden de listas con una directiva. Cero configuración.
3. **`motion-v` (Motion for Vue, MIT)** solo donde se necesita gesto, layout animation o spring (kanban, drag de columnas, onboarding, landing). Usar `LazyMotion` + `m` (≈ 6 KB inicial + `domAnimation` ~18 KB cargado bajo demanda). Misma API conceptual que Motion para React Native/Expo → lenguaje compartido con las apps móviles (`moti`/Reanimated en Expo replicarán tokens, no código).
4. Rechazado: GSAP para la app (excesivo para UI operativa; aunque ahora es gratuito, su licencia es propietaria "no-charge" y prohíbe usos competidores de Webflow — innecesario riesgo). `@vueuse/motion`: mantenimiento lento, superado por motion-v.

---

## 4. Inventario de componentes (sobre shadcn-vue / reka-ui)

Ubicación: primitivos shadcn en `components/ui/*` (no se editan salvo tokens); compuestos de dominio en
`components/<dominio>/`; compuestos transversales en `components/nucleo/`.

| Componente | Base | Especificación clave |
|---|---|---|
| **TablaDatos** | TanStack Table v9 (`@tanstack/vue-table`) + `@tanstack/vue-virtual` | Server-side por defecto (paginación/orden/filtro vía query string Inertia con `preserveState`); virtualización > 200 filas; columnas fijables, redimensionables, ocultables; selección múltiple con acciones en barra flotante; totales al pie (calculados por backend); densidad; exportar CSV/XLSX (generado en backend); navegación con flechas, `Enter` abre detalle, `Espacio` selecciona; encabezado pegajoso; celdas tipadas (`monto`, `fecha`, `estado`, `folio`, `porcentaje`). Estados: cargando (skeleton de filas), vacío, error, sin resultados de filtro (distinto de vacío). |
| **Monto** (display) | — | Recibe string decimal del backend (`"1234.50"`) + `moneda`; formatea con `Intl.NumberFormat('es-MX', {style:'currency'})`; nunca convierte a `number` para operar; props: `signo`, `sentido` (cargo/abono), `revertido`, `compacto` (`$1.2 M` con tooltip exacto). |
| **CampoMonto** (input) | Input | Máscara en vivo con separadores, `inputmode="decimal"`, acepta pegar "1,234.5"; emite string normalizado `"1234.50"`; respeta decimales por moneda (ISO 4217); validación de límites provista por backend; sin flechas de spinner. |
| **InsigniaEstado** | Badge | Catálogo tipado estado→(rol de color, ícono, etiqueta). Un solo lugar define "Vencido 31-60". Ícono + texto siempre. |
| **LineaTiempo** | — | Eventos de bitácora/crédito: actor, acción, fecha relativa + absoluta en tooltip, diff de campos desplegable, enlace a póliza. Agrupada por día. |
| **TarjetaKpi** | — | Etiqueta, valor (`Monto`/número), variación vs periodo (con signo y flecha, color semántico), sparkline opcional (ECharts ligero o SVG propio), enlace "ver detalle" que aplica el filtro en la tabla. Sin animar valor. |
| **BarraFiltros** | Popover + Command | Chips de filtros activos removibles, filtro rápido de texto (`/` enfoca), constructor "campo · operador · valor", rango de fechas con presets MX (hoy, semana, mes, mes anterior, ejercicio). Serializa a query string. |
| **VistasGuardadas** | Tabs + Dropdown | Pestañas sobre la tabla: vistas del sistema ("Vencidos > 30 días") + personales + compartidas por rol; guardar filtros/columnas/orden/densidad en backend. |
| **PanelLateral** (Sheet) | Sheet | Detalle rápido sin perder la lista; ancho 480/720 px; URL refleja el panel abierto (`?ver=credito:123`) para compartir; `Esc` cierra; navegación `J/K` entre registros. |
| **PaletaComandos** | Command (reka-ui Combobox / `Listbox`) | `Ctrl/⌘+K`: navegar a módulos, acciones ("Nuevo pago", "Abrir caja"), registros recientes, búsqueda global; resultados agrupados; respetar permisos. |
| **BusquedaGlobal** | dentro de la paleta | Búsqueda por cliente (nombre, CURP, RFC, teléfono), crédito (folio), pago (folio/referencia); endpoint único con resultados tipados; debounce 200 ms; resaltado de coincidencia. |
| **SelectorContexto** | Popover + Command | Empresa / sucursal / nodo / caja en cascada; muestra estado de caja (abierta/cerrada) y ambiente; cambiar contexto pide confirmación si hay formulario sucio; atajo `Ctrl+Shift+E`. |
| **AccionSensible** | AlertDialog | Para desembolsar, cancelar, reversar, cerrar caja, aprobar: resumen de impacto (montos, cuentas afectadas), campo de motivo cuando aplica, reautenticación/PIN o 2FA según política, frase de confirmación tipeada solo para irreversibles masivos. Botón con **clave de idempotencia** generada al abrir el diálogo (UUID v7) y enviada en header `Idempotency-Key`; el botón pasa a `procesando` (deshabilitado + texto "Procesando…") al primer clic; si el backend responde "ya procesado" se muestra el resultado original, no un error. |
| **BotonAccion** | Button | `useAccionUnica()`: bloquea doble clic/Enter repetido, muestra spinner tras 300 ms, conserva ancho para no mover layout. |
| **Esqueletos** | Skeleton | Por patrón: fila de tabla, tarjeta KPI, ficha de cliente, recibo. Se muestran solo si la carga > 200 ms (Inertia deferred props / `WhenVisible`). |
| **EstadoVacio / EstadoError** | — | Vacío: qué es este módulo + acción primaria ("Registrar primer producto"). Error: mensaje humano, código de correlación copiable, botón reintentar; errores 403 explican qué permiso falta. Sin ilustraciones. |
| **FlujoAprobacion** (stepper) | — | Pasos de originación/comité: estado de cada paso (pendiente, en revisión, aprobado, rechazado, devuelto), responsable, SLA restante, comentarios; vertical en detalle, horizontal compacto en encabezado. |
| **Mapa\*** | MapLibre GL 6 | `MapaBase` (estilo `VITE_MAPA_ESTILO_URL`, atribución OSM visible, controles accesibles), `CapaGeocercas` (polígonos editables con `terra-draw` o `maplibre-gl-draw` equivalente MIT), `MarcadoresCobradores` (cluster), `RutaVisita`, `SelectorUbicacion` (para domicilio del cliente). Lista sincronizada al lado del mapa como alternativa accesible. |
| **VistaRecibo** | — | Render del ticket (58/80 mm) y PDF carta; mismo componente para vista previa y para impresión (`@media print`); folio, QR de verificación, leyendas legales; reimpresión marcada "COPIA". |
| **TecladoNumerico** | — | POS y mobile: teclas 64 px, `00`, borrar, limpiar; acepta teclado físico simultáneo; no reemplaza al input (el input sigue siendo la fuente de verdad). |
| **CampoFecha / RangoFechas** | reka-ui DatePicker/DateRangePicker | `@internationalized/date` (ya dependencia de reka-ui), semana inicia lunes, formato `dd/MMM/aaaa`, escribir fecha directamente. |
| **FormularioDominio** | vee-validate + zod | `Campo`, `GrupoCampos`, errores en línea + resumen arriba al enviar; errores de servidor (Inertia `errors`) mapeados a los mismos campos. |
| **TablaAmortizacion** | TablaDatos | Columnas fijas: no., fecha, capital, interés, IVA, comisión, total, saldo; fila actual resaltada; estado por fila. |
| **FichaCliente** (encabezado) | — | Avatar iniciales, nombre, CURP/RFC mono, semáforo de riesgo, saldo total, créditos activos, acciones rápidas. |
| **Calendario** | Schedule-X (vista mes/semana/agenda) | Agenda de visitas de cobranza, comités, vencimientos de tesorería. |
| **Grafica** | Apache ECharts (`vue-echarts`, tree-shaken) | Wrapper que inyecta tema desde tokens CSS (claro/oscuro), formato es-MX, `aria` + tabla de datos alternativa. |

Notificaciones: `vue-sonner` solo para confirmaciones no críticas y errores de red; los resultados de
operaciones de dinero se muestran **en la propia pantalla** (estado del comprobante), no solo en un toast.

---

## 5. Patrones de layout

### 5.1 App shell (escritorio, ≥ 1024 px)
```
┌──────────┬───────────────────────────────────────────────────────────┐
│ CL       │ [cinta ambiente 2px]                                       │
│ (sidebar │ Migas › Página        [Contexto: Empresa·Suc·Nodo·Caja ▾]  │
│ petróleo │                       [⌘K Buscar]  [🔔]  [Usuario ▾]       │
│ 240/64px)├───────────────────────────────────────────────────────────┤
│ Inicio   │ Título de página            [Acción secundaria][Primaria] │
│ ▸Clientes│ Vistas guardadas | Barra de filtros                        │
│ ▸Crédito │ ┌────────────────────────────────────┐┌──────────────────┐ │
│ ▸Caja    │ │ TablaDatos                         ││ PanelLateral     │ │
│ ...      │ └────────────────────────────────────┘└──────────────────┘ │
└──────────┴───────────────────────────────────────────────────────────┘
```
- Sidebar modular: grupos por dominio, solo módulos habilitados por plan SaaS **y** permisos; colapsable a
  íconos (`Ctrl+B`); favoritos fijables arriba; contador de pendientes por módulo (p. ej. "Comité 4").
- Topbar 52 px fija. Contenido con ancho fluido (tablas usan todo el ancho); formularios máx. 760 px.

### 5.2 POS / Caja
- Pantalla completa sin sidebar (layout `LayoutCaja`), dividida 60/40: izquierda búsqueda de cliente/crédito
  y detalle de adeudo (concepto, vencido, a pagar hoy); derecha monto recibido, forma de pago, cambio, `TecladoNumerico`, botón "Cobrar (F9)".
- Barra superior con estado de caja (abierta desde, fondo, efectivo esperado), usuario y reloj.
- Flujo: `F2` buscar → `Enter` seleccionar → monto prellenado con el exigible → `F9` cobrar → recibo
  → foco vuelve a búsqueda. Objetivo: un cobro estándar en < 10 s y ≤ 4 teclas además del monto.
- Arqueo: tabla de denominaciones (billetes/monedas MXN) con cantidades; total calculado **por backend** al confirmar; diferencia visible antes de cerrar.

### 5.3 Cobrador móvil (PWA ahora, Expo después)
- Barra inferior con 4 destinos: Ruta de hoy, Mapa, Cobrar, Sincronizar. Encabezado con estado de
  conexión y pendientes por sincronizar.
- Tarjetas de visita (no tablas): cliente, dirección, monto exigible, días de atraso, distancia.
- Registro de pago/promesa en hoja inferior (bottom sheet) con teclado numérico, foto de evidencia,
  geolocalización capturada y validación de geocerca visible ("Dentro de geocerca ✓").
- Offline-first: cola local (IndexedDB) con clave de idempotencia por operación; el usuario ve cada
  operación como "En dispositivo" → "Enviada" → "Confirmada".

### 5.4 Grid de dashboard
- 12 columnas, gap 16. Fila 1: 4 KPI (3 col c/u). Fila 2: gráfica principal (8) + lista de alertas (4).
  Fila 3: tablas resumen (6+6). Dashboards por rol (cajero, cobrador, analista, gerente, contador, dirección),
  no un dashboard universal. Todo KPI es clicable y lleva a la tabla filtrada.

### 5.5 Páginas de detalle
- **Cliente integral**: encabezado `FichaCliente` pegajoso; pestañas: Resumen · Créditos · Pagos · Documentos ·
  Referencias · Domicilios (mapa) · Bitácora. Columna derecha (320 px) con alertas, próximas fechas y acciones.
- **Crédito**: encabezado con folio, producto, estado, saldo, días de atraso y `FlujoAprobacion` compacto;
  pestañas: Resumen · Amortización · Movimientos · Pólizas · Garantías · Gestiones de cobranza · Bitácora.
  Acciones (pagar, reestructurar, condonar) en un menú de acciones con permisos.

---

## 6. Accesibilidad y teclado

**Objetivo: WCAG 2.2 AA** en toda la app; AA también en la landing.
- Contraste: texto ≥ 4.5:1, componentes y foco ≥ 3:1 (verificado en tabla 2.2). Probar ambos modos.
- Foco visible siempre (2.4.7) y no oculto por barras fijas (2.4.11 *Focus Not Obscured*): `scroll-padding-top` = alto de topbar.
- Objetivos táctiles ≥ 24 × 24 px (2.5.8) en escritorio; 44 px en POS/mobile.
- Arrastrar siempre tiene alternativa sin arrastre (2.5.7): reordenar con menú "Mover arriba/abajo"; dibujar
  geocerca también por coordenadas/importación.
- Autenticación accesible (3.3.8): permitir pegar contraseñas y OTP; sin acertijos cognitivos.
- Entrada redundante (3.3.7): no pedir dos veces el mismo dato en un flujo (originación reutiliza datos del cliente).
- Tablas con `<table>` semántico, `aria-sort`, `aria-rowcount` en virtualizadas; anuncios `aria-live="polite"`
  para resultados de filtro y "Pago aplicado, folio X".
- Formularios: `label` visible siempre, errores enlazados con `aria-describedby`, foco al primer error.
- Mapas: lista equivalente, controles con nombre accesible, no depender del color de polígonos.
- Idioma `lang="es-MX"`; formatos de fecha/número de `Intl` es-MX.

**Esquema de atajos** (mostrados en tooltips y en `?` → hoja de atajos; deshabilitables por usuario; nunca
capturar atajos mientras se escribe en un campo excepto `Esc`, `Ctrl/⌘+Enter` y teclas F en POS):

| Atajo | Acción | Ámbito |
|---|---|---|
| `Ctrl/⌘ + K` | Paleta de comandos / búsqueda global | Global |
| `/` | Enfocar filtro de la tabla | Listas |
| `G` luego `C` / `R` / `P` / `T` | Ir a Clientes / cRéditos / Pagos(caja) / Tesorería | Global (secuencia) |
| `N` | Nuevo registro del módulo actual | Listas |
| `J` / `K` | Siguiente / anterior registro (lista o panel) | Listas, panel |
| `Enter` | Abrir detalle | Listas |
| `Esc` | Cerrar panel/diálogo, limpiar búsqueda | Global |
| `Ctrl/⌘ + Enter` | Guardar / enviar formulario | Formularios |
| `Ctrl/⌘ + B` | Colapsar sidebar | Global |
| `Ctrl + Shift + E` | Cambiar contexto | Global |
| `?` | Hoja de atajos | Global |
| `F2` | Buscar cliente/crédito | POS |
| `F4` | Forma de pago | POS |
| `F8` | Reimprimir último recibo | POS |
| `F9` | Cobrar | POS |
| `F10` | Arqueo / corte | POS |

Implementación: composable `useAtajos()` sobre `useMagicKeys` de VueUse con registro central (para la hoja
de ayuda y evitar colisiones).

---

## 7. Decisiones de bibliotecas

Tamaños aproximados min+gzip, verificar con `vite build --report` al instalar.

| Biblioteca | Propósito | Licencia | Tamaño aprox. | Decisión | Por qué |
|---|---|---|---|---|---|
| shadcn-vue + reka-ui | Primitivos accesibles | MIT | por componente | **Adoptar** (ya está) | Código propio, accesible, temable con tokens |
| @tanstack/vue-table v9 | Tablas headless | MIT | ~15 KB | **Adoptar** | v9 estable (ago-2026), adaptador Vue con `useTable` y features explícitas (tree-shaking); server-side friendly |
| @tanstack/vue-virtual | Virtualización | MIT | ~5 KB | **Adoptar** | Listas grandes (cartera, movimientos) |
| AG Grid Community | Grid completo | MIT (Enterprise de pago) | ~300 KB | Rechazar | Pesado, estilo ajeno; funciones clave (agrupación, Excel) son de pago |
| motion-v | Animación avanzada/gestos | MIT | 6 KB (LazyMotion) + features | **Adoptar acotado** | API declarativa Vue, springs, layout, reduced motion; alineado con ecosistema Motion |
| @formkit/auto-animate | FLIP de listas | MIT | ~3 KB | **Adoptar** | Cero esfuerzo para listas |
| @vueuse/motion | Animación | MIT | ~20 KB | Rechazar | Mantenimiento lento, superado por motion-v |
| GSAP | Timelines | Licencia propia gratuita (no OSI) | ~25 KB+ | Rechazar (app) / Diferir (landing) | Excesivo para UI operativa; licencia no OSI |
| tw-animate-css | Keyframes utilitarios | MIT | CSS | **Adoptar** (ya está) | Estados `data-state` de reka-ui |
| Apache ECharts + vue-echarts | Gráficas | Apache-2.0 | 150–350 KB (tree-shaken, lazy) | **Adoptar** | Canvas rápido con miles de puntos, gráficas financieras (velas, embudos, heatmap de mora), aria, temas; cargar por ruta |
| Chart.js / vue-chartjs | Gráficas | MIT | ~70 KB | Rechazar | Menos tipos y menos control en dashboards densos |
| Unovis / LayerChart | Gráficas | Apache/MIT | variable | Diferir | Buen estilo, ecosistema Vue más chico |
| vee-validate 4 + zod 4 (`@vee-validate/zod`) | Formularios tipados | MIT | ~15 + ~13 KB (zod mini menos) | **Adoptar** | Esquemas tipados compartibles, integra con errores de Inertia; zod también valida payloads de cola offline |
| Inertia `useForm` solo | Formularios | MIT | 0 | Complementar | Para formularios simples sin validación cliente |
| FormKit | Formularios | MIT (Pro de pago) | ~40 KB | Rechazar | Estilo propio choca con shadcn |
| @internationalized/date | Fechas en calendarios | Apache-2.0 | ya incluido por reka-ui | **Adoptar** | Ya en el árbol; calendario/zonas horarias |
| date-fns 4 (+ `@date-fns/tz`, locale `es`) | Formateo y aritmética de fechas UI | MIT | modular ~2–10 KB | **Adoptar** | Funcional, tree-shakable, locale es; fechas de negocio (vencimientos) vienen calculadas del backend |
| Day.js / Luxon | Fechas | MIT | 3 / 25 KB | Rechazar | Duplicaría a date-fns |
| `Intl.NumberFormat` nativo | Formato de moneda | — | 0 | **Adoptar** | es-MX, multi-moneda ISO 4217 |
| big.js | Comparaciones/sumas visuales no autoritativas (p. ej. cambio en POS a mostrar mientras se escribe) | MIT | ~6 KB | **Adoptar** | Evita errores de float sin la carga de decimal.js. El total autoritativo siempre lo devuelve el backend |
| decimal.js | Decimal arbitrario | MIT | ~32 KB | Rechazar | Sobrado para presentación |
| dinero.js v2 | Dinero inmutable | MIT | ~10 KB | Rechazar | v2 sigue sin estable prolongado; el modelo monetario vive en backend |
| Schedule-X (`@schedule-x/vue`) | Calendario/agenda | MIT (núcleo) | ~40 KB | **Adoptar** | Moderno, temable con tokens, vistas mes/semana/agenda y drag en núcleo libre |
| FullCalendar | Calendario | MIT (premium de pago) | ~100 KB | Rechazar | Recursos/timeline de pago; estilo difícil de alinear |
| maplibre-gl 6 | Mapas | BSD-3 | ~220 KB (lazy) | **Adoptar** (decidido) | Sin Google; cargar solo en rutas de mapa |
| terra-draw + adaptador MapLibre | Dibujo de geocercas | MIT | ~30 KB | **Adoptar** | Mantenido, agnóstico, reemplaza a mapbox-gl-draw |
| @turf/* (módulos sueltos) | Geometría visual (área, punto en polígono previo) | MIT | por función | **Adoptar acotado** | Solo vista previa; validación oficial en backend |
| @fontsource-variable/ibm-plex-sans, @fontsource/ibm-plex-mono | Fuentes | OFL 1.1 | ~40 KB woff2 | **Adoptar** | Autoalojadas |
| vue-sonner | Toasts | MIT | ya está | **Adoptar** | |
| idb-keyval / Dexie | Cola offline de cobranza | Apache-2.0 | 1 / 25 KB | Adoptar idb-keyval; Dexie si crece | PWA cobrador |
| vite-plugin-pwa (Workbox) | PWA cobrador | MIT | build | **Adoptar** en fase cobranza | Offline y actualización |
| qrcode (`qrcode` npm) | QR en recibos | MIT | ~12 KB | **Adoptar** | Verificación de comprobantes |
| SheetJS (xlsx) | Exportar Excel cliente | Apache-2.0 (CDN propio) | ~300 KB | Rechazar | Exportaciones las genera el backend |

Notas generales:
- El frontend **nunca** calcula montos autoritativos: intereses, tablas de amortización, totales de caja y
  pólizas llegan del backend como strings decimales. big.js solo se usa para vistas previas y se etiqueta
  como "estimado" hasta que el servidor responde.
- Toda dependencia nueva pasa por esta tabla antes de instalarse.
