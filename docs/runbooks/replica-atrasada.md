# Réplica atrasada

**Métricas**: `corelana_replicacion_primario_retraso_bytes|_segundos{replica}` (vista desde el
primario) y `corelana_replicacion_replica_retraso_segundos` (vista desde la réplica). Advertencia a
más de 30 s y crítica a más de 300 s.

**Impacto**:
- Operaciones financieras: **ninguno**, porque siempre leen del primario.
- Réplica de lectura general: los usuarios pueden ver datos viejos tras escribir en otra solicitud
  (`sticky` solo cubre la misma solicitud).
- Réplica de reportes: los reportes salen con datos atrasados. Los reportes de corte no se afectan
  porque son snapshots.
- Réplica candidata a failover: un failover ahora perdería ese retraso (Patroni no la promueve si
  supera `maximum_lag_on_failover`).

## Diagnóstico
En el primario:
```sql
SELECT application_name, state, sent_lsn, replay_lsn,
       pg_wal_lsn_diff(sent_lsn, replay_lsn) AS bytes_atraso, write_lag, flush_lag, replay_lag
  FROM pg_stat_replication;
SELECT slot_name, active, pg_wal_lsn_diff(pg_current_wal_lsn(), restart_lsn) AS retenido
  FROM pg_replication_slots;
```
En la réplica:
```sql
SELECT now() - pg_last_xact_replay_timestamp() AS atraso, pg_is_wal_replay_paused();
SELECT pid, now()-query_start AS dur, state, left(query,120) FROM pg_stat_activity
 WHERE state <> 'idle' ORDER BY dur DESC LIMIT 10;
```
Hay que distinguir:
- `replay_lag` alto con `write_lag` bajo: la réplica recibe pero no aplica. Normalmente es una
  consulta larga en conflicto, que espera hasta `max_standby_streaming_delay` (perfil B de
  reportes: hasta 15 min). **Es esperado durante reportes largos.**
- `write_lag` alto: red o disco de la réplica, o el primario genera WAL más rápido de lo que se
  envía (carga masiva, `VACUUM`, `CREATE INDEX`).
- Estado distinto de `streaming` o fila ausente: la réplica se desconectó. Revisar su log; puede
  estar recuperando desde el archivo (`restore_command`).

## Acción
1. **Lectura general** con más de 5 s: sacar la réplica de `DB_READ_HOST` (o apuntar su alias de
   PgBouncer al primario) y recargar.
2. **Reportes** con más de 30 min: pausar el supervisor `reportes`
   (`php artisan horizon:pause-supervisor reportes`) hasta que la réplica alcance al primario.
   Cancelar la consulta más larga si es necesario (`SELECT pg_cancel_backend(pid)`); el reporte
   queda fallido y se re-solicita.
3. Carga masiva en el primario (migración o reindex): esperar a que termine. En adelante, programar
   esas tareas fuera del horario de reportes.
4. Slot inactivo reteniendo WAL (`active = f` y `retenido` creciendo): si la réplica se perdió
   definitivamente, `SELECT pg_drop_replication_slot('replica_x');` y reconstruirla.
   `max_slot_wal_keep_size` (50 GB) evita que se llene el disco del primario.
5. Réplica rota o detrás del archivo por mucho tiempo: reconstruir con
   `pgbackrest --stanza=corelana --type=standby --delta restore`.

## Verificación
El retraso vuelve a menos de 30 s. Reanudar con `horizon:continue-supervisor reportes` y
reincorporar a `DB_READ_HOST`.
