# Observabilidad

Base existente: `infra/observabilidad/` (Prometheus, reglas `alertas.yml`/`registro.yml`, Grafana,
exporters de PostgreSQL/PgBouncer/Redis/php-fpm) y `docs/infraestructura.md` §5 (correlación).

## 1. Logs

- **Formato JSON a stdout/stderr** en todos los roles: Laravel con `LOG_CHANNEL=stderr` +
  `LOG_STDERR_FORMATTER=Monolog\Formatter\JsonFormatter`; nginx con el `log_format json` de
  `docker/nginx/nginx.conf`; supervisord reenvía la salida de cada programa.
- Campos mínimos: `ts`, `nivel`, `canal`, `id_correlacion` (cabecera `X-Correlation-Id`, la
  propaga `App\Nucleo\Observabilidad\Correlacion`), `instancia` (`CORELANA_INSTANCIA`), empresa
  (uuid, nunca id interno).
- **Prohibido en logs**: tokens, `Authorization`, contraseñas, API keys de buró, CURP/RFC/CLABE
  completos, cuerpos de solicitud (regla 7). Revisión obligatoria en code review.
- Recolección: Vector/Fluent Bit/Promtail → Loki u OpenSearch. Retención: 30 días en caliente,
  180 en frío. Los logs no sustituyen la bitácora de auditoría (inmutable, en PostgreSQL).

## 2. Salud

| Endpoint | Uso | Respuesta |
|---|---|---|
| `GET /up` | Liveness (Laravel) | 200 si el proceso arranca |
| `GET /listo` | Readiness del balanceador | 200/503 por componente (BD, caché, cola) |
| `GET /api/v1/salud` | Monitoreo de atrasos | Público: solo `{estado}`. Con token Sanctum de **superadministrador**: detalle |

Detalle de `/api/v1/salud` (`App\Nucleo\Api\Salud\ControladorSaludApi`):
- `base_datos`: `SELECT 1` y latencia. Si falla: HTTP 503, `estado=falla`.
- `colas`: con driver `database`, pendientes y antigüedad del más viejo por cola (tabla `jobs`);
  con `redis`, tamaño por cola (con Horizon usar sus métricas de espera). `fallidos_24h`.
- `outbox`: pendientes y antigüedad del más viejo (`eventos_outbox.publicado_en IS NULL`).
- `scheduler`: último latido; lo escribe `App\Nucleo\Api\Escuchas\RegistrarLatidoScheduler` cada
  vez que arranca una tarea programada (hay tareas cada minuto).
- Umbrales: cola 300 s, outbox 300 s, scheduler 180 s ⇒ `atrasado`; el global queda `degradado`
  (HTTP 200, para no sacar del balanceador a nodos sanos por un atraso de colas).

Sonda sintética recomendada: cada minuto desde fuera del clúster, con un token de una cuenta de
plataforma dedicada (solo lectura) guardado en el gestor de secretos.

## 3. Métricas

- Infraestructura: exporters de `infra/observabilidad` (PostgreSQL con `queries.yml`, PgBouncer,
  Redis ×2, php-fpm, nodo, MinIO).
- Negocio (consultas SQL periódicas del exporter de PostgreSQL, contra la **réplica**):

```sql
-- Pagos en revisión (ADR 0006: nunca se rechazan; quedan para el supervisor)
SELECT empresa_id, count(*) AS en_revision, extract(epoch FROM now() - min(registrado_en)) AS antiguedad_s
  FROM pagos WHERE estado = 'en_revision' GROUP BY empresa_id;
-- Operaciones offline sin resolver
SELECT empresa_id, count(*) AS en_revision FROM operaciones_offline WHERE estado = 'en_revision' GROUP BY empresa_id;
-- Desembolsos de campo en revisión
SELECT empresa_id, count(*) FROM recepciones_desembolso_campo WHERE estado = 'en_revision' GROUP BY empresa_id;
-- Cortes de cartera/cobranza que debieron cerrarse (cierre diario 01:30)
SELECT empresa_id, tipo, min(fecha_corte) AS mas_antiguo_abierto FROM cortes
 WHERE estado = 'abierto' AND fecha_corte < current_date - 1 GROUP BY empresa_id, tipo;
-- Trabajos fallidos
SELECT queue, count(*) FROM failed_jobs WHERE failed_at > now() - interval '1 hour' GROUP BY queue;
```

## 4. Alertas

Ya definidas en `infra/observabilidad/prometheus/reglas/alertas.yml` (5xx, latencia, colas,
outbox, réplica, locks, disco, respaldos, Redis). Agregar las de negocio:

| Alerta | Condición | Severidad | Acción |
|---|---|---|---|
| OutboxAtrasado | evento pendiente > 5 min | crítica | `docs/runbooks/workers-caidos.md` |
| RevisionAcumulada | pagos/operaciones `en_revision` > 50 por empresa o > 24 h | advertencia | avisar a supervisores de la empresa |
| CorteNoCerrado | corte abierto con `fecha_corte` < ayer a las 03:00 | crítica | revisar `corelana:cortes:cerrar` y logs del scheduler |
| SchedulerSinLatido | `/api/v1/salud` → `scheduler.estado=atrasado` | crítica | verificar rol scheduler (2 réplicas) |
| TrabajosFallidos | > 0 en `pagos`/`eventos` en 15 min; > 20/h en el resto | crítica / advertencia | `php artisan queue:failed`, reintentar tras corregir |
| IntegridadSaldos | `corelana:creditos:verificar-integridad` con diferencias | crítica | congelar ajustes manuales; escalar a contabilidad |
| DiscoPocoEspacio | < 15 % (pg_wal, datos, nodos) | crítica | `DiscoPocoEspacio`/`DiscoCritico` existentes |
| CertificadoPorVencer | TLS < 14 días | advertencia | renovar en el balanceador |

Ruteo: críticas a guardia (PagerDuty/Opsgenie) 24×7; advertencias a canal del equipo en horario.
Cada alerta enlaza a un runbook (`docs/runbooks/README.md`).

## 5. Trazas

OpenTelemetry en evaluación (`docs/infraestructura.md` §6). Mientras tanto el `id_correlacion`
une nginx → Laravel → jobs → outbox.
