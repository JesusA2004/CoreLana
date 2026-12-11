# Contabilidad: libro mayor de partida doble

Dominio `app/Dominios/Contabilidad` · migración `2026_01_06_000100_crear_tablas_contabilidad.php` ·
API `routes/api/v1/contabilidad.php` · pruebas `tests/Feature/Contabilidad`, `tests/Unit/Contabilidad`.

> ⚠ El catálogo base y las reglas de contabilización que instala `InstalarCatalogoBase` son una
> **PLANTILLA** (`es_plantilla = true`). Deben ser validados por el contador de cada empresa antes
> de operar. Ver la sección final "Decisiones que requieren validación de un contador".

## 1. Modelo

| Tabla | Propósito |
|---|---|
| `catalogos_contables` | Catálogo versionado por empresa (`version`); solo uno `vigente` (índice único parcial). |
| `cuentas_contables` | Código jerárquico por segmentos (`1.2.01`), `nivel` (lo calcula un trigger), `padre_id`, `naturaleza` (deudora/acreedora), `tipo` (activo/pasivo/capital/ingreso/gasto/orden), `acepta_movimientos` (solo cuentas de detalle reciben partidas), `requiere_auxiliar`, `moneda` (NULL = cualquiera), `codigo_agrupador`, `activa`. |
| `centros_costos` | Dimensión analítica por clave. |
| `periodos_contables` | Mes contable por empresa: `abierto` → `en_cierre` → `cerrado` (`bloqueado_en`). |
| `cierres_contables` | Historial **inmutable** de aperturas, inicios/cancelaciones de cierre, cierres (con totales) y reaperturas (con motivo y autorizador). |
| `polizas` | Encabezado: `folio` (al contabilizar), `tipo` (diario/ingreso/egreso/ajuste/cierre/reverso), `fecha_contable`, `periodo_id`, `estado` (borrador/contabilizada), `moneda`, `tipo_cambio NUMERIC(20,10)`, `concepto`, origen (`evento_tipo`, `evento_uuid`, `hash_evento`, `regla_id`), `poliza_reversada_id` (único), `motivo_reverso`, `autorizado_por`, `creada_por`, `contabilizada_por/en`. |
| `partidas_contables` | Renglones: `cuenta_id`, `cargo`/`abono NUMERIC(24,2)` (exactamente uno > 0), `moneda`, `tipo_cambio`, `importe_moneda_base`, auxiliar polimórfico (`tercero_tipo` + `tercero_id` y/o `tercero_uuid`), dimensiones (`sucursal_id`, `nodo_id`, `producto_id`, `centro_costo_id`), `descripcion`, `fecha_contable` (copiada de la póliza). |
| `reglas_contabilizacion` | Evento (+ `producto_id` / `version_producto_id` opcionales), `tipo_poliza`, vigencia, `activa`. |
| `lineas_reglas_contabilizacion` | Concepto del evento → cuenta de cargo / cuenta de abono (fija o **variable** aportada por el evento, p. ej. `medio_pago`) y rol del tercero por lado. |

`sucursal_id`, `nodo_id`, `producto_id` y `version_producto_id` son bigint indexados **sin FK**:
las tablas `sucursales`/`nodos_operativos` pertenecen a Organización y `productos_crediticios` /
`versiones_producto` a Productos. Se agregará la FK cuando esas migraciones se estabilicen.

## 2. Invariantes y cómo se refuerzan

| Invariante | Servicio (mensaje claro) | PostgreSQL (garantía final) |
|---|---|---|
| Póliza contabilizada cuadra: Σcargo = Σabono **por moneda** y en **moneda base**; ≥ 2 partidas | `ServicioPolizas::validarCuadre()` → `PolizaDescuadrada` | `CONSTRAINT TRIGGER polizas_cuadre ... DEFERRABLE INITIALLY DEFERRED` → falla al **COMMIT** (probado con COMMIT real en una conexión independiente y con `SET CONSTRAINTS ... IMMEDIATE`). |
| Póliza contabilizada inmutable (encabezado y partidas: sin UPDATE/DELETE, sin INSERT de partidas nuevas, sin volver a borrador) | El servicio solo opera borradores | Triggers `polizas_proteger` y `partidas_contables_proteger`. |
| En un borrador no cambian empresa/fecha/periodo/moneda/tipo | — | `polizas_proteger`. |
| Sin pólizas en periodo cerrado; en `en_cierre` solo se contabilizan ajuste/cierre | `EstadoPeriodo::admitePolizas()` + `FOR SHARE` sobre el periodo | `polizas_proteger` (también valida que la fecha caiga en el periodo y que el periodo sea de la empresa). |
| Solo cuentas de detalle, activas, de la misma empresa, con auxiliar si se exige y en su moneda | `ServicioPolizas::insertarPartidas()` | `partidas_contables_proteger`. |
| Exactamente uno de cargo/abono > 0, sin negativos | `DatosPartida` | `CHECK partidas_contables_importes_chk`. |
| Estructura de cuenta (código, tipo, naturaleza, padre, detalle, moneda) fija si tiene movimientos; una cuenta de detalle no tiene hijas; hija del mismo tipo que el padre | `ServicioCatalogo` | Trigger `cuentas_contables_validar`. |
| Transiciones de periodo válidas; no se borran periodos; no se cierra con borradores | `ServicioPeriodos` | Trigger `periodos_contables_validar`; `CHECK` de fechas del mes y de `bloqueado_en`. |
| Historial de cierres inmutable | — | `corelana_prohibir_modificacion()` sobre `cierres_contables`. |
| Una póliza por hecho financiero | Candado consultivo por evento + búsqueda previa | Índice único `polizas_origen_unico (empresa_id, evento_tipo, evento_uuid)`. |
| Una póliza se revierte una sola vez | Verificación previa | `UNIQUE (poliza_reversada_id)` + `CHECK (tipo = 'reverso') = (poliza_reversada_id IS NOT NULL)`. |
| Folios consecutivos sin huecos | `Folios::siguiente('poliza', '<tipo>-<año>', '<L>-<año>-', 6)` al contabilizar (los borradores no consumen folio) | Índice único parcial `(empresa_id, folio)`. |
| Multiempresa | `PerteneceAEmpresa` en todos los modelos | `empresa_id NOT NULL` + FK; los triggers comparan la empresa de póliza, partida, cuenta y periodo. |

## 3. Ciclo de la póliza y folios

`borrador` → `contabilizada` (inmutable). Un borrador puede eliminarse (`eliminarBorrador`). Al
contabilizar se bloquea la póliza (`FOR UPDATE`) y luego el periodo (`FOR SHARE`, orden consistente),
se valida el cuadre y se asigna el folio `D-2026-000001` (letras: D diario, I ingreso, E egreso,
A ajuste, C cierre, R reverso; serie `poliza`, ámbito `<tipo>-<año>`).

## 4. Contabilización automática (API para otros dominios)

```php
use App\Dominios\Contabilidad\Datos\{EventoContable, TerceroContable, DimensionesContables};
use App\Dominios\Contabilidad\Servicios\MotorContabilizacion;

// DENTRO de la transacción de negocio del dominio que origina el hecho:
$poliza = app(MotorContabilizacion::class)->contabilizar(new EventoContable(
    empresaId: $empresaId,
    tipo: 'pago.aplicado',
    uuidOrigen: $pago->uuid,                  // estable: llave de idempotencia
    fechaContable: '2026-03-15',              // fecha de negocio (o DateTimeInterface)
    importes: ['capital' => '1000.00', 'interes' => '200.00', 'iva_interes' => '32.00'],
    moneda: 'MXN', tipoCambio: '1',
    dimensiones: new DimensionesContables(sucursalId: 5, nodoId: 9, productoId: 3, versionProductoId: 31, centroCosto: 'SUC-NORTE'),
    terceros: ['principal' => new TerceroContable('credito', $credito->id, $credito->uuid),
               'medio_pago' => new TerceroContable('caja', $caja->id)],
    cuentas: ['medio_pago' => '1.1.01'],      // variable => código de cuenta
    concepto: 'Pago recibo R-000123', usuarioId: $usuario->id,
));
```

- **Idempotente**: mismo `(empresa, tipo, uuidOrigen)` ⇒ misma póliza. El mismo uuid con contenido
  distinto (hash canónico) ⇒ `ConflictoEventoContable` (409).
- **Nunca omite en silencio**: sin regla vigente ⇒ `ReglaContableNoEncontrada`; concepto con importe
  ≠ 0 sin línea en la regla ⇒ `ReglaContableNoEncontrada`; variable de cuenta no informada ⇒
  `ReglaContableNoEncontrada`; tercero obligatorio ausente ⇒ `ErrorContable`.
- Importes: cadenas decimales ≥ 0 con máximo 2 decimales (el redondeo es del dominio origen);
  conceptos en cero se ignoran. Para hechos "negativos" use el evento contrario (p. ej. `pago.reversado`).
- **Resolución de regla**: activa y vigente a la fecha contable; prioridad versión de producto >
  producto > genérica; empate: vigencia más reciente.
- Cada línea carga y abona el mismo importe ⇒ la póliza cuadra por construcción. Renglones con
  misma cuenta, lado y tercero se agrupan (p. ej. una sola partida de caja por el total cobrado).
- **Moneda extranjera**: el importe en moneda base se redondea (HalfUp) **por concepto** y se usa en
  ambos lados, así la póliza cuadra también en moneda base.
- **Terceros**: cada lado usa el rol que indique la línea (`credito_nuevo`, `credito_anterior`,
  `caja`, `colaborador`…); si no indica rol, el tercero con el nombre de la variable de cuenta
  (`medio_pago`) y, en su defecto, `principal`.
- Si no hay periodo para la fecha se abre automáticamente (auditado) salvo que exista un periodo
  posterior cerrado. Si el periodo está cerrado ⇒ `PeriodoNoDisponible` y la transacción del llamador
  debe revertir.
- `reversarPorOrigen(eventoTipo, eventoUuid, motivo, ?autorizadoPor, ?fecha)`: cancelación técnica
  idempotente de la póliza de un evento.
- Requisito: la empresa debe tener catálogo vigente y reglas (`InstalarCatalogoBase::ejecutar()`, idempotente).

### Tabla evento → regla (plantilla base)

`@medio_pago` = cuenta indicada por el evento (`cuentas['medio_pago']`: caja `1.1.01…`, bancos `1.1.02…`).

| Evento | Póliza | Concepto: cargo / abono |
|---|---|---|
| `desembolso.ejecutado` | egreso | capital: 1.2.01 Capital vigente / @medio_pago · comision_apertura: @medio_pago / 2.4.01 Comisiones por apertura por devengar · iva_comision: @medio_pago / 2.2.01 IVA trasladado cobrado · seguro: @medio_pago / 2.3.01 Primas por enterar |
| `pago.aplicado` | ingreso | capital: @mp / 1.2.01 · interes: @mp / 1.2.02 · iva_interes: @mp / 1.2.04 · moratorio: @mp / 1.2.03 · iva_moratorio: @mp / 2.2.01 · comision, cargo: @mp / 1.2.05 · iva_comision: @mp / 2.2.01 · seguro: @mp / 2.3.01 · capital_vencido / interes_vencido / moratorio_vencido / iva_interes_vencido: @mp / 1.3.01…1.3.04 · excedente: @mp / 2.3.03 Saldos a favor |
| `pago.reversado` | diario | espejo de `pago.aplicado` (cuenta de cartera / @medio_pago) |
| `interes.devengado` | diario | interes: 1.2.02 / 4.1.01 · iva_interes: 1.2.04 / 2.2.02 IVA no cobrado · interes_cartera_vencida: 7.1.01 / 7.2.01 (orden) |
| `moratorio.devengado` | diario | moratorio: 1.2.03 / 4.1.02 |
| `iva.trasladado` | diario | iva: 2.2.02 / 2.2.01 (IVA cobrado deja de estar "por trasladar") |
| `reestructura.aplicada` | diario | capital: 1.2.01[credito_nuevo] / 1.2.01[credito_anterior] · capital_vencido: 1.2.01[nuevo] / 1.3.01[anterior] · interes_capitalizado: 1.2.01[nuevo] / 1.2.02[anterior] · interes_vencido_capitalizado: 1.2.01[nuevo] / 1.3.02[anterior] |
| `castigo.aplicado` | diario | capital, interes, moratorio: 1.4.01 Estimación / 1.3.01, 1.3.02, 1.3.03 · iva_interes: 2.2.02 / 1.3.04 · capital_no_reservado: 5.2.01 Quebrantos / 1.3.01 · registro_orden: 7.1.02 / 7.2.02 |
| `caja.diferencia` | diario | faltante: 1.5.01[colaborador] / 1.1.01[caja] · sobrante: 1.1.01[caja] / 2.3.02 |
| `condonacion.aplicada` | diario | capital: 5.2.01 / 1.2.01 · interes, moratorio, comision, cargo: 5.2.02 / 1.2.02, 1.2.03, 1.2.05 · iva_interes: 2.2.02 / 1.2.04 |
| `comision.cobrada` | ingreso | comision: @mp / 4.2.01 · iva_comision: @mp / 2.2.01 |
| `seguro.cobrado` | ingreso | seguro: @mp / 2.3.01 |
| `cargo.cobrado` | ingreso | cargo: @mp / 4.2.02 · iva_cargo: @mp / 2.2.01 |
| `cargo.devengado` | diario | comision: 1.2.05 / 4.2.01 · cargo: 1.2.05 / 4.2.02 |
| `cartera.traspasada_vencida` / `cartera.traspasada_vigente` | diario | capital, interes, moratorio, iva_interes entre 1.2.0x y 1.3.0x |
| `estimacion.constituida` / `estimacion.cancelada` | diario | estimacion: 5.1.01 / 1.4.01 (y su inverso) |
| `comision_apertura.devengada` | diario | comision: 2.4.01 / 4.1.03 |
| `recuperacion.cobrada` | ingreso | recuperacion: @mp / 4.3.01 |

La tabla vigente de cada empresa se consulta en `GET /api/v1/contabilidad/reglas`.

## 5. Política de reversos

- Una póliza contabilizada **nunca** se modifica ni elimina. Se corrige con `ServicioPolizas::reversar(poliza, motivo, autorizadoPor, ?fecha)`.
- El reverso es una póliza tipo `reverso` con las **mismas** cuentas, auxiliares, dimensiones,
  monedas, tipos de cambio e importes base, intercambiando cargo y abono; se contabiliza de inmediato
  (folio `R-<año>-…`). Ambas pólizas permanecen; la relación queda en `poliza_reversada_id` y su
  origen en `evento_tipo = 'contabilidad.reverso'`, `evento_uuid = uuid de la original`.
- Se registra en un periodo **abierto** (por omisión, la fecha de hoy en la zona de la empresa). Si el
  periodo original está cerrado, el reverso queda en el periodo abierto (no se reabren periodos para
  revertir).
- No se revierte un reverso ni se revierte dos veces (único sobre `poliza_reversada_id`).
- Requiere motivo; por API exige `contabilidad.poliza.reversar` (con monto) e `Idempotency-Key`.
- Los reversos de negocio con hecho propio (p. ej. cancelación de un pago ya conciliado) deben usar
  su evento (`pago.reversado`) para conservar trazabilidad del hecho operativo.

## 6. Periodos y procedimiento de cierre

1. `abrir(año, mes)` explícito o apertura automática al contabilizar (auditada; nunca detrás de un periodo cerrado).
2. `iniciarCierre`: el periodo pasa a `en_cierre`; solo admite pólizas de **ajuste** y **cierre**.
   Los dominios operativos (pagos, devengos) deben fechar en el periodo siguiente.
3. Revisión: balanza del periodo, conciliaciones (sección 8), pólizas de ajuste.
4. `cerrar`: exige `en_cierre`, **ninguna póliza en borrador** y balanza del periodo **cuadrada**
   por moneda y en moneda base. Fija `bloqueado_en`, guarda totales en `cierres_contables`.
   El cierre toma `FOR UPDATE` sobre el periodo: espera a las contabilizaciones en curso (que tienen
   `FOR SHARE`) y las siguientes son rechazadas por el trigger.
5. `cancelarCierre`: `en_cierre` → `abierto`.
6. `reabrir`: solo el **último** periodo cerrado, con motivo y quien autoriza, permiso
   `contabilidad.periodo.reabrir` (sensible, dual). Queda en `cierres_contables` y en auditoría.
7. Cierre anual (traspaso de resultados a `3.2.02`/`3.2.01` con póliza tipo `cierre`): **pendiente**;
   el tipo de póliza y su admisión en `en_cierre` ya existen. Mientras tanto el balance general
   presenta el "resultado no traspasado".

## 7. Reportes

`ReportesContables` (conexión inyectable: `app()->makeWith(ReportesContables::class, ['conexion' => 'reportes'])`
para analítica en réplica; por omisión la principal):

- **Balanza de comprobación** (`balanza(desde, hasta, ?moneda)`): saldo inicial, cargos, abonos y saldo
  final por cuenta con acumulación a cuentas padre (CTE recursiva), una sola consulta agregada.
  Totales solo con cuentas de detalle; `cuadrada` exige cargos = abonos y saldos deudores = acreedores.
  Sin moneda: importes en moneda base; con moneda: importes originales de esa moneda.
- **Libro mayor** (`libroMayor(codigo, desde, hasta)`): incluye subcuentas, saldo corrido con función de ventana.
- **Libro diario**: pólizas + partidas en dos consultas.
- **Estado de resultados** (excluye pólizas de cierre) y **balance general** (activo = pasivo + capital + resultado no traspasado; excluye cuentas de orden).
- Solo cuentan pólizas `contabilizada`. Signo del saldo según la naturaleza de la cuenta.

## 8. Plan de conciliación

`ConciliacionContable` (conexión principal): `saldoCuenta`, `saldoAuxiliar(cuenta, terceroTipo, id|uuid, ?hasta)`,
`saldosPorTercero(cuenta, terceroTipo, ?hasta)` y `diferencias(cuenta, terceroTipo, saldosOperativos)`.

| Conciliación | Libro | Submayor operativo (dueño) | Frecuencia |
|---|---|---|---|
| Capital por crédito | 1.2.01 + 1.3.01 por `credito` | `saldos_credito` (Créditos) | diaria (job) y al cierre |
| Intereses devengados no cobrados | 1.2.02 / 1.3.02 por `credito` | devengos − aplicados (Créditos/Pagos) | diaria |
| IVA por cobrar / por trasladar | 1.2.04, 2.2.02 | conceptos IVA de cuotas | al cierre |
| Caja | 1.1.01 por `caja` | sesiones/cortes de caja (Caja) | por corte |
| Bancos | 1.1.02 por `cuenta_bancaria` | estados de cuenta / conciliaciones bancarias (Tesorería) | diaria |
| Efectivo en tránsito | 1.1.03 | remesas (Tesorería/Cobranza) | diaria |
| Primas de seguros por enterar | 2.3.01 | seguros cobrados − enterados | mensual |
| Saldos a favor de clientes | 2.3.03 por `credito` | excedentes de pago (Pagos) | al cierre |

Toda diferencia se corrige con el hecho operativo faltante o con una póliza de ajuste autorizada; nunca editando partidas.

## 9. Índices y particionamiento

- `partidas_contables`: `(empresa_id, cuenta_id, fecha_contable)` (mayor/balanza), `(empresa_id, sucursal_id, fecha_contable)`,
  `(empresa_id, producto_id)`, `(empresa_id, nodo_id)`, `(empresa_id, centro_costo_id)`, auxiliar parcial
  `(empresa_id, tercero_tipo, tercero_id, cuenta_id) WHERE tercero_tipo IS NOT NULL`, `(…, tercero_uuid)`, y **BRIN** sobre `fecha_contable`
  (barato, eficaz porque las partidas llegan casi en orden de fecha).
- `polizas`: `(empresa_id, fecha_contable)`, `(empresa_id, periodo_id, estado)`, únicos de origen y folio.

**Particionamiento (diferido)**: el plan es particionar `partidas_contables` por rango de `fecha_contable`
(anual o trimestral, con partición DEFAULT), igual que `bitacoras_auditoria`. Se difiere porque:
(1) la PK debe incluir la llave de partición (`(id, fecha_contable)`), (2) las FK entrantes hacia partidas
y las salientes ya funcionan, pero el `CASCADE` de borradores y los triggers por fila deben verificarse por
partición, y (3) con el volumen inicial los índices compuestos + BRIN son suficientes. Activarlo cuando
partidas supere ~50–100 M filas: crear la tabla particionada, copiar por rangos, recrear triggers e índices
(se heredan) y mantener las particiones futuras con un comando programado. La siguiente optimización antes
de particionar es **materializar saldos por cuenta/periodo cerrado** (los periodos cerrados son inmutables),
para que la balanza no recorra la historia completa.

## 10. Permisos (`App\Dominios\Contabilidad\Permisos`)

`contabilidad.catalogo.ver|instalar`, `contabilidad.cuenta.crear|editar`, `contabilidad.regla.ver|gestionar`,
`contabilidad.poliza.ver|crear|eliminar_borrador|contabilizar|reversar`, `contabilidad.periodo.ver|abrir|iniciar_cierre|cerrar|reabrir`,
`contabilidad.balanza.ver|exportar`, `contabilidad.mayor.ver`, `contabilidad.diario.ver`,
`contabilidad.estados_financieros.ver`, `contabilidad.conciliacion.ver`. Toda ruta verifica su permiso con `Autorizador`.

## 11. API v1 (`/api/v1/contabilidad`)

| Método y ruta | Permiso | Notas |
|---|---|---|
| `GET cuentas` · `POST cuentas` · `PATCH cuentas/{uuid}` | catalogo.ver · cuenta.crear · cuenta.editar | PATCH solo nombre/activa/requiere_auxiliar/codigo_agrupador |
| `POST catalogo/instalar-base` | catalogo.instalar | idempotente, plantilla |
| `GET reglas` | regla.ver | |
| `GET polizas` (cursor) · `GET polizas/{uuid}` | poliza.ver | |
| `POST polizas` | poliza.crear (+ contabilizar si `contabilizar=true`) | `Idempotency-Key`; partidas por código de cuenta; montos como cadena |
| `POST polizas/{uuid}/contabilizar` · `POST polizas/{uuid}/reversar` · `DELETE polizas/{uuid}` | poliza.contabilizar · poliza.reversar · poliza.eliminar_borrador | `Idempotency-Key` en las dos primeras |
| `GET periodos` · `POST periodos` · `POST periodos/{uuid}/iniciar-cierre|cancelar-cierre|cerrar|reabrir` | periodo.* | reabrir exige motivo |
| `GET reportes/balanza` · `reportes/balanza/exportar` (CSV) · `reportes/mayor` · `reportes/diario` · `reportes/estado-resultados` · `reportes/balance-general` | balanza.ver/exportar, mayor.ver, diario.ver, estados_financieros.ver | rango `periodo=uuid` o `desde/hasta`; `moneda` opcional |
| `GET conciliacion/saldo-auxiliar` | conciliacion.ver | por `tercero_uuid` |

Errores de negocio: 422 `{message, codigo}` (`contabilidad.poliza_descuadrada`, `contabilidad.periodo_no_disponible`,
`contabilidad.regla_no_encontrada`, …); conflicto de evento 409.

## 12. Decisiones que requieren validación de un contador

1. **Catálogo base completo** (códigos, nombres, niveles, `codigo_agrupador` SAT vacío) y su correspondencia con el criterio contable aplicable (CNBV para SOFOM E.R. / NIF para SOFOM E.N.R.).
2. **IVA de intereses**: se reconoce "por trasladar" (2.2.02) al devengar y pasa a "cobrado" (2.2.01) con `iva.trasladado`; en el pago, el IVA se abona a 1.2.04. Validar contra flujo de efectivo (art. 1-B LIVA) y el momento de causación.
3. **IVA de moratorios y de comisiones/cargos cobrados**: se abona directo a IVA trasladado cobrado (base flujo).
4. **Moratorios**: se reconocen como ingreso al devengar (`moratorio.devengado`). Muchas entidades los reconocen solo al cobro o en cuentas de orden.
5. **Cartera vencida**: suspensión de devengo en balance y registro en cuentas de orden (7.1.01/7.2.01); criterio y días de traspaso los define el dominio Créditos.
6. **Comisión por apertura**: se difiere (2.4.01) y se devenga con `comision_apertura.devengada` (método y plazo a validar).
7. **Seguros**: cobrados como pasivo con la aseguradora (2.3.01), no como ingreso; validar si existe comisión de intermediación.
8. **Castigos**: aplican primero contra la estimación (1.4.01) y el excedente a quebrantos; validar política de estimación y registro en orden.
9. **Condonaciones**: capital a quebrantos (5.2.01), intereses/accesorios a bonificaciones (5.2.02) y cancelación del IVA por trasladar.
10. **Faltantes de caja** como cuenta por cobrar al colaborador (1.5.01) vs. gasto (5.2.03).
11. **Apertura automática de periodos** al contabilizar (vs. apertura solo manual) y política de `en_cierre` (solo ajuste/cierre).
12. **Multimoneda**: cuadre exigido por moneda **y** en moneda base; tipo de cambio por póliza/partida; revaluación cambiaria no implementada.
13. **Redondeo** a moneda base HalfUp por concepto.
14. **Cierre anual** y traspaso de resultados (pendiente de implementar).
15. **Reverso en periodo abierto** cuando el original está en periodo cerrado (vs. reapertura).
