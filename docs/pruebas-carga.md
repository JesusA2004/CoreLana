# Pruebas de carga (k6)

Suite de pruebas de rendimiento y corrección bajo concurrencia de la API `/api/v1`.
Su objetivo es **validar con datos** las estimaciones de `docs/capacity-planning.md`:
toda cifra de capacidad es hipótesis hasta que una corrida de esta suite la confirma.

## 1. Reglas de entorno (obligatorias)

1. **Nunca contra producción.** `k6/lib/config.js` rechaza cualquier `BASE_URL` cuyo host no
   contenga `localhost`, `staging`, `qa`, `test`, `carga`, `perf`, `.local` o `.internal`;
   para otro host de pruebas se exige `-e PERMITIR_HOST=1` (decisión consciente).
2. Entorno de **staging dedicado a carga**, con la misma topología que se quiere validar
   (nodos web, PgBouncer, réplica, Redis, Horizon). Medir en un laptop no dice nada de un VPS.
3. Proveedores externos **siempre en modo sandbox/simulador**: dispersión (desembolsos),
   buró, push, correo (Mailpit), SMS. `desembolsos.js` exige `-e DESEMBOLSOS_SANDBOX=1`.
4. Base de datos poblada con el **generador sintético** (sección 8); nunca con copia de
   datos reales (PII).
5. Usuarios de prueba con rol explícito, contraseñas solo en staging, fuera del repositorio
   (`k6/datos/*.json` está en `.gitignore`; solo se versionan los `*.example.json`).
6. Rate limiting: en staging de carga, los límites por IP de la API deben elevarse o
   desactivarse para la IP del generador de carga; los límites por usuario se mantienen
   (son parte de lo que se prueba).
7. El generador de carga corre en una máquina **distinta** a los servidores bajo prueba y
   con red suficiente (k6 consume ~1 CPU por cada 1 000–3 000 solicitudes/seg).

## 2. Estructura

```
k6/
  lib/endpoints.js     Catálogo ÚNICO de rutas (con TODO(backend) donde no existen aún)
  lib/config.js        BASE_URL, ESCENARIO, VUS/TASA/DURATION, perfiles y umbrales
  lib/auth.js          Login Sanctum, pool de tokens en setup(), revocación en teardown()
  lib/utilidades.js    UUID/Idempotency-Key, cabeceras, checks, datos (SharedArray), montos en centavos
  datos/*.example.json Formas de los archivos de datos (usuarios, clientes, creditos, cajas, gestores)
  escenarios/
    auth.js                 login -> /auth/yo -> logout
    busqueda-clientes.js    búsqueda (pg_trgm/hash) + 2ª página por cursor + ficha
    consulta-creditos.js    detalle, saldos (cadena decimal), calendario, movimientos
    cartera.js              cartera del gestor completa (cursor) + resumen por mora
    pagos.js                pagos idempotentes por tasa + reintentos con la misma llave
    pagos-concurrentes.js   contención en UN crédito, duplicados, conciliación final de saldo
    caja.js                 abrir sesión -> movimientos -> arqueo -> cierre
    desembolsos.js          desembolsos simulados (sandbox) + sondeo de estado
    sincronizacion-movil.js paquete incremental + lote offline + reenvío idempotente
    visitas.js              visitas/gestiones con ubicación y promesa de pago
    ubicacion.js            puntos GPS en lote a tasa constante (eventos/seg)
    dashboards.js           tableros (carga paralela de 3 widgets)
    exportaciones.js        reportes asíncronos: solicitar, sondear, verificar url firmada
    mixto.js                mezcla ponderada realista de todo lo anterior
```

Requisitos: k6 ≥ 0.54 (usa `import.meta.resolve` para localizar `k6/datos`). Sintaxis
verificable sin k6 con `node --check k6/escenarios/<archivo>.js`.

## 3. Cómo ejecutar

```bash
# Humo (por defecto): 1 VU, 1 minuto. Primero siempre esto.
k6 run -e BASE_URL=https://staging.ejemplo.internal k6/escenarios/consulta-creditos.js

# Carga sostenida: 200 VUs, meseta de 15 min
k6 run -e BASE_URL=... -e ESCENARIO=load -e VUS=200 -e DURATION=15m k6/escenarios/busqueda-clientes.js

# Pagos por tasa: 20 pagos/seg, estrés (x1, x2, x4)
k6 run -e BASE_URL=... -e ESCENARIO=stress -e TASA=20 k6/escenarios/pagos.js

# Rastreo GPS: 300 puntos/seg en lotes de 10 (= 30 solicitudes/seg)
k6 run -e BASE_URL=... -e ESCENARIO=load -e EVENTOS_POR_SEG=300 -e LOTE_PUNTOS=10 k6/escenarios/ubicacion.js

# Corrección bajo contención: 50 cajeros pagan el MISMO crédito
k6 run -e BASE_URL=... -e CREDITO_UUID=<uuid dedicado> -e CONCURRENCIA=50 -e MONTO=100.00 k6/escenarios/pagos-concurrentes.js

# Mezcla de referencia (capacity planning)
k6 run -e BASE_URL=... -e ESCENARIO=load -e TASA=60 -e EVENTOS_POR_SEG=200 -e DURATION=30m \
       -e DATOS_GENERADOS=1 --out json=resultados/mixto-$(date +%F).json k6/escenarios/mixto.js
```

### Variables de entorno

| Variable | Uso | Defecto |
|---|---|---|
| `BASE_URL` | URL de staging | `http://localhost:8000` |
| `ESCENARIO` | `smoke` \| `load` \| `stress` \| `spike` \| `soak` | `smoke` |
| `VUS` | VUs objetivo (scripts por VU) | 10 |
| `TASA` | iteraciones/seg objetivo (scripts por tasa; en `mixto.js` es la tasa TOTAL) | 5 |
| `DURATION` | duración de la meseta | smoke 1m, load 10m, stress 5m por escalón, spike 3m, soak 2h |
| `MAX_VUS` | tope de VUs para ejecutores por tasa | `VUS*4` |
| `DATOS_GENERADOS=1` | usar `k6/datos/<n>.json` (del generador) en lugar de `*.example.json` | — |
| `DATOS_DIR` | carpeta alternativa de datos | `k6/datos` |
| `USUARIOS_JSON` / `TOKENS_JSON` | credenciales o tokens ya emitidos (evita logins en setup) | — |
| `USUARIOS_MAX` | máximo de logins en setup | 50 (`mixto`: 200) |
| `K6_CORRIDA` | etiqueta para `referencia` de pagos/movimientos (rastrear la corrida en BD) | `local` |
| `PROB_REINTENTO` | fracción de pagos reenviados con la misma llave (`pagos.js`) | 0.1 |
| `CREDITO_UUID`, `CONCURRENCIA`, `MONTO` | `pagos-concurrentes.js` | primer crédito, 20, `100.00` |
| `EVENTOS_POR_SEG`, `LOTE_PUNTOS` | `ubicacion.js`, `mixto.js` | 50, 10 |
| `OPERACIONES_POR_LOTE` | `sincronizacion-movil.js` | 25 |
| `MOVIMIENTOS_POR_SESION`, `VUS_CAJA` | `caja.js`, `mixto.js` | 10, 5 |
| `MAX_ESPERA_S`, `INTERVALO_SONDEO_S`, `UMBRAL_REPORTE_MS` | `exportaciones.js` | 600, 5, 300000 |
| `PESOS_JSON` | pesos de la mezcla en `mixto.js` | ver archivo |
| `DESEMBOLSOS_SANDBOX=1` | confirma proveedor simulado (`desembolsos.js`, y lo incluye en `mixto.js`) | — |
| `PERMITIR_HOST=1` | permite un host que no parece de pruebas | — |

## 4. Escenarios (perfiles de carga)

| Escenario | Por VU (`ramping-vus`) | Por tasa (`ramping-arrival-rate`) | Pregunta que responde |
|---|---|---|---|
| `smoke` | 1 VU constante, 1 min | 1 it/s constante | ¿Funciona el flujo? (gate antes de todo) |
| `load` | 2 min rampa → `VUS` meseta `DURATION` → 1 min bajada | igual con `TASA` | ¿Cumple SLO con la carga esperada del tier? |
| `stress` | escalones `VUS`, `2×`, `4×` (meseta `DURATION` c/u) | escalones `TASA`, `2×`, `4×` | ¿Dónde se rompe y cómo degrada? (punto de saturación) |
| `spike` | base `VUS/10` → `5×VUS` en 30 s → vuelve | base `TASA/10` → `5×TASA` | ¿Sobrevive a picos (quincena, 9:00 h en cajas) y se recupera? |
| `soak` | `VUS` durante 2 h (o `DURATION`) | `TASA` durante 2 h | Fugas de memoria en workers, bloat, crecimiento de colas, deriva de latencia |

Los flujos donde importa el *ritmo* (pagos, GPS, desembolsos, exportaciones, toda la mezcla)
usan ejecutores por **tasa de llegada** (modelo abierto): si el sistema se frena, k6 no
"espera" y la cola de solicitudes crece, como en la vida real. Los flujos de usuario
interactivo (búsqueda, consulta, caja, tableros) usan VUs con tiempo de pensamiento.

## 5. Umbrales

Globales (todas las solicitudes):

| Escenario | p95 | p99 | `http_req_failed` |
|---|---|---|---|
| smoke | < 500 ms | < 1 000 ms | < 1 % |
| load | < 500 ms | < 1 200 ms | < 1 % |
| stress | < 1 500 ms | < 3 000 ms | < 5 % |
| spike | < 2 000 ms | < 4 000 ms | < 5 % |
| soak | < 600 ms | < 1 500 ms | < 0.5 % |

Por tipo de operación (etiqueta `tipo`), valores para smoke/load/soak; en stress se
multiplican ×2.5 y en spike ×3:

| `tipo` | p95 | p99 | Ejemplos |
|---|---|---|---|
| `lectura` | 300 ms | 800 ms | búsqueda, crédito, saldos, cartera, estado de reporte |
| `escritura` | 500 ms | 1 200 ms | visitas |
| `financiera` | 800 ms | 2 000 ms | pagos, caja, desembolsos (transacción + lock + folio + auditoría + outbox) |
| `ubicacion` | 250 ms | 600 ms | lote de puntos GPS (insert + encolar geocerca) |
| `sincronizacion` | 1 500 ms | 4 000 ms | paquete incremental, lote offline |
| `tablero` | 800 ms | 2 000 ms | tableros (deben salir de snapshots/caché) |
| `exportacion` | 1 000 ms | 2 500 ms | solo la SOLICITUD (202); la generación va en cola |
| `auth` | 600 ms | 1 500 ms | login (hash de contraseña caro a propósito) |

Métricas de corrección (deben ser **0** siempre, en cualquier escenario):

| Métrica | Script | Significado |
|---|---|---|
| `inconsistencias` | pagos-concurrentes | pago duplicado por la misma llave, sobrepago, saldo final ≠ saldo inicial − Σ pagos |
| `pagos_idempotencia_rota` | pagos, mixto | reintento con la misma llave devolvió otro pago |
| `sync_operaciones_duplicadas` | sincronizacion-movil, mixto | reenvío de lote offline creó operaciones nuevas |
| `reportes_fallidos` | exportaciones, mixto | un reporte terminó en `fallido` |

Respuestas de negocio esperadas (no cuentan como error de infraestructura, se configuran
con `http.setResponseCallback`): `409` (llave en curso, sesión de caja ya abierta, jornada
cerrada), `422` (regla de negocio: sobrepago, crédito liquidado), `429` (límite de reportes
simultáneos). Cualquier `5xx` es error.

## 6. Qué medir del lado servidor durante cada corrida

Sin estas métricas la corrida no sirve para capacity planning. Antes de iniciar:
`SELECT pg_stat_statements_reset();` y anotar `pg_current_wal_lsn()`.

| Componente | Qué capturar | Cómo |
|---|---|---|
| PostgreSQL | Top 20 consultas por `total_exec_time` y `mean_exec_time`; `calls`; `shared_blks_read` vs `hit` | `pg_stat_statements` (dashboard Grafana "PostgreSQL") |
| PostgreSQL | Conexiones activas/idle in transaction, esperas por lock, deadlocks (delta de `pg_stat_database.deadlocks`) | `pg_stat_activity`, `pg_locks`, postgres_exporter |
| PostgreSQL | WAL generado (`pg_wal_lsn_diff(fin, inicio)`) → extrapolar WAL/día | consulta manual antes/después |
| PostgreSQL | Retraso de réplica (bytes y segundos), checkpoints, autovacuum en tablas calientes | postgres_exporter, `pg_stat_replication`, `pg_stat_user_tables` |
| PgBouncer | `cl_waiting`, `sv_active`, `avg_wait_time`, `maxwait` | `SHOW POOLS; SHOW STATS;` |
| Horizon / colas | Espera y throughput por cola (`financiero`, `eventos`, `geolocalizacion`, `reportes`, `notificaciones`…), jobs fallidos, memoria por worker | Horizon / métricas Redis |
| Outbox | Pendientes (`SELECT count(*) FROM eventos_outbox WHERE publicado_en IS NULL`) y edad del más antiguo | consulta cada 30 s |
| Redis | `used_memory`, `evicted_keys` (cache), `instantaneous_ops_per_sec`, latencia | redis_exporter |
| PHP-FPM | procesos activos vs `pm.max_children`, `listen queue`, memoria por proceso | php-fpm status / exporter |
| Nodos | CPU, RAM, load, red, IOPS y latencia de disco del primario | node_exporter |
| App | Logs con `id_correlacion` (las solicitudes de k6 llevan `X-Correlation-Id: k6-<uuid>`) | canal de logs JSON |

## 7. Criterios de aceptación

Una corrida `load` de `mixto.js` sobre un tier se considera **aprobada** si:

1. Todos los umbrales de k6 pasan (salida con código 0) y las métricas de corrección son 0.
2. Cero respuestas `5xx` atribuibles a la aplicación; cero deadlocks no reintentados.
3. Espera en cola p95: `financiero` < 5 s, `eventos` < 10 s, `geolocalizacion` < 30 s,
   `notificaciones` < 60 s; `reportes`: inicio < 5 min y ningún job supera su timeout.
4. Outbox: pendientes estables (no crecen durante la meseta), edad máxima < 30 s.
5. PgBouncer sin `cl_waiting` sostenido > 10 s; PostgreSQL primario con CPU < 70 % y
   sin I/O de disco saturado; réplica con retraso p95 < 5 s.
6. PHP-FPM con `listen queue` = 0 la mayor parte del tiempo y procesos activos < 80 % de `pm.max_children`.
7. **Soak**: memoria de workers y FPM plana (sin crecimiento monotónico), deriva de p95
   entre la primera y la última media hora < 10 %, bloat de tablas calientes estable.
8. **Stress**: se documenta el punto de saturación (tasa a la que p95 o errores rompen
   umbral) y el componente que satura primero. El sistema debe **degradar con 429/503
   controlados**, no con timeouts en cascada, y recuperarse solo al bajar la carga.
9. `pagos-concurrentes.js` con `CONCURRENCIA` ≥ 50 sin inconsistencias y con
   p99 financiero < 5 s (la contención serializa: se acepta latencia alta, nunca error de saldo).

Resultados: guardar `--out json=...` y el resumen, junto con capturas de Grafana y el
volcado de `pg_stat_statements`, en el registro de corridas (fecha, commit, tier, perfil
de datos). Actualizar `docs/capacity-planning.md` con lo medido.

## 8. Endpoints pendientes (TODO backend)

Todas las rutas viven en `k6/lib/endpoints.js`; las marcadas `TODO(backend): confirmar`
aún no existen o no tienen contrato cerrado. Cuando el dominio publique su ruta, se
corrige **solo** ese archivo (y el cuerpo en el script si cambió el contrato).

| Clave | Ruta supuesta | Dominio | Contrato asumido |
|---|---|---|---|
| `authToken` | `POST /api/v1/auth/token` | Seguridad | `{usuario, password, nombre_dispositivo}` → `data.token` |
| `authYo` / `authCerrar` | `GET /auth/yo`, `DELETE /auth/token` | Seguridad | usuario actual; revoca token actual |
| `clientes`, `cliente` | `GET /clientes?q=&cursor=&por_pagina=`, `GET /clientes/{uuid}` | Personas | `meta.next_cursor` |
| `credito*` | `GET /creditos/{uuid}`, `/saldos`, `/calendario`, `/movimientos`, `/pagos?referencia=` | Créditos / Pagos | `data.saldo_exigible` cadena decimal; pagos con `estado`, `monto` |
| `cartera`, `carteraResumen` | `GET /cobranza/cartera`, `/cobranza/cartera/resumen` | Cobranza | cartera del usuario por cursor |
| `pagos` | `POST /pagos` | Pagos | `{credito_uuid, monto, medio_pago, referencia, canal}` + `Idempotency-Key` → `data.uuid`; 422 sobrepago; 409 llave en curso o cuerpo distinto |
| `cajaSesion*` | `POST /caja/sesiones`, `/{uuid}/movimientos`, `/arqueos`, `/cierre` | Caja | idempotentes; arqueo devuelve `data.diferencia` |
| `desembolsos` | `POST /desembolsos`, `GET /desembolsos/{uuid}` | Desembolsos | asíncrono, `data.estado` |
| `sincronizacion*` | `GET /sincronizacion/paquete?desde_version=`, `POST /sincronizacion/operaciones` | Sincronización | `data.resultados[]` por operación (`aceptada`/`duplicada`/`rechazada`) |
| `visitas` | `POST /cobranza/visitas` | Cobranza | `uuid` del cliente como idempotencia |
| `jornadaPuntos` | `POST /cobranza/jornadas/{uuid}/puntos` | Cobranza y territorio | lote de puntos; 409 fuera de jornada |
| `tablero*` | `GET /tableros/{cartera,cobranza,caja}` | Cortes y reportes | servidos desde snapshots/caché |
| `reportesSolicitudes`, `reporteSolicitud` | `POST /reportes/solicitudes` (202), `GET /reportes/solicitudes/{uuid}` | Cortes y reportes | `data.estado`, `data.progreso`, `data.url_descarga` (firmada) |

Decisiones de negocio abiertas que afectan las verificaciones: política de sobrepago
(rechazo 422 vs saldo a favor), catálogo de medios de pago, tipos de movimiento de caja,
tipos de operación offline, estados finales de desembolso y de reporte.

## 9. Contrato del generador de datos sintéticos

Lo implementan los agentes de backend (dominio Núcleo, con apoyo de cada dominio dueño de
tablas). Este documento es su especificación.

### 9.1 Firma

```
php artisan corelana:datos-sinteticos
    {--perfil=pequeno : pequeno|mediano|grande|masivo (fija valores por defecto de lo demás)}
    {--empresas=1 : empresas sintéticas a crear}
    {--sucursales= : sucursales por empresa}
    {--clientes= : clientes por empresa; acepta sufijos 10k, 100k, 1M}
    {--creditos-por-cliente=1.2 : promedio (incluye históricos liquidados)}
    {--meses-historia=12 : meses de operación simulada hacia atrás desde hoy}
    {--movimientos= : movimientos de crédito promedio por crédito (por defecto derivado de frecuencia y meses)}
    {--puntos-gps= : total de puntos de rastreo a generar (0 = ninguno)}
    {--gestores= : gestores por sucursal}
    {--cajas= : cajas por sucursal}
    {--semilla=20260101 : semilla del generador; misma semilla + mismas opciones = mismos datos}
    {--lote=5000 : filas por COPY/INSERT}
    {--salida-k6=k6/datos : carpeta donde escribir los JSON de fixtures}
    {--solo-esquema-check : solo verifica esquema y estima volumen/disco; no escribe}
    {--confirmar : obligatorio para escribir}
```

### 9.2 Reglas de seguridad

1. **Se niega a ejecutar si `app()->isProduction()`** (`APP_ENV=production`), sin opción
   para forzarlo. También se niega si `--confirmar` no está presente (salvo `--solo-esquema-check`).
2. Se niega si la base ya contiene empresas sintéticas con la misma semilla (no hay
   "reemplazar": las tablas inmutables no admiten DELETE). Flujo previsto: base dedicada
   (`corelana_carga`) recién migrada.
3. Las empresas creadas se marcan como sintéticas (clave/RFC con prefijo `SINT-` y bandera
   en metadatos) para que nunca se confundan con clientes reales.
4. Nunca llama a proveedores externos (buró, dispersión, push, correo); no encola
   notificaciones.
5. Contraseñas de usuarios de prueba: tomadas de `K6_PASSWORD` (variable de entorno), nunca
   impresas en log.

### 9.3 Determinismo

- Un solo generador pseudoaleatorio sembrado (`Random\Randomizer` con
  `Random\Engine\Xoshiro256StarStar(semilla)`), Faker `es_MX` sembrado con la misma semilla.
- UUIDs públicos derivados del generador (formato UUIDv7 con marca de tiempo = fecha
  simulada del registro), de modo que dos corridas con igual semilla producen los mismos
  UUID y los fixtures de k6 son reproducibles.
- Orden de generación fijo (empresa → organización → productos → personas → créditos →
  historia día por día → cortes) y sin paralelismo que altere el orden de consumo de la semilla
  (si se paraleliza, una sub-semilla derivada por empresa/sucursal).

### 9.4 Inserción e invariantes

- Inserción masiva con `COPY ... FROM STDIN` (`Pdo\Pgsql::copyFromArray`) o `INSERT`
  multi-fila por lotes de `--lote`, en transacciones por lote. **Sin Eloquent** (sin
  eventos, observers, casts por fila).
- Lo que se salta es Eloquent, **no los invariantes**: triggers (`corelana_prohibir_modificacion`),
  CHECK, UNIQUE y FK permanecen activos. Prohibido `session_replication_role = replica` y
  `ALTER TABLE ... DISABLE TRIGGER`.
- Los cálculos financieros (calendario de amortización, intereses, prelación de
  aplicación de pagos, devengos) se hacen con los **servicios de dominio puros** (sin
  persistencia), los mismos que usa la aplicación, con `Decimal` (brick/math). Nunca float.
- Consistencia obligatoria:
  - `saldos_credito` = resultado de aplicar en orden los `movimientos_credito` del crédito.
  - cada `pagos` aplicado tiene `aplicaciones_pago` que suman su monto y `recibos` con folio.
  - cada póliza tiene partidas cuadradas (Σ debe = Σ haber).
  - sesiones de caja históricas cerradas con arqueo y corte; ninguna abierta salvo las
    destinadas a k6 (que se dejan cerradas para que `caja.js` las abra).
  - movimientos solo por INSERT; correcciones como reversos que referencian al original
    (generar un ~0.5 % de reversos para ejercitar ese camino).
  - `cortes_cartera` mensuales cerrados con sus `snapshots_cartera`.
  - todo registro con el `empresa_id` correcto; ningún cruce entre empresas.
- **Folios**: se reservan por bloques dentro de la transacción del lote. Requiere que
  `App\Nucleo\Folios\Folios` exponga una reserva de bloque (p. ej.
  `reservarBloque(serie, ambito, cantidad): array{desde:int, hasta:int}` con
  `UPDATE secuencias_folios SET ... RETURNING`); nunca `MAX()+1`.
- **Particiones**: antes de insertar, crea las particiones de `bitacoras_auditoria` y
  `puntos_rastreo` para todo el rango de `--meses-historia` (más los meses futuros que
  ya crea el programador). Al final verifica que las particiones DEFAULT estén vacías.
- Al terminar: `ANALYZE` de cada tabla tocada; `VACUUM (ANALYZE)` de `puntos_rastreo` y
  `movimientos_credito`; reporte de filas y tamaño por tabla.
- Progreso visible (barra por etapa) y tiempo por etapa; si falla un lote, aborta con el
  último lote confirmado indicado (sin reanudación automática en la primera versión).

### 9.5 Salida para k6

Escribe en `--salida-k6` (por defecto `k6/datos/`, ignorado por git) archivos con
**exactamente** la forma de los `*.example.json`:

| Archivo | Contenido | Tamaño |
|---|---|---|
| `usuarios.json` | usuarios por rol (cajero, gestor, ejecutivo, tesorero, gerente_sucursal, supervisor, director, contador) con `password` = `K6_PASSWORD` | ≤ 2 000 |
| `clientes.json` | uuid, empresa, sucursal, `termino_busqueda` (apellido parcial, teléfono, etc.) | muestra de 5 000 |
| `creditos.json` | uuid, cliente, sucursal, `saldo_exigible`, `pago_sugerido`, `referencia_pago`; el primero con `"dedicado_concurrencia": true` y saldo alto, reservado a `pagos-concurrentes.js` | muestra de 10 000 vigentes |
| `cajas.json` | una caja por cajero de prueba, sin sesión abierta, `fondo_inicial` | = cajeros |
| `gestores.json` | jornada **abierta hoy**, ruta, dispositivo, centro y radio de geocerca, `version_paquete` | = gestores de prueba |

Las muestras se eligen con la misma semilla y se reparten entre sucursales y empresas.

### 9.6 Perfiles de volumen

Valores por defecto por perfil (por empresa salvo indicación). Disco = tablas + índices,
estimación ±50 % a confirmar con `pg_total_relation_size` tras generar.

| Concepto | pequeño | mediano | grande | masivo |
|---|---|---|---|---|
| Empresas | 1 | 2 | 5 | 10 |
| Sucursales (total) | 10 | 50 | 500 | 1 000 |
| Clientes (total) | 10 k | 100 k | 1 M | 10 M |
| Créditos (×1.2) | 12 k | 120 k | 1.2 M | 12 M |
| Meses de historia | 12 | 24 | 24 | 24 |
| Cuotas | ~300 k | ~3 M | ~30 M | ~300 M |
| Movimientos de crédito | ~360 k | ~6 M | ~60 M | ~600 M |
| Pagos (+detalles, aplicaciones, recibos) | ~250 k | ~4 M | ~40 M | ~400 M |
| Partidas contables | ~1 M | ~16 M | ~160 M | ~1 600 M |
| Gestores | 50 | 250 | 2 500 | 10 000 |
| Puntos GPS (por defecto: 3 meses en línea) | ~1.5 M | ~15 M | ~150 M | ~600 M |
| Bitácora de auditoría | ~1 M | ~8 M | ~80 M | ~800 M |
| Disco estimado | ~3 GB | ~35 GB | ~350 GB | ~3.5 TB |
| Tiempo de generación (orientativo, 8 vCPU) | minutos | ~1 h | ~10 h | días; por empresa en paralelo |

El perfil `masivo` no se genera completo para pruebas rutinarias: se usa para validar
planes de consulta, particionado y mantenimiento (VACUUM, índices, respaldos/restauración).

### 9.7 `--solo-esquema-check`

Sin escribir nada: verifica extensiones (`postgis`, `citext`, `pg_trgm`, `btree_gist`),
tablas requeridas, particionado de `bitacoras_auditoria`/`puntos_rastreo`, índices que
empiezan por `empresa_id`, triggers de inmutabilidad presentes; imprime filas y disco
estimados para las opciones dadas y el espacio libre del tablespace. Código de salida ≠ 0
si falta algo.

### 9.8 Consultas de validación posteriores

Nombres de columnas a ajustar a las migraciones reales de cada dominio.

```sql
-- 1. Volumen y tamaño por tabla
SELECT relname, n_live_tup, pg_size_pretty(pg_total_relation_size(relid)) AS total
  FROM pg_stat_user_tables ORDER BY pg_total_relation_size(relid) DESC LIMIT 30;

-- 2. Particiones DEFAULT vacías (si no, el programador de particiones fallará)
SELECT 'bitacoras_auditoria_default' AS t, count(*) FROM bitacoras_auditoria_default
UNION ALL SELECT 'puntos_rastreo_default', count(*) FROM puntos_rastreo_default;

-- 3. Pólizas cuadradas
SELECT poliza_id FROM partidas_contables
 GROUP BY poliza_id HAVING sum(debe) <> sum(haber) LIMIT 10;

-- 4. Saldo del crédito = efecto acumulado de sus movimientos
SELECT c.id FROM creditos c
  JOIN saldos_credito s ON s.credito_id = c.id
  JOIN (SELECT credito_id, sum(efecto_capital) AS capital FROM movimientos_credito GROUP BY credito_id) m
    ON m.credito_id = c.id
 WHERE s.saldo_capital <> m.capital LIMIT 10;

-- 5. Aplicaciones de pago suman el monto del pago
SELECT p.id FROM pagos p JOIN aplicaciones_pago a ON a.pago_id = p.id
 WHERE p.estado = 'aplicado' GROUP BY p.id, p.monto HAVING sum(a.monto) <> p.monto LIMIT 10;

-- 6. Sin cruces entre empresas
SELECT count(*) FROM pagos p JOIN creditos c ON c.id = p.credito_id WHERE p.empresa_id <> c.empresa_id;

-- 7. Folios únicos por serie/ámbito
SELECT empresa_id, serie, folio, count(*) FROM recibos
 GROUP BY 1, 2, 3 HAVING count(*) > 1 LIMIT 10;

-- 8. Ningún saldo negativo
SELECT count(*) FROM saldos_credito WHERE saldo_capital < 0;

-- 9. Estadísticas al día (planner)
SELECT relname, last_analyze, last_autoanalyze FROM pg_stat_user_tables
 WHERE coalesce(last_analyze, last_autoanalyze) IS NULL AND n_live_tup > 0;
```

Todas deben devolver 0 filas / 0 (salvo la 1 y la 9 informativas). El comando puede
ejecutarlas al final con `--validar` (opcional) y salir con código ≠ 0 si alguna falla.
