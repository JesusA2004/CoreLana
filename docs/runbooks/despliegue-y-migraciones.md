# Despliegue sin caída y política de migraciones (expand/contract)

Scripts: `infra/deploy/construir-artefacto.sh` (CI), `orquestar.sh` (bastión), `deploy.sh` (en cada
host) y `rollback.sh`.

> Mientras no haya despliegue persistente, CLAUDE.md permite **editar** las migraciones
> originales. Desde el primer despliegue a un entorno con datos reales, las migraciones publicadas
> son **inmutables** y aplica todo lo de este documento.

## 1. Flujo

1. CI: pruebas en verde y `construir-artefacto.sh` genera `dist/corelana-<sha>.tar.gz` (vendor sin
   dev, assets compilados y `node_modules` de producción para puppeteer).
2. Revisión de migraciones pendientes: un humano revisa el SQL (`php artisan migrate --pretend` en
   staging) y lo clasifica como **expand** o **contract**.
3. `orquestar.sh <artefacto> hosts`:
   1. **Host migrador** (exactamente uno, marcado con `/etc/corelana/host-migraciones`):
      `deploy.sh --migrar`, que ejecuta `migrate --force --isolated` directo al primario con el rol
      `corelana_migraciones` **antes** de cambiar su symlink.
   2. Workers, uno a la vez: symlink, `horizon:terminate`, `queue:restart` y reinicio de outbox y
      scheduler.
   3. Web, uno a la vez: `drain` en HAProxy, symlink, `reload` de php-fpm, verificación de `/up` y
      `/listo`, y `ready`.
4. Si falla la verificación de salud de un host, `deploy.sh` regresa **su symlink** al release
   anterior y la ola se detiene. **La base de datos nunca se revierte automáticamente.**

Durante la ola conviven el código N-1 y el N sobre el esquema N. Por eso cada migración debe ser
compatible con el código anterior.

## 2. Expand/contract

| Cambio | Release N (expand) | Release N+1 o posterior (contract) |
|---|---|---|
| Agregar columna | `ADD COLUMN` nullable o con `DEFAULT` constante (PG 11+ no reescribe la tabla) | `SET NOT NULL` tras backfill, usando `CHECK ... NOT VALID` + `VALIDATE` |
| Renombrar columna | Agregar la nueva, escribir en ambas (código) y backfill por lotes | Leer solo la nueva; luego borrar la vieja |
| Borrar columna | El código deja de usarla (release N) | `DROP COLUMN` en N+1 |
| Cambiar tipo | Columna nueva + backfill | Cambio de lectura y luego drop |
| Índice | `CREATE INDEX CONCURRENTLY` en una migración sin transacción | — |
| FK nueva | `ADD CONSTRAINT ... NOT VALID` | `VALIDATE CONSTRAINT` (no bloquea escrituras) |
| CHECK nuevo | `NOT VALID` | `VALIDATE` |
| Tabla nueva | libre | — |
| Borrar tabla | El código deja de usarla | `DROP` en una release posterior, tras un respaldo verificado |
| Enum o estado nuevo | El código N-1 debe tolerar valores desconocidos (o agregar primero el valor y después usarlo) | — |

Reglas:
- `lock_timeout=5s` en el rol de migraciones. Si una migración no obtiene el lock (por ejemplo, por
  una transacción larga), falla rápido en lugar de bloquear toda la tabla detrás de ella. Se
  reintenta en otro momento.
- Nada de `UPDATE` masivo dentro de la migración. El backfill va en un comando por lotes (`lazyById`
  de 1 000–5 000 filas con pausas), idempotente y reanudable, que corre en la cola `mantenimiento`.
- Las tablas inmutables (movimientos, partidas, recibos, auditoría) **no** se modifican con
  backfill. Si cambian, se agregan columnas nuevas con valor para lo nuevo y se interpretan los
  NULL de lo histórico.
- Las migraciones de datos financieros requieren revisión de dos personas y respaldo verificado
  previo (último diff de menos de 24 h y última prueba de restauración en verde).
- `down()` no se usa en producción. Revertir un cambio de esquema es otra migración **hacia
  adelante**.

## 3. Rollback

| Situación | Acción |
|---|---|
| Falla la salud tras cambiar el symlink | Automático en `deploy.sh` (solo código) |
| Error funcional detectado después | `rollback.sh --rol <rol>` en todos los hosts (solo código). Válido porque el esquema expandido es compatible con N-1 |
| Migración fallida a medias | Detener la ola (ya ocurre). El DBA revisa `migrations` y el estado real. Corrección con migración hacia adelante. PITR solo con daño de datos (`restauracion-pitr.md`) |
| Ya se aplicó un contract | No hay rollback de código a una versión que dependa de lo eliminado. Solo hacia adelante |

## 4. Preparación de un host nuevo

1. Usuario `corelana`, PHP 8.4 (fpm y cli) con las extensiones de la imagen, nginx, PgBouncer,
   Chromium (si procesa documentos), node 22 (Browsershot) y chrony.
2. `/srv/corelana/{releases,shared/storage}`, `shared/.env` desde el gestor de secretos y
   `/srv/corelana/bin/` con los scripts de `infra/deploy` y `infra/backup`.
3. Unidades systemd o supervisor según el rol, el vhost de nginx y el pool de fpm.
4. `deploy.sh --artefacto <actual> --rol <rol>` y alta en HAProxy o en `file_sd` de Prometheus.
