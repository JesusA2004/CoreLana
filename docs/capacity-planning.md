# Planeación de capacidad

> **Todas las cifras son estimaciones a validar con pruebas de carga** (`docs/pruebas-carga.md`).
> Sirven para elegir la topología inicial y saber qué medir. No son garantías. Cada vez que se tome
> una línea base real, se actualizan las hipótesis (H) y se recalcula.

## 1. Hipótesis

| # | Hipótesis | Valor inicial |
|---|---|---|
| H1 | Los clientes registrados **no** son usuarios concurrentes. Créditos activos = 40 % de los clientes registrados | 0.4 |
| H2 | Frecuencia de pago dominante semanal, repartida en 5 días hábiles | pagos/día = activos / 5 |
| H3 | El 60 % de los pagos del día cae en 4 horas pico, con un factor de ráfaga de 3 | pps pico ≈ activos × 2.5·10⁻⁵ |
| H4 | Una sucursal tiene unos 10 usuarios web (cajero, ejecutivo, analista, gerente) y unos 8 gestores de campo | — |
| H5 | En el pico hay 70 % de usuarios web activos y cada uno genera 0.2 solicitudes/s (navegación Inertia) | — |
| H6 | El rastreo GPS se hace solo en jornada (9 h), con un punto cada 30 s, subido en lotes. La ráfaga al sincronizar es 3× | — |
| H7 | Un pago escribe unas 25 filas (pago, detalles, aplicaciones, movimientos, cuotas, saldos, recibo, folio, auditoría, outbox, idempotencia), con unos 50 KB de WAL incluyendo índices y full-page writes | — |
| H8 | Devengo diario: una fila por crédito activo al día (si el dominio Créditos lo materializa así), unos 1.5 KB de WAL por fila | — |
| H9 | Almacenamiento por crédito activo al año: unos 0.8 MB (52 pagos más devengos más índices), más 30 % de auditoría | — |
| H10 | Una solicitud web cuesta de 40 a 80 ms de CPU PHP, es decir 15–25 rps por vCPU en nodos web | — |
| H11 | App cliente: 20 % de los acreditados la instala, 0.3 sesiones/día, 10 solicitudes por sesión | — |

## 2. Escenarios

| | E1 | E2 | E3 | E4 | E5 |
|---|---|---|---|---|---|
| Sucursales | 10 | 50 | 100 | 500 | 1000 |
| Clientes registrados | 10 k | 100 k | 500 k | 2 M | 10 M |
| Créditos activos (H1) | 4 k | 40 k | 200 k | 800 k | 4 M |
| Usuarios web (H4) | 100 | 500 | 1 000 | 5 000 | 10 000 |
| Gestores (H4) | 80 | 400 | 800 | 4 000 | 8 000 |
| Pagos/día (H2) | 800 | 8 k | 40 k | 160 k | 800 k |
| **Pagos/s pico** (H3) | 0.1 | 1 | 5 | 20 | 100 |
| rps web pico (H5) | 14 | 70 | 140 | 700 | 1 400 |
| rps app cliente pico (H11) | <1 | 2 | 8 | 35 | 170 |
| rps API gestores (sync, visitas, cobros) | 2 | 10 | 20 | 100 | 200 |
| **rps totales pico** | ~20 | ~85 | ~170 | ~850 | ~1 800 |
| Puntos GPS/s promedio (H6) | 2.7 | 13 | 27 | 133 | 267 |
| Puntos GPS/s ráfaga | 8 | 40 | 80 | 400 | 800 |
| Puntos GPS/día | 86 k | 430 k | 860 k | 4.3 M | 8.6 M |
| WAL/día (pagos H7 + devengo H8 + GPS + otros ×1.5) | ~0.2 GB | ~1.1 GB | ~4 GB | ~18 GB | ~77 GB |
| Crecimiento BD/año (H9, sin GPS) | ~4 GB | ~40 GB | ~200 GB | ~0.8 TB | ~4 TB |
| GPS/año (unos 300 B por punto con índice, sin purga) | ~10 GB | ~50 GB | ~95 GB | ~0.5 TB | ~1 TB |
| Nivel de PostgreSQL primario | 8 GB / 4 vCPU | 16 GB / 8 vCPU | 32 GB / 16 vCPU | 64 GB / 32 vCPU | 256–512 GB / 64 vCPU |
| Conexiones reales a PG (pool total de PgBouncer) | 20 | 40 | 60 | 100 | 150–200 |

Lectura de la tabla:
- El límite está en el **primario de PostgreSQL**, no en PHP. Los nodos web escalan linealmente.
  El primario solo escala verticalmente hasta que se particiona o se separan cargas.
- 100 pagos/s con unos 25 writes cada uno da unas 2 500 filas/s más índices. Es viable en un
  primario NVMe de 64 vCPU **si** los locks son por crédito (sin contención global). La pieza
  crítica es `Folios::siguiente()`: una fila de secuencia por serie y ámbito serializa todos los
  pagos de ese ámbito. Hay que validarlo en E4 y E5 (folio por sucursal o caja, no global).
- WAL/día determina el ancho de banda de réplicas y respaldos y el tamaño del repositorio. En E5
  son unos 77 GB/día, que comprimidos con zstd quedan en unos 25–30 GB/día en S3.
- Conexiones: con PgBouncer en modo transacción, unas 1 800 rps a unos 20 ms de BD por solicitud
  dan unas 36 conexiones ocupadas en promedio. El pool se dimensiona para el p99 y las ráfagas,
  no para el número de workers de php-fpm.

## 3. CPU y RAM por rol (punto de partida)

| Rol | E1 | E2 | E3 | E4 | E5 |
|---|---|---|---|---|---|
| web (vCPU totales, H10 con 50 % de holgura) | 2 | 6 | 12 | 60 | 120 |
| nodos web de 8 vCPU / 16 GB | 1* | 1–2 | 2 | 8 | 15–16 |
| workers (Horizon) | 1* | 1 × 4/8 | 2 × 8/16 | 4 × 8/16 | 6 × 8/16 |
| reportes | compartido | compartido | 1 × 4/16 | 2 × 8/32 | 2 × 16/64 |
| PDF (Chromium) | compartido | compartido | compartido | 2 × 8/16 | 3 × 8/16 |
| redis-cache / redis-colas | 1 GB / 1 GB | 2 / 2 GB | 4 / 4 GB | 8 / 8 GB + réplica | 16 / 16 GB + Sentinel |
| Reverb | en web | en web | 1 × 2/4 | 2 × 4/8 | 3 × 4/8 |

\* E1: un solo VPS de aplicación con todo.

RAM por worker php-fpm: unos 80 MB (medir). Por proceso de Horizon: 60–150 MB. Por Chromium:
150–400 MB.

## 4. Topologías

### Mínima (E1–E2): 2 VPS
- VPS-1 (8 vCPU / 16 GB): nginx, php-fpm, PgBouncer, Horizon, scheduler, outbox, Redis (2
  instancias en el mismo host), Reverb.
- VPS-2 (4–8 vCPU / 16 GB, NVMe): PostgreSQL primario (tier 16gb) y pgBackRest a S3.
- S3 administrado. La réplica de reportes es opcional. Sin ella, la conexión `reportes` apunta al
  primario con `statement_timeout` y la cola `reportes` limitada a 1 proceso.
- RPO de unos 1 min (archivado WAL). RTO de horas (restaurar en un VPS nuevo).

### Intermedia (E2–E3): 6–7 VPS
- LB administrado (o 1 HAProxy), 2 web (8/16), 1 workers (8/16), 1 reportes/PDF (4/16).
- 1 Redis (4/8, con las 2 instancias).
- PostgreSQL primario (16/64) y 1 réplica (16/64) que sirve reportes y es candidata manual a
  failover.
- RPO menor a 1 min. RTO de 30–60 min (promoción manual de la réplica).

### Alta disponibilidad (E3–E4): unos 16–18 VPS
- 2 HAProxy + keepalived, 3–8 web, 2–4 workers, 1–2 reportes, 2 PDF.
- Redis: 3 nodos con Sentinel para colas y 2 para caché.
- PostgreSQL con Patroni: 1 primario y 1 standby síncrono por quórum (ANY 1) en otra zona, más 1
  réplica de reportes **fuera** del quórum. etcd de 3 nodos (pueden ser VPS pequeños o compartir con
  los LB).
- RPO 0 para commits confirmados (síncrono). RTO menor a 1 min (failover con consenso).

### Masiva (E5): unos 35–45 VPS
- 2 LB, 15–16 web, 6 workers, 2 reportes, 3 PDF, 3 Reverb.
- Redis separados para caché y colas, cada uno con Sentinel.
- PostgreSQL primario de 64 vCPU / 256–512 GB NVMe, 2 standby de HA y 2 réplicas de reportes.
- Particionamiento obligatorio (movimientos, partidas, puntos_rastreo, auditoría, eventos).
- Hay que evaluar la separación por corporativo o empresa: una base por grupo grande de empresas,
  enrutada por tenancy. Ver ADR 0003 y `docs/escalamiento.md`.

## 5. Qué medir para validar (por prueba de carga)

1. Pagos/s sostenidos con p95 menor a 500 ms y 0 inconsistencias (`k6/escenarios/pagos-concurrentes.js`).
2. Tiempo de espera de locks (`log_lock_waits`) y deadlocks durante los pagos concurrentes.
3. CPU, IOPS y WAL/s del primario por cada 100 pagos/s y por cada 100 rps de lectura.
4. RSS real de php-fpm y de Horizon, para recalcular `pm.max_children` (fórmula en `infra/php-fpm/www.conf`).
5. Inserciones GPS/s con índice GiST y particiones, contra la ráfaga de E4/E5.
6. Duración y memoria de un reporte de cartera de 100 k créditos por cursor desde la réplica.
7. Retraso de réplica durante un reporte largo con `hot_standby_feedback=off`.
