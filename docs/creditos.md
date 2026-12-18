# Dominio Créditos

Dueño de: `creditos`, `historial_estado_credito`, `versiones_condiciones_credito`, `calendarios_pago`, `cuotas`, `conceptos_cuota`, `movimientos_credito`, `detalles_movimiento_credito`, `devengos`, `saldos_credito`, `saldos_credito_conceptos`, `asignaciones_cartera`, `traspasos_cartera`, `detalle_traspaso_cartera`, `politicas_cartera_credito` (migraciones `2026_01_09_*`).

## 1. Modelo
- **Crédito**: nace de Originación en `pendiente_desembolso` y se activa con la fecha REAL del desembolso.
  - Columnas de originación inmutables (trigger `creditos_proteger`).
  - Máquina de estados `EstadoCredito` con historial inmutable:
    - `pendiente_desembolso → vigente | cancelado`
    - `vigente ↔ vencido`
    - `vigente|vencido → liquidado | castigado | reestructurado`
    - `liquidado → vigente|vencido` (solo por el reverso del pago que lo liquidó)
- **Versiones de condiciones y calendarios**: inmutables y versionados. Un recálculo (abono a capital) crea una versión nueva y un calendario nuevo. Las cuotas reemplazadas quedan `vigente=false, estado=reemplazada`; nunca se borran.
- **conceptos_cuota**: una fila por cuota × concepto, con:
  - `exigible` (cargos asentados), `pagado`, `condonado`, `ajustado` (con signo);
  - `saldo` almacenado = exigible − pagado − condonado + ajustado, con CHECK `saldo ≥ 0`.
  - Las categorías se definen en `CategoriaConcepto`. El IVA de cada concepto es una categoría aparte.
- **Libro** (`movimientos_credito` + `detalles_movimiento_credito`): inmutable.
  - Cada cambio de saldo es un movimiento con renglones con signo.
  - El origen es único: `(empresa, tipo, origen_tipo, origen_uuid)`, lo que da idempotencia.
  - Todo movimiento distingue `fecha_valor` de `registrado_en` y lleva `corte_id` (Cortes), `operado_por`, `caja_id`/`sesion_caja_id`, `ruta_id`, `cobertura_id` y `clase_transaccion` (PAGO/DESCUENTO/CONDONACION/REVERSO/SALDO_FAVOR).
- **Proyección**: `LibroCredito` es el ÚNICO que escribe conceptos/cuotas/saldos. `VerificadorIntegridad` y el comando `corelana:creditos:verificar-integridad` comprueban que la proyección = Σ detalles y que el devengado = Σ devengos.

## 2. Contrato para otros dominios (`ServicioCredito`)
| Método | Uso |
|---|---|
| `crearDesdeSolicitud(solicitudUuid)` | Escucha `originacion.solicitud_lista_para_desembolso`. Idempotente por solicitud. |
| `activar(creditoUuid, fechaDesembolso, desembolsoUuid, ?User)` | Desembolsos. Genera la versión 1 y el calendario desde la fecha real y asienta el adeudo total. La póliza `desembolso.ejecutado` la genera Desembolsos. |
| `aplicarPago(DatosAplicacionPago)` → `ResultadoAplicacion` | Pagos / Sincronización, dentro de SU transacción. Idempotente por `origenUuid`. |
| `reversarAplicacion(origenUuid, motivo, User, origenTipo='pago', ?cuentaMedioPago)` | Restaura exactamente la proyección, incluido el recálculo que haya generado el pago. |
| `condonar(DatosCondonacion)` | `Autorizador::verificarAprobacion(..., 'creditos.condonacion.autorizar', ámbito, monto)`. |
| `registrarCargo(DatosCargo)` | Gastos de cobranza, penalizaciones, etc. |
| `cotizarLiquidacion(creditoUuid, ?fecha)` | Lectura (ver §6). |
| `cancelar(creditoUuid, motivo)` | Crédito que nunca se desembolsó. |
| `ServicioDevengo::devengarCredito / marcarVencido / evaluarCartera` | Job `DevengarCreditos` (cola `devengos`) y comando `corelana:creditos:devengar`. |
| `aplicarSaldoAFavor(creditoUuid, fecha, ?User, ?origenUuid, incluirFuturas=false)` | Uso del saldo a favor (§7.1). Job `AplicarSaldosAFavor` y comando `corelana:creditos:aplicar-saldo-a-favor`. |
| `PoliticasCartera::para(Credito) / configurar(...)` | Política de cartera por empresa o producto (§7.1). |
| `ServicioPagoSostenido::estado(Credito)` | Bandera de pago sostenido para Regulatorio / Riesgos (§5). |

**Orden de bloqueo**: 1) fila del crédito (`FOR UPDATE`); 2) sesión de caja (Caja); 3) filas hijas. Si hay varios créditos, se bloquean por id ascendente. Se prueba con dos procesos en `ConcurrenciaCreditoTest`.

**Pagos y ADR 0006**: `aplicarPago` NUNCA rechaza un pago por el estado de negocio.
- Crédito liquidado, cancelado, reestructurado o pendiente de desembolso: todo va a saldo a favor, con la observación `credito_<estado>`.
- Castigado con saldo: se aplica como recuperación.
- Fecha valor anterior al desembolso: se aplica con la fecha del desembolso.
- Excedente no aplicable: va a saldo a favor.
- En todos esos casos el movimiento lleva `observaciones` en sus metadatos, el resultado sale como `aplicada_con_observacion` y se emite el outbox `creditos.pago_con_observacion` (alerta).
- Solo son error las entradas inválidas: `creditos.monto_invalido` (float, negativo o más de 2 decimales), `creditos.fecha_invalida`, `creditos.no_encontrado` (crédito inexistente en la empresa).
- El estado de la caja nunca interviene.

**Excedente** (`EstrategiaExcedente`, por defecto `saldo_a_favor`):
1. Si el excedente cubre la liquidación (capital pendiente + interés devengado de la cuota en curso + sus cargos), se liquida. El interés no devengado de las cuotas futuras se AJUSTA a 0: no se cobra ni se condona.
2. `abono_capital_reduce_plazo` / `abono_capital_reduce_cuota`: recalcula con `CalculadoraPrepago`. Requiere que la cuota en curso no tenga abonos; si no se puede, aplica como `pago_adelantado` con observación.
3. `pago_adelantado`: cuotas futuras en orden de prelación.
4. Remanente: saldo a favor.

**Prelación**: la del producto. Los tipos con adeudo que no aparezcan en el orden configurado (p. ej. un cargo por evento) se agregan al final en el orden por defecto del motor.

## 3. Eventos outbox
- Ciclo de vida: `creditos.credito_creado`, `creditos.credito_activado`, `creditos.credito_cancelado`, `creditos.credito_liquidado`, `creditos.credito_vencido`, `creditos.credito_regularizado`.
- Aplicaciones: `creditos.pago_aplicado_credito`, `creditos.pago_con_observacion`, `creditos.aplicacion_reversada`, `creditos.condonacion_aplicada`, `creditos.cargo_registrado`, `creditos.calendario_recalculado`.
- Cartera: `creditos.cartera_traspasada`, `creditos.cartera_pendiente_traspaso`.
- Saldo a favor y pago sostenido: `creditos.saldo_a_favor_aplicado`, `creditos.pago_sostenido_iniciado`, `creditos.pago_sostenido_alcanzado` (una sola vez por requerimiento).
- `creditos.contabilizacion_pendiente`: se emite cuando la empresa aún no tiene regla contable.

Escucha: `originacion.solicitud_lista_para_desembolso`, `personas.colaborador_dado_de_baja`, `rutas.rotacion_ejecutada` (`cartera_sigue_a = "ruta"`).

## 4. Contabilidad
Se hace con `MotorContabilizacion`, en la misma transacción. Los importes se calculan a partir de los detalles del movimiento:
- `pago.aplicado`: solo si el DTO trae `cuentaMedioPago`. Si no, Pagos usa `ResultadoAplicacion::importesContables`. En cartera vencida usa los conceptos `*_vencido`; el saldo a favor va a `excedente`.
- `pago.reversado`, `interes.devengado` (`interes` o `interes_cartera_vencida`, más `iva_interes`), `moratorio.devengado`, `condonacion.aplicada`, `cargo.devengado`, `cartera.traspasada_vencida`, `cartera.traspasada_vigente`.
- `interes.devengo_ajustado` (compensación neta negativa del devengo) y `moratorio.ajustado` (moratorio recalculado a la baja; `moratorio_liberado` / `iva_moratorio_liberado` para lo ya cobrado que pasa a saldo a favor): las reglas las instala Créditos al primer uso (`InstalarReglasContablesCreditos`) si la empresa no las tiene.
- La aplicación del saldo a favor contabiliza `pago.aplicado` con `medio_pago` = 2.3.03 (saldo a favor); su reverso, `pago.reversado` contra la misma cuenta.

## 5. Métricas de días, moratorio, cartera vencida y pago sostenido
Sea F la fecha de referencia. Solo cuentan cuotas vigentes con saldo > 0 y vencimiento < F.
- `dias_vencido` = F − vencimiento de la cuota más antigua. Es la base de `tramo_mora` (0, 1-30, 31-60, 61-90, 91-120, >120).
- `dias_atraso` = igual que `dias_vencido`, pero solo cuenta cuotas cuya `fecha_limite` (vencimiento + `tolerancia_dias_moratorio`) ya pasó.
- `dias_mora` = igual, pero solo cuenta cuotas con capital pendiente.

**Moratorio** (`CalculoMoratorioCredito`):
- Fórmula: tasa moratoria × días / base de días de la versión sobre la base de la versión (capital vencido o cuota vencida), desde el día siguiente al vencimiento, pasada la tolerancia.
- Se recalcula SIEMPRE desde el vencimiento con la historia del libro: la base de cada día es el saldo después de los movimientos con fecha valor anterior; se parte en tramos en cada fecha valor y cada tramo se redondea. Lo asentado se compara con lo debido y la diferencia se asienta con signo (nunca UPDATE).
- **Pago con fecha valor anterior a `moratorio_calculado_hasta`**: el moratorio se asienta (o compensa) a la fecha valor, se aplica el pago y se vuelve a asentar hasta donde estaba con la historia nueva (metadatos `recalculo_retroactivo`). Si el moratorio ya cobrado resulta no adeudado, se libera a saldo a favor (renglón pago −x, saldo a favor +x, póliza `moratorio.ajustado`); lo condonado de más se devuelve con un renglón `condonacion` negativo. Es determinista: el mismo pago registrado a tiempo o tarde deja los mismos saldos. El reverso del pago vuelve a recalcular.

**Traspaso a vencida**: `dias_vencido ≥ dias_traspaso_vencida` de la política de cartera por producto o empresa (sin política: `config('creditos.dias_traspaso_vencida', 90)`). El job diario (`evaluarCartera`) traspasa con historial, movimiento `traspaso_vencida` y outbox `creditos.credito_vencido`.

**Pago sostenido (CNBV)**: al traspasar a vencida (si la política lo exige) o al reestructurar, el crédito queda con `pago_sostenido_requerido`, `motivo`, `desde` y `capital_base`. Cuenta las cuotas consecutivas con vencimiento > desde pagadas completas a más tardar en su `fecha_limite`; una cuota tardía reinicia la racha. Se alcanza con `pago_sostenido_periodos` cuotas (por omisión 3) y/o `pago_sostenido_porcentaje_capital` del capital base (modo `todos` o `cualquiera`), además de `dias_vencido = 0`. Al alcanzarse: `pago_sostenido_alcanzado_en`, auditoría y outbox `creditos.pago_sostenido_alcanzado`. El regreso de vencido a vigente exige el pago sostenido si `regreso_vigente_requiere_pago_sostenido` (por omisión sí). Expuesto en `GET /creditos/{uuid}` (`pago_sostenido`).

## 6. Devengo y liquidación
- **Devengo lineal por concepto de interés** (`ObjetivoDevengo`): objetivo(d) = base + monto × (min(d, fin) − inicio) / (fin − inicio), con `devengo_base`, `devengo_monto`, `devengo_inicio`, `devengo_fin` en `conceptos_cuota` (nulos = la cuota completa). El acumulado al vencimiento es exactamente el interés de la tabla.
- Filas `devengos` por crédito, cuota y día (`origen = diario`, únicas) más filas `origen = ajuste` con signo. `monto_contable` = round2(objetivo del día) − round2(objetivo del día anterior). Idempotente: arranca desde `saldos_credito.ultimo_devengo`.
- **Abono a capital o reestructura en el periodo en curso**: la cuota reemplazada se congela en la fecha efectiva F (devenga hasta F y nada después; se restaura si se reversa) y la cuota nueva hereda lo devengado (`devengo_base`) y devenga solo el resto desde F. Así el periodo partido se devenga una vez, sobre el saldo real de cada tramo, sin huecos.
- **Fecha valor anterior al último devengo**: `ConciliadorDevengo` compara lo devengado con el objetivo al último día devengado y asienta compensaciones `ajuste` (nunca modifica filas); el neto negativo se contabiliza con `interes.devengo_ajustado`.
- **Cotización** = Σ saldo vencido + moratorio pendiente + capital no vencido + interés devengado no pagado de la cuota en curso (incluido lo heredado; o el periodo completo si la política es `periodo_completo`) + su IVA y cargos + penalización − saldo a favor.

## 6.1 Fórmulas a confirmar con Lendus
| Fórmula | Implementación actual | Dónde se configura |
|---|---|---|
| Días vencido | F − vencimiento de la cuota vigente más antigua con saldo > 0 | Fijo (`MetricasDias`) |
| Días de atraso | Igual, solo cuotas con `fecha_limite` < F (vencimiento + tolerancia) | `versiones_producto.tolerancia_dias_moratorio` (se copia a la versión del crédito) |
| Días de mora | Igual, solo cuotas con capital pendiente | Fijo |
| Moratorio | tasa moratoria anual × días / base sobre capital vencido (o cuota vencida), desde vencimiento + 1 pasada la tolerancia, redondeo por tramo | `tasa_moratoria_anual` / `factor_moratorio`, `base_moratorio` (`capital_vencido` \| `cuota_vencida`), `convencion_dias` (la del crédito; por omisión real/360), `iva_sobre_moratorios` en la versión de producto |
| Interés en liquidación anticipada | Devengado lineal por días de la cuota en curso; el no devengado de cuotas futuras se ajusta a 0 | `politicas_producto.liquidacion_intereses` (`devengado` \| `periodo_completo`) |
| Días a cartera vencida | `dias_vencido ≥ 90` | `politicas_cartera_credito.dias_traspaso_vencida` (empresa o producto) |
| Regreso a vigente | Pago sostenido (3 cuotas a tiempo) y al corriente | `politicas_cartera_credito` (`regreso_vigente_requiere_pago_sostenido`, `pago_sostenido_*`) |

Pendiente de confirmar con un archivo real de Lendus: si sus "días de atraso" cuentan la tolerancia, si el moratorio usa 360 o 365 y si la liquidación cobra el periodo completo.

## 7. Cartera
- `asignaciones_cartera`: titular (único vigente), `volante_temporal`, promotor, coordinador.
- Traspasos:
  - Flujo: borrador → validado (lista congelada) → autorizado (por otra persona) → ejecutando → ejecutado | fallido.
  - Se ejecuta con el job `EjecutarTraspasoCartera` (cola `operaciones`): lotes de 200, una transacción por lote, créditos bloqueados por id.
  - Criterios: selección, todos (de un gestor o ruta) o filtro (nombre por trigram `%` sobre `personas.nombre_completo_busqueda`, número de contrato exacto o prefijo `*`, estado, días de atraso, sucursal).
- Baja de colaborador: sus asignaciones quedan con `pendiente_traspaso_desde` (`GET /creditos/cartera/pendiente-traspaso`).
- Rotación de rutas: el titular de los créditos de cada ruta pasa al gestor entrante.

## 7.1 Política de cartera y saldo a favor
`politicas_cartera_credito`: una fila por empresa (producto nulo) y opcionalmente una por producto (gana la del producto; sin filas, valores por omisión). `PUT /creditos/politica-cartera` audita `creditos.politica_cartera.configurada`.
- `uso_saldo_a_favor`: `conservar` (por omisión; se aplica solo a solicitud: `POST /creditos/{uuid}/saldo-a-favor/aplicar`, Idempotency-Key, `incluir_futuras`) o `aplicar_siguiente_vencimiento`: el comando diario aplica el saldo a la cuota que vence ese día (y a las vencidas) en orden de prelación.
- La aplicación es un movimiento `aplicacion_saldo`, clase `SALDO_FAVOR`, origen `saldo_a_favor` determinista por crédito y fecha (idempotente), con saldo antes/después y movimientos que originaron el saldo en metadatos, auditoría y outbox. No es dinero nuevo: no cuenta como pago ni recuperación ni cambia `fecha_ultimo_pago`. Es reversable; el pago que generó el saldo no se puede reversar mientras el saldo esté aplicado (`creditos.reverso_no_permitido`).

## 8. Contratos implementados (`ProveedorCreditos`)
`ContextoCreditoDeposito` (Tesorería), `ConsultaCuotasParaRecordatorio` (Comunicaciones), `ConsultaExposicionCliente` (Originación) y `ConsultaCreditosCliente` (Personas).

> **Integrador**: agregar `App\Dominios\Creditos\ProveedorCreditos::class` a `bootstrap/providers.php`.

## 9. API v1 (`/api/v1/creditos`)
Los permisos están en `Permisos.php` y el ámbito es la sucursal del crédito.

**Créditos**:
- `GET /`: cursor. Filtros: `numero_contrato` (exacto o `PRE*`), `nombre`, `cliente`, `sucursal`, `ruta`, `gestor`, `estado[]`, `tramo`, `dias_atraso_min`/`dias_atraso_max`.
- `GET /{uuid}`.
- `GET /{uuid}/calendario?historial=1`.
- `GET /{uuid}/movimientos`.
- `GET /{uuid}/estado-cuenta`.
- `GET /{uuid}/cotizacion-liquidacion?fecha=`.
- `POST /{uuid}/condonaciones`: Idempotency-Key + `X-Autorizacion-Supervisor`.
- `POST /{uuid}/cargos`: Idempotency-Key.
- `POST /{uuid}/saldo-a-favor/aplicar`: Idempotency-Key (`creditos.saldo_favor.aplicar`).
- `GET|PUT /politica-cartera?producto=`: `creditos.politica_cartera.ver|configurar`.

**Cartera**: `GET /cartera/pendiente-traspaso`, `GET|POST /traspasos`, `GET /traspasos/{uuid}` (con progreso), `POST /traspasos/{uuid}/validar|autorizar|ejecutar|cancelar`.

**App cliente** (solo créditos propios, `Cache-Control: no-store`): `GET /mis-creditos`, `/mis-creditos/{uuid}`, `/calendario`, `/saldo`, `/cuenta-deposito`. La cuenta de depósito se lee en tiempo real de Tesorería, junto con la referencia de pago.

## 10. Pendientes
- Castigo, renovación y reestructura: ver §11 (API para Reestructuras). El estado final `reestructurado` no se usa para la reestructura del mismo crédito (bloquearía la cobranza).
- Penalización por liquidación en la liquidación automática.
- Asignación de fuente de fondeo al activar.
- Pago retroactivo cuyo moratorio cobrado se liberó a saldo a favor: el dinero queda como saldo a favor (no se reaplica en cascada a otros conceptos); reversar el pago anterior exige reversar antes el posterior si el saldo a favor ya no alcanza.
- Dos abonos a capital en el mismo periodo: el motor de prepago no suma el interés al primer abono (pendiente del motor).

## 11. API para Reestructuras

Clases ADITIVAS (no cambian el comportamiento de `ServicioCredito`): `Servicios/ReestructuradorCredito`, `Datos/DatosNuevaVersionCondiciones`, `Datos/ProyeccionNuevaVersion`, `Datos/DatosCastigo`. Las usa el dominio Reestructuras (docs/reestructuras.md).

**`proyectar(Credito, DatosNuevaVersionCondiciones): ProyeccionNuevaVersion`**: solo lectura (simulación).
**`aplicarNuevaVersionCondiciones(DatosNuevaVersionCondiciones): array`**: una transacción, bloquea la fila del crédito, idempotente por `origenUuid` (movimiento `recalculo` con `origen_tipo = reestructura`).
- Fecha efectiva F. Cuotas vencidas (vencimiento < F) con saldo: el capital pasa al nuevo principal; el interés/IVA y el moratorio/IVA pasan a capital solo si se capitalizan (`capitalizarIntereses`, `capitalizarMoratorios`); lo demás queda exigible en esas cuotas. Si una vencida queda en cero, se reemplaza.
- Cuota en curso y futuras: se reemplazan (`estado = reemplazada`, `vigente = false`, nunca se borran). Los cargos por evento pasan a la primera cuota nueva. Se rechaza (`creditos.reestructura_con_abonos_adelantados`) si tienen abonos a conceptos distintos de capital.
- El calendario nuevo inicia en el inicio de la cuota en curso, con numeración consecutiva tras la última cuota que queda vigente. Hay versión de condiciones nueva (`motivo = reestructura`); la anterior se conserva.
- Ajustes (−saldo) sobre lo reemplazado y cargos de lo nuevo en el mismo movimiento. Σ detalles = proyección (VerificadorIntegridad).
- El estado no cambia: la cartera vencida reestructurada sigue vencida hasta el pago sostenido (CNBV), que empieza a medirse desde F (`ServicioPagoSostenido::iniciar`, motivo `reestructura`). `subestatus = reestructurado`.
- Devengo: la primera cuota nueva hereda lo devengado por la cuota en curso reemplazada hasta F (§6).
- Contabilidad: evento `reestructura.capitalizada` con conceptos `interes`, `iva_interes`, `moratorio`, `iva_moratorio` (sufijo `_vencido` en cartera vencida). Reestructuras instala la regla. Outbox `creditos.credito_reestructurado`.

**`castigar(DatosCastigo): array`**: requiere estado `vencido` (`creditos.castigo_requiere_cartera_vencida`). Asienta el moratorio, crea un movimiento `castigo` (clase `CASTIGO`, sin renglones: el saldo NO se extingue), pasa a `castigado` con `castigado_en` y contabiliza `castigo.aplicado`: `capital` (menos el capital no reservado), `capital_no_reservado`, `interes`, `iva_interes` y `moratorio`, más `registro_orden` = total en cuentas de orden 7.1.02/7.2.02. Idempotente por `origenUuid`. Outbox `creditos.credito_castigado`. Los pagos posteriores se siguen aplicando con la observación `recuperacion_cartera_castigada`.
## 12. Créditos migrados

Clases ADITIVAS para arrancar con la cartera del sistema anterior (dominio Migración, docs/migracion.md): `Servicios/ServicioCreditoMigrado`, `Datos/DatosCreditoMigrado`, `Datos/DatosCuotaMigrada`. No cambian el comportamiento de los créditos originados en CoreLana.

**`crearMigrado(DatosCreditoMigrado): Credito`**: una transacción, idempotente por `origenUuid` (= uuid de la fila de migración, guardado en `desembolso_uuid`). Otro origen con el mismo número ⇒ `creditos.contrato_duplicado` (409).
- `origen_credito = migracion`, sin solicitud ni condiciones aprobadas (CHECK `creditos_migracion_chk`), `fecha_corte_migracion` = fecha de corte. El número del sistema anterior se conserva tal cual (`numero_contrato` y `numero_contrato_origen`; CHECK relajado solo para migrados: 1–20 caracteres alfanuméricos y `/_.-`).
- Versión de condiciones 1 con `motivo = migracion` (tasa del archivo, moratorio de la versión de producto) y calendario 1 con las cuotas PENDIENTES del sistema anterior (números y fechas originales). Las cuotas pagadas no se migran.
- Un movimiento inmutable `saldo_inicial_migracion` (clase `MIGRACION`) por categoría de concepto, renglones `cargo` por cuota, con fecha valor = corte. Nunca se simulan pagos históricos.
- Estado `vigente` o `vencido` (días de atraso históricos: se calculan del vencimiento más antiguo pendiente); `vencido` inicia pago sostenido si la política lo exige.
- Devengo: inicia en el corte (`ultimo_devengo = corte`). Cuota vencida: ya devengada. Cuota en curso: `devengo_base` = interés × días transcurridos / días de la cuota (HalfEven, 2 decimales) y devenga el resto hasta su vencimiento.
- Moratorio: el moratorio del sistema anterior se toma como debido tal cual (`CalculoMoratorioCredito` suma los renglones `saldo_inicial_migracion` de moratorio); el de CoreLana corre desde el corte sobre la base asentada ese día.
- Cartera asignada al gestor (o al promotor). Auditoría `creditos.credito.migrado`, outbox `creditos.credito_migrado`.

**`importesApertura(Credito)`**: importes de la póliza de apertura por concepto (`capital`, `interes`, `iva_interes`, `moratorio`, sufijo `_vencido` en cartera vencida, y `cargo`): interés devengado al corte, cargos solo de cuotas vencidas, IVA de moratorio al cobro.

**`operacionesPosteriores(Credito)`** y **`revertirMigrado(uuid, motivo, User)`**: la reversión se bloquea si hubo cualquier movimiento, devengo o traspaso posterior; si no, compensa cada movimiento de migración con un `reverso` (renglones negados), reemplaza las cuotas, cierra la asignación de cartera y deja el crédito `cancelado` (el índice único parcial libera el número para reimportar). Outbox `creditos.credito_migrado_revertido`.
