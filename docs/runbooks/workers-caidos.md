# Workers caídos / colas sin consumir

**Síntomas**: alerta de backlog (`corelana:cola_pendientes:suma`), Horizon en estado `inactive`,
`corelana_outbox_antiguedad_segundos` creciendo, notificaciones o PDF que no llegan.

**Impacto**: los pagos y operaciones síncronas siguen funcionando. Se retrasan la contabilidad
derivada, las notificaciones, los recibos PDF, los reportes y las alertas de geocerca. Si la cola
`financiero` está detenida, la contabilidad asíncrona se atrasa: avisar a Contabilidad antes de un
cierre.

## Diagnóstico
```bash
sudo -u corelana php /srv/corelana/current/artisan horizon:status
systemctl status corelana-horizon corelana-outbox corelana-scheduler
journalctl -u corelana-horizon --since '-30 min' | tail -100
sudo -u corelana php /srv/corelana/current/artisan queue:failed | head -30
redis-cli -h <redis-colas> llen corelana-database-queues:financiero
```
Causas típicas:
- Horizon terminó tras un despliegue (`horizon:terminate`) y supervisor o systemd no lo relanzó.
- Horizon en **pausa** (`horizon:pause`) olvidada.
- No se puede conectar a Redis o a PostgreSQL (ver los otros runbooks).
- Un job envenenado consume el `timeout` una y otra vez (log: `has been attempted too many times`).
- Memoria: el proceso se recicla en bucle (`memory` de Horizon demasiado bajo).

## Acción
1. Si está pausado: `php artisan horizon:continue`.
2. Si está detenido: `systemctl restart corelana-horizon`. Si el problema es de despliegue, verificar
   que `current` apunte a un release íntegro.
3. Job envenenado: identificar la clase en `queue:failed` y corregir con un despliegue. Mientras
   tanto, dejar que agote sus `tries` y se mueva a fallidos. **No** borrar jobs financieros
   fallidos. Reintentar con `queue:retry <uuid>` después de corregir, porque son idempotentes.
4. Outbox atrasado con Horizon sano: revisar `systemctl status corelana-outbox` y
   `SELECT count(*), max(intentos), min(ocurrido_en) FROM eventos_outbox WHERE publicado_en IS NULL;`.
   Si `ultimo_error` se repite, corregir la causa. El scheduler también publica cada minuto como
   red de seguridad.
5. Si el backlog es por volumen (no por caída), aumentar los procesos del supervisor afectado. Esto
   **no** aplica a `financiero` (ver `arquitectura-distribuida.md` §6).

## Verificación
Backlog decreciente, `horizon:status` en running y `corelana_outbox_pendientes` de vuelta a la
línea base.
