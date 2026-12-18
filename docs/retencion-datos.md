# Retención de datos

Objetivo: que las tablas operativas no se saturen sin violar la inmutabilidad de los registros financieros.
Dos mecanismos, ambos con registro en `registros_retencion`:

1. **Depuración por lotes** de tablas desechables (`App\Nucleo\Retencion`, `config/retencion.php`).
2. **Archivo de particiones** de la bitácora de auditoría, sin borrar filas (`App\Nucleo\Auditoria\ArchivadorAuditoria`).

## Qué nunca se borra

Movimientos financieros, partidas, pólizas, recibos, pagos, créditos, cuotas, operaciones offline,
bitácoras, cortes y snapshots. `GuardiaInmutabilidad` rechaza (resultado `rechazada`, con registro) toda
política cuya tabla:

- tenga el trigger `corelana_prohibir_modificacion()` o **cualquier** trigger `BEFORE DELETE` por fila
  (los dominios protegen agregados con funciones propias, p. ej. `creditos_proteger()`), en ella o en su
  tabla particionada madre — se consulta `pg_trigger` en cada ejecución;
- sea particionada (se depura por partición, no por filas) o no exista;
- coincida con `retencion.tablas_prohibidas` (defensa adicional).

La conservación legal de registros financieros en México suele ser de **5 a 10 años** (CFF art. 30:
5 años para contabilidad; disposiciones de CNBV/PLD: 10 años para expedientes y operaciones). Esos
registros permanecen en línea o en el archivo de auditoría; esta retención no los toca.

## Políticas (config/retencion.php)

| Política | Tabla | Regla |
|---|---|---|
| notificaciones_leidas | notificaciones | leídas, creadas hace > 60 días (envíos en cascada) |
| notificaciones_no_leidas | notificaciones | no leídas, creadas hace > 90 días |
| envios_notificacion | envios_notificacion | enviados/fallidos/descartados > 60 días (pendientes nunca) |
| eventos_outbox_publicados | eventos_outbox | publicados hace > 30 días (pendientes nunca) |
| eventos_procesados | eventos_procesados | > 45 días (más que el outbox: ningún evento vivo pierde su marca) |
| claves_idempotencia | claves_idempotencia | vencidas (`expira_en < ahora`). Sustituye al comando `corelana:idempotencia:purgar`, **retirado**: borraba lo mismo sin registro ni límites por lote. Solo existen claves `completada` confirmadas (`en_proceso` vive dentro de la transacción de la operación y se revierte con ella), así que la política no puede borrar una operación en curso |
| failed_jobs | failed_jobs | > 30 días |
| job_batches | job_batches | terminados/cancelados > 30 días |
| sessions | sessions | sin actividad en 2 días |
| personal_access_tokens | personal_access_tokens | vencidos hace > 30 días (los revocados ya se borran al revocar) |
| cache, cache_locks | cache, cache_locks | vencidos (almacén `database`) |

Fuera del marco (lo administra su dominio, documentado):

- `puntos_rastreo`: Rutas, `corelana:rutas:particiones --depurar` (DROP de particiones, 6 meses). La API
  `retencion/politicas` informa su estado.
- `solicitudes_reporte` / `exportaciones` y sus archivos: dominio Reportes.
- `historial_sesiones` (Seguridad): pendiente de que Seguridad defina su política.

## Ejecución por lotes

- Simulación por defecto: `php artisan corelana:retencion:ejecutar [--tabla=notificaciones]` cuenta y registra
  (`modo = simulacion`). Solo `--ejecutar` borra.
- `DELETE ... WHERE ctid = ANY(ARRAY(SELECT ctid ... LIMIT lote)) AND <predicado>`: sirve para tablas sin `id`
  y re-evalúa el predicado. Lote 5 000, transacción corta por lote con `statement_timeout` 15 s y
  `lock_timeout` 2 s, pausa de 200 ms, tope de 400 lotes por política y corrida (`parcial` si quedó algo).
- Índices de apoyo agregados: `notificaciones (created_at)`, `envios_notificacion (created_at)`,
  `eventos_outbox (publicado_en) WHERE publicado_en IS NOT NULL`, `eventos_procesados (procesado_en)`.
- Programación (routes/console.php): diario 03:30 hora de Ciudad de México, `withoutOverlapping` + `onOneServer`.

## Archivo de la bitácora de auditoría

`php artisan corelana:auditoria:archivar [--meses=24] [--ejecutar]` (simulación por defecto). Por cada
partición mensual cuyo mes terminó hace más de `retencion.auditoria.meses_en_linea` (24):

1. Exporta por lotes (keyset por id) a `plataforma/archivo/auditoria/YYYY-MM.ndjson.gz` (una fila JSON por
   línea) en el disco `retencion.auditoria.disco` (S3-compatible en producción) + `YYYY-MM.manifest.json`
   con filas, SHA-256 del contenido y del archivo.
2. Verifica releyendo **desde el almacenamiento**: hash del archivo, descompresión, conteo de líneas y hash
   del contenido contra el manifiesto y contra `count(*)` de la partición.
3. Solo entonces, en una transacción con `lock_timeout`: `LOCK TABLE ... IN SHARE MODE`, re-conteo,
   `ALTER TABLE ... DETACH PARTITION` y `DROP TABLE`. `DETACH ... CONCURRENTLY` no es posible porque la
   tabla tiene partición DEFAULT (restricción de PostgreSQL); el DETACH normal es instantáneo pero toma un
   candado breve sobre la madre, por eso corre de madrugada.
4. Registra `accion = archivo_particion` con archivo y hash.

Programación: mensual (día 3, 04:00 CDMX). Restaurar un mes: descargar el `.ndjson.gz`, verificar el hash y
cargarlo en una tabla de consulta (`jsonb_populate_record`), nunca en la tabla en línea.

## registros_retencion

Una fila por tabla y política en cada ejecución (también rechazadas y errores): tabla, política, acción,
modo, resultado (`exito|parcial|rechazada|error`), filas candidatas/eliminadas/archivadas, lotes, desde
(fecha más antigua afectada), hasta (límite), duración, archivo, hash, error, quién la ejecutó. Es inmutable.

API (solo superadministrador con permiso; la retención es global):

| Endpoint | Permiso |
|---|---|
| `GET /api/v1/auditoria/retencion/registros?tabla=` | `plataforma.retencion.ver` |
| `GET /api/v1/auditoria/retencion/politicas` | `plataforma.retencion.ver` |
| `POST /api/v1/auditoria/retencion/simular {tabla?}` | `plataforma.retencion.simular` (no borra) |

La ejecución real solo existe por consola/programador.
