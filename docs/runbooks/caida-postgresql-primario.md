# Caída del PostgreSQL primario

**Síntomas**: `pg_up == 0`, `/listo` falla en todos los nodos, errores `SQLSTATE[08006]` en los
logs y PgBouncer con `cl_waiting` creciendo.

**Impacto**: **servicio financiero detenido**. No se pueden registrar pagos, caja ni desembolsos.
Las apps móviles siguen capturando offline como pendientes.

> Regla de oro: **un solo primario.** No se promueve una réplica sin aplicar fencing al primario
> anterior. Ver `docs/backup-recovery.md` §4.

## Con Patroni (topología HA)
1. `patronictl -c /etc/patroni.yml list`. Si ya hay un nuevo Leader, Patroni hizo failover con
   consenso.
2. Verificar que PgBouncer o HAProxy apuntan al nuevo líder (check `/primary`) y que `/listo`
   responde 200.
3. **No** reincorporar el nodo viejo a mano: Patroni lo hace con `pg_rewind` cuando vuelve.
4. Si **no** hubo failover (por ejemplo, porque no hay réplica dentro de
   `maximum_lag_on_failover`), escalar al DBA. No forzar `patronictl failover --force` sin evaluar
   la pérdida de datos.

## Sin Patroni (promoción manual: topologías mínima e intermedia)
1. **Confirmar la caída** desde 2 orígenes distintos:
   `pg_isready -h <primario>`, consola del proveedor, ping y SSH.
   - Si el primario responde pero está lento o saturado, **no es caída**. Revisar locks y consultas
     (`pg_stat_activity`). No promover.
2. Decidir: ¿el primario vuelve en menos del RTO aceptable (p. ej. un reinicio del VPS)? Si sí,
   esperar o reiniciar. Promover implica perder lo no replicado (revisar el retraso de la réplica en
   el último scrape).
3. **Fencing**: apagar el VPS primario desde la consola del proveedor o bloquear el puerto 5432
   por firewall. Confirmar que no acepta conexiones.
4. En la réplica:
   ```bash
   sudo -u postgres psql -c "SELECT pg_is_in_recovery(), pg_last_wal_replay_lsn(), pg_last_xact_replay_timestamp();"
   sudo -u postgres psql -c "SELECT pg_promote(wait => true);"
   ```
5. Copiar `primario.conf` como `30-corelana-primario.conf` en el nuevo primario (archive_command
   de pgBackRest) y recargar.
6. PgBouncer en cada nodo app: cambiar `host=` en `[databases]` al nuevo primario y ejecutar
   `RELOAD` (`psql -p 6432 -U postgres pgbouncer -c RELOAD`).
7. Migraciones: actualizar `/etc/corelana/entorno-migraciones` con el nuevo host.
8. `pgbackrest --stanza=corelana check` y después un **full inmediato** (`--type=full backup`) en
   el nuevo timeline.
9. Reconstruir la réplica faltante (el primario viejo) con `pg_rewind` o con pgBackRest
   `--type=standby restore`. **Nunca** arrancarlo como primario.

## Verificación
- `/listo` en 200 en todos los nodos y pagos de prueba en staging o un pago controlado.
- `corelana_outbox_pendientes` drenando.
- Conciliación: comparar los últimos folios y recibos emitidos contra los registros de caja. Las
  transacciones que el cliente vio confirmadas y no están en el nuevo primario son pérdida de RPO y
  se recapturan con los comprobantes. Las apps móviles re-sincronizan solas (idempotencia).

## Después
Postmortem. Registrar el RPO y RTO reales en `docs/backup-recovery.md`.
