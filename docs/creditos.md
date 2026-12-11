# Dominio Créditos

Dueño de: `creditos`, `historial_estado_credito`, `versiones_condiciones_credito`, `calendarios_pago`, `cuotas`, `conceptos_cuota`, `movimientos_credito`, `detalles_movimiento_credito`, `devengos`, `saldos_credito`, `saldos_credito_conceptos`, `asignaciones_cartera`, `traspasos_cartera`, `detalle_traspaso_cartera` (migraciones `2026_01_09_*`).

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
  - Todo movimiento distingue `fecha_valor` de `registrado_en` y lleva `corte_id` (Cortes), `operado_por`, `caja_id`/`sesion_caja_id`, `ruta_id`, `cobertura_id` y `clase_transaccion` (PAGO/DESCUENTO/CONDONACION/REVERSO).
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
| `ServicioDevengo::devengarCredito / marcarVencido` | Job `DevengarCreditos` (cola `devengos`) y comando `corelana:creditos:devengar`. |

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
- `creditos.contabilizacion_pendiente`: se emite cuando la empresa aún no tiene regla contable.

Escucha: `originacion.solicitud_lista_para_desembolso`, `personas.colaborador_dado_de_baja`, `rutas.rotacion_ejecutada` (`cartera_sigue_a = "ruta"`).

## 4. Contabilidad
Se hace con `MotorContabilizacion`, en la misma transacción. Los importes se calculan a partir de los detalles del movimiento:
- `pago.aplicado`: solo si el DTO trae `cuentaMedioPago`. Si no, Pagos usa `ResultadoAplicacion::importesContables`. En cartera vencida usa los conceptos `*_vencido`; el saldo a favor va a `excedente`.
- `pago.reversado`, `interes.devengado` (`interes` o `interes_cartera_vencida`, más `iva_interes`), `moratorio.devengado`, `condonacion.aplicada`, `cargo.devengado`, `cartera.traspasada_vencida`, `cartera.traspasada_vigente`.

## 5. Métricas de días (POR CONFIRMAR contra un archivo real de Lendus)
Sea F la fecha de referencia. Solo cuentan cuotas vigentes con saldo > 0 y vencimiento < F.
- `dias_vencido` = F − vencimiento de la cuota más antigua. Es la base de `tramo_mora` (0, 1-30, 31-60, 61-90, 91-120, >120).
- `dias_atraso` = igual que `dias_vencido`, pero solo cuenta cuotas cuya `fecha_limite` (vencimiento + `tolerancia_dias_moratorio`) ya pasó.
- `dias_mora` = igual, pero solo cuenta cuotas con capital pendiente.

**Moratorio**:
- Fórmula: tasa moratoria × días / 360 sobre la base de la versión (capital vencido o cuota vencida).
- Corre desde el día siguiente al vencimiento, una vez pasada la tolerancia.
- Se asienta hasta la fecha valor antes de cada pago.
- Limitación: un pago con fecha valor anterior a `moratorio_calculado_hasta` no recalcula el moratorio ya asentado.

**Traspaso a vencida**: `dias_vencido ≥ config('creditos.dias_traspaso_vencida', 90)`. El regreso a vigente ocurre con `dias_vencido = 0`; la regla CNBV de pago sostenido queda pendiente.

## 6. Devengo y liquidación
- **Devengo lineal por cuota**: el acumulado al vencimiento es exactamente el interés de la tabla.
  - Una fila por crédito y día.
  - `monto_contable` = round2(acumulado del día) − round2(acumulado del día anterior).
  - Es idempotente: arranca desde `saldos_credito.ultimo_devengo`.
- **Cotización** = Σ saldo vencido + moratorio pendiente + capital no vencido + interés devengado no pagado de la cuota en curso (o el periodo completo si la política es `periodo_completo`) + su IVA y cargos + penalización − saldo a favor.

## 7. Cartera
- `asignaciones_cartera`: titular (único vigente), `volante_temporal`, promotor, coordinador.
- Traspasos:
  - Flujo: borrador → validado (lista congelada) → autorizado (por otra persona) → ejecutando → ejecutado | fallido.
  - Se ejecuta con el job `EjecutarTraspasoCartera` (cola `operaciones`): lotes de 200, una transacción por lote, créditos bloqueados por id.
  - Criterios: selección, todos (de un gestor o ruta) o filtro (nombre por trigram `%` sobre `personas.nombre_completo_busqueda`, número de contrato exacto o prefijo `*`, estado, días de atraso, sucursal).
- Baja de colaborador: sus asignaciones quedan con `pendiente_traspaso_desde` (`GET /creditos/cartera/pendiente-traspaso`).
- Rotación de rutas: el titular de los créditos de cada ruta pasa al gestor entrante.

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

**Cartera**: `GET /cartera/pendiente-traspaso`, `GET|POST /traspasos`, `GET /traspasos/{uuid}` (con progreso), `POST /traspasos/{uuid}/validar|autorizar|ejecutar|cancelar`.

**App cliente** (solo créditos propios, `Cache-Control: no-store`): `GET /mis-creditos`, `/mis-creditos/{uuid}`, `/calendario`, `/saldo`, `/cuenta-deposito`. La cuenta de depósito se lee en tiempo real de Tesorería, junto con la referencia de pago.

## 10. Pendientes
- Castigo, renovación y reestructura: ver §11 (API para Reestructuras). El estado final `reestructurado` no se usa para la reestructura del mismo crédito (bloquearía la cobranza).
- Consumo automático del saldo a favor en pagos posteriores.
- Penalización por liquidación en la liquidación automática.
- Asignación de fuente de fondeo al activar.
- Devengo del periodo partido tras un abono a capital: la cuota nueva devenga desde la fecha del abono, sin descontar lo devengado por la reemplazada.

## 11. API para Reestructuras

Clases ADITIVAS (no cambian el comportamiento de `ServicioCredito`): `Servicios/ReestructuradorCredito`, `Datos/DatosNuevaVersionCondiciones`, `Datos/ProyeccionNuevaVersion`, `Datos/DatosCastigo`. Las usa el dominio Reestructuras (docs/reestructuras.md).

**`proyectar(Credito, DatosNuevaVersionCondiciones): ProyeccionNuevaVersion`**: solo lectura (simulación).
**`aplicarNuevaVersionCondiciones(DatosNuevaVersionCondiciones): array`**: una transacción, bloquea la fila del crédito, idempotente por `origenUuid` (movimiento `recalculo` con `origen_tipo = reestructura`).
- Fecha efectiva F. Cuotas vencidas (vencimiento < F) con saldo: el capital pasa al nuevo principal; el interés/IVA y el moratorio/IVA pasan a capital solo si se capitalizan (`capitalizarIntereses`, `capitalizarMoratorios`); lo demás queda exigible en esas cuotas. Si una vencida queda en cero, se reemplaza.
- Cuota en curso y futuras: se reemplazan (`estado = reemplazada`, `vigente = false`, nunca se borran). Los cargos por evento pasan a la primera cuota nueva. Se rechaza (`creditos.reestructura_con_abonos_adelantados`) si tienen abonos a conceptos distintos de capital.
- El calendario nuevo inicia en el inicio de la cuota en curso, con numeración consecutiva tras la última cuota que queda vigente. Hay versión de condiciones nueva (`motivo = reestructura`); la anterior se conserva.
- Ajustes (−saldo) sobre lo reemplazado y cargos de lo nuevo en el mismo movimiento. Σ detalles = proyección (VerificadorIntegridad).
- El estado no cambia: la cartera vencida reestructurada sigue vencida hasta el pago sostenido (CNBV). `subestatus = reestructurado`.
- Contabilidad: evento `reestructura.capitalizada` con conceptos `interes`, `iva_interes`, `moratorio`, `iva_moratorio` (sufijo `_vencido` en cartera vencida). Reestructuras instala la regla. Outbox `creditos.credito_reestructurado`.

**`castigar(DatosCastigo): array`**: requiere estado `vencido` (`creditos.castigo_requiere_cartera_vencida`). Asienta el moratorio, crea un movimiento `castigo` (clase `CASTIGO`, sin renglones: el saldo NO se extingue), pasa a `castigado` con `castigado_en` y contabiliza `castigo.aplicado`: `capital` (menos el capital no reservado), `capital_no_reservado`, `interes`, `iva_interes` y `moratorio`, más `registro_orden` = total en cuentas de orden 7.1.02/7.2.02. Idempotente por `origenUuid`. Outbox `creditos.credito_castigado`. Los pagos posteriores se siguen aplicando con la observación `recuperacion_cartera_castigada`.