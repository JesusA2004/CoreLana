# Escalamiento

Principio: **medir primero y escalar lo que la medición señale**. El orden de las palancas de
abajo va de menor a mayor costo y riesgo. Antes de cualquier palanca debe existir una línea base de
`docs/pruebas-carga.md` en staging con un volumen sintético comparable.

## 1. Orden de palancas

| # | Palanca | Cuándo | Señal |
|---|---|---|---|
| 1 | Consultas e índices (`pg_stat_statements`, N+1, `EXPLAIN (ANALYZE, BUFFERS)`) | siempre primero | p95 alto con CPU de BD alta |
| 2 | Caché de lecturas no financieras (catálogos, productos, permisos) con llaves por empresa | lecturas repetidas | mucho `calls` idéntico en `pg_stat_statements` |
| 3 | Más nodos web (horizontal) | CPU web mayor al 60 % sostenido y BD con holgura | `phpfpm_active_processes` cerca de `max_children` |
| 4 | Más procesos de Horizon por cola (no financiero) | backlog sostenido | `corelana:cola_pendientes:suma` |
| 5 | Réplica de reportes y cola `reportes` aislada | reportes que afectan p95 | CPU o IO del primario durante reportes |
| 6 | Vertical en el primario (tier siguiente) | CPU de BD mayor al 60 % o working set mayor a RAM | hit ratio menor al 99 %, IO wait |
| 7 | Réplica de lectura general (`DB_READ_HOST`) | lecturas no financieras dominan la CPU del primario | — |
| 8 | Particionamiento de tablas grandes | tablas mayores a unos 100 GB, o vacuum o índices lentos | duración de autovacuum, bloat |
| 9 | Octane | ver §2 | — |
| 10 | Separar bases por grupo de empresas | primario en el tier máximo y aún saturado | E5+ (ADR 0003) |

## 2. Laravel Octane: criterios de evaluación (solo tras la línea base)

Octane (FrankenPHP, Swoole o RoadRunner) mantiene la app en memoria y ahorra el arranque del
framework en cada solicitud (unos 10–30 ms). En CoreLana la mayor parte de la latencia es
PostgreSQL. **No** se adopta por defecto.

Se evalúa **solo si** se cumplen todas estas condiciones:
1. La línea base muestra que el arranque del framework es más del 30 % del tiempo de solicitud en
   los endpoints de mayor volumen. Se mide con un perfil (Xdebug/Blackfire/SPX) en staging.
2. Los nodos web, no la BD, son el costo dominante (más de 8 nodos web en el escenario objetivo).
3. Se audita el código contra estado compartido entre solicitudes:
   - singletons con estado y propiedades `static`;
   - `ContextoEmpresa` (tenancy), que **debe** reiniciarse por solicitud. Una fuga entre solicitudes
     significa fuga **entre empresas**;
   - el `Context` de correlación, `Auth` y la configuración mutada en tiempo de ejecución.
4. Hay una suite de pruebas que corra contra Octane con solicitudes intercaladas de dos empresas y
   verifique aislamiento.
5. Browsershot o Chromium no corre dentro de los workers de Octane; queda en la cola `documentos`.

Criterio de aceptación: mejora de p95 de al menos 30 % o reducción de nodos de al menos 30 % con 0
fallas de aislamiento en la suite de tenancy. Si no se alcanza, se queda en php-fpm.

## 3. Lo que NO escala agregando nodos

- **Locks por agregado**: los pagos al mismo crédito se serializan. Es correcto y no se "arregla" con
  más workers.
- **Secuencias de folio**: una fila caliente por serie y ámbito. Si una serie global limita, se
  cambia el ámbito (por sucursal o caja), nunca se cambia por `MAX(id)+1`.
- **Cierres y cortes**: procesos por empresa que se paralelizan por empresa o sucursal en la cola,
  no dentro de una sola transacción gigante.
- **El primario de PostgreSQL**: solo vertical, hasta la palanca 10.
