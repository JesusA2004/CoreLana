# Respaldo y recuperación

Herramienta: **pgBackRest** (`infra/backup/pgbackrest.conf`). Repositorio en S3 cifrado con
AES-256 del lado del cliente, archivado continuo de WAL y PITR. Los respaldos lógicos (`pg_dump`)
**no** son la estrategia de recuperación; solo sirven para extraer datos puntuales.

## 1. Objetivos por topología

| Topología | RPO (pérdida máxima) | RTO (tiempo de recuperación) | Cómo |
|---|---|---|---|
| Mínima | ≤ 1 min (`archive_timeout=60s`, `archive-async`) | 2–4 h | restaurar el último full + diff + WAL en un VPS nuevo |
| Intermedia | ≤ 1 min | 30–60 min | promover manualmente la réplica (§4) |
| HA | **0** para transacciones confirmadas (síncrono por quórum) | < 1 min | Patroni (failover con consenso etcd) |
| Masiva | 0 | < 1 min en el primario; horas para reconstruir réplicas | Patroni + repo2 en otra región |

Desastre regional (pérdida del centro de datos): se restaura desde S3 en otra región con un RPO
igual al último WAL archivado y un RTO de horas, según el tamaño. En E5 hay que medirlo con la
prueba de restauración.

## 2. Política

| Elemento | Valor |
|---|---|
| Full | semanal (domingo 02:00 UTC), `corelana-respaldo-full.timer` |
| Diferencial | diario lunes a sábado, `corelana-respaldo-diff.timer` |
| WAL | continuo (`archive_command` en `infra/postgresql/primario.conf`) |
| Retención | 4 full, por lo que el PITR cubre unas 4 semanas; 7 diff |
| Cifrado | `repo1-cipher-type=aes-256-cbc`. La frase se guarda en la bóveda y en un sobre sellado (sin ella no hay recuperación) |
| Segundo repo | recomendado desde la topología intermedia: otra región o proveedor con Object Lock (inmutable, contra ransomware) |
| Conservación legal | respaldo mensual a repo2 con retención en años según la regulación aplicable (por confirmar con cumplimiento) |
| Prueba de restauración | **mensual y automática** (`probar-restauracion.sh` en un host aislado) más un simulacro trimestral de PITR con el runbook |
| Métricas | `corelana_backup_ultimo_exito_timestamp`, `corelana_backup_prueba_restauracion_timestamp` (alerta si el full tiene más de 8 días o el diff más de 2) |

Un respaldo que no se ha restaurado no cuenta como respaldo. Cada prueba deja registro en la tabla
de abajo.

| Fecha | Tipo | Tamaño | Duración (RTO observado) | Resultado | Responsable |
|---|---|---|---|---|---|
| — | — | — | — | — | — |

## 3. Qué más se respalda

- **S3 de documentos y exportaciones**: versionado de bucket, replicación entre regiones y regla
  de ciclo de vida. Las exportaciones son regenerables, así que expiran en N días. Los documentos de
  expediente no expiran.
- **Configuración**: `.env` y secretos en el gestor de secretos, nunca dentro del respaldo de la BD.
- **Redis**: no se respalda. La caché se regenera y las colas se recuperan desde el outbox o
  reintentando.

## 4. Failover del primario

### Principios
1. **Nunca hay failover automático sin consenso.** Un proceso que decide solo ("no veo al primario,
   me promuevo") causa *split-brain*: dos primarios aceptan pagos distintos y los saldos divergen
   sin forma limpia de reconciliar.
2. Con Patroni, el consenso lo da etcd con 3 o 5 nodos en al menos 2 zonas. Patroni solo promueve
   si tiene el lock del líder en etcd. Un primario aislado de etcd se degrada a solo lectura (se
   *demota*) al vencer el TTL.
3. Sin Patroni (topologías mínima e intermedia): **solo promoción manual** por una persona, después
   de confirmar que el primario está muerto o aislado (fencing).
4. Fencing antes de promover: apagar el primario viejo o aislarlo de la red (consola del proveedor
   o regla de firewall). Si no se puede confirmar, no se promueve.
5. Después de promover, el primario viejo **nunca** vuelve como primario. Se reconstruye como
   réplica con `pg_rewind` (requiere `wal_log_hints=on`, ya activo) o con restauración de
   pgBackRest.

### Promoción manual (topología intermedia)
Pasos detallados en `docs/runbooks/caida-postgresql-primario.md`. En resumen: confirmar la caída,
aplicar fencing, `pg_ctl promote` o `SELECT pg_promote()` en la réplica, apuntar PgBouncer
(`[databases]`) al nuevo primario y `RELOAD`, verificar `/listo`, recrear el archivado y lanzar un
full inmediato en el nuevo timeline.

### Patroni (topología HA)
- 3 nodos PostgreSQL (primario, standby síncrono y standby asíncrono) más 3 etcd.
- `synchronous_mode: true` y `synchronous_mode_strict: false`: si no queda standby síncrono, se
  degrada a asíncrono en vez de detener los commits. Esto es una decisión de negocio: es preferible
  seguir cobrando con RPO de segundos.
- `maximum_lag_on_failover: 1048576` (1 MB): no se promueve una réplica muy atrasada.
- Las apps se conectan por HAProxy con el check REST de Patroni (`/primary` en el puerto 8008) o
  con la VIP de vip-manager. PgBouncer apunta a ese endpoint.
- La réplica de reportes queda **fuera** de la elección (`nofailover: true`).
- Watchdog del kernel (softdog) activado para evitar que un primario colgado siga escribiendo.
