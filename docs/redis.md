# Redis en CoreLana

**Redis nunca es fuente de verdad ni mecanismo final de integridad** (regla 4). PostgreSQL garantiza
saldos, idempotencia y folios. Redis acelera y coordina.

En Windows local no hay Redis: caché, colas y sesiones van en `database`.

## 1. Dos instancias con políticas opuestas

| | redis-cache | redis-colas |
|---|---|---|
| Archivo | `infra/redis/redis-cache.conf` | `infra/redis/redis-colas.conf` |
| Contenido | caché de Laravel, sesiones, locks (`onOneServer`, `withoutOverlapping`, `Cache::lock`, `migrate --isolated`), rate limiting, pub/sub de Reverb | colas de Horizon (`queues:*`), métricas y estado de Horizon |
| Política de memoria | `allkeys-lru` | **`noeviction`** |
| Persistencia | ninguna | AOF `everysec` + RDB |
| Si se llena | expulsa llaves (degrada el rendimiento) | **rechaza escrituras** (falla al encolar, se ve y se alerta) |
| Si se pierde | caché fría, re-login, locks liberados | jobs encolados perdidos (máx. ~1 s con AOF); los eventos se recuperan del outbox |
| HA | réplica opcional | réplica + Sentinel (3) desde la topología HA |

Por qué no una sola instancia: con `allkeys-lru` Redis puede expulsar un job de la cola financiera;
con `noeviction` una caché llena tira errores de escritura en todas las solicitudes. Mezclar ambos
usos obliga a elegir el modo de falla equivocado para uno de ellos.

## 2. Configuración de Laravel (pendiente en el código)

- `config/database.php` → `redis`: conexiones `default` y `cache` hacia redis-cache (bases 0 y 1)
  y una nueva conexión `colas` hacia `REDIS_COLAS_HOST`.
- `config/queue.php`: la conexión `redis` apunta a `'connection' => 'colas'` con `retry_after=150`.
  La nueva conexión `redis-largos` usa `'connection' => 'colas'` con `retry_after=1900`. Ambas con
  `after_commit=true`.
- `config/horizon.php`: `'use' => 'colas'` (referencia en `infra/laravel-config/horizon.php`).
- `REDIS_CLIENT=phpredis` (extensión incluida en la imagen). `predis` queda como respaldo.
- Prefijo: `REDIS_PREFIX`. Por defecto es `corelana-database-`, y el exporter de colas usa
  `corelana-database-queues:*`. Si se cambia, hay que actualizar `REDIS_COLAS_LLAVES` en compose.
- **Llaves con empresa** (regla 2): `empresa:{id}:...` en toda llave de caché de datos de negocio.
  Una llave sin empresa mezcla datos entre empresas.

## 3. Locks distribuidos

- `onOneServer` y `withoutOverlapping` usan locks de caché con expiración. Si redis-cache expulsa
  el lock por presión de memoria, una tarea podría correr dos veces. Por eso todas las tareas
  programadas deben ser **idempotentes**. Mitigación: mantener `used_memory` por debajo del 70 % de
  `maxmemory`, o usar `volatile-lru`.
- `Cache::lock()` sirve para evitar trabajo duplicado. Nunca protege invariantes financieras; esas
  las protege `lockForUpdate()` en PostgreSQL.

## 4. Seguridad

Red privada solamente, ACL por usuario (`user corelana on >secreto ~corelana-* +@all -@dangerous`)
y TLS si cruza hosts o zonas. `FLUSHALL` y `DEBUG` están deshabilitados en la configuración.

## 5. Métricas y alertas

Las expone `redis_exporter` (`infra/observabilidad`): memoria usada contra `maxmemory`, expulsiones
(**cualquier expulsión en redis-colas es una alerta crítica**), conexiones rechazadas, estado del
AOF y longitud de `queues:<cola>`. Runbook: `docs/runbooks/caida-redis.md`.
