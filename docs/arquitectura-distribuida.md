# Arquitectura distribuida

CoreLana es un **monolito modular** (ADR 0001) que escala horizontalmente porque **ningún nodo de
aplicación guarda estado**. Este documento define dónde vive cada estado y qué reglas aplican al
correr la aplicación en N servidores.

## 1. Vista general

```
                 Internet
                    │ TLS
          ┌─────────▼─────────┐   2× HAProxy + keepalived (VIP) o LB administrado
          │   HAProxy (L7)    │   rate limit por IP/login · sin afinidad
          └──┬──────┬──────┬──┘
   /app,/apps│      │ resto
      ┌──────▼─┐ ┌──▼──────────┐ ┌─────────────┐
      │ Reverb │ │ web 1..N    │ │ workers 1..M │  horizon (colas) · outbox · scheduler
      │ 1..R   │ │ nginx+fpm   │ │ reportes 1..K│  (cola reportes aislada)
      └───┬────┘ └──┬───────┬──┘ └──┬────────┬──┘
          │         │PgBouncer local │        │
          │    ┌────▼───────┐   ┌────▼─────┐  │
          └───►│ redis-cache│   │redis-colas│◄─┘   caché/sesiones/locks │ colas (noeviction, AOF)
               └────────────┘   └───────────┘
                    │                 escrituras + lecturas financieras
             ┌──────▼──────────────┐ streaming ┌─────────────────────┐
             │ PostgreSQL PRIMARIO │──────────►│ réplica HA (standby)│
             └──────┬──────────────┘           └─────────────────────┘
                    │ streaming                ┌─────────────────────┐
                    └─────────────────────────►│ réplica REPORTES    │◄── conexión "reportes"
                                               └─────────────────────┘
             S3 (documentos, exportaciones, respaldos pgBackRest cifrados)
```

## 2. Dónde vive cada estado

| Estado | Ubicación | Nunca en |
|---|---|---|
| Datos de negocio | PostgreSQL primario (fuente de verdad) | Redis, disco local |
| Sesiones web | Redis (`SESSION_DRIVER=redis`, instancia caché) | archivos locales |
| Caché, locks de `onOneServer`, `withoutOverlapping` y `migrate --isolated` | redis-cache (compartida por todos los nodos) | `file` o `array` en producción |
| Colas | redis-colas (Horizon) | redis-cache (que puede expulsar llaves) |
| Eventos de dominio | `eventos_outbox` (en la misma transacción) → relevo → cola `eventos` | despacho directo desde la transacción |
| Archivos (documentos, PDF, exportaciones) | S3 (`empresas/{uuid}/...`), descarga con URL temporal firmada | `storage/app` local |
| Tokens API | `personal_access_tokens` (PostgreSQL) | — |
| Idempotencia | `claves_idempotencia` (PostgreSQL) | Redis (no es mecanismo final de integridad) |
| Logs | stderr / journald → agregador central | archivos sin rotación |

Consecuencia: cualquier nodo web puede atender cualquier solicitud, y perder un nodo no pierde datos.
Los nodos web se reemplazan, no se reparan (runbook `caida-servidor-app.md`).

## 3. Roles de nodo

| Rol | Procesos | Escala por |
|---|---|---|
| web | nginx, php-fpm, PgBouncer local | CPU (rps) |
| workers | Horizon (financiero, eventos, operación, documentos, segundo plano), relevo outbox, scheduler | backlog de colas |
| reportes | Horizon con solo el supervisor `reportes` (conexión `reportes` → réplica) | tamaño y número de reportes; **limitado a propósito** |
| pdf (opcional) | supervisor `documentos` (Chromium) | volumen de PDF por lote |
| reverb | `reverb:start` con escalado por pub/sub de Redis | conexiones WebSocket |
| migrador | cualquier nodo workers marcado (`/etc/corelana/host-migraciones`) | — (exactamente uno) |

## 4. Reglas distribuidas (obligatorias para el código)

1. **Scheduler**: toda tarea programada usa `->onOneServer()`. Las que pueden traslaparse también
   usan `->withoutOverlapping()`. Así el scheduler puede correr en 2 o más nodos por redundancia.
   Ambos requieren la caché Redis compartida (con `CACHE_STORE=database` también funciona, pero es
   más lento).
2. **Migraciones**: un solo host designado, `php artisan migrate --force --isolated`, **antes** de
   cambiar el código, conectado directo al primario (no PgBouncer) con el rol
   `corelana_migraciones`. Política expand/contract en `runbooks/despliegue-y-migraciones.md`.
   Ningún contenedor ni nodo migra al arrancar.
3. **Jobs**: llevan `empresaId` (regla 2 de CLAUDE.md), son idempotentes y tienen
   `timeout < retry_after` de su conexión. Los de más de 120 s van en la conexión `redis-largos`
   (`retry_after` de 1900 s). Si no, un job largo se re-entrega mientras sigue corriendo.
4. **Despacho tras commit**: `after_commit => true` en las conexiones de cola, o `->afterCommit()`.
   Un job no debe ver datos que todavía no se confirman.
5. **Outbox**: el relevo usa `FOR UPDATE SKIP LOCKED` y es seguro con N instancias. Los
   consumidores usan `ProcesadorIdempotente::unaVez()`, porque la entrega es *al menos una vez*.
6. **Archivos**: siempre en el disco `s3`. Las rutas incluyen la empresa. Nunca se sirven
   directamente desde nginx.
7. **Broadcast/Reverb**: solo notifica (avance de reportes, alertas). La confirmación de una
   operación es la respuesta HTTP.
8. **Tiempo**: los servidores usan NTP (chrony) y UTC. Las fechas de negocio se calculan en la
   zona de la empresa.

## 5. Lecturas: primario, réplicas y `sticky`

| Tipo de lectura | Conexión | Motivo |
|---|---|---|
| Validar saldo, aplicar pago, desembolsar, abrir o cerrar caja, autorizar, idempotencia, folios | **primario** (`DB::connection('pgsql')` en escritura o dentro de `DB::transaction`) | Debe ver el último commit y tomar locks |
| Pantallas de consulta generales | `pgsql` con `read` → réplica de lectura (opcional), `sticky=true` | Tras escribir en la misma solicitud, `sticky` fuerza el primario |
| Reportes masivos, exportaciones, analítica | `reportes` → réplica de reportes | Aísla cargas pesadas del primario |
| Reportes de **cortes** cerrados | `reportes` (los snapshots son inmutables) | El retraso de réplica no altera el resultado |

**Política de retraso de réplica** (medida con `corelana_replicacion_*` en Prometheus):
- **Las operaciones financieras nunca leen de una réplica**, sin importar el retraso.
- Lectura general (si hay `DB_READ_HOST`): si el retraso es mayor a 5 s, quitar la réplica de
  `DB_READ_HOST` (o redirigirla al primario con PgBouncer) y abrir alerta.
- Reportes: se toleran hasta 15 min (configuración del perfil B en `infra/postgresql/replica.conf`).
  El reporte registra en sus metadatos `pg_last_xact_replay_timestamp()` de la réplica ("datos al
  HH:MM"). Si el retraso supera 30 min, los reportes no basados en corte se encolan con espera o se
  reprograman (runbook `replica-atrasada.md`).
- Al inicio no hay réplica de lectura general. Se agrega solo cuando el primario esté limitado por
  CPU en lecturas (ver `docs/escalamiento.md`).

## 6. Colas (Horizon)

Configuración de referencia en `infra/laravel-config/horizon.php`.

| Cola | Uso | Procesos | timeout | tries | Conexión | Alerta |
|---|---|---|---|---|---|---|
| financiero | aplicación de pagos asíncrona, contabilidad derivada | 4 fijos (no autoescala) | 120 s | 3 (5/30/120 s) | redis | backlog > 50 por 2 min: crítica |
| eventos | entrega de outbox | 2–12 auto | 60 s | 10 | redis | backlog > 1000 o outbox > 300 s |
| integraciones | buró, People, proveedores | supervisor `operacion` 2–16 | 120 s | 5 | redis | espera > 120 s |
| conciliaciones | bancaria y de pagos | `operacion` | 120 s | 5 | redis | espera > 300 s |
| notificaciones | push, correo, recordatorios | `operacion` | 120 s | 5 | redis | espera > 120 s |
| geolocalizacion | puntos GPS, alertas de geocerca | `operacion` | 120 s | 5 | redis | espera > 60 s |
| documentos | PDF con Browsershot | 1–3 | 120 s | 3 | redis | espera > 300 s |
| reportes | Excel/PDF masivos (réplica) | 1–2 fijos | 1800 s | 1 | redis-largos | backlog > 20 por 10 min |
| analitica, mantenimiento | snapshots, purgas | 1–2 | 900 s | 3 | redis-largos | espera > 900 s |

La cola financiera tiene poca concurrencia a propósito. Los pagos del mismo crédito se serializan
con `lockForUpdate()`, así que agregar procesos solo aumenta la espera de locks y el riesgo de
deadlock.
