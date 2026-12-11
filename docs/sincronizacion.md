# Sincronización móvil (protocolo offline del gestor)

Dueño: dominio **Sincronizacion** (`app/Dominios/Sincronizacion`, migraciones `2026_01_18_*`, API
`routes/api/v1/sincronizacion.php` → `/api/v1/sincronizacion/...`, nombres `api.v1.sincronizacion.*`).
Especificación: [ADR 0006](adr/0006-operacion-continua-sin-perdida.md) (cero pérdida) y
[ADR 0007](adr/0007-tickets-e-impresion-en-campo.md) (tickets e impresión). Este documento es el contrato para los
desarrolladores de las apps (Expo) y para los dominios que aportan secciones o manejadores.

## Principios

1. **Nada se borra en un lado sin acuse del otro.** El dispositivo conserva cada operación en su bandeja de salida
   (cifrada) hasta recibir el acuse del servidor; el servidor no da por entregado nada hasta el acuse del dispositivo.
2. **Recibir siempre, validar después, nunca descartar.** Toda operación con `uuid_cliente` y `tipo` válidos se
   persiste antes de cualquier regla de negocio. Termina `aplicada`, `aplicada_con_observacion` o `en_revision`
   (supervisor). Solo la **seguridad** rechaza (401/403), y aun así el intento queda registrado.
3. **Idempotencia por `uuid_cliente`** (UUIDv7 generado en el dispositivo) por `(empresa, dispositivo, uuid_cliente)`.
   Reenviar es siempre seguro.
4. **El backend es la autoridad de cálculo.** Saldos del paquete = datos de corte para el ticket provisional.

## Autenticación

Token Sanctum emitido para un dispositivo (`POST /api/v1/autenticacion/token`, ver [api.md](api.md)). Las rutas del
protocolo del dispositivo exigen que el token esté ligado a un dispositivo (403 `sincronizacion.token_sin_dispositivo`).
Dispositivo revocado/bloqueado o reasignado ⇒ **401 `dispositivo_no_autorizado`** y el token se borra: la app debe
**conservar su bandeja de salida** (no borrar nada), pedir inicio de sesión y reenviar después. Usuario sin acceso a
la empresa ⇒ 403. Todos los 401/403 de esta API se registran en `intentos_rechazados_sincronizacion` (empresa,
usuario y dispositivo del token, huella SHA-256 del token, ruta, IP, cuántas operaciones traía; nunca la carga).

## Endpoints

| Método y ruta | Permiso | Uso |
|---|---|---|
| `POST /sincronizacion/inicio` | `sincronizacion.dispositivo.sincronizar` | Saludo: versión de app, reloj; devuelve hora del servidor, desfase, versión mínima, secciones, pendientes, parámetros |
| `GET /sincronizacion/paquete?secciones=a,b&cursores[a]=v3&limite=500` | ídem (+ permiso de la sección) | Descarga incremental (manifiesto) |
| `POST /sincronizacion/acuse` | ídem | Acuse del manifiesto y de cambios pendientes |
| `POST /sincronizacion/operaciones` | `sincronizacion.operacion.enviar` | Lote de operaciones capturadas |
| `GET /sincronizacion/operaciones/estado?uuids=u1,u2` | `sincronizacion.operacion.ver_propia` | Estado de operaciones cuyo acuse se perdió (máx. 500) |
| `GET /sincronizacion/folios/bloques` | `sincronizacion.folio.reservar` | Bloques activos del dispositivo |
| `POST /sincronizacion/folios/reservar` (`Idempotency-Key`) | `sincronizacion.folio.reservar` | Reserva de un bloque de folios de ticket |
| `POST /sincronizacion/folios/reportar` | `sincronizacion.folio.reportar` | Folios usados y cierre del bloque |
| `POST /sincronizacion/impresiones` | `sincronizacion.impresion.registrar` | Bitácora de impresiones (lote, idempotente) |
| `GET /sincronizacion/revisiones` (`?estado= tipo= gestor_uuid= sucursal_uuid= desde= hasta= cursor=`) | `sincronizacion.revision.ver` | Supervisor: operaciones (por omisión `en_revision`) de su ámbito |
| `GET /sincronizacion/revisiones/{uuid}` | `sincronizacion.revision.ver` | Detalle con carga e intentos |
| `POST /sincronizacion/revisiones/{uuid}/resolver` `{accion: resolver\|reprocesar, motivo}` | `sincronizacion.revision.resolver` | Resolver (auditado) o reprocesar. Nadie resuelve lo propio |
| `GET /sincronizacion/estadisticas?desde=&hasta=&gestor_uuid=` | `sincronizacion.estadistica.ver` | Conteos por gestor y día |
| `GET/PUT /sincronizacion/configuracion` | `sincronizacion.configuracion.ver/editar` | Parámetros del protocolo por empresa |

## Flujo recomendado de la app

```
abrir app / antes de salir a ruta / al recuperar señal:
  1. POST inicio                       → si actualizacion_requerida: avisar (la subida sigue permitida)
  2. POST operaciones (bandeja salida)  → en lotes ≤ max_lote_operaciones, hasta vaciar
  3. GET operaciones/estado            → para las que quedaron "recibida" o sin acuse
  4. GET paquete (con cursores guardados) → aplicar localmente en UNA transacción
  5. POST acuse {paquete_uuid, cambios_pendientes:[…]} → solo después de aplicar; guardar los cursores SOLO tras 200
  6. si data.hay_mas: volver a 4
  7. folios: si quedan < 20 % del bloque, POST folios/reservar; al cerrar jornada, POST folios/reportar {cerrar:true}
  8. POST impresiones (bitácora pendiente)
```

### 1. Inicio

```json
POST /api/v1/sincronizacion/inicio
{ "version_app": "1.4.0", "reloj_dispositivo": "2026-12-10T09:58:12-06:00", "version_protocolo": "1" }

200 { "data": {
  "protocolo": "1", "hora_servidor": "2026-12-10T16:00:00+00:00",
  "desfase_reloj_segundos": 108, "reloj_desfasado": false,
  "version_minima_app": "1.2.0", "actualizacion_requerida": false,
  "dispositivo": { "uuid": "…", "numero_corto": 42 },
  "secciones": [ { "seccion": "catalogos", "permitida": true, "version_acusada": 3, "cursor": "v3" }, … ],
  "cambios_pendientes": 1,
  "operaciones": { "recibidas": 0, "en_revision": 2 },
  "tipos_operacion": ["visita", "impresion_ticket", …],
  "configuracion": { "max_lote_operaciones": 200, "retencion_local_dias": 7, "limite_elementos_pagina": 500,
    "tolerancia_reloj_segundos": 300, "reintento": { "base_segundos": 15, "max_segundos": 900 },
    "folios": { "series": ["ticket"], "tamano_bloque": 100 } } } }
```

**Reloj**: `desfase_reloj_segundos = hora servidor − hora dispositivo`. La app sigue enviando `capturado_en` con SU
reloj (no lo corrige); el servidor guarda el desfase conocido con cada operación y los manejadores pueden usar
`capturadoEnCorregido()`. Una captura posterior a la recepción (más la tolerancia) se aplica con la observación
`reloj_desfasado`. Si `reloj_desfasado` es true, la app debe pedir al usuario corregir la hora.

### 2. Paquete (servidor → dispositivo)

```json
GET /api/v1/sincronizacion/paquete?secciones=catalogos,ruta,cartera&cursores[catalogos]=v3&cursores[ruta]=v1

200 { "data": {
  "paquete_uuid": "019…", "generado_en": "…", "hash_contenido": "sha256…", "tamano_bytes": 18233,
  "total_elementos": 4, "hay_mas": false,
  "secciones": [
    { "seccion": "catalogos", "version_esquema": 1, "reinicio": false,
      "upserts": [ { "clave": "sucursal:019…", "datos": { "tipo": "sucursal", "uuid": "019…", "codigo": "ORI", "nombre": "…" } } ],
      "eliminados": [], "siguiente_cursor": "v4", "hay_mas": false },
    { "seccion": "cartera", "version_esquema": 1, "reinicio": true, "upserts": [ … ], "eliminados": [],
      "siguiente_cursor": "v1", "hay_mas": false } ],
  "cambios_pendientes": [ { "uuid": "019…", "tipo": "cliente_retirado", "seccion": "cartera", "clave": "credito:019…",
      "datos": { "mensaje": "Cuenta reasignada" }, "prioridad": 5, "registrado_en": "…", "envios": 2 } ],
  "omitidas": [ { "seccion": "cobros_hoy", "motivo": "sin_permiso" } ] } }
```

Reglas para la app:
- Envíe en `cursores[seccion]` el último `siguiente_cursor` **acusado con éxito**. Sin cursor (instalación nueva,
  datos borrados) ⇒ el servidor responde `reinicio: true` con todo el conjunto.
- `reinicio: true` ⇒ vaciar la sección local antes de aplicar la página.
- `upserts` reemplazan el elemento completo por `clave`; `eliminados` son **revocaciones** (borrar localmente: cliente
  retirado de la cartera, ruta que ya no opera, cuenta retirada).
- Aplique el paquete completo en una transacción local; si falla, NO acuse (vuelva a pedir: el servidor recalcula).
- `hay_mas: true` ⇒ acuse y vuelva a pedir con el nuevo cursor (página → acuse → página).
- Cabeceras: `X-Paquete-Uuid`, `X-Paquete-Hash` (= `hash_contenido`, SHA-256 del JSON de `secciones` +
  `cambios_pendientes`). La respuesta es JSON compresible: envíe `Accept-Encoding: gzip` (el balanceador comprime).
- Un cursor que no coincide con lo acusado en el servidor (respaldo viejo) ⇒ `reinicio`.

Secciones actuales (cada dominio puede agregar las suyas):

| Sección | Dueño | Claves | Contenido |
|---|---|---|---|
| `catalogos` | Sincronización (Organización) | `empresa:`, `sucursal:`, `nodo:` | Nombre comercial, zona horaria, moneda; sucursales donde opera hoy (código, nombre, teléfono, domicilio, coordenadas) y sus nodos |
| `ruta` (permiso `rutas.ruta.ver_propia`) | Sincronización (Rutas) | `ruta:`, `geocerca:` | Rutas que opera hoy (`rutasQueOperaHoy`): trayecto, corredor, paradas con coordenada, `rol`, `cobertura_uuid`; geocercas GeoJSON |
| `productos` | Sincronización (Productos) | `producto:` | Productos activos con versión publicada vigente: montos/plazos permitidos, frecuencias |
| `cuenta_deposito` | Sincronización (Tesorería) | `sucursal:` | Cuenta vigente DE LA EMPRESA (banco, beneficiario, CLABE, convenio, instrucciones) por sucursal; imprimible |
| `cartera` (permiso `sincronizacion.operacion.enviar`) | Créditos vía `FuenteCarteraDispositivo` | `credito:` | Ver campos abajo |
| `cobros_hoy` (ídem) | Créditos vía `FuenteCarteraDispositivo` | `cobro:<credito>:<n>` | `credito_uuid, cuota_uuid, numero_cuota, fecha_vencimiento, monto_exigible, monto_atrasado, total, dato_corte_en` |
| `plantillas_ticket` | Pagos (pendiente) | — | Plantilla vigente + recursos rasterizados (ADR 0007) |

**Campos de `cartera`** (PII mínima, `ElementoCarteraDispositivo`): `credito_uuid, numero_contrato, cliente_uuid,
nombre_corto` ("Juan P."), `telefono_enmascarado` ("******5678"), `sucursal_uuid, ruta_uuid, grupo_uuid,
producto_nombre, estado_credito, saldo_total, saldo_exigible, cuota_monto` (cadenas decimales), `proxima_fecha_pago,
dias_atraso, referencia_pago, domicilio_uuid, latitud, longitud, referencia_domicilio, dato_corte_en`.
Nunca: CURP, RFC, identificaciones, correo, datos bancarios del cliente, domicilio completo.

### 3. Acuse

```json
POST /api/v1/sincronizacion/acuse
{ "paquete_uuid": "019…", "cambios_pendientes": ["019…"] }

200 { "data": { "paquete_uuid": "019…", "repetido": false,
  "secciones": [ { "seccion": "catalogos", "resultado": "aplicada", "siguiente_cursor": "v4" } ],
  "cambios_pendientes_acusados": 1 } }
```

- `resultado`: `aplicada` (la línea base avanzó), `sin_cambios`, `obsoleta` (manifiesto generado sobre una versión ya
  superada: la app debe descartar ese paquete y pedir uno nuevo con su cursor), `ya_acusada` (acuse repetido).
- El acuse es idempotente: si no recibió respuesta, **reintente el mismo acuse** antes de pedir otro paquete.
- Los cambios pendientes se acusan por uuid (con o sin paquete). Hasta entonces se reenvían en cada paquete
  (`envios` cuenta los reenvíos).

### 4. Operaciones (dispositivo → servidor)

```json
POST /api/v1/sincronizacion/operaciones
{ "lote_uuid": "019…", "operaciones": [
  { "uuid_cliente": "019…", "tipo": "pago", "capturado_en": "2026-12-10T10:31:00-06:00",
    "secuencia": 1532, "agrupador": "credito:019…",
    "carga": { "credito_uuid": "019…", "monto": "350.00", "folio_ticket": "T-ORI-0042-000123", "latitud": 19.4, "longitud": -99.1 } },
  { "uuid_cliente": "019…", "tipo": "visita", "capturado_en": "…",
    "carga": { "resultado": "contactado", "ruta_uuid": "019…", "cliente_uuid": "019…", "latitud": 19.4, "longitud": -99.1 } } ] }

200 { "data": [
  { "uuid_cliente": "019…", "servidor_uuid": "019…", "tipo": "pago", "estado": "aplicada_con_observacion",
    "observaciones": [ { "codigo": "excedente_saldo_a_favor", "mensaje": "…" } ],
    "referencias": { "pago_uuid": "019…", "recibo_uuid": "019…" }, "recibido_en": "…", "aplicado_en": "…", "repetida": false },
  { "uuid_cliente": "019…", "estado": "rechazada_formato", "errores": { "tipo": ["…"] } } ],
  "meta": { "total": 2, "por_estado": { "aplicada_con_observacion": 1, "rechazada_formato": 1 }, "hora_servidor": "…" } }
```

- Sobre por operación: `uuid_cliente` (uuid, obligatorio), `tipo` (`[a-z][a-z0-9_]*`), `capturado_en` (ISO-8601),
  `secuencia` (consecutivo local opcional), `agrupador` (orden por agregado, p. ej. `credito:<uuid>`), `carga` (objeto).
- Cada operación se persiste en su propia transacción: una defectuosa nunca hace perder a las demás.
- Estados por operación y qué hace la app:

| Estado | Significado | App |
|---|---|---|
| `aplicada` | Efecto completo | Marcar sincronizada; depurar tras `retencion_local_dias` |
| `aplicada_con_observacion` | Efecto con observación (excedente, caja de continuidad, visita fuera de radio…) | Ídem; mostrar observación |
| `en_revision` | Registrada sin efecto; el supervisor fue alertado | Marcar sincronizada (el servidor ya la tiene); mostrar "en revisión" |
| `recibida` | Registrada; aplicación en cola o falla técnica transitoria | Marcar sincronizada; consultar `operaciones/estado` más tarde |
| `rechazada_formato` | Sobre inválido (sin uuid/tipo/fecha/carga): NO registrada | Conservar, reportar a soporte; es un error de la app |
| `error_temporal` | No se pudo registrar (BD) | Conservar y reintentar con backoff |

- `repetida: true` = ya estaba registrada (acuse perdido); se devuelve el resultado guardado, nunca se re-aplica.
- Un `uuid_cliente` reutilizado con otro contenido devuelve el original más `conflicto: {codigo: "uuid_reutilizado"}`.
- Lote mayor que `max_lote_operaciones` ⇒ 413 `sincronizacion.lote_excedido` (nada se registra: dividir y reenviar).
- Orden: dentro de un lote el servidor aplica por `agrupador`, `secuencia`, `capturado_en`. Entre lotes, los
  manejadores reciben `predecesorasSinAplicar()` y deciden (aplicar con observación, esperar…). La app debe enviar
  la bandeja en orden de captura.
- Lotes de más de `max_en_linea` operaciones se aplican en la cola `sincronizacion` (respuesta `recibida`).

**Tipos** (`tipos_operacion` del inicio): `visita` (Rutas; carga = la de `POST /rutas/visitas` sin `uuid`, opcional
`visita_uuid` para una visita planeada) e `impresion_ticket` (misma forma que una impresión) los implementa
Sincronización. `pago` (Pagos), `desembolso_efectivo` (Desembolsos), `promesa_pago` y `gestion` (Cobranza) los
registran sus dominios (ver abajo); `evidencia`… aún no: mientras no exista el manejador, la operación queda
`en_revision` con `tipo_desconocido` y se puede **reprocesar** cuando el manejador exista.

#### Tipos `pago` y `desembolso_efectivo` (para desarrolladores de la app)

Reglas comunes:
- **Montos como cadena decimal** con máximo 2 decimales (`"888.49"`). Un número JSON (`888.49`) o más decimales no
  cumple las reglas: la operación **se registra igual** (nunca se pierde) y queda `en_revision` con `carga_invalida`;
  es un error de la app que debe corregirse.
- La hora es la del sobre (`capturado_en`, reloj del dispositivo); el servidor la corrige con el desfase conocido y
  toma como `fecha_valor` / fecha de entrega la fecha de captura en la zona horaria de la empresa.
- El operador es el usuario del dispositivo y el efectivo entra/sale de **su** caja (sesión abierta o, si está
  cerrada o en corte, su sesión de continuidad: `aplicada_con_observacion`). La llave de idempotencia es la operación
  (`servidor_uuid`): reenviar el mismo `uuid_cliente` nunca duplica.
- Use `agrupador: "credito:<uuid>"` (o `"solicitud:<uuid>"`) y `secuencia` para conservar el orden por crédito.
- `latitud`/`longitud`/`precision_metros` son opcionales y quedan en la carga inmutable de la operación.

`pago` (Pagos, `ManejadorPagoOffline`):

```json
{ "uuid_cliente": "019…", "tipo": "pago", "capturado_en": "2026-12-10T10:31:00-06:00",
  "secuencia": 1532, "agrupador": "credito:019…",
  "carga": {
    "credito_uuid": "019…",            // o "numero_contrato": "ORI26S0001" (uno de los dos)
    "monto": "350.00",                 // cadena decimal, obligatorio
    "medio": "efectivo",               // opcional (por omisión efectivo)
    "referencia_externa": null,        // opcional (terminal, corresponsal)
    "folio_ticket": "T-ORI-0042-000123", // opcional: folio del bloque del dispositivo impreso en el ticket
    "caja_uuid": null,                 // opcional: si el usuario opera varias cajas
    "ruta_uuid": "019…", "cobertura_uuid": "019…", // opcionales: lo que la app cree (del paquete `ruta`)
    "latitud": 19.43, "longitud": -99.13, "precision_metros": 8 } }
```

| Resultado | Cuándo | `referencias` |
|---|---|---|
| `aplicada` | Pago aplicado sin observaciones | `pago_uuid, pago_folio, recibo_uuid, recibo_folio, folio_ticket` |
| `aplicada_con_observacion` | `excedente_a_saldo_a_favor`, `credito_liquidado` (todo a saldo a favor), `cobro_en_continuidad`, `cobertura_no_vigente` / `ruta_distinta` (la atribución KPI la decide el servidor), `folio_ticket_desconocido` | ídem |
| `en_revision` | `credito_no_identificado` (crédito/contrato desconocido: el pago **queda registrado** en revisión de Pagos y el supervisor lo asigna con `POST /pagos/{uuid}/aplicar`), `carga_invalida`, `sin_permiso` (sin `pagos.pago.registrar_campo`: no se crea el pago, la operación queda para el supervisor) | `pago_uuid` cuando el pago se registró |

- La atribución KPI (ruta, cobertura, gestor vigente y gestor operativo = quien cobró, el volante en una cobertura)
  la calcula Pagos con el historial de Rutas al instante de captura; `ruta_uuid`/`cobertura_uuid` solo se comparan.
- **Folio del ticket**: si viene `folio_ticket`, se registra el uso en `usos_folio_dispositivo` (tipo `pago`,
  `operacion_uuid_cliente` = esta operación; idempotente con la bitácora de impresión) y en el historial del pago.
  El vínculo folio → pago es: `usos_folio_dispositivo.operacion_uuid_cliente` → `operaciones_offline.referencias.pago_uuid`
  (la tabla `pagos` no tiene columna de folio de ticket).
- Con `recibo_uuid` la app puede mostrar después el recibo oficial (`GET /pagos/recibos/{uuid}` / `pdf`).

`desembolso_efectivo` (Desembolsos, `ManejadorDesembolsoOffline`):

```json
{ "uuid_cliente": "019…", "tipo": "desembolso_efectivo", "capturado_en": "2026-12-10T11:05:00-06:00",
  "agrupador": "solicitud:019…",
  "carga": {
    "solicitud_desembolso_uuid": "019…", // obligatorio
    "monto": "9650.00",                  // cadena decimal = neto a entregar de la solicitud
    "caja_uuid": null, "ruta_uuid": null, "cobertura_uuid": null, // opcionales (KPI de colocación)
    "folio_ticket": null,                // opcional (se guarda en los metadatos de la recepción)
    "latitud": 19.4, "longitud": -99.1, "precision_metros": 10 } }
```

| Resultado | Cuándo | `referencias` |
|---|---|---|
| `aplicada` | Desembolso ejecutado (crédito vigente, movimiento en la caja del gestor) | `recepcion_uuid, desembolso_uuid, credito_uuid` |
| `aplicada_con_observacion` | `sesion_continuidad`, `efectivo_insuficiente_continuidad`, `contabilizacion_pendiente`, `fondeo_no_asignado`, `ruta_desconocida` / `cobertura_desconocida`… | ídem |
| `en_revision` | Control del proceso de crédito: `solicitud_inexistente`, `estado_no_ejecutable` (no autorizada), `ya_ejecutada`, `monto_distinto`, `metodo_distinto`, `persona_bloqueada`, `sin_permiso`, `no_aplicable`; o `carga_invalida` | `recepcion_uuid` (la entrega queda registrada en `recepciones_desembolso_campo` con alerta `desembolsos.entrega_campo_en_revision`) |

### 5. Reintentos, backoff y retención local

- Backoff exponencial con jitter: espera = `min(max_segundos, base_segundos · 2^intento) · aleatorio(0.5, 1.5)`.
  Reintentar ante: sin red, timeout, 5xx, 429 (respetar `Retry-After`), `error_temporal`.
- No reintentar sin cambios ante 4xx de validación del lote completo (413, 422): corregir/dividir.
- 401: conservar todo, reautenticar, reenviar. 403: conservar todo, avisar al usuario/supervisor.
- **Retención local**: una operación se borra del dispositivo solo después de tener acuse (`aplicada`,
  `aplicada_con_observacion`, `en_revision` o `recibida`) **y** haber pasado `retencion_local_dias`. Nunca antes.
- "Caída a media sincronización": como cada operación se registra por separado y todo es idempotente, basta repetir
  el ciclo completo.

### 6. Folios de tickets (ADR 0007)

```json
POST /api/v1/sincronizacion/folios/reservar     Idempotency-Key: 019…
{ "serie": "ticket", "cantidad": 100, "jornada_uuid": "019…" }

201 { "data": { "uuid": "019…", "serie": "ticket", "prefijo": "T-ORI-0042-", "relleno": 6, "desde": 101, "hasta": 200,
  "primer_folio": "T-ORI-0042-000101", "ultimo_folio": "T-ORI-0042-000200", "usados": 0, "anulados": 0, "estado": "activo" } }
```

- Prefijo: inicial de la serie, código de la sucursal principal del gestor y `numero_corto` del dispositivo.
  La numeración es por dispositivo y nunca se repite (incluso entre bloques).
- Máximo `max_bloques_activos` (2) por serie: un tercero responde 409 con los bloques activos (repórtelos primero).
- La app usa los folios en orden, sin saltos. Al cerrar la jornada:

```json
POST /api/v1/sincronizacion/folios/reportar
{ "bloque_uuid": "019…", "cerrar": true, "motivo": "fin de jornada",
  "usados": [ { "numero": 101, "tipo_comprobante": "pago", "operacion_uuid_cliente": "019…", "usado_en": "…" } ] }
```

  Respuesta por número: `registrado`, `repetido`, `conflicto` (mismo número con otra operación; se audita),
  `fuera_de_rango`, `registrado_posterior_al_cierre`. Al cerrar, los no usados quedan **anulados** y jamás se
  reutilizan. Un uso que llegue después del cierre se acepta (nunca se pierde) y ajusta los anulados.
- Una impresión original (`numero_reimpresion: 0`) con folio también registra el uso automáticamente.

### 7. Bitácora de impresión

```json
POST /api/v1/sincronizacion/impresiones
{ "impresiones": [ { "uuid_cliente": "019…", "folio": "T-ORI-0042-000101", "tipo_comprobante": "pago",
  "numero_reimpresion": 0, "resultado": "impreso", "impreso_en": "…", "operacion_uuid_cliente": "019…", "impresora": "PT-210" } ] }
```

Por elemento: `registrada`, `repetida` (idempotente por `uuid_cliente`) o `rechazada_formato`. `resultado`:
`impreso | fallido | enviado_digital`. Las reimpresiones imprimen "REIMPRESIÓN n" y se registran con su número.

## Panel del supervisor

- Alerta: outbox `sincronizacion.operacion_en_revision` con `destinatarios.supervisores` = usuarios con asignación
  vigente en la sucursal de la operación (nivel sucursal o nodo) cuyo rol tiene `sincronizacion.revision.resolver`;
  sin ninguno, el responsable de la sucursal. Comunicaciones lo convierte en push.
- `resolver` (motivo obligatorio) → `resuelta`; `reprocesar` → `recibida` y se aplica de nuevo. Segregación: el
  supervisor no resuelve sus propias operaciones (Autorizador::verificarAprobacion). Todo se audita.
- Ámbito: la sucursal de la operación (sucursal principal del gestor al recibirla: su primera ruta del día o su
  asignación); sin sucursal solo la ven usuarios con alcance de empresa.

## Tablas

| Tabla | Contenido |
|---|---|
| `dispositivos_sincronizacion` | Estado por dispositivo: `numero_corto`, versión de app, desfase de reloj, contactos, `versiones_acusadas` (JSONB `{seccion: {version, cursor, acusado_en}}`) |
| `paquetes_sincronizacion` | Manifiesto por descarga (secciones, versiones, huellas entregadas, hash, tamaño). Inmutable salvo `acusado_en` (una vez; trigger) |
| `estado_elementos_dispositivo` | Línea base acusada por (dispositivo, sección, clave) → hash. Base del cálculo incremental |
| `cambios_pendientes_entrega` | Avisos que exigen acuse; `envios`, `acusado_en` |
| `operaciones_offline` | Operaciones recibidas. Único `(empresa, dispositivo, uuid_cliente)`. Carga JSONB inmutable + `hash_carga`; máquina de estados por trigger; nunca DELETE |
| `intentos_operacion_offline` | Rastro inmutable de cada intento/resolución/conflicto |
| `bloques_folio_dispositivo` | Rangos reservados; EXCLUDE gist sin traslape por (empresa, serie, ámbito); rango inmutable; un bloque cerrado no se reabre |
| `usos_folio_dispositivo` | Folios usados (único por bloque y número). Inmutable |
| `bitacora_impresiones` | Impresiones/reimpresiones. Único `(empresa, dispositivo, uuid_cliente)`. Inmutable |
| `intentos_rechazados_sincronizacion` | Rechazos de seguridad (401/403) sin carga. `empresa_id` nullable (un token inválido puede no revelar empresa). Inmutable |

Reserva de folios: Núcleo `Folios` entrega de uno en uno; `ServicioFoliosCampo::reservarRango()` reserva N números en
la misma tabla `secuencias_folios` con UNA sentencia atómica (`INSERT … ON CONFLICT DO UPDATE SET ultimo_valor =
ultimo_valor + N RETURNING`), serie `campo_<serie>`, ámbito `disp:<uuid>`. La fila queda bloqueada hasta el fin de la
transacción (reservas concurrentes se serializan; rangos disjuntos). Si Núcleo agrega `Folios::reservarBloque()`,
reemplazar esta llamada.

## Contratos para otros dominios

| Contrato | Registro | Quién |
|---|---|---|
| `Contratos\ProveedorPaqueteSincronizacion` (o extender `Proveedores\ProveedorPorInstantanea`) | `$app->tag([…], ProveedorPaqueteSincronizacion::ETIQUETA)` (`'sincronizacion.proveedores_paquete'`) | Pagos (`plantillas_ticket`), Cobranza, Grupos… |
| `Contratos\ManejadorOperacionOffline` | `$app->tag([…], ManejadorOperacionOffline::ETIQUETA)` (`'sincronizacion.manejadores_operacion'`) | Pagos (`pago`), Desembolsos (`desembolso_efectivo`), Cobranza (`promesa_pago`, `gestion`), Caja (`entrega_coordinadora`) |
| `Contratos\FuenteCarteraDispositivo` | `$app->bind(FuenteCarteraDispositivo::class, …)` (por omisión `FuenteCarteraDispositivoNula`) | Créditos |
| `Servicios\ServicioCambiosPendientes::registrarParaUsuario()` | llamada dentro de la transacción del dominio | Créditos (cliente retirado), Tesorería (cuenta cambiada), Pagos (plantilla nueva), Seguridad (borrar datos locales) |

Reglas para manejadores (ver docblock del contrato): nunca rechazar por negocio; usar
`ServicioCaja::sesionParaOperar()` para cobros de campo (sesión normal o de continuidad, docs/caja.md). Las únicas
negativas que Caja aún devuelve (409 `caja.sin_sucursal`, faltante físico de efectivo en sesión normal) o cualquier
otra excepción se convierten automáticamente en `en_revision` con el código de la excepción, el efecto parcial se
revierte (savepoint) y se alerta al supervisor. Usar `$operacion->uuid` como llave de idempotencia propia.

## Eventos Outbox (`version: 1`)

| Evento | Carga |
|---|---|
| `sincronizacion.operacion_aplicada` | `operacion_uuid, uuid_cliente, tipo, estado, gestor_uuid, referencias, capturado_en` |
| `sincronizacion.operacion_en_revision` | `operacion_uuid, uuid_cliente, tipo, estado, gestor_uuid, sucursal_uuid, observaciones, destinatarios{supervisores:[uuid]}, capturado_en` |
| `sincronizacion.revision_resuelta` | `operacion_uuid, uuid_cliente, tipo, resuelta_por_uuid, gestor_uuid` |

## Configuración (`configuraciones`, por empresa)

`sincronizacion.lote.max_operaciones` (200), `.lote.max_en_linea` (50), `.operacion.max_intentos` (5),
`.retencion_local_dias` (7), `.app.version_minima` ("1.0.0"), `.paquete.limite_elementos` (500),
`.reloj.tolerancia_segundos` (300), `.reintento.base_segundos` (15), `.reintento.max_segundos` (900),
`.folios.tamano_bloque` (100), `.folios.max_bloque` (1000), `.folios.max_bloques_activos` (2), `.folios.series` (["ticket"]).
`PUT /sincronizacion/configuracion {configuracion: {clave: valor}}` valida tipo y rango y audita.

## Operación

- `corelana:sincronizacion:reprocesar [--minutos=5] [--limite=500]`: reintenta operaciones que siguen `recibida`
  (fallo técnico, cola caída). Programar cada 5 minutos `onOneServer` en `routes/console.php`; los lotes grandes van a
  la cola `sincronizacion`.
- Pendiente: depuración de manifiestos acusados antiguos y de `intentos_rechazados_sincronizacion` (retención).
