# ADR 0005 — Cortes cerrados, fecha valor y reportes masivos

- Estado: aceptado
- Fecha: 2026-12-11

## Contexto
La operación de cobranza trabaja por cortes (diarios, semanales o por periodo configurado). Un pago puede corresponder a una cuota de días atrás (fecha valor) pero registrarse después de que el corte de ese día ya se cerró y se reportó. Si el sistema reabriera el corte, los reportes ya entregados a sucursales y dirección dejarían de cuadrar. Además, los reportes (por sucursal, generales, cobranza, mora, seguros, intereses, cargos iniciales y adicionales) abarcan cientos de miles o millones de créditos.

## Decisión
1. **Dos fechas en todo movimiento financiero**:
   - `fecha_valor` (date): día al que corresponde económicamente (para intereses, mora y antigüedad).
   - `registrado_en` (timestamptz) y `corte_id`: momento real de entrada y corte en el que se reporta.
2. **Cortes** (`cortes_cartera`): por empresa y tipo (cobranza, cartera, contable), con estado `abierto → cerrando → cerrado`. Al cerrar se toma un snapshot (`snapshots_cartera`) y el corte queda **inmutable**.
3. Un movimiento registrado cuando su corte natural ya está cerrado se asigna al **siguiente corte abierto**. Los reportes de un corte pasado siempre devuelven el mismo resultado. El reporte del siguiente corte muestra el movimiento con su `fecha_valor` original para trazabilidad ("pago extemporáneo").
4. La mora y los días de atraso se calculan con `fecha_valor` para el estado del crédito, pero lo reportado en un corte cerrado no se recalcula: los ajustes aparecen en el corte siguiente como movimientos de ajuste.
5. Todos los conceptos (capital, interés ordinario, moratorio, IVA, comisiones, seguros, cargos iniciales y adicionales) son conceptos configurables con código, y cada snapshot y reporte los desglosa por concepto.
6. **Reportes masivos**: siempre asíncronos.
   - Solicitud → `solicitudes_reporte` (estado, progreso, parámetros, usuario, empresa) → job en la cola `reportes` (concurrencia limitada por servidor y por empresa).
   - Lectura por cursor en lotes desde la conexión `reportes` (réplica) o desde snapshots/tablas agregadas; nunca carga completa en memoria.
   - Excel por streaming (escritor tipo OpenSpout), PDF por lotes (Browsershot) en la cola `documentos`.
   - Archivo en almacenamiento S3-compatible bajo `empresas/{uuid}/reportes/...`, URL temporal, aviso al terminar.
   - Si se solicitan muchos reportes, se encolan y se atienden en orden; la UI muestra posición y progreso.
7. Las operaciones de dinero nunca leen de la réplica.

## Consecuencias
- Créditos, Pagos, Caja y Cobranza deben persistir `fecha_valor`, `registrado_en` y `corte_id` desde el inicio.
- El cierre de corte es una operación autorizada, auditada e idempotente.
- Se requieren índices por `(empresa_id, corte_id)` y BRIN por fecha en tablas de movimientos de alto volumen.

## Pendiente de validación
- Periodicidad de cortes por tipo de institución y política exacta de ajustes de mora extemporánea: requiere validación del área de operación/contabilidad.
