# ADR 0002 — PostgreSQL 18 + PostGIS como única base de datos

- **Estado**: aceptado
- **Fecha**: 2026-12

## Contexto
Hay operaciones financieras con invariantes estrictas (saldos, folios, inmutabilidad), datos
geoespaciales (geocercas, rastreo de gestores, visitas), búsqueda difusa de personas y reportes
masivos. Las pruebas deben correr contra el mismo motor que producción.

## Decisión
PostgreSQL 18 + PostGIS 3.x como **única** base de datos y fuente de verdad, en todos los
entornos, incluidas las pruebas (Pest contra PostgreSQL real; nunca SQLite ni MySQL).

Capacidades que se usan a propósito:
- `NUMERIC` exacto para dinero y tasas.
- `CHECK`, `UNIQUE`, `EXCLUDE` (`btree_gist`) y triggers para invariantes e inmutabilidad
  (`corelana_prohibir_modificacion()`).
- `SELECT ... FOR UPDATE` / `SKIP LOCKED` para locks por agregado y para el relevo del outbox.
- `geography(Point,4326)` con índices GiST para geocercas y rastreo (sin Google Maps; MapLibre en
  el frontend).
- `pg_trgm` para búsqueda difusa y `citext` para correos y usuarios.
- Particionamiento declarativo (auditoría y rastreo), BRIN y réplicas de streaming para reportes.
- `timestamptz` siempre.

## Consecuencias
- (+) Integridad en el motor: un bug en la aplicación no puede saltarse un CHECK ni un trigger.
- (+) Un solo sistema que operar, respaldar (pgBackRest) y monitorear.
- (−) El desarrollo local en Windows requiere PostgreSQL portable con PostGIS
  (`docs/infraestructura.md`).
- (−) Hay que dominar la operación de PostgreSQL: vacuum, particiones, réplicas y PgBouncer
  (`docs/postgresql.md`).
- (−) La escala de escritura es vertical (ver ADR 0001 y 0003).

## Alternativas descartadas
- MySQL/MariaDB: el soporte geoespacial y las restricciones (`EXCLUDE`, índices parciales,
  triggers) son más débiles para este caso.
- Una base geoespacial o de series de tiempo separada para el rastreo: hoy no lo justifica el
  volumen (E5 son unos 800 puntos/s en ráfaga, manejable con particiones). Se puede revaluar si el
  rastreo crece de forma desproporcionada.
