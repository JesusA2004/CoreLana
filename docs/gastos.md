# Gastos (egresos / OPEX)

Dominio dueño: migraciones `2026_01_19_*`, código en `app/Dominios/Gastos`, API en `routes/api/v1/gastos.php`.

## Tablas
| Tabla | Propósito |
|---|---|
| `clasificaciones_gasto` | Catálogo KPI configurable: `tipo_kpi` (opex, nomina_empleado, nomina_cubierta_noi, fondeo_intersucursal, excedente_corporativo, polizas, otro_excluido) y banderas `cuenta_para_opex` / `cuenta_para_ebitda`. |
| `categorias_gasto` | Jerárquica (`padre_id`). Clasificación y cuenta contable heredables de la raíz, `requiere_comprobante`, umbrales `requiere_autorizacion_desde` y `autorizacion_dual_desde`, IVA, `nombre_lendus`. |
| `proveedores_gasto` | RFC cifrado + `rfc_hash` (búsqueda exacta, único por empresa) y enmascarado en API. |
| `gastos` | Folio `G-########`, sucursal/nodo/centro de costo, `subtotal + iva = total` (CHECK), reparto `monto_empleado + monto_empresa = total` (CHECK), `fecha_gasto` (negocio) vs `registrado_en`, medio de pago, caja/banco, snapshot de clasificación y cuenta, pólizas. |
| `autorizaciones_gasto` | Votos inmutables (nivel, monto, decisión). Trigger: el solicitante no vota. |
| `historial_estados_gasto` | Bitácora inmutable de transiciones. |
| `comprobantes_gasto` | Archivo (sha256, `empresas/{uuid}/gastos/{gasto}/comprobantes/...`), datos del CFDI; folio fiscal único por empresa. Inmutable. |
| `plantillas_gasto_recurrente` | Programa (periodicidad, día, vigencia, responsable) y `ultimo_periodo_generado`. |

## Máquina de estados
```
borrador → solicitado → autorizado → pagado → comprobado
    │           │            │          │         │
    └→ cancelado└→ rechazado └→ cancelado└→ reversado ←┘
```
Bajo el umbral de la categoría, `solicitar` pasa directo a `autorizado`. El trigger `gastos_validar` refuerza transiciones, inmutabilidad de importes fuera de borrador, estados definitivos y borrado solo en borrador.

## Autorización
- Permiso `gastos.gasto.autorizar` (por monto): cada voto se valida con `Autorizador::verificarAprobacion` sobre el **total** (límites de `limites_autorizacion` = niveles).
- Dual: si `total ≥ autorizacion_dual_desde` de la categoría o `seguridad.dual.gastos.gasto.autorizar` está activo → 2 personas distintas.
- Segregación: solicitante ≠ autorizador (servicio + CHECK + trigger).

## Pago
- **Efectivo** (`efectivo_caja`): siempre desde la **caja propia** del pagador (`ServicioCaja::cajaOperativaDe` + sesión abierta). Movimiento `EgresoAutorizado`, origen `gasto`/uuid, monto = `monto_empresa`, supervisor = último autorizador del gasto (o cabecera `X-Autorizacion-Supervisor`). Requisitos: pagador con `gastos.gasto.pagar` + `caja.efectivo.operar`; supervisor con `caja.egreso.autorizar` (por monto). Orden de bloqueo: gasto → sesión de caja.
- **Banco** (transferencia, cheque, tarjeta): cuenta bancaria activa; póliza `gastos.gasto_pagado_banco`. El gasto se publica a Tesorería como operación conciliable (`FuenteGastosConciliables`, tipo `gasto`, sentido cargo).
- `pagar` y `reversar` exigen `Idempotency-Key`.

## Contabilidad
Acreedor puente (2.3.05 por omisión) para no duplicar con Caja:
- Reconocimiento `gastos.gasto_reconocido` (Diario): cargo cuenta de gasto (subtotal) + IVA acreditable (1.5.03) / abono acreedor. Si el empleado absorbe parte, la parte de la empresa se prorratea entre subtotal e IVA.
- Pago en efectivo: Caja contabiliza `caja.egreso_autorizado` (cargo acreedor / abono caja).
- Pago banco: `gastos.gasto_pagado_banco` (cargo acreedor / abono banco con tercero `cuenta_bancaria`).
- Momento del reconocimiento configurable: `gastos.momento_contable` = `pago` (omisión) | `comprobacion`.
- Configuración: `gastos.cuenta_acreedor`, `gastos.cuenta_iva_acreditable`, `gastos.cuenta_banco_por_omision`, `gastos.cuenta_gasto_por_omision`.
- Reglas instaladas por `InstalarReglasContablesGastos` (idempotente; también desde `InstalarCatalogoGastosBase`).

## Reverso
- Efectivo con la sesión original abierta: `reversarMovimientoDeOrigen` + contra-asiento de `caja.egreso_autorizado` (quien reversa necesita `caja.sesion.operar_otras` si no es el operador de la sesión).
- Efectivo con la sesión cerrada: reintegro `IngresoOtro` (origen `gasto_reintegro`) en la caja abierta de quien reversa.
- Banco: solo si el pago no está conciliado; contra-asiento de la póliza bancaria.
- En todos los casos se reversa el reconocimiento si existía.

## Comprobantes / CFDI
CFDI 3.3/4.0 leído con DOM sin red ni DTD/entidades. Validaciones: timbre (UUID), tipo `I`, moneda, **total igual al del gasto**, RFC receptor = RFC de la empresa (si está registrado), emisor = proveedor del gasto (por hash), folio fiscal no repetido. Máx. 10 MB; extensiones por tipo; duplicado por sha256 → 409.

## Recurrentes
`corelana:gastos:generar-recurrentes {--empresa=} {--fecha=}` crea borradores por (plantilla, periodo). Idempotente: índice único parcial `(empresa_id, plantilla_id, periodo_recurrente)` + `ultimo_periodo_generado`. La primera ejecución solo genera el último periodo vencido. Programación (routes/console.php, integrador):
```php
Schedule::command('corelana:gastos:generar-recurrentes')->dailyAt('05:00')->withoutOverlapping()->onOneServer();
```

## Reportes
`ConsultasGastos` (conexión configurable; usar `reportes` en lotes):
- `resumen(desde, hasta, ['sucursal','categoria','clasificacion'], sucursales, soloAplicados)`.
- `totalesKpi`: OPEX, EBITDA, excluidos y por tipo KPI sobre `monto_empresa` de gastos aplicados (pagado/comprobado) por `fecha_gasto`.
- `filasLendus`: generador por cursor con las 13 columnas de la hoja «Gastos» de Lendus en orden (`ENCABEZADOS_LENDUS`) + columnas extra a la derecha; excluye borradores; categoría padre/subcategoría como Lendus; protección contra inyección de fórmulas.
- `GeneradorRelacionGastos`: PDF «Relación de gastos» (`resources/views/pdf/gastos/relacion.blade.php`).

## API v1 (`/api/v1/gastos`)
`GET/POST /`, `GET/PATCH /{gasto}`, `POST /{gasto}/{solicitar|autorizar|rechazar|pagar|comprobar|cancelar|reversar}`, `GET /{gasto}/historial`, `GET/POST /{gasto}/comprobantes`, `GET /{gasto}/comprobantes/{comprobante}`; `clasificaciones`, `categorias` (+ `desactivar`), `catalogo/instalar-base`, `proveedores` (+ `desactivar`, `completo=1` con `gastos.proveedor.ver_rfc`), `recurrentes` (+ `generar`, `desactivar`), `reportes/resumen`, `reportes/exportacion-lendus` (vista previa JSON), `reportes/relacion-pdf`.

## Integración pendiente (archivos fuera del dominio)
- `AppServiceProvider`: `$this->app->tag([FuenteGastosConciliables::class], FuenteOperacionesConciliables::ETIQUETA);`
- `routes/console.php`: línea de programación indicada arriba.
- `CatalogoRolesBase`: asignar `gastos.*` a roles base (p. ej. ejecutivo: crear/solicitar/comprobante; gerente_sucursal: autorizar/rechazar; cajero: pagar; contador/auditor: ver/reporte/exportar; administrador_empresa: catálogos).
