# Escalado

Orden de palancas y límites: `docs/escalamiento.md`; capacidad: `docs/capacity-planning.md`;
topologías: `docs/arquitectura-distribuida.md`. Aquí: lo operativo de PgBouncer, réplica y colas.

## 1. PgBouncer en modo transacción

La app va por PgBouncer (`pool_mode=transaction`, `infra/pgbouncer/`) con `DB_PGBOUNCER=true`
(prepares emulados: `PDO::ATTR_EMULATE_PREPARES`). Advertencias:

| Qué | Por qué | Regla |
|---|---|---|
| Migraciones | DDL largo y advisory lock de `migrate --isolated` necesitan sesión estable | Rol `migrar` **directo al primario** (5432), nunca por PgBouncer |
| `SET` de sesión | En modo transacción la conexión física cambia entre transacciones | Solo `SET LOCAL` dentro de `DB::transaction` (timeouts, contexto RLS si se activa) |
| Advisory locks de sesión | Se quedan en otra conexión física | Usar `pg_advisory_xact_lock` (de transacción) |
| `LISTEN/NOTIFY`, cursores `WITH HOLD`, tablas temporales | Dependen de la sesión | No usar por PgBouncer; los reportes por cursor van en una transacción |
| Prepared statements nativos | PgBouncer < 1.21 no los soporta en modo transacción | Prepares emulados (ya configurado) o PgBouncer ≥ 1.21 con `max_prepared_statements` |
| RLS (`CORELANA_RLS`) | Variable de contexto por sesión | Evaluar con `SET LOCAL` antes de activar (ADR 0003) |

Dimensionamiento: Σ(`pm.max_children` de web) + procesos de colas ≤ `max_client_conn`;
conexiones reales al servidor = `default_pool_size` (≈ 2–4 × vCPU del primario).

## 2. Réplica para reportes

- Conexión `reportes` (`DB_REPORTES_*`) con rol de solo lectura (`default_transaction_read_only=on`,
  `statement_timeout=15min`). Solo reportes masivos, exportaciones y analítica (regla 12).
  Validaciones de saldo, pagos, desembolsos y autorizaciones leen **siempre** del primario.
- En la réplica: `hot_standby_feedback=on` con cuidado (evita cancelaciones pero causa bloat en el
  primario), `max_standby_streaming_delay=15min` para reportes largos.
- Cortes cerrados e inmutables + snapshots: un reporte de un corte pasado da el mismo resultado
  aunque la réplica vaya retrasada; para cortes abiertos, el reporte indica el instante de lectura.
- Alerta `ReplicaRetrasoCritico`: el despachador de reportes debe pausar (runbook
  `docs/runbooks/replica-atrasada.md`).

## 3. Colas

Colas a las que **el código despacha hoy** (`onQueue` en `app/**`): `pagos`, `eventos`,
`operaciones`, `devengos`, `sincronizacion`, `notificaciones`, `geolocalizacion`, `documentos`
(`DOCUMENTOS_COLA`), `reportes`, `default`.

> **Desalineación detectada**: `infra/laravel-config/horizon.php`, `infra/supervisor/corelana.conf`
> y el servicio `worker` del `docker-compose.yml` de la raíz consumen `financiero`,
> `integraciones`, `conciliaciones`… pero **no** `pagos`, `operaciones`, `devengos` ni
> `sincronizacion`: con esa configuración esos jobs nunca se procesarían. `docker/supervisor/colas.conf`
> ya usa los nombres reales; al instalar Horizon, alinear sus supervisores con esta lista.

| Grupo | Colas | Procesos (inicio) | timeout | Notas |
|---|---|---|---|---|
| pagos | pagos | 2 (`COLA_PAGOS_PROCESOS`) | 120 s | Más procesos no ayudan: lockForUpdate por crédito serializa |
| eventos | eventos | 2 | 60 s | Entrega de outbox; tries=10 |
| operación | sincronizacion, operaciones, notificaciones, geolocalizacion, default | 2 | 120 s | Escalar con la cantidad de gestores en sincronización |
| devengos | devengos | 1 | 900 s | Lote nocturno; conexión de jobs largos |
| documentos | documentos | 2 (`COLA_DOCUMENTOS_PROCESOS`) | 120 s | Chrome 150–400 MB por proceso; memoria del contenedor ≥ procesos × 500 MB |
| reportes | reportes | 2 (`COLA_REPORTES_PROCESOS`) | 1800 s | Conexión `redis-largos` (retry_after 1900 s); concurrencia lógica por empresa/global en `CORELANA_REPORTES_CONCURRENCIA_*` |

Reglas de afinación (Horizon o queue:work):
- `retry_after` de la conexión > `--timeout` > duración real del job; `stop_grace_period` /
  `stopwaitsecs` ≥ `--timeout`.
- Escalar por **antigüedad** del trabajo más viejo (`/api/v1/salud`, Horizon *wait time*), no por
  tamaño de cola.
- Autoescalado de Horizon (`balance=auto`) solo en operación/notificaciones; `pagos` y `reportes`
  con `balance=false` y procesos fijos.
- Los reportes nunca corren en el nodo web; en topología grande, nodo dedicado de reportes con
  `CORELANA_ROL=colas` y solo el grupo reportes.

## 4. Web

- `PHP_FPM_MAX_CHILDREN` por réplica según la fórmula de `infra/php-fpm/www.conf` (medir RSS real).
- Escalar réplicas web antes que subir `max_children`; vigilar `PhpFpmMaxChildrenAlcanzado`.
- Octane: solo tras línea base (`docs/escalamiento.md` §2).
