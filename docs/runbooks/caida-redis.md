# Caída o saturación de Redis

Primero hay que identificar **cuál** instancia falla, porque cambian el impacto y la acción
(ver `docs/redis.md`).

## redis-cache (caché, sesiones, locks)

**Impacto**: si cae, los usuarios web pierden la sesión y ven errores en cada solicitud que toca
caché. `onOneServer` y `withoutOverlapping` no pueden adquirir el lock, así que las tareas
programadas **no corren**. `migrate --isolated` falla, lo cual es seguro. Los datos financieros no
se afectan.

Acción:
1. `redis-cli -h <host> ping`, `systemctl status redis-cache`, `journalctl -u redis-cache`.
2. Reiniciar. Al no tener persistencia, arranca vacía y los usuarios vuelven a iniciar sesión.
3. Si cayó por memoria (OOM del kernel), revisar `maxmemory` contra la RAM del host.
4. Si se prolonga: degradación temporal con `CACHE_STORE=database` y `SESSION_DRIVER=database`
   en `.env` de todos los nodos, seguido de `php artisan config:cache` y `reload` de fpm. Revertir
   al recuperar Redis.

## redis-colas (Horizon)

**Impacto**: no se pueden encolar jobs. Las operaciones síncronas (pago, caja) **siguen
funcionando**, porque el pago se confirma en PostgreSQL. Los eventos quedan en `eventos_outbox` y
el relevo los reintenta con backoff. Las notificaciones, PDF y reportes se retrasan.

Acción:
1. `redis-cli -h <host> info persistence | grep -E 'aof_last_write_status|aof_last_bgrewrite_status'`
   y `info memory`.
2. **Memoria llena (OOM, noeviction)**: identificar la cola que crece
   (`redis-cli llen corelana-database-queues:<cola>`). Normalmente los workers están caídos (ver
   `workers-caidos.md`). Reactivar workers o subir `maxmemory` temporalmente
   (`CONFIG SET maxmemory 2gb`). **Nunca** `FLUSHDB` ni cambiar a una política con expulsión.
3. **Caída del proceso**: reiniciar. AOF recupera hasta el último segundo. Con Sentinel, verificar
   que el failover ocurrió (`SENTINEL get-master-addr-by-name corelana-colas`).
4. **AOF corrupto**: `redis-check-aof --fix` sobre una **copia** del archivo. Arrancar con el
   archivo reparado. Los jobs perdidos se recuperan con el paso 5.
5. Tras la recuperación: los eventos del outbox se republican solos. Los jobs que no vienen del
   outbox (p. ej. PDF solicitados) se re-solicitan desde la UI. Los reportes muestran estado
   "fallido o reintentar".

## Expulsiones en redis-colas (alerta crítica)
Indica que alguien cambió `maxmemory-policy`. Restaurar `noeviction` de inmediato
(`CONFIG SET maxmemory-policy noeviction` y corregir el archivo de configuración). Revisar
`eventos_outbox` y los consumidores: los idempotentes toleran la re-entrega.

## Verificación
`redis-cli ping`, `php artisan horizon:status` en running, backlog bajando y
`corelana_outbox_pendientes` de vuelta a la normalidad.
