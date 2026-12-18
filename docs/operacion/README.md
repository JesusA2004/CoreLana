# Operación de CoreLana

Guías para operar CoreLana en producción. Nada de esto está desplegado todavía: son los
procedimientos y archivos listos para cuando se contrate la infraestructura. Ningún archivo
del repositorio contiene secretos reales (solo marcadores `CAMBIAR_*`).

| Documento | Contenido |
|---|---|
| [despliegue.md](despliegue.md) | Imagen, roles, blue/green con migraciones expand/contract, rollback |
| [respaldos.md](respaldos.md) | pgBackRest + archivado WAL, PITR, retención, simulacro de restauración |
| [observabilidad.md](observabilidad.md) | Logs JSON, métricas, `/api/v1/salud`, alertas de negocio y de plataforma |
| [seguridad.md](seguridad.md) | Gestor de secretos, rotación de llaves (PII, buró), 2FA, red |
| [escalado.md](escalado.md) | PgBouncer en modo transacción, réplica de reportes, colas/Horizon |

Archivos relacionados:

| Ruta | Qué es |
|---|---|
| `docker/Dockerfile` | Imagen de producción "una imagen, varios roles" (`CORELANA_ROL`) con chrome-headless-shell |
| `docker/docker-compose.yml` | Staging local con la imagen de producción (PostGIS 18, Redis, MinIO, Mailpit) |
| `docker/supervisor/*.conf` | Procesos por rol: web, colas (Horizon o queue:work), scheduler, reverb, outbox |
| `scripts/docker.sh` | Comandos comunes (construir, arrancar, migrar, salud, logs) |
| `.env.produccion.example` | Todas las variables requeridas en producción (marcadores) |
| `.github/workflows/ci.yml` | CI: pint, phpstan, vite build, vue-tsc, vitest, Pest por shards contra PostGIS |
| `infra/**` | Topología distribuida de referencia (PgBouncer, pgBackRest, Prometheus, systemd) |
| `docs/runbooks/` | Runbooks de incidentes (caídas, réplica atrasada, PITR) |

Relación entre `docker/` e `infra/docker/`: `infra/docker/app/Dockerfile` separa php-fpm y nginx
en contenedores distintos para la topología de `docs/arquitectura-distribuida.md`; `docker/`
empaqueta el rol web completo en un contenedor (staging y despliegues pequeños). Ambas comparten
configuración de PHP y reglas; si se cambia una, revisar la otra.
