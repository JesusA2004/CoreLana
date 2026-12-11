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
| `plantillas_gasto_recurrente` | Programa (periodicidad, día, vigencia, responsable), atribución y `ultimo_periodo_generado`. |
| `prorrateos_gasto` | Reparto de un gasto compartido: destino `usuario` / `ruta` / `sucursal`, `porcentaje` NUMERIC(9,6) y `monto` NUMERIC(24,2). Σ porcentaje = 100 y Σ monto = `monto_empresa` (trigger de restricción DIFERIDO); solo editable en borrador. |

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

## Atribución («cuánto me cuesta este gestor»)
- `gastos.alcance_atribucion`: `individual` | `ruta` | `sucursal` | `zona` | `region` | `empresa`. Si no se captura, se toma `categorias_gasto.alcance_por_omision` (heredable; catálogo base: combustible/viáticos/nómina → individual, renta/servicios → sucursal, envío de utilidad → empresa); si tampoco hay, `sucursal`.
- `individual` exige `atribuido_usuario_id` (colaborador con asignación en la empresa) salvo que haya prorrateo; puede llevar además `atribuido_ruta_id`. `ruta` exige `atribuido_ruta_id` salvo prorrateo. CHECK `gastos_atribucion_chk`.
- `zona_id` / `region_id`: fotografía de la sucursal al registrar.
- Prorrateo: todo en porcentajes (Σ = 100) o todo en montos (Σ = `monto_empresa`); el valor derivado se redondea y el residuo va al último renglón. Un gasto prorrateado no lleva colaborador/ruta directos.
- Atribución y prorrateo son inmutables fuera de borrador (trigger). Plantillas recurrentes: alcance/colaborador/ruta sí, prorrateo no.
- Pago en efectivo: el gasto guarda `caja_id`, `sesion_caja_id` y `movimiento_caja_id` de la caja propia del pagador.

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
- `costoPorColaborador`, `costoPorRuta`, `costoPorSucursal(desde, hasta, filtros)`: generadores por cursor sobre gastos APLICADOS por `fecha_gasto`, base `monto_empresa`. Cada gasto aporta un renglón directo (si no está prorrateado) o un renglón por destino de prorrateo. Sucursal atribuida = la del renglón de prorrateo, la de la ruta prorrateada o la del gasto. Filtros: `sucursales` (ids atribuidos), `usuarios`, `rutas`, `clasificaciones` (claves), `solo_opex`, `agrupar` (`categoria`, `clasificacion`). Columnas: identificador del grupo (`usuario_id/uuid/nombre`, `ruta_id/uuid/clave/nombre` o `sucursal_id/uuid/codigo/nombre`), `c_clave`, `c_nombre`, `cl_clave`, `cl_nombre`, `cl_tipo_kpi`, `cl_cuenta_para_opex` (si se agrupa), `gastos`, `directo`, `prorrateado`, `total`, `opex`, `ebitda` y, en sucursal, `alcance_superior` (gastos de alcance zona/región/empresa cargados a la sucursal que los registró).
- `gastosDetallados(desde, hasta, ['sucursales', 'estados', 'solo_aplicados'])`: una fila por gasto (sin borradores), ver columnas abajo.

## Columnas para reportes (`ConsultasGastos::gastosDetallados`)
Montos como cadena decimal; fechas `Y-m-d` (negocio) o ISO-8601 en la zona de la empresa (timestamps); texto libre protegido contra inyección de fórmulas; datos sensibles enmascarados.

| Columna | Contenido |
|---|---|
| `folio`, `uuid` | Folio `G-########` y uuid público |
| `estado`, `estatus_lendus` | Estado interno y PENDIENTE/AUTORIZADO/APLICADO/CANCELADO |
| `fecha_gasto`, `registrado_en` | Fecha de negocio y momento de captura |
| `sucursal_codigo`, `sucursal`, `zona`, `region` | Unidad que registró (zona/región fotografiadas) |
| `caja_codigo`, `caja`, `sesion_caja_folio`, `sesion_caja_ciclo`, `sesion_fecha_operativa`, `monto_aplicado_caja` | Caja propia del pagador, sesión/ciclo y monto del movimiento (efectivo) |
| `medio_pago`, `cuenta_bancaria`, `referencia_pago` | Medio; cuenta como `alias ****1234`; referencia/cheque |
| `categoria_clave`, `categoria`, `categoria_padre` | Categoría y su padre |
| `clasificacion_clave`, `clasificacion`, `tipo_kpi`, `cuenta_para_opex`, `cuenta_para_ebitda` | Clasificación KPI/OPEX |
| `concepto`, `descripcion`, `justificacion` | Texto del gasto (`descripcion` = observación) |
| `proveedor`, `proveedor_rfc` | Proveedor y RFC enmascarado |
| `subtotal`, `iva`, `total`, `monto_empleado`, `monto_empresa`, `moneda` | Importes |
| `alcance_atribucion`, `atribuido_colaborador`, `atribuido_colaborador_uuid`, `atribuido_ruta_clave`, `atribuido_ruta` | Atribución directa |
| `prorrateado`, `prorrateo` | Bandera y detalle `tipo:destino porcentaje% = monto; …` |
| `solicitado_por`, `autorizado_por`, `autorizaciones`, `autorizado_en` | Solicitante, último autorizador, todos los votos `Nombre (Nn, decisión); …` |
| `pagado_por`, `pagado_en`, `fecha_pago` | Pago |
| `comprobantes`, `uuid_fiscal`, `rfc_emisor` | Núm. de comprobantes; último CFDI (folio fiscal, RFC emisor enmascarado) |
| `centro_costo_clave`, `centro_costo` | Centro de costo |
| `poliza_reconocimiento`, `poliza_pago` | Folios de póliza (reconocimiento; pago bancario) |
| `sucursal_destino`, `periodo_recurrente`, `motivo_cierre` | Préstamo intersucursal, periodo de plantilla, motivo de rechazo/cancelación/reverso |

## API v1 (`/api/v1/gastos`)
Alta/edición aceptan `alcance_atribucion`, `atribuido_usuario` (uuid), `atribuido_ruta` (uuid) y `prorrateo: [{destino_tipo, destino (uuid), porcentaje | monto}]` (PATCH sin `prorrateo` conserva el existente). `GET/POST /`, `GET/PATCH /{gasto}`, `POST /{gasto}/{solicitar|autorizar|rechazar|pagar|comprobar|cancelar|reversar}`, `GET /{gasto}/historial`, `GET/POST /{gasto}/comprobantes`, `GET /{gasto}/comprobantes/{comprobante}`; `clasificaciones`, `categorias` (+ `desactivar`), `catalogo/instalar-base`, `proveedores` (+ `desactivar`, `completo=1` con `gastos.proveedor.ver_rfc`), `recurrentes` (+ `generar`, `desactivar`), `reportes/resumen`, `reportes/exportacion-lendus` (vista previa JSON), `reportes/relacion-pdf`.

## Integración pendiente (archivos fuera del dominio)
- `AppServiceProvider`: `$this->app->tag([FuenteGastosConciliables::class], FuenteOperacionesConciliables::ETIQUETA);`
- `routes/console.php`: línea de programación indicada arriba.
- `CatalogoRolesBase`: asignar `gastos.*` a roles base (p. ej. ejecutivo: crear/solicitar/comprobante; gerente_sucursal: autorizar/rechazar; cajero: pagar; contador/auditor: ver/reporte/exportar; administrador_empresa: catálogos).
