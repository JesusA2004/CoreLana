# ADR 0001 — Monolito modular

- **Estado**: aceptado
- **Fecha**: 2026-12

## Contexto
CoreLana es un core de crédito multiempresa con muchos dominios fuertemente acoplados por
transacciones financieras. Un pago toca créditos, caja, contabilidad, auditoría, folios e
idempotencia, y debe ser atómico. El equipo es pequeño y las cargas esperadas (ver
`docs/capacity-planning.md`, E1–E4) caben en un solo primario de PostgreSQL con nodos web
horizontales.

## Decisión
Un **monolito modular** en Laravel: un artefacto y una base PostgreSQL. Los dominios están aislados
en `app/Dominios/<Dominio>` con dueños de tablas (CLAUDE.md), núcleo compartido en `app/Nucleo` y
comunicación entre dominios por:
- llamadas síncronas a Acciones o Servicios públicos del otro dominio dentro de la misma
  transacción, cuando la invariante lo exige;
- eventos de dominio por el **outbox transaccional** para efectos derivados (contabilidad
  asíncrona, notificaciones, snapshots).

El mismo artefacto corre en distintos **roles de proceso** (web, workers, reportes, Reverb,
scheduler), cada uno con su escalamiento (`docs/arquitectura-distribuida.md`).

## Consecuencias
- (+) Transacciones ACID entre dominios sin sagas ni compensaciones distribuidas.
- (+) Un solo pipeline de CI y despliegue, con refactors seguros guiados por tipos y pruebas.
- (+) Los eventos y el outbox ya fijan los límites, lo que permite extraer servicios después si un
  dominio lo justifica (candidatos: geolocalización y rastreo, notificaciones, reportes).
- (−) El primario de PostgreSQL es el límite de escala vertical. Se mitiga con réplicas,
  particionamiento y, en E5, separación por grupos de empresas (ADR 0003).
- (−) Hace falta disciplina para no cruzar límites (consultar tablas de otro dominio sin su API).
  Se puede vigilar con reglas de arquitectura (Pest arch tests) por dominio.

## Alternativas descartadas
- **Microservicios desde el inicio**: consistencia eventual en operaciones de dinero, costo
  operativo alto y equipo pequeño.
- **Monolito sin módulos**: acoplamiento sin dueños que impide extraer o escalar dominios después.
