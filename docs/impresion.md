# Impresión de tickets en campo (dominio Impresión)

Implementa el ADR 0007 (`docs/adr/0007-tickets-e-impresion-en-campo.md`). El administrador diseña cada
comprobante en un estudio visual. Lo que ve en la vista previa es exactamente lo que la app del gestor
imprime por Bluetooth en una impresora térmica: 58 mm = 384 px u 80 mm = 576 px, a 203 dpi.

| Pieza | Dónde |
|---|---|
| Tablas `plantillas_ticket`, `versiones_plantilla_ticket`, `recursos_ticket` | `database/migrations/2026_01_22_000100_crear_tablas_impresion.php` |
| Dominio (validador, rasterizador, publicación, paquete) | `app/Dominios/Impresion` |
| API | `routes/api/v1/impresion.php` (`/api/v1/impresion/...`) |
| Motor de render compartido (TypeScript, sin DOM) | `resources/js/lib/ticket` |
| Catálogo de variables (fuente única PHP + TS) | `resources/js/lib/ticket/catalogo-variables.json` |

## Modelo de datos

- **`plantillas_ticket`**: una fila por plantilla con `empresa_id`, `uuid`, `tipo_comprobante` y `sucursal_id`.
  - `tipo_comprobante` es uno de: `pago`, `desembolso`, `entrega_efectivo`, `promesa_pago`, `convenio`, `visita` o `reimpresion`.
  - `sucursal_id` es NULL para la plantilla de toda la empresa; con valor, es la variante de esa sucursal.
  - Otras columnas: `nombre`, `ancho_papel` (58/80), `estado`, `version` (la última publicada), `vigente_desde`, `diseno` y `hash_diseno`.
  - `diseno` es JSONB y guarda el **borrador de trabajo**. Se justifica porque es un documento declarativo de maquetación (lista ordenada de bloques heterogéneos), validado por esquema y renderizado tal cual por el motor.
  - Un índice único parcial permite **una sola plantilla publicada** por `(empresa, tipo, COALESCE(sucursal, 0))`.
- **`versiones_plantilla_ticket`**: cada publicación crea una fila **inmutable** (trigger `corelana_prohibir_modificacion`).
  - Columnas: `version`, `diseno`, `hash_diseno` (SHA-256 canónico), `recursos` (los uuid que cita), `vigente_desde`, `restaurada_de` y `publicada_por`/`publicada_en`.
- **`recursos_ticket`**: logotipos y fondos. Se guardan el original y el raster PBM de 1 bit, ambos con SHA-256, bajo `empresas/{empresa_uuid}/tickets/recursos/{uuid}/original.{png|jpg|webp}` y `raster.pbm`. La baja es lógica (`eliminado_en`): los archivos se conservan porque las versiones publicadas y los paquetes offline los citan.

### Estados y versiones
`borrador → publicada → archivada`. Una plantilla publicada puede volver a publicarse con una versión nueva. Una archivada vuelve a `publicada` solo al restaurar una versión.

- **Editar** (`PUT`) cambia solo el borrador. Lo impreso no cambia hasta publicar. `cambios_sin_publicar` indica si el borrador difiere de la última versión.
- **Publicar** revalida el borrador y crea la versión N+1. La `vigente_desde` opcional puede quedar en el futuro: hasta esa fecha se sigue imprimiendo la versión anterior. El resolutor toma la versión más alta con `vigente_desde ≤ ahora`.
- **Reemplazo**: si otra plantilla estaba publicada para el mismo tipo y ámbito, se archiva en la misma transacción. En ese caso la vigencia debe ser inmediata (`vigencia_no_inmediata`), para no dejar el tipo sin plantilla.
- **Vuelta atrás** (`restaurar`): vuelve a publicar el diseño de la versión *n* como versión nueva, con `restaurada_de = n`. Las versiones nunca se modifican.
- **Concurrencia**: se bloquean en una sola consulta, ordenada por id, la plantilla y las publicadas del mismo ámbito. El índice parcial es la garantía final.
- **Resolución** (`ResolutorPlantilla`): primero la variante publicada de la sucursal; si no hay, la de la empresa.
- **Auditoría**: crear, editar, publicar, restaurar y archivar se auditan con `Auditoria::registrar` en la misma transacción.
- **Eventos**: publicar y archivar registran en el Outbox `impresion.plantilla_publicada` e `impresion.plantilla_archivada` (la carga incluye uuid, versión, tipo y sucursal). Sirven para invalidar paquetes.

## Especificación de diseño, versión 1

El esquema está en `resources/js/lib/ticket/tipos.ts` y se valida en `ValidadorDiseno`. Ambos cambian juntos.

```json
{
  "version": 1,
  "ancho_papel": 58,
  "margen": { "izquierdo": 8, "derecho": 8 },
  "fondo": { "recurso": "<uuid>", "posicion": "centro" },
  "bloques": [
    { "id": "logo", "tipo": "imagen", "recurso": "<uuid>" },
    { "id": "empresa", "tipo": "texto", "contenido": "{{empresa.nombre}}", "estilo": { "alineacion": "centro", "negrita": true, "tamano": "doble_alto" } },
    { "id": "reimp", "tipo": "texto", "contenido": "REIMPRESIÓN {{reimpresion.numero}}", "estilo": { "invertido": true }, "visible_si": { "op": "es_reimpresion" } },
    { "id": "monto", "tipo": "campo", "etiqueta": "Recibido", "valor": "{{pago.monto}}", "valor_negrita": true },
    { "id": "exc", "tipo": "campo", "etiqueta": "Excedente", "valor": "{{pago.excedente}}", "visible_si": { "op": "mayor_que", "var": "pago.excedente", "valor": "0" } },
    { "id": "desglose", "tipo": "tabla", "origen": "desglose", "columnas": [ { "campo": "concepto", "titulo": "Concepto", "peso": 3 }, { "campo": "monto", "titulo": "Monto", "peso": 2 } ] },
    { "id": "qr", "tipo": "qr", "contenido": "{{qr.url_validacion}}", "modulo": 4 }
  ]
}
```

| Bloque | Propiedades (además de `id`, `tipo`, `estilo`, `visible_si`) |
|---|---|
| `texto` | `contenido` (≤ 1000 caracteres, admite `\n` y variables) |
| `legal` | `contenido` (≤ 2000 caracteres) |
| `campo` | `etiqueta` (≤ 80), `valor` (≤ 300) y `valor_negrita`. Dos columnas: la etiqueta a la izquierda y el valor a la derecha; si no caben en una línea, el valor pasa a la siguiente alineado a la derecha |
| `imagen` | `recurso` (uuid de `recursos_ticket` de la empresa, no dado de baja, con ancho ≤ área imprimible) |
| `separador` | `linea`: `solida`, `punteada`, `guiones` o `doble` (alto: una línea de texto) |
| `tabla` | `origen` (`desglose`), `encabezado` y 1–4 `columnas` con `campo`, `titulo` (≤ 40), `peso` (1–10) y `alineacion`. Sin filas no ocupa alto |
| `qr` | `contenido` (≤ 300 caracteres; el motor admite como máximo 213 bytes, versión 10-M) y `modulo` (1–10 px) |
| `codigo_barras` | `contenido` (Code 128, ASCII imprimible, ≤ 80), `alto` (16–240), `modulo` (1–4) y `mostrar_texto` |
| `espacio` | `alto` (1–400 px) |
| `firma` | `leyenda` (≤ 120, con variables) |

- **Estilo:**
  - `alineacion`: `izquierda`, `centro` o `derecha`.
  - `negrita`: se emula con un desplazamiento de 1 px.
  - `tamano`: `normal`, `doble_alto`, `doble_ancho` o `doble`.
  - `invertido`: blanco sobre negro a todo el ancho del contenido.
  - `margen_superior` y `margen_inferior`: de 0 a 120 px.
- **Condiciones de visibilidad:** forman un conjunto cerrado; no hay `eval` ni expresiones libres.
  - Operadores: `existe(var)`, `verdadero(var)`, `igual(var, valor)`, `distinto(var, valor)`, `mayor_que(var, decimal)`, `es_reimpresion`, `no`, `y` y `o`.
  - `y` y `o` admiten de 1 a 8 condiciones; la profundidad máxima es 4.
  - Los números se comparan como decimales en texto, sin `float`.
- **Límites:** 100 bloques, 64 KiB por diseño e ids únicos. Se rechazan las claves desconocidas, los caracteres de control y la sintaxis `{%` o `<?`.

### Variables (lista blanca)
La fuente es `catalogo-variables.json`, que leen tanto PHP como TS. `GET /impresion/variables` lo expone con descripción, tipo y ejemplo, junto con los escenarios de datos de ejemplo.

- **Generales:** `empresa.nombre`, `empresa.rfc`, `empresa.telefono`, `sucursal.nombre`, `gestor.nombre`, `cliente.nombre_corto` y `credito.numero_contrato`.
- **Pago y saldo:** `pago.monto`, `pago.excedente`, `saldo.antes`, `saldo.despues`, `saldo.provisional` (booleano), `proximo_pago.fecha` y `proximo_pago.monto`.
- **Otros comprobantes:** `desembolso.monto`, `promesa_pago.fecha`, `promesa_pago.monto`, `convenio.numero` y `visita.resultado`.
- **Comprobante:** `folio`, `fecha_hora`, `reimpresion.numero`, `referencia_pago`, `cuenta_deposito.banco`, `cuenta_deposito.clabe_enmascarada` y `qr.url_validacion`.
- **Colección** `desglose[]` con `concepto` y `monto`.

No existen variables de PII completa (CURP, RFC del cliente, nombre completo, datos bancarios del cliente): el ADR 0007 lo prohíbe.

**Formato determinista en el motor**, sin `Intl` ni la zona horaria del dispositivo:
- `dinero`: `"1250.5"` se imprime `$1,250.50` (redondeo half-up sobre el texto).
- `fecha`: `DD/MM/AAAA`.
- `fecha_hora`: `DD/MM/AAAA HH:MM`, tomando la hora local tal como la envía el backend (zona de la empresa).
- `booleano`: `Sí` o `No`.

Los datos de entrada llegan como cadenas decimales (regla de dinero).

## Recursos (logo, fondo)
`POST /impresion/recursos` es multipart y recibe `archivo`, `nombre`, `tipo` (logo|fondo), `ancho_papel`, `ancho_px` (opcional, ≤ ancho del papel) e `intensidad` (1–100; por omisión 100 para logo y 20 para fondo).

- **Validación:** tipo real con `finfo` (PNG, JPEG o WebP), ≤ 2 MB, de 8 a 4000 px por lado y ≤ 2000 px de alto tras escalar.
- **`RasterizadorImagen`**, en este orden:
  1. Escala con GD sin agrandar.
  2. Compone la transparencia sobre blanco.
  3. Calcula el gris BT.601 entero.
  4. Aplica la intensidad: `255 − (255 − g)·i/100`.
  5. Aplica **Floyd–Steinberg en aritmética entera** (errores ×16, `intdiv`), de forma determinista.
  6. Escribe un PBM P4, empaquetado igual que GS v 0 y que el motor TS: bit 7 = izquierda, 1 = negro.

## Motor de render (TypeScript)
`resources/js/lib/ticket/index.ts` exporta `renderizarTicket(diseno, datos, opciones)`, que devuelve `{ operaciones, mapaBits, escpos }`.

| Archivo | Contenido |
|---|---|
| `fuente.ts` | Fuente monoespaciada de mapa de bits 12×24 (equivalente a la "Font A" ESC/POS: 32 columnas en 58 mm y 48 en 80 mm). Los glifos ASCII vienen de **font8x8_basic** (Daniel Hepper, **dominio público**, derivada de la ROM del IBM PC), escalados 8→12 × 8→16. Los acentos del español (á é í ó ú ñ ü ¿ ¡ °, mayúsculas incluidas) están dibujados para este proyecto (dominio público). Los caracteres sin glifo se reducen a su letra base (à → a) o a `?` |
| `render.ts` | Maquetación, ajuste de líneas por palabras (parte palabras más largas que la línea), estilos, condiciones y fondo (se dibuja detrás en modo OR, con posición `arriba`, `centro` o `mosaico`) |
| `qr.ts` | Codificador QR propio: modo byte UTF-8, versiones 1–10, nivel M y máscara por penalización. Se verificó módulo a módulo contra `bacon/bacon-qr-code` (fixture `__pruebas__/fixtures/qr-bacon.json`) |
| `code128.ts` | Code 128 B (o C si son solo dígitos con longitud par ≥ 4), con dígito verificador |
| `escpos.ts` | Modo `raster` (por omisión): `ESC @` y el ticket completo con `GS v 0` en bandas (`altoBanda`, 128 por omisión); al final `ESC d n` y, si se pide, `GS V 66 0`. Es idéntico píxel a píxel a la vista previa. Modo `texto` (opcional): las líneas de texto van con `ESC a`/`ESC E`/`GS !`/`GS B` en PC850 (`ESC t 2`) y los gráficos en raster. Es más rápido, pero depende de la fuente de la impresora y no imprime el fondo |
| `mapaBits.ts` | Lienzo, empaquetado, base64 y PBM, sin `atob` ni `Buffer` |
| `canvas.ts` | Único archivo con DOM: dibuja el mapa en un `<canvas>` con zoom entero |

La app móvil (React Native) importa el mismo núcleo, sin `canvas.ts`. Para enviar a la impresora usa `escpos` tal cual, en fragmentos de 512 bytes por la característica BLE.

## API (`/api/v1/impresion`, nombres `api.v1.impresion.*`)

| Ruta | Permiso |
|---|---|
| `GET variables` | `impresion.plantilla.ver` |
| `GET plantillas[?tipo_comprobante&estado&sucursal]`, `GET plantillas/{uuid}`, `GET plantillas/{uuid}/versiones`, `GET resolver?tipo_comprobante&sucursal` | `impresion.plantilla.ver` |
| `POST plantillas` | `impresion.plantilla.crear` |
| `PUT plantillas/{uuid}` | `impresion.plantilla.editar` |
| `POST plantillas/{uuid}/publicar {vigente_desde?}` | `impresion.plantilla.publicar` |
| `POST plantillas/{uuid}/restaurar {version}` | `impresion.plantilla.restaurar` |
| `POST plantillas/{uuid}/archivar` | `impresion.plantilla.archivar` |
| `POST plantillas/{uuid}/vista-previa {diseno?, version?, escenario?, reimpresion?}`, `POST vista-previa {diseno, escenario?, sucursal?}`, `GET recursos/{uuid}` (incluye `pbm_base64`) | `impresion.vista_previa.ver` |
| `GET plantillas/{uuid}/bitacora` | `impresion.bitacora.ver` |
| `GET recursos` | `impresion.plantilla.ver` |
| `POST recursos` | `impresion.recurso.subir` |
| `DELETE recursos/{uuid}` | `impresion.recurso.eliminar` |

- **Ámbito:** las acciones sobre una variante de sucursal verifican el permiso con el ámbito de esa sucursal (`AmbitoOperacion`).
- **Errores de diseño:** responden `422 diseno_invalido` con `detalles.errores = [{ruta, mensaje}]`, por ejemplo `bloques[3].valor`.
- **Vista previa:** devuelve `{diseno, datos, escenario, ancho_px, recursos: {uuid: {ancho, alto, sha256, pbm_base64}}, escenarios}`.
  - `datos` son los de ejemplo del catálogo, con el nombre y el RFC reales de la empresa y la sucursal encima.
  - El render ocurre en el navegador con el mismo motor que usa la app.

## Paquete offline
**Implementado:** `ProveedorPlantillasTicket` (sección `plantillas_ticket`) extiende `ProveedorPorInstantanea` de Sincronización.

**Pendiente:** hay que registrarlo en `AppServiceProvider` con `$this->app->tag([ProveedorPlantillasTicket::class], ProveedorPaqueteSincronizacion::ETIQUETA);`.

Claves del conjunto vigente:
- `plantilla:{tipo}` contiene `tipo_comprobante`, `plantilla`, `nombre`, `de_sucursal`, `version`, `version_uuid`, `ancho_papel`, `vigente_desde`, `hash_diseno` y `diseno`.
- `recurso:{uuid}` contiene `uuid`, `ancho`, `alto`, `sha256` y `pbm_base64`.

La forma agregada (`ProveedorPaqueteImpresion::construir`) es esta:

```json
{ "version_contrato": 1, "generado_en": "…", "sucursal": "<uuid>|null", "huella": "<sha256>",
  "plantillas": [ { "tipo_comprobante": "pago", "plantilla": "<uuid>", "version": 3, "version_uuid": "<uuid>", "ancho_papel": 58, "vigente_desde": "…", "hash_diseno": "…", "diseno": { } } ],
  "recursos": { "<uuid>": { "ancho": 384, "alto": 64, "sha256": "…", "pbm_base64": "…" } } }
```

- **Sucursal:** se usa la de la asignación organizacional vigente del usuario. Solo viajan versiones publicadas y vigentes.
- **Huella:** cambia solo si cambia la versión o un recurso. Editar un borrador no la cambia.
- **Datos por cuenta:** saldo antes, folio, etc. los aporta Sincronización. La app pone `saldo.provisional = true` y calcula `saldo.despues = saldo.antes − monto` (sin prelación local, ADR 0007).

## Pruebas
- **PHP:** `DB_DATABASE=corelana_t6 php artisan test tests/Feature/Impresion tests/Unit/Impresion`. Cubren:
  - Validación del diseño: bloque no permitido, variable no permitida, imagen inexistente o demasiado ancha.
  - Publicar, versionar y restaurar.
  - Una plantilla vigente por tipo y sucursal, con el índice parcial como garantía.
  - Resolución con variante de sucursal y vigencia futura.
  - Raster: dimensiones, determinismo, transparencia y ruta por empresa con SHA-256.
  - Floyd–Steinberg calculado a mano.
  - Aislamiento entre empresas, permisos y ámbito de sucursal.
  - Paquete offline.
- **TS:** `npx vitest run --root resources/js/lib/ticket` usa el vitest ya presente en `node_modules`, sin configuración del proyecto. Cubren:
  - Ajuste de líneas: casos límite.
  - Formato de dinero calculado a mano.
  - Condiciones y rechazo de variables o bloques desconocidos.
  - Maquetación de campos e invertido.
  - **Imágenes doradas**: SHA-256 del mapa de bits de 5 diseños/escenarios en 58 y 80 mm, guardadas en `__pruebas__/fixtures/doradas.json`.
  - Bytes de cabecera y pie ESC/POS en los modos raster y texto.
  - QR frente a bacon y checksums de Code 128 calculados a mano.
- **Cambiar el render cambia las huellas.** Revise la vista previa y regenere con `ACTUALIZAR_DORADAS=1 npx vitest run --root resources/js/lib/ticket`, en el mismo cambio.

## Estudio (UI) — especificación para la fase de interfaz
Es una página Inertia en `resources/js/pages/impresion/Estudio.vue`, con shadcn-vue y la dirección de `docs/diseno-ui.md`. No calcula nada por su cuenta: todo el render pasa por `renderizarTicket`.

1. **Disposición en tres columnas.** A la izquierda, la **paleta de bloques**. Al centro, el **lienzo**. A la derecha, el **inspector**. Arriba, una barra con el nombre, el tipo de comprobante, la sucursal (o "Toda la empresa"), el ancho (58/80, fijo una vez creada), el estado, la versión y el indicador "cambios sin publicar".
2. **Paleta.** Contiene los 10 tipos de bloque con icono y descripción breve. Un bloque se agrega arrastrándolo al lienzo o con clic (se inserta después del seleccionado). Debajo están los recursos de la empresa (logos y fondos, con miniatura del raster) y el botón "Subir imagen", que permite elegir la intensidad y muestra la previsualización del raster devuelto.
3. **Lienzo.** Muestra el `<canvas>` del motor (`dibujarEnCanvas`) al **ancho real** (384/576 px) y se repinta en cada cambio con debounce de unos 100 ms.
   - Zoom de 100 %, 150 %, 200 % y 300 % en escala entera, sin suavizado. Se puede mostrar una regla en mm.
   - Sobre el canvas, una capa de selección usa `operaciones[]` (`y`, `alto`) para resaltar el bloque, mostrar las asas de arrastre (reordenar), duplicar y eliminar.
   - Los bloques ocultos por `visible_si` aparecen en una lista colapsable "ocultos con estos datos".
4. **Inspector.** Edita el bloque seleccionado con controles tipados:
   - En los campos de texto, un selector de variables lista solo las de `GET /impresion/variables` e inserta `{{variable}}`.
   - Hay controles de alineación, negrita, tamaño (4 opciones), invertido y márgenes.
   - El constructor de condición `visible_si` permite elegir operador, variable y valor, y anidar `y`/`o`/`no` hasta 4 niveles.
   - El lienzo tiene propiedades propias: márgenes y fondo (recurso y posición).
5. **Datos de ejemplo.** Un selector de escenario (`pago`, `pago_con_excedente`, `pago_en_linea`, `reimpresion`, `nombre_largo`) y un interruptor "Reimpresión". Los datos vienen de la vista previa del backend, con el nombre real de la empresa y de la sucursal.
6. **Validación.** Mientras se edita, los `ErrorTicket` del motor se muestran junto al bloque. Al guardar (`PUT`), los errores `422 diseno_invalido` se marcan con su `ruta` en el bloque correspondiente. No se puede publicar con errores.
7. **Publicar y versiones.** El diálogo de publicación ofrece vigencia inmediata o programada (fecha y hora). El panel "Versiones" lista cada versión con su vista previa al pasar el cursor y el botón "Volver a esta versión" (restaurar, con confirmación). El panel "Bitácora" muestra la auditoría.
8. **Imprimir prueba.** Con Web Bluetooth (`navigator.bluetooth`, solo si está disponible), el botón conecta con una impresora BLE ESC/POS y envía `escpos` en fragmentos de 512 bytes. Si el navegador no lo soporta, ofrece "Descargar .bin" (los mismos bytes) y "Descargar PNG" (desde el canvas).
9. **Accesibilidad.** Todo se puede hacer con teclado: ↑/↓ seleccionan, Alt+↑/↓ mueven, Supr elimina y Ctrl+D duplica. El estado se anuncia a lectores de pantalla y hay "deshacer/rehacer" local, con historial de diseños en memoria.
10. **Permisos.** La UI oculta las acciones sin permiso, pero la autorización está siempre en el backend: `impresion.plantilla.crear|editar|publicar|archivar|restaurar`, `impresion.recurso.subir|eliminar`, `impresion.vista_previa.ver` e `impresion.bitacora.ver`.
