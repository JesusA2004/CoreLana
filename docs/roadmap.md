# Roadmap de CoreLana

Plan de ejecución por tandas de agentes (máximo 5–8 en paralelo). Cada tanda parte de contratos ya fijados en `CLAUDE.md`.
El agente principal integra, revisa, ejecuta la suite completa y hace commit/push a `main`.

## Tanda 0 — Fundamentos (hecha)
- PostgreSQL 18 + PostGIS 3.7 local, pruebas contra PostgreSQL real.
- Núcleo: Decimal, multiempresa, idempotencia, folios, auditoría, outbox, correlation ID, API v1, conexión de reportes.
- Especificación UI (docs/diseno-ui.md, docs/frontend-modulos.md).

## Tanda 1 — Dominios base (en curso)
| Agente | Alcance |
|---|---|
| Organización + SaaS + Seguridad | Jerarquía, nodos, geocercas PostGIS, dispositivos, planes/módulos, permisos por acción, ámbitos, límites por monto, autorización dual, tokens de dispositivo |
| Motor financiero | Calendarios, amortizaciones, tasas condicionales, moratorios, prelación de pagos, anticipos, devengo, simulador |
| Contabilidad | Libro mayor de partida doble, reglas de contabilización por evento, periodos, reversos, balanza |
| Personas | Modelo party, clientes, colaboradores, avales, documentos, consentimientos, bloqueos, invitaciones QR, conector People |
| Productos | Productos versionados, reglas de tasa, cargos, seguros, calendarios operativos, simulación |
| Infraestructura | Docker, CI con PostGIS, Nginx/HAProxy/PgBouncer/Redis/Horizon, backups, monitoreo, k6, capacity planning |

## Tanda 2 — Primera operación financiera completa
- Tesorería base (bancos, cuentas bancarias, cuentas de depósito para clientes).
- Originación (solicitud, evaluación, comité, aprobación, contrato PDF).
- Créditos (condiciones versionadas, calendario, cuotas, movimientos, saldos, devengo diario).
- Desembolsos (efectivo/transferencia, idempotentes, contabilizados).
- Caja (sesiones, movimientos, arqueo por denominación, corte, cierre, diferencias).
- Pagos (aplicación con prelación, recibos, reversos, pagos multi-medio) + PDF estado de cuenta/historial.
- Pruebas de concurrencia reales (procesos paralelos sobre el mismo crédito / caja).

## Tanda 3 — Territorio y cliente
- Cobranza (asignaciones, gestiones, promesas, convenios), rutas, jornadas de campo, rastreo GPS en jornada, alertas de geocerca a gestor y gerente.
- Sincronización offline del gestor (paquetes, cambios incrementales, operaciones pendientes).
- API de la app del cliente (estado de cuenta, pagos, contrato, cuenta de depósito vigente).
- Comunicaciones: push, correo, recordatorios programables.

## Tanda 4 — Operación avanzada
- Reestructuras, refinanciamientos, renovaciones, condonaciones.
- Tesorería completa (conciliación bancaria, remesas, fondeos, pronósticos).
- Riesgos, buró de crédito (adaptadores + sandbox), listas de control, cumplimiento configurable.
- Cortes de cartera y snapshots; reportes masivos asíncronos (Excel/PDF) en cola `reportes`.

## Tanda 5 — Interfaz
- Sistema de diseño (tokens, componentes base), shell con selector de contexto, command palette.
- Pantallas P0 según docs/frontend-modulos.md, después el resto de módulos y la landing comercial.
- Pruebas E2E con Playwright del flujo completo.

## Tanda 6 — Consolidación
- Auditoría independiente de código, revisión financiera y contable, seguridad, rendimiento (EXPLAIN ANALYZE, pg_stat_statements), pruebas de carga k6 con datasets sintéticos, accesibilidad, documentación final.
