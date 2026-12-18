# Migración desde el sistema anterior (Lendus)

Dominio `app/Dominios/Migracion`. Importador seguro y repetible para arrancar CoreLana con la cartera VIGENTE de Lendus a una fecha de corte. Tablas en `database/migrations/2026_01_23_*`, API en `routes/api/v1/migracion.php`, pruebas en `tests/Feature/Migracion` y `tests/Unit/Migracion` (solo datos SINTÉTICOS: nunca se copian datos reales de los Excel del repositorio).

## 1. Principios

- **Nunca se simulan pagos**: un crédito migrado nace con sus saldos al corte (un movimiento inmutable `saldo_inicial_migracion` por concepto, clase `MIGRACION`) y su calendario remanente. Ver docs/creditos.md §12.
- **Staging primero**: el archivo se guarda en `empresas/{uuid}/migracion/{lote}/`, cada renglón va a `filas_migracion` (fila original CIFRADA en `datos`; `normalizado` sin PII) y se valida por fila. Un renglón malo nunca aborta el lote.
- **Ensayo antes de aplicar**: la simulación ejecuta TODO dentro de una transacción que siempre se revierte y produce el resumen, la póliza y la conciliación.
- **Autorización dual**: quien cargó el lote no lo autoriza (`migracion.lote.autorizar` es dual).
- **Idempotente y reanudable**: cada fila se aplica en su propia transacción y queda `aplicada` con la entidad creada; volver a aplicar continúa donde se quedó. El mismo archivo (sha256) no se carga dos veces mientras su lote no se revierta.
- **Conciliación al centavo**: saldo del archivo contra el libro de CoreLana al corte, por crédito y concepto.
- **Reversible solo si no hubo operaciones**: revertir compensa (nunca borra movimientos) y se bloquea con motivo si hubo pagos, devengos o traspasos posteriores.

## 2. Tablas

| Tabla | Uso |
|---|---|
| `lotes_migracion` | Lote por fuente: archivo(s), sha256, fecha de corte, estado, avance, contadores, resumen, póliza, iniciado/autorizado (CHECK distintos), reversión |
| `historial_lotes_migracion` | Transiciones del lote (inmutable) |
| `filas_migracion` | Staging por renglón: `datos` cifrado, `normalizado`, `errores`/`advertencias` (sin PII), `clave` (contrato/código), `clave_persona` (hash CURP/RFC), entidad creada |
| `mapeos_migracion` | Valor de origen → entidad/valor de CoreLana (sucursal, producto, frecuencia, usuario, estatus, puesto; `cliente` lo llena el importador) |
| `conciliaciones_migracion` | Origen vs CoreLana por crédito/concepto y totales (`numero_contrato` NULL), etapas `simulacion` / `aplicacion` / `revision`; `diferencia` y `estado` calculados por PostgreSQL |
| `colocaciones_migracion`, `pagos_historicos_migracion` | Datos de REFERENCIA (originación histórica y cobranza histórica) ligados por número de contrato |

## 3. Plantillas canónicas (`GET /api/v1/migracion/plantillas`)

Los encabezados se reconocen sin acentos, mayúsculas ni signos («Saldo Interés» = `saldo_interes`) y la fila de encabezados puede estar en las primeras 15 filas (los reportes de Lendus traen títulos). CSV (`,` o `;`, UTF-8) o XLSX. Montos con hasta 2 decimales (se aceptan `$` y separador de miles); tasas como fracción (0.12) o porcentaje (12 → advertencia); fechas `AAAA-MM-DD`, `DD/MM/AAAA` o serial de Excel.

### 3.1 Cartera (`tipo_fuente = cartera`, dos archivos, `fecha_corte` obligatoria)

**`saldos`** (Analítico de Saldos al corte, un renglón por contrato): Contrato*, Cliente*, Nombre(s)*, Apellido Paterno*, Apellido Materno, CURP, RFC, Fecha de Nacimiento, Sexo, Oficina*, Promotor*, Gestor de Cobranza*, Producto de Crédito*, Periodicidad*, Estatus* (VIGENTE/VENCIDO), Tasa Anual*, Tasa Moratoria (si falta: la del producto), Fecha Desembolso*, Fecha Primer Pago, Fecha Vencimiento, Pagos*, Capital* (monto otorgado), Cuota, Cuota Cargos Calendario, Ciclo, Tipo Cliente, Substatus, Comentario, Días Atraso / Días Vencido (solo para comparar), Total Pagado, Total Condonado, **Saldo Actual*** y un saldo por concepto: Saldo Capital*, Saldo Interés, Saldo Impuesto, Saldo Interés Moratorio, Saldo Impuesto Interés Moratorio, Saldo Cargos Primer Pago, Saldo Impuesto Cargos Primer Pago, Saldo Cargos Calendario, Saldo Impuesto Cargos Calendario, Saldo Otros Cargos Vencimiento, Saldo Impuesto Otros Cargos Vencimiento, Saldo Cargos Evento, Saldo Impuesto Cargos Evento, Saldo Seguro, Saldo Impuesto Seguro.

**`calendario`** (cuotas PENDIENTES, un renglón por cuota; el Analítico de Lendus no trae el detalle por cuota, se exporta de su calendario): Contrato*, Número Cuota*, Fecha Inicio (si falta: vencimiento de la cuota anterior o desembolso), Fecha Vencimiento*, y el pendiente por concepto con los mismos nombres sin «Saldo» (Capital, Interés, Impuesto, Interés Moratorio, …).

Validaciones: Σ conceptos = Saldo Actual; Σ calendario por concepto = saldo del contrato; contrato único en el archivo y no existente en CoreLana; mapeos completos; fechas y montos válidos; sin cuotas huérfanas. Advertencias: días vencido de Lendus ≠ calculado del calendario, VENCIDO sin cuotas vencidas, frecuencia fuera del producto, persona ya existente, misma CURP con otro nombre.

Personas: dedupe por hash de CURP, luego RFC, luego número de cliente ya migrado (modelo party: una persona por empresa). Se dan de alta como clientes activos de la sucursal y gestor.

### 3.2 Empleados (`empleados`)
CODIGO*, NOMBRE (o Nombre(s) + apellidos)*, CURP, RFC, CORREO, PUESTO, OFICINA, PROMOTOR, ESTATUS* (ACTIVO/BAJA), FECHA INICIO*, FECHA BAJA. Crea colaboradores con `numero_empleado = CODIGO`; con `crear_usuarios = true` crea el usuario interno (correo) con ámbito de su sucursal y SIN rol (los roles se asignan después). El código queda mapeado a su usuario para resolver promotores y gestores de la cartera: **cargar Empleados antes que la Cartera**.

### 3.3 Colocación (`colocacion`) — referencia
Contrato*, Monto Desembolsado*, $ Desembolsado (neto), Fecha Desembolso*, Producto, Oficina, Promotor, Periodicidad, No. Pagos, Tasa Anual, Interés, Impuesto, Adeudo Total, Garantía, Seguro, Apertura, descuentos, Método de Desembolso. Si se carga ANTES de la cartera, el neto desembolsado se usa en el crédito migrado.

### 3.4 Ingresos Cobranza (`cobranza`) — referencia
Contrato*, Fecha Transacción*, Transacción (PAGO/DESCUENTO/CONDONACION/…), componentes (Capital, Interés, Impuesto, Cargos …, Pago Adelantado, Excedente) y Total* (= Σ componentes). Solo para reportes/KPI históricos: NUNCA se aplica al libro (los saldos de apertura ya lo incluyen).

## 4. Flujo y estados

```
cargando → cargado → (validar) → validado | con_errores → (simular) → simulado → (autorizar, otra persona) → autorizado
   → (aplicar) → aplicando → aplicado | con_errores (reanudable) → (revertir) → revertido
```
Cada etapa pesada (cargar, validar, simular, aplicar) corre en `ProcesarLoteMigracion` (cola `operaciones`, `MantenerContextoEmpresa`, una etapa por lote) con avance en `progreso.procesadas/total`. Con errores se puede simular/aplicar `omitir_errores = true`: las filas con error quedan `omitida`. Toda transición queda en historial y auditoría (`migracion.lote.*`); outbox `migracion.lote_aplicado` / `migracion.lote_revertido`.

## 5. Contabilidad

Una póliza de diario por lote de cartera, evento `migracion.saldos_iniciales` (uuid origen = lote). `InstalarReglaContableMigracion` instala la regla (plantilla, validar con el contador) y la cuenta puente **2.9.01** si el catálogo no la tiene. Cargo a cartera (1.2.01 capital, 1.2.02 interés devengado, 1.2.04 IVA, 1.2.03 moratorio, 1.2.05 cargos; vencida 1.3.01–1.3.04) contra 2.9.01. La cuenta puente se salda al registrar los saldos contables de cierre del sistema anterior. Sin catálogo, la póliza queda pendiente en outbox (`migracion.contabilizacion_pendiente`). Revertir el lote reversa la póliza.

Números de contrato con el formato de CoreLana (`ORI25M0007`) adelantan el folio de su sucursal/año/frecuencia para que Originación no los repita; los de Lendus (`10ABC000123`) se conservan tal cual.

## 6. API v1 (`/api/v1/migracion`)

| Método y ruta | Permiso | Notas |
|---|---|---|
| GET `plantillas` | `migracion.plantilla.ver` | Columnas por fuente |
| GET/PUT `mapeos` | `migracion.mapeo.ver` / `.configurar` | `destino_uuid` (sucursal, versión de producto, puesto, usuario) o `destino_valor` (frecuencia, estatus: vigente/vencido/excluir) |
| GET/POST `lotes` | `migracion.lote.ver` / `.cargar` | multipart `tipo_fuente`, `fecha_corte`, `crear_usuarios`, `archivos[rol]` |
| GET `lotes/{uuid}`, `lotes/{uuid}/filas` | `migracion.lote.ver` | errores por código, historial; filas filtrables, sin PII |
| POST `lotes/{uuid}/validar` / `simular` | `.validar` / `.simular` | 202; `omitir_errores` |
| POST `lotes/{uuid}/autorizar` | `migracion.lote.autorizar` (dual) | solo un lote simulado, otra persona |
| POST `lotes/{uuid}/aplicar` | `migracion.lote.aplicar` | **Idempotency-Key** |
| POST `lotes/{uuid}/revertir` | `migracion.lote.revertir` | **Idempotency-Key**, `motivo`; 409 `migracion.reversion_bloqueada` con motivos |
| POST `lotes/{uuid}/conciliar`, GET `conciliacion` | `migracion.conciliacion.ver` | etapa, `solo_diferencias`, totales |
| GET `lotes/{uuid}/conciliacion/exportar` | `migracion.conciliacion.exportar` | CSV (UTF-8 con BOM) |

## 7. Runbook de arranque (cutover)

1. **Preparación (semanas antes)**: catálogo contable, sucursales (prefijos), productos publicados, puestos. Configurar mapeos (`PUT mapeos`). Cargar Empleados y revisar usuarios/roles. Ensayos completos con exportaciones reales en un ambiente de prueba (simular, revisar conciliación y errores, corregir mapeos), hasta cero errores y cero diferencias.
2. **Congelamiento de Lendus**: fijar la fecha de corte (fin de día). Desde ese momento Lendus no registra pagos ni desembolsos; los cobros en campo se capturan en CoreLana (quedan pendientes hasta la apertura) o en un formato de contingencia.
3. **Exportar al corte**: Analítico de Saldos + calendario remanente (+ Colocación e Ingresos Cobranza históricos). Guardar los archivos y sus sha256.
4. **Cargar, validar, simular**: lote de cartera con `fecha_corte`. Revisar `errores_por_codigo`, advertencias de días vencido y la conciliación de simulación (diferencia total 0.00) y los importes de la póliza contra la balanza de Lendus.
5. **Autorizar y aplicar**: autoriza una persona distinta (dirección/contraloría). Aplicar; verificar estado `aplicado`, conciliación de aplicación sin diferencias y póliza cuadrada. Exportar el CSV de conciliación y firmarlo.
6. **Registrar saldos contables de apertura** contra la cuenta puente (debe quedar en cero) y cargar la cobranza histórica para reportes.
7. **Apertura**: habilitar pagos y desembolsos en CoreLana. Sincronizar los cobros de contingencia (fecha valor posterior al corte).
8. **Plan de regreso**: mientras no haya operaciones en CoreLana, `revertir` deja todo compensado (créditos cancelados, póliza reversada, números libres) y Lendus sigue siendo la fuente; después de la primera operación la reversión se bloquea y las correcciones se hacen por crédito (ajustes autorizados, reestructura o reverso de pago).

## 8. Casos verificados a mano (pruebas)

`tests/Feature/Migracion/fixtures/` (nombres ficticios), corte 2026-01-10:
- **ORI25M0007** vigente mensual: cuotas 3 (750.00 + 15.00) y 4 (750.00 + 7.50) ⇒ 1,522.50. Interés devengado al corte: 15.00 × 26/31 = 12.58.
- **10ABC000123** vencido 45 días (cuota más antigua 2025-11-26), catorcenal: 5 cuotas de 700.00 + 20.00, moratorio 63.00, cargo por vencimiento 100.00 ⇒ 3,763.00. Interés vencido 80.00 + 20.00 × 3/14 = 84.29.
- **10ABC000124** vigente (misma CURP que ORI25M0007 ⇒ misma persona): 2,030.00; devengado 20.00 × 21/31 = 13.55.
- Póliza: 3,500.00 + 26.13 + 3,500.00 + 84.29 + 63.00 + 100.00 = **7,273.42** contra 2.9.01. Conciliación: 7,315.50 = 7,315.50.
- Pago en caja el 2026-01-15 de 765.00 a ORI25M0007: liquida la cuota 3 (15.00 + 750.00); queda 750.00 + 7.50.
- Moratorio de un migrado vencido 10 días después del corte: 40.00 + 700.00 × 0.18 / 360 × 10 = 43.50.

## 9. Pendientes

- Colocación con detalle de cargos financiados por cuota (seguros de terceros) cuando se tenga el layout real.
- Saldo a favor del sistema anterior (no se migra: cargar como ajuste autorizado).
- Grupos solidarios y fondeo de la cartera migrada (asignación posterior con sus dominios).
