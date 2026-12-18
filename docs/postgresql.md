# PostgreSQL en CoreLana

Versión 18 con PostGIS 3.7. Las configuraciones de referencia están en `infra/postgresql/`.
Arquitectura de lecturas y réplicas: `docs/arquitectura-distribuida.md` §5. Respaldos:
`docs/backup-recovery.md`.

## 1. Conexiones y roles

| Rol | Uso | Ajustes por rol |
|---|---|---|
| `corelana_migraciones` | dueño del esquema; solo el host migrador | `lock_timeout=5s` |
| `corelana` | app web y colas (DML) | `statement_timeout=30s`, `lock_timeout=10s`, `idle_in_transaction_session_timeout=60s` |
| `corelana_reportes` | conexión `reportes` (réplica) | `default_transaction_read_only=on`, `statement_timeout=15min`, `work_mem=128MB` |
| `corelana_monitor` | exporters (`pg_monitor`) | — |
| `replicador` | streaming | — |

Script: `infra/postgresql/roles.sql`. Los ajustes por rol (`ALTER ROLE ... SET`) **sí** funcionan
con PgBouncer en modo transacción porque se aplican al abrir la conexión de servidor de ese rol.
Un `SET` de sesión **no** funciona (ver §6).

Los comandos que hacen DDL en tiempo de ejecución, como `corelana:auditoria:particiones`,
necesitan privilegios de dueño. Hay dos opciones:
(a) ejecutarlos en el host migrador con `DB_USERNAME=corelana_migraciones` (recomendado);
(b) dar la propiedad de las tablas particionadas a un rol `corelana_mantenimiento`.
La decisión queda pendiente para el equipo de Núcleo.

## 2. Política de índices

1. Toda tabla de negocio tiene índices compuestos que **empiezan por `empresa_id`** (regla 2), y
   los únicos de negocio incluyen `empresa_id`.
2. Toda FK tiene un índice en la columna que referencia (PostgreSQL no lo crea solo). Sin él, los
   `DELETE`/`UPDATE` de la tabla padre y los joins hacen barrido completo.
3. Para consultas de "pendientes" se usan índices parciales, como el existente
   `eventos_outbox_pendientes ... WHERE publicado_en IS NULL`. Lo mismo aplica a cuotas vencidas
   no pagadas, sesiones de caja abiertas y solicitudes en estado activo.
4. Búsqueda de personas: `pg_trgm` (GIN `gin_trgm_ops`) sobre el nombre normalizado. Los
   identificadores (CURP/RFC) se buscan por **hash** con un índice B-tree, nunca por texto
   descifrado.
5. Geoespacial: `geography(Point,4326)` con GiST. Para "puntos de la jornada X" basta un B-tree en
   `(empresa_id, jornada_id, registrado_en)`; el GiST se reserva para consultas espaciales.
6. BRIN para columnas temporales en tablas de solo inserción, muy grandes y con orden físico
   correlacionado con el tiempo: `puntos_rastreo.registrado_en`, `bitacoras_auditoria.creado_en`,
   `movimientos_*.registrado_en`. Ocupan unos KB contra GB del B-tree. Se complementan con B-tree
   en `(empresa_id, ...)` para el acceso selectivo.
7. En producción los índices se crean con `CREATE INDEX CONCURRENTLY` en una migración
   independiente con `public $withinTransaction = false;`. Si falla, el índice queda `INVALID`:
   se elimina y se reintenta.
8. Revisión mensual: índices no usados (`pg_stat_user_indexes.idx_scan = 0` tras 30 días),
   duplicados, y las consultas top de `pg_stat_statements` por `total_exec_time`.

## 3. Particionamiento

| Tabla | Estado | Llave | Granularidad | Retención y archivo |
|---|---|---|---|---|
| `bitacoras_auditoria` | **particionada** (RANGE `creado_en`, mensual, con partición DEFAULT) | `creado_en` | mensual | Se conserva según la regulación (años). Las particiones viejas se desprenden (`DETACH`) y se archivan en almacenamiento frío |
| `puntos_rastreo` | particionada (según CLAUDE.md) | `registrado_en` | **diaria o semanal** desde E3 (ver capacity) | Caliente 90 días. `DETACH` + exportación a Parquet/S3 + `DROP` |
| `movimientos_credito`, `movimientos_caja`, `movimientos_bancarios` | candidatas (E4+) | `fecha_valor` o `registrado_en` | mensual | Nunca se borran (inmutables). Las particiones antiguas pasan a tablespace barato |
| `partidas_contables` | candidata (E4+) | fecha de la póliza | mensual o anual por periodo contable | Ídem |
| `eventos_outbox` | candidata | `ocurrido_en` | diaria o semanal | Lo publicado se purga a los N días con `DROP` de partición en lugar de `DELETE` masivo |
| `eventos_procesados`, `claves_idempotencia` | candidatas | fecha de creación o expiración | semanal | Purga por `DROP` de partición |

Reglas:
- La PK y los únicos de una tabla particionada **deben incluir la llave de partición** (así lo hace
  `bitacoras_auditoria` con `PRIMARY KEY (id, creado_en)`). Esto afecta las FK entrantes: no se
  puede hacer FK hacia una tabla particionada sin incluir la llave. Hay que diseñarlo desde la
  migración original.
- Crear particiones **por adelantado** con un comando programado (`onOneServer`), como
  `corelana:auditoria:particiones`. La partición DEFAULT es una red de seguridad, no un destino.
  Si recibe filas, se aplica el runbook `docs/runbooks/auditoria.md`.
- Particionar antes de tener volumen. Migrar una tabla de 500 GB a particiones es un proyecto
  aparte.

## 4. VACUUM, bloat y tablas de alta rotación

Configuración global en `postgresql.comun.conf` (autovacuum agresivo, `naptime` de 15 s). Los ajustes
por tabla **ya están aplicados en las migraciones de los dominios dueños** con los valores de
docs/rendimiento.md (fuente de verdad; p. ej. `secuencias_folios` fillfactor 70, `eventos_outbox`
scale 0.02). El bloque siguiente es orientativo para ajustes manuales en producción; `jobs` y
`puntos_rastreo` (particionada: por partición) no se fijan en migraciones:

```sql
-- Mucho UPDATE/DELETE: vacuum temprano
ALTER TABLE claves_idempotencia SET (autovacuum_vacuum_scale_factor = 0.01, autovacuum_vacuum_threshold = 1000);
ALTER TABLE eventos_outbox      SET (autovacuum_vacuum_scale_factor = 0.01, autovacuum_vacuum_threshold = 1000, fillfactor = 90);
ALTER TABLE jobs                SET (autovacuum_vacuum_scale_factor = 0.01);   -- solo si QUEUE_CONNECTION=database
ALTER TABLE saldos_credito      SET (fillfactor = 80, autovacuum_vacuum_scale_factor = 0.02);  -- UPDATE frecuente: HOT updates
ALTER TABLE cuotas              SET (fillfactor = 85);
ALTER TABLE secuencias_folios   SET (fillfactor = 50, autovacuum_vacuum_scale_factor = 0.0, autovacuum_vacuum_threshold = 500);
-- Solo inserción, muy grandes: que el vacuum por inserción mantenga el visibility map
ALTER TABLE puntos_rastreo      SET (autovacuum_vacuum_insert_scale_factor = 0.02);
```

`fillfactor` menor a 100 deja espacio para *HOT updates*: el UPDATE no toca los índices si no
cambian columnas indexadas. Esto es clave en `saldos_credito` y `secuencias_folios`.

Monitoreo de bloat: las consultas de `infra/observabilidad/postgres_exporter/queries.yml` exponen
`corelana_tablas_*` (filas muertas y último autovacuum). Para medir con precisión se usa la
extensión `pgstattuple` en staging. Si una tabla supera 30 % de bloat de forma sostenida, se
corrige el patrón que lo causa. `pg_repack` es el último recurso (requiere la extensión y espacio
2×). `VACUUM FULL` está prohibido en producción porque bloquea la tabla.

Las transacciones largas son el enemigo del vacuum. Por eso existen
`idle_in_transaction_session_timeout`, el `statement_timeout` por rol, los reportes en réplica y
`hot_standby_feedback=off` en la réplica de reportes (ver `infra/postgresql/replica.conf`).

Wraparound: alertar cuando `age(datfrozenxid)` supere 1 000 millones
(`corelana_xid_edad`). Las tablas inmutables enormes se congelan con el vacuum de inserción.

## 5. Concurrencia financiera

- `lockForUpdate()` sobre el agregado (crédito, sesión de caja o cuenta), siempre en el mismo
  orden. Si una operación toca dos agregados, se bloquean por `id` ascendente.
- `lock_timeout=10s` para el rol `corelana`: una espera de lock no puede consumir el
  `statement_timeout` completo. La app traduce el error `55P03` a "operación en curso, reintente"
  (409), que es idempotente gracias a `Idempotency-Key`.
- Deadlock (`40P01`) o error de serialización (`40001`): reintentar la transacción completa como
  máximo 3 veces (`DB::transaction($fn, 3)`).
- `log_lock_waits=on` con `deadlock_timeout=1s` deja en el log cada espera mayor a 1 s.

## 6. RLS (Row Level Security) con PgBouncer: evaluación

Objetivo: defensa en profundidad del aislamiento multiempresa (ADR 0003). La barrera principal
sigue siendo `PerteneceAEmpresa`, que falla cerrado.

Problema: RLS necesita saber la empresa de la sesión. Con PgBouncer en modo transacción, `SET
corelana.empresa_id = 42` (de sesión) puede quedar en una conexión de servidor que luego atiende a
**otra** solicitud, lo que provocaría una fuga entre empresas.

Opciones evaluadas:

| Opción | Seguro con PgBouncer (transacción) | Costo |
|---|---|---|
| `SET` de sesión al conectar | **No** | — |
| PgBouncer en modo sesión | Sí | Pierde el multiplexado; las conexiones reales crecen a Σ workers |
| Un rol de BD por empresa | Sí | Inmanejable con cientos de empresas, y pools por rol |
| **`set_config('corelana.empresa_id', ?, true)` dentro de cada transacción** | **Sí** (el ámbito es la transacción y se descarta en COMMIT/ROLLBACK) | Toda consulta debe correr dentro de una transacción explícita |

**Recomendación**:
1. Política: `USING (empresa_id = current_setting('corelana.empresa_id', true)::bigint)`. Si
   la variable no existe, `current_setting(..., true)` devuelve NULL y la política no devuelve
   filas (falla cerrado).
2. La app envuelve cada unidad de trabajo en una transacción y ejecuta primero
   `SELECT set_config('corelana.empresa_id', :id, true)`. Para eso hace falta un middleware de web
   y API y un trait para jobs. Las lecturas sueltas fuera de transacción **fallarían cerradas**
   (0 filas), lo que obliga a envolver también las consultas de solo lectura.
3. `FORCE ROW LEVEL SECURITY` en las tablas de negocio, porque el dueño (`corelana_migraciones`)
   salta RLS si no se fuerza. `corelana` no debe ser dueño ni tener `BYPASSRLS`. Un rol de
   plataforma separado, con `BYPASSRLS`, atiende los procesos multiempresa explícitos
   (superadministrador, cierres globales).
4. Activar de forma progresiva con `CORELANA_RLS` (ya existe en `config/corelana.php`). Primero en
   staging con la suite completa, luego en tablas de mayor riesgo (personas, créditos, pagos).
5. Medir el costo: la política agrega un filtro que ya está cubierto por los índices que empiezan
   por `empresa_id`. El costo esperado es mínimo, pero `set_config` agrega un round-trip por
   transacción (unos 0.1 ms).

Hasta completar la evaluación, `rls_habilitado=false` (estado actual).

## 7. Parámetros clave (resumen)

Valores completos en `infra/postgresql/postgresql.comun.conf` y `tiers/`.

| Parámetro | Valor | Motivo |
|---|---|---|
| `shared_buffers` | 25 % de RAM | — |
| `work_mem` | 8–48 MB según tier; reportes 128 MB por rol | Se multiplica por nodo de plan y por conexión |
| `idle_in_transaction_session_timeout` | 60 s | Locks y vacuum |
| `statement_timeout` | por rol | Web 30 s, reportes 15 min |
| `log_lock_waits` / `deadlock_timeout` | on / 1 s | Diagnóstico de contención |
| `pg_stat_statements` | precargado | Línea base de consultas |
| `wal_compression` | zstd | Menos WAL y menor tráfico de réplica y respaldo |
| `max_slot_wal_keep_size` | 50 GB | Un slot abandonado no llena el disco |
| `archive_timeout` | 60 s | RPO del archivado en baja actividad |
| `jit` | off | Latencia OLTP |
