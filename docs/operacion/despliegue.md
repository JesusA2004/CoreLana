# Despliegue (blue/green con migraciones)

Complementa `docs/runbooks/despliegue-y-migraciones.md` (política expand/contract) y
`infra/deploy/*.sh` (despliegue por symlink en VPS). Aquí: despliegue con contenedores.

## 1. Artefacto

- Una imagen inmutable por commit: `docker build -f docker/Dockerfile --build-arg VERSION=<tag> --build-arg COMMIT=<sha> -t <registro>/corelana/app:<sha> .`
- La misma imagen corre todos los roles (`CORELANA_ROL`): `web`, `colas`, `scheduler`, `outbox`,
  `reverb`, `migrar`, `comando`.
- Antes de producción: fijar imágenes base por digest (`php:8.4-fpm-bookworm@sha256:…`,
  `node:22-bookworm-slim@sha256:…`, `composer:2@sha256:…`) y la versión de `chrome-headless-shell`
  (`--build-arg CHROME_HEADLESS_VERSION=<versión>` compatible con puppeteer de `package.json`).
- Escaneo de la imagen (Trivy/Grype) en el pipeline de release; bloquear CVE críticas.
- El entrypoint falla si falta `APP_KEY` o si `APP_DEBUG=true` en producción.
- `config:cache`, `route:cache`, `view:cache` y `event:cache` se generan al arrancar con las
  variables reales del entorno (nunca en el build: la imagen no lleva secretos).

## 2. Topología mínima de producción

| Rol | Réplicas | Notas |
|---|---|---|
| web | ≥ 2 detrás del balanceador | Sin estado local; sesiones/caché en Redis; archivos en S3 |
| colas | ≥ 1 (2 para HA) | `stop_grace_period` ≥ 1830 s (reportes) |
| scheduler | 2 | `onOneServer()` evita duplicados (lock en caché compartida) |
| outbox | 1–2 | `FOR UPDATE SKIP LOCKED`; seguro con varias réplicas |
| reverb | 1+ | Solo cuando se instale `laravel/reverb` |
| migrar | job efímero | Exactamente uno por despliegue |

## 3. Blue/green paso a paso

Estado inicial: **azul** (versión N) recibe 100 % del tráfico.

1. **Pre-vuelo** (CI verde en el commit): imagen publicada, `php artisan corelana:api:openapi --verificar`
   sin diferencias no revisadas, notas de migración revisadas (¿solo *expand*?).
2. **Respaldo lógico de seguridad**: confirmar que el último respaldo pgBackRest diferencial es
   de < 24 h y que el archivado WAL está al día (`pgbackrest check`). No se toma un dump completo
   por despliegue (PITR cubre el caso).
3. **Migraciones (expand)** con la imagen N+1: `CORELANA_ROL=migrar`
   (`php artisan migrate --force --isolated`).
   - Directo al primario, **no por PgBouncer** (DDL, advisory lock de `--isolated`).
   - `lock_timeout` corto en la sesión de migración (las migraciones de CoreLana ya lo fijan
     donde aplica); si una migración espera locks más de 5 s, abortar y reintentar en ventana.
   - Solo cambios compatibles con N: tablas/columnas nuevas, columnas *nullable* o con default,
     índices `CONCURRENTLY`, triggers nuevos. Nada de `DROP`/`RENAME` (eso es *contract*, en el
     despliegue N+2).
4. **Levantar verde** (N+1) en paralelo: web, colas, scheduler, outbox. Las colas de verde y azul
   consumen las mismas colas: por eso los jobs deben ser compatibles hacia atrás y adelante
   (payload versionado; nunca renombrar una clase de job en el mismo despliegue en que se usa).
5. **Verificar verde** sin tráfico de usuarios: `/up`, `/listo` (200), `/api/v1/salud` con token de
   plataforma (outbox y colas sin atraso), prueba de humo de lectura (login de un usuario de
   prueba de plataforma, `GET /api/v1/yo`).
6. **Cambiar tráfico** en el balanceador: 10 % → 50 % → 100 % observando 5xx, p95 y
   `/api/v1/salud` (5 min por escalón). Las apps móviles reintentan con la misma
   `Idempotency-Key`, así que un corte a mitad de solicitud no duplica cobros.
7. **Drenar azul**: dejar de enviarle tráfico; en colas de azul `SIGTERM` (supervisord espera
   `stopwaitsecs`, el job en curso termina). Scheduler de azul se detiene primero (verde ya corre
   el suyo; `onOneServer` evita doble ejecución durante el traslape).
8. **Contract** (otro despliegue, N+2): quitar columnas/tablas viejas solo cuando ninguna versión
   en ejecución las lea.

Regla de CLAUDE.md: mientras no haya despliegue persistente se **editan** las migraciones
originales. Desde el primer despliegue productivo esto se termina: toda corrección es una
migración nueva (expand/contract).

## 4. Rollback

- **Antes del paso 6**: apagar verde. Las migraciones *expand* son compatibles con N; no se revierten.
- **Después del paso 6**: regresar el tráfico a azul (si sigue vivo) o desplegar la imagen N
  como verde. **Nunca** `migrate:rollback` en producción con datos financieros: los `down()` no
  están pensados para conservar datos. Si una migración dañó datos: `docs/runbooks/restauracion-pitr.md`.
- Operaciones financieras registradas por N+1 son válidas en N (mismo esquema expandido).

## 5. Ventanas y cortes

- No desplegar entre 00:00 y 02:00 (zona de la empresa): devengo (00:05), saldo a favor (00:45)
  y cierre de cortes (01:30) corren ahí.
- No desplegar con un corte de cartera/cobranza cerrándose o con la cola `reportes` saturada.
- Mantenimiento: `php artisan down --secret=<token>` solo para la UI web; la API móvil debe seguir
  recibiendo (ADR 0006: nunca perder operaciones). Preferir blue/green a `down`.

## 6. Lista de verificación posterior

- [ ] `/api/v1/salud` = `ok` en verde durante 15 min.
- [ ] `failed_jobs` sin crecimiento anómalo.
- [ ] Outbox pendiente < 1 min de antigüedad.
- [ ] El scheduler late (latido < 3 min) y la próxima tarea diaria aparece en logs.
- [ ] `docs/api/openapi.json` publicado a los equipos de apps si cambió el contrato.
