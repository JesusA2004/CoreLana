# Rendimiento: consultas, índices y límites

Pase de rendimiento de plataforma (diciembre 2026). Método, hallazgos con números, cambios y
recomendaciones de operación. Complementa [postgresql.md](postgresql.md), [escalamiento.md](escalamiento.md)
y [capacity-planning.md](capacity-planning.md).

## Método

1. **Perfil de consultas de las suites.** `pg_stat_statements` no está disponible para el rol `corelana`
   (no superusuario) en el entorno local, así que se perfiló en la capa de Laravel: una conexión
   `PostgresConnection` instrumentada (bootstrap temporal fuera del repositorio) agregó tiempo y número de
   ejecuciones por SQL normalizado mientras corrían las 590 pruebas de Organización, Personas, Productos,
   Contabilidad, Tesorería, Originación, Rutas, Comunicaciones, Fondeo, Grupos, Riesgos y Gastos
   (1 785 consultas distintas, 171 s de tiempo de base de datos). En producción usar `pg_stat_statements`
   (ver consultas al final).
2. **EXPLAIN (ANALYZE, BUFFERS)** de las consultas calientes sobre datos sintéticos generados con
   `generate_series` en la base de pruebas (`corelana_t1`, se eliminan con `migrate:fresh`): 200 000 personas
   y clientes en 20 empresas (una empresa pequeña con el 1 %), 100 000 notificaciones de 120 días y 300 000
   filas de bitácora en 12 particiones mensuales. Medición antes/después de cada índice.
3. **N+1**: `Model::shouldBeStrict()` ya impide la carga perezosa fuera de producción, pero los
   presentadores resolvían cada llave foránea a uuid con una consulta explícita por campo y fila. Se midió el
   número de consultas por solicitud con `DB::listen` y se agregaron pruebas `RendimientoConsultasTest`
   que exigen un número de consultas constante respecto del tamaño de la página.

## Hallazgos y cambios

### Consultas (datos sintéticos)

| Consulta | Antes | Después | Cambio |
|---|---|---|---|
| Personas: listado de una empresa pequeña (1 % de 200k), `ORDER BY uuid LIMIT 26` | 0,91 ms, 62 buffers (índice global `uuid` + filtro) | 0,31 ms, 26 buffers | `personas (empresa_id, uuid)` |
| Clientes: ídem | 0,73 ms, 50 buffers | 0,25 ms, 26 buffers | `clientes (empresa_id, uuid)` |
| Bandeja: contador de no leídas (100k notificaciones) | 31,0 ms, Seq Scan 1 640 buffers | 12,0 ms en frío (Index Only Scan, 371 buffers) | parcial `notificaciones_no_leidas` |
| Bandeja: página de notificaciones | 0,08 ms (pkey) | 0,09 ms | ya óptima |
| Retención: lote de 5 000 notificaciones leídas >60 d (50 % candidatas) | 133 ms | 65 ms | con muchas candidatas el planificador elige Seq Scan (correcto); el índice `created_at` sirve en régimen estable (pocas candidatas por día) |
| Bitácora: historial de entidad sin rango (12 particiones, 300k filas) | 16,1 ms, 5 848 buffers (bitmap por partición) | 0,94 ms, 31 buffers | parcial `(empresa_id, recurso_uuid, creado_en)` |
| Bitácora: un mes, 1.ª página | 0,16 ms (solo 1 partición) | 0,15 ms | rango obligatorio = poda |
| Bitácora: un mes, página siguiente por cursor | 0,12 ms, 23 buffers | 0,15 ms, Index Only Scan 5 buffers | `(empresa_id, creado_en DESC, id DESC)` |
| Bitácora: usuario en un mes | 1,40 ms, 502 buffers | 0,09 ms, 2 buffers | `(empresa_id, usuario_id, creado_en)` |
| Bitácora: prefijo de acción en un mes | 1,18 ms | 1,25 ms | sin índice nuevo (descartado) |

### N+1 en listados (consultas por página)

| Endpoint | Antes (página de N) | Después | Cambio |
|---|---|---|---|
| `GET /api/v1/rutas` | 8 por fila (7 uuid + caja) → ~330 con 40 rutas | constante (no depende de N) | `PresentadorRutas::lista()` precarga uuid, ubicaciones y encargados de caja por tabla |
| `GET /api/v1/rutas/{jornadas,coberturas,alertas,visitas}` | 4–8 por fila (+1 ubicación) | constante | ídem |
| `GET /api/v1/grupos` | 7 por fila (5 uuid + conteo H/M + ubicación) | constante | `PresentadorGrupos::conPrecarga()` + `ServicioGrupos::ubicaciones()` en lote |
| `GET /api/v1/originacion/solicitudes` | 6 por fila (usuarios) | +1 consulta por página | `PrecargaUuids::durante()` |
| `GET /api/v1/originacion/prospectos` | 1 por fila | +1 por página | ídem |
| `GET /api/v1/tesoreria/traslados*` | 2–3 por fila | +2 por página | ídem |
| `GET /api/v1/riesgos/{alertas,coincidencias}` | 1 por fila | +1 por página | `PrecargaUuids::lista()` |

`App\Nucleo\Rendimiento\PrecargaUuids` es el mecanismo reutilizable: el presentador consulta primero el
mapa precargado y, fuera de un listado, hace la consulta puntual original (comportamiento idéntico). El
mapa vive solo durante la serialización de la página.

### Perfil de las suites (tiempo total de base de datos)

| SQL | Ejecuciones | ms totales | Observación |
|---|---|---|---|
| `insert into cuentas_contables` + `exists` + `select ... for update` + `select by id` | ~10 000 c/u | ~41 000 | Siembra del catálogo contable por empresa: 4 consultas por cuenta. Es aprovisionamiento (una vez por empresa), no camino caliente; candidato a inserción en lote si el alta de empresas se vuelve masiva. |
| `insert into lineas_reglas_contabilizacion` | 11 644 | 13 100 | Ídem (reglas plantilla por empresa). |
| `INSERT INTO bitacoras_auditoria` | 3 638 | 4 476 (1,2 ms) | Escritura por operación; 3 índices secundarios. Se retiró el índice `(recurso_tipo, recurso_id)` sin lectores. |
| `select ... from configuraciones where empresa_id and clave` | 1 125 | 1 151 | Lectura repetida de configuración por solicitud; candidata a caché por empresa (llave con empresa) cuando haya Redis. |
| `select max(numero_linea) from partidas_contables where poliza_id` | 454 | 1 128 | Por partida; cubierto por el índice de la póliza. |

Ninguna consulta de lectura de las suites superó 30 ms de media con datos de prueba; los riesgos reales
aparecen con volumen (tabla anterior).

### Paginación

Todos los listados de los dominios terminados usan `cursorPaginate` (keyset). Única excepción encontrada:
`Caja/EntregasControlador` usa `paginate()` (OFFSET + COUNT) — dominio Caja, informado a su dueño.
La bitácora pagina por `(creado_en, id)` con comparación de filas.

## Índices agregados / retirados

| Tabla | Índice | Motivo |
|---|---|---|
| bitacoras_auditoria | `(empresa_id, creado_en DESC, id DESC)` (reemplaza `(empresa_id, creado_en DESC)`) | búsqueda + cursor sin ordenar en memoria |
| bitacoras_auditoria | `(empresa_id, recurso_uuid, creado_en DESC) WHERE recurso_uuid IS NOT NULL` | historial de entidad |
| bitacoras_auditoria | `(empresa_id, usuario_id, creado_en DESC)` (reemplaza `(usuario_id, creado_en DESC)`) | filtro por usuario dentro de la empresa |
| bitacoras_auditoria | (descartado) `(empresa_id, accion varchar_pattern_ops, creado_en)` | medido sin uso: el planificador prefiere el índice por fecha con LIMIT |
| bitacoras_auditoria | retirado `(recurso_tipo, recurso_id)` | sin empresa, sin lectores |
| personas, clientes | `(empresa_id, uuid)` | listados por cursor ordenados por uuid dentro de la empresa |
| notificaciones | `(empresa_id, usuario_id) WHERE visible_en_bandeja AND leida_en IS NULL` | contador de no leídas de la bandeja |
| notificaciones, envios_notificacion | `(created_at)` | retención por lotes |
| eventos_outbox | `(publicado_en) WHERE publicado_en IS NOT NULL` | retención |
| eventos_procesados | `(procesado_en)` | retención |

## Límites por conexión

`config/database.php` → `connections.{pgsql,reportes}.limites`, aplicados por
`App\Dominios\Auditoria\Escuchas\AplicarLimitesConexion` al abrir la conexión:

| Conexión | statement_timeout | lock_timeout | idle_in_transaction | Dónde |
|---|---|---|---|---|
| pgsql (app) | 30 s (`DB_STATEMENT_TIMEOUT_MS`) | 10 s | 60 s | solicitudes HTTP (consola solo con `DB_LIMITES_EN_CONSOLA`) |
| reportes (réplica) | 15 min | 10 s | 5 min | también en consola (workers de la cola `reportes`) |

Las migraciones y el mantenimiento no heredan el límite de 30 s (un `CREATE INDEX` en producción tarda
más); la retención fija sus propios límites por lote. Con PgBouncer en modo transacción (`DB_PGBOUNCER`)
el `SET` de sesión se omite: configurar en el rol, p. ej.
`ALTER ROLE corelana_app SET statement_timeout = '30s'; ALTER ROLE corelana_reportes SET statement_timeout = '15min';`.

## Autovacuum y fillfactor (tablas de actualización intensiva)

Tablas con UPDATE frecuente de la misma fila: `saldos_credito`, `sesiones_caja`, `cajas`
(`sesion_vigente_id`), `secuencias_folios`, `eventos_outbox` (`publicado_en`, intentos), `jornadas_campo`
(contadores), `claves_idempotencia`. **Aplicado** en la migración original de cada dominio dueño
(Núcleo `2026_01_01_000100`, Contabilidad `2026_01_06_000100`, Créditos `2026_01_09_000200/300/400`,
Caja `2026_01_11_000100`, Rutas `2026_01_13_000200`) y verificado por
`tests/Feature/Nucleo/AlmacenamientoTablasTest.php`. Además: `saldos_credito_conceptos` (fillfactor 85),
`cuotas` (85), `cajas` (90), `claves_idempotencia` (scale 0.01, threshold 1000):

```sql
-- Deja espacio libre en cada página para actualizaciones HOT (sin tocar índices).
ALTER TABLE saldos_credito   SET (fillfactor = 80, autovacuum_vacuum_scale_factor = 0.02, autovacuum_analyze_scale_factor = 0.02);
ALTER TABLE sesiones_caja    SET (fillfactor = 85, autovacuum_vacuum_scale_factor = 0.05);
ALTER TABLE secuencias_folios SET (fillfactor = 70, autovacuum_vacuum_scale_factor = 0.0, autovacuum_vacuum_threshold = 1000);
ALTER TABLE eventos_outbox   SET (fillfactor = 90, autovacuum_vacuum_scale_factor = 0.02);
ALTER TABLE jornadas_campo   SET (fillfactor = 85);
```

- No indexar columnas que cambian en cada actualización (rompe HOT): p. ej. `ultimo_punto_en`, contadores.
- Tablas de solo inserción (`movimientos_credito`, `movimientos_caja`, `partidas_contables`; aplicado):
  `autovacuum_vacuum_insert_scale_factor` bajo (0.05) para mantener el mapa de visibilidad y permitir
  index-only scans. Las particionadas (`bitacoras_auditoria`, `puntos_rastreo`) no admiten parámetros de
  almacenamiento en la tabla padre: se ajustan por partición o con la configuración global.
- Global sugerido para producción: `autovacuum_max_workers = 5`, `autovacuum_naptime = 15s`,
  `autovacuum_vacuum_cost_limit = 2000`, `maintenance_work_mem = 1GB`.

## Consultas de diagnóstico en producción

```sql
-- Requiere shared_preload_libraries = 'pg_stat_statements' y CREATE EXTENSION pg_stat_statements.
SELECT round(total_exec_time) AS total_ms, calls, round(mean_exec_time::numeric, 2) AS media_ms, left(query, 160)
  FROM pg_stat_statements ORDER BY total_exec_time DESC LIMIT 25;
-- Índices nunca usados (tras semanas de operación; excluye únicos/PK):
SELECT s.relname, s.indexrelname, s.idx_scan, pg_size_pretty(pg_relation_size(s.indexrelid))
  FROM pg_stat_user_indexes s JOIN pg_index i ON i.indexrelid = s.indexrelid
 WHERE s.idx_scan = 0 AND NOT i.indisunique ORDER BY pg_relation_size(s.indexrelid) DESC;
-- Tablas con más lecturas secuenciales que por índice:
SELECT relname, seq_scan, idx_scan, n_live_tup FROM pg_stat_user_tables WHERE seq_scan > idx_scan AND n_live_tup > 10000;
```

## Entorno local: incidente durante la medición

Con varios agentes ejecutando suites en paralelo, el clúster local (Windows, `max_connections = 200`)
agotó la tabla de candados (`out of shared memory`, `max_locks_per_transaction`) y después un backend
falló al iniciar (`0xC0000142`, típico de agotamiento del *desktop heap* de Windows al crear procesos);
el postmaster quedó sin poder reservar memoria compartida y requirió reinicio manual. Recomendación local:
`max_locks_per_transaction = 512` (ya aplicado), limitar suites concurrentes y desactivar trabajadores
paralelos en sesiones de carga masiva (`SET max_parallel_workers_per_gather = 0`).
