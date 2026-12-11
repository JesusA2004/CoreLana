# Infraestructura de CoreLana

Índice de la infraestructura y del entorno de desarrollo. Las decisiones de arquitectura están en
`docs/arquitectura-distribuida.md`. El dimensionamiento está en `docs/capacity-planning.md`. Los
procedimientos de operación están en `docs/runbooks/`.

> Ningún archivo de `infra/` se aplica solo. Son configuraciones de referencia versionadas. Un
> operador las instala en cada servidor y adapta las IP, rutas y secretos. Los valores `CAMBIAR*`
> y `TODO(infra)` son marcadores, no valores reales.

## 1. Entorno local actual (Windows, sin Docker)

| Componente | Estado local |
|---|---|
| SO | Windows 11, sin Docker y sin permisos de administrador |
| PHP | 8.4 (WAMP, ZTS). `pdo_pgsql` habilitado. Sin `pcntl`, por lo que Horizon no corre en Windows |
| PostgreSQL | 18 + PostGIS 3.7 **portable** en `C:\Users\Jesus\corelana-runtime` (`pgsql\` binarios, `data\` cluster, `postgres.log`) |
| Bases | `corelana` (desarrollo), `corelana_testing` (`php artisan test`), `corelana_t1` … `corelana_t8` (una por agente para pruebas aisladas) |
| Redis | **No hay.** `CACHE_STORE=database`, `QUEUE_CONNECTION=database`, `SESSION_DRIVER=database` |
| Colas | `php artisan queue:work database --queue=financiero,eventos,default,...` manual |
| PDF | Browsershot con Node y Chrome locales (`BROWSERSHOT_NODE_BINARY` y `BROWSERSHOT_CHROME_PATH` en `.env` si no están en PATH) |

Arrancar y detener PostgreSQL:

```powershell
C:\Users\Jesus\corelana-runtime\pgsql\bin\pg_ctl.exe -D C:\Users\Jesus\corelana-runtime\data -l C:\Users\Jesus\corelana-runtime\postgres.log start
C:\Users\Jesus\corelana-runtime\pgsql\bin\pg_ctl.exe -D C:\Users\Jesus\corelana-runtime\data stop -m fast
C:\Users\Jesus\corelana-runtime\pgsql\bin\pg_ctl.exe -D C:\Users\Jesus\corelana-runtime\data status
```

Crear una base de pruebas adicional con las extensiones que usan las migraciones:

```powershell
$bin = "C:\Users\Jesus\corelana-runtime\pgsql\bin"
& "$bin\createdb.exe" -U postgres -O corelana corelana_t9
& "$bin\psql.exe" -U postgres -d corelana_t9 -c "CREATE EXTENSION IF NOT EXISTS postgis; CREATE EXTENSION IF NOT EXISTS citext; CREATE EXTENSION IF NOT EXISTS pg_trgm; CREATE EXTENSION IF NOT EXISTS btree_gist;"
```

Pruebas: `php artisan test` (usa `corelana_testing`). Para pruebas aisladas por agente:
`DB_DATABASE=corelana_tN php artisan test tests/Feature/<Dominio>`.

Lo que **no** se prueba localmente y se valida en CI o staging Linux: Redis (cache y colas),
Horizon, Reverb, PgBouncer (prepares emulados), réplicas y S3. Hay código que depende de estas
piezas, como `onOneServer`, los locks y `lockForUpdate` bajo concurrencia real. Ese código debe
tener pruebas de concurrencia en staging (`docs/pruebas-carga.md`).

## 2. Docker (Linux: desarrollo, CI y staging)

| Archivo | Propósito |
|---|---|
| `docker-compose.yml` | Entorno completo de desarrollo y CI en Linux, con perfiles `herramientas`, `paquetes`, `observabilidad` y `chrome-remoto` |
| `infra/docker/app/Dockerfile` | Imagen multi-stage con los targets `dev`, `app` (producción) y `web` (nginx con estáticos) |
| `infra/docker/app/php/*.ini` | PHP y OPcache de producción (`validate_timestamps=0`) |
| `infra/docker/app/entrypoint.sh` | Genera `config/route/view/event:cache` al arrancar. **No migra** |
| `infra/docker/postgres/initdb/01-corelana.sh` | Roles, bases `corelana` y `corelana_testing`, y extensiones (solo con volumen vacío) |
| `infra/docker/env.docker.example` | `.env` de ejemplo para compose |
| `.dockerignore` | Contexto de build mínimo |

```bash
cp infra/docker/env.docker.example .env
docker compose up -d --build
docker compose exec app composer install && docker compose exec app php artisan key:generate
docker compose exec app npm ci && docker compose exec app npm run build
docker compose --profile herramientas run --rm migrar
docker compose --profile observabilidad up -d     # Prometheus :9090, Grafana :3000
docker compose --profile paquetes up -d           # horizon + reverb (requieren los paquetes)
```

Servicios: `app` (php-fpm), `web` (nginx en :8080), `worker` y `worker-reportes` (`queue:work`
mientras no esté Horizon), `scheduler` (`schedule:work`), `outbox` (relevo continuo), `postgres`
(PostGIS 18), `pgbouncer` (modo transacción), `redis-cache` (allkeys-lru), `redis-colas`
(noeviction + AOF), `minio` + `minio-init` (bucket privado), `mailpit` (:8025), `prometheus`,
`grafana` y los exporters.

Notas:
- La imagen `postgis/postgis:18-3.6` se usa porque al escribir esto no se había verificado un tag
  publicado con 3.7. Se puede alinear con `POSTGIS_IMAGE`. PostgreSQL 18 en la imagen oficial monta
  el volumen en `/var/lib/postgresql`.
- La imagen `app` incluye Chromium de Debian y `node_modules/puppeteer` (solo producción). Browsershot
  usa `BROWSERSHOT_CHROME_PATH=/usr/bin/chromium`. Opcionalmente, el servicio `chrome`
  (headless-shell) permite separar la carga de PDF.
- Las migraciones van **directo** a `postgres:5432`, no por PgBouncer.
- Fijar las imágenes `:latest` por versión o digest antes de usar compose en staging.

## 3. Servidores (VPS / bare metal)

| Ruta | Contenido |
|---|---|
| `infra/nginx/corelana.conf` + `snippets/` | vhost: cabeceras de seguridad, gzip (notas de brotli), `client_max_body_size 25m`, `/nginx-salud`, `/up`, `/listo`, IP real desde el LB, log JSON con id de correlación |
| `infra/nginx/contenedor.conf` | vhost para contenedor (incluye el proxy de WebSockets de Reverb) |
| `infra/haproxy/haproxy.cfg` | LB HTTP/HTTPS sin afinidad, health checks, rate limiting por IP y login, WebSockets hacia Reverb, métricas en `/metrics` |
| `infra/php-fpm/www.conf` | Pool con la fórmula de `pm.max_children` documentada, status y ping |
| `infra/supervisor/corelana.conf` | horizon, scheduler, outbox, reverb y alternativa `queue:work` por cola |
| `infra/systemd/*.service`, `colas/*.env` | Las mismas piezas como unidades systemd (plantilla `corelana-cola@.service`) |
| `infra/pgbouncer/` | `pgbouncer.ini` (producción), `pgbouncer.docker.ini` y `userlist.txt` (**solo desarrollo**, con placeholders) |
| `infra/postgresql/` | `postgresql.comun.conf`, `tiers/{8,16,32,64}gb.conf`, `primario.conf`, `replica.conf`, `roles.sql`, `pg_hba.conf.example` |
| `infra/redis/` | `redis-cache.conf` (allkeys-lru, sin persistencia) y `redis-colas.conf` (noeviction, AOF) |
| `infra/laravel-config/` | Referencias **no instaladas**: `horizon.php`, `reverb.php`, `logging-canales.php` |
| `infra/deploy/` | `construir-artefacto.sh`, `deploy.sh`, `orquestar.sh`, `rollback.sh`, `hosts.example` |
| `infra/backup/` | `pgbackrest.conf`, `probar-restauracion.sh`, timers systemd |
| `infra/observabilidad/` | Prometheus (scrape, reglas de registro y alertas), Grafana (provisioning y 4 dashboards), consultas de `postgres_exporter` y métricas textfile de respaldos |

Usuario de sistema `corelana`. Código en `/srv/corelana/{releases,shared,current}`. Variables en
`/srv/corelana/shared/.env` (permisos `0640`, dueño root, grupo corelana). Las variables de
migración están en `/etc/corelana/entorno-migraciones`, que **solo** existe en el host designado
junto con la marca `/etc/corelana/host-migraciones`.

## 4. CI (GitHub Actions)

- `.github/workflows/tests.yml` corre en el service container `postgis/postgis:18-3.6`. Crea las
  extensiones `postgis`, `citext`, `pg_trgm` y `btree_gist`. Después ejecuta composer, npm ci y
  build, `pint --test`, phpstan, `npm run check`, `vue-tsc` y `php artisan test` contra
  `corelana_testing`.
- `.github/workflows/auditoria-dependencias.yml` ejecuta `composer audit` y `npm audit` cada lunes
  y cuando cambian los lockfiles. Falla con vulnerabilidades high o critical en dependencias de
  producción.
- Las acciones se fijan por SHA. Dependabot actualiza `github-actions`.

## 5. Logs y correlación

- `App\Nucleo\Observabilidad\Correlacion` acepta o genera `X-Correlation-Id` y lo guarda en
  `Context` (`id_correlacion`, `instancia`). Laravel lo anexa a cada log y lo propaga a los jobs.
  El outbox lo persiste en `eventos_outbox.id_correlacion`.
- En producción se usa log JSON a stderr: `LOG_CHANNEL=stderr` y
  `LOG_STDERR_FORMATTER=Monolog\Formatter\JsonFormatter` (sin código nuevo). También se puede usar
  el canal `json_stderr` de `infra/laravel-config/logging-canales.php`. Lo recoge journald o
  Docker y lo envía Vector o Fluent Bit a Loki/OpenSearch.
- nginx registra `$sent_http_x_correlation_id` en `log_format corelana_json`, así que el mismo id
  une nginx, la app, los jobs y los eventos.

## 6. OpenTelemetry (evaluación)

| Aspecto | Evaluación |
|---|---|
| Estado en PHP | SDK `open-telemetry/opentelemetry` estable para trazas. La autoinstrumentación (`ext-opentelemetry` + `open-telemetry/opentelemetry-auto-laravel`, PDO, Guzzle) está madura para HTTP, PDO y colas |
| Costo | La extensión agrega unos 3–8 % de latencia con muestreo bajo. El exportador OTLP necesita un collector local (agent) por nodo para no bloquear solicitudes |
| Valor | Trazas que cruzan web → job → listener. Hoy el id de correlación cubre el 80 % de la necesidad a costo cero |
| Recomendación | **Fase 2**: después de la línea base de carga, en staging, con muestreo del 1–5 % y 100 % de errores, usando collector → Tempo/Jaeger. Usar `id_correlacion` como atributo para unir con los logs. No instrumentar en el MVP |
