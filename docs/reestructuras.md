# Reestructuras

Dominio `app/Dominios/Reestructuras`, migración `2026_01_14_000100_crear_tablas_reestructuras.php`, API `routes/api/v1/reestructuras.php`, PDF `resources/views/pdf/reestructuras/*`.
Ningún crédito se sobrescribe: la reestructura crea una versión nueva de condiciones y calendario, y la renovación crea un crédito nuevo ligado al anterior.

## 1. Tipos
| Tipo | Efecto | Ejecuta |
|---|---|---|
| `reestructura` | Mismo crédito: versión nueva de condiciones y calendario (plazo, frecuencia, tasa, capitalización) | `Creditos\ReestructuradorCredito::aplicarNuevaVersionCondiciones` |
| `renovacion`, `refinanciamiento` | Crédito nuevo (Originación → Créditos, `origen_credito = tipo`) que liquida el anterior al desembolsar | Desembolsos (descuento `LiquidacionCredito`) |
| `unificacion` | 2 a 10 créditos de la misma persona → un crédito nuevo (relaciones N:1) | Desembolsos |
| `condonacion` | Quita sobre categorías (clase `CONDONACION`) | `ServicioCredito::condonar` |
| `castigo` | Write-off a cuentas de orden; el crédito pasa a `castigado` y la cobranza sigue | `ReestructuradorCredito::castigar` |

## 2. Máquina de estados (`solicitudes_reestructura`)
`borrador → simulada (re-simulable) → en_autorizacion → autorizada | rechazada → aplicada`. Se puede cancelar desde cualquier estado no final.
Cada transición escribe en `historial_estado_reestructura` (inmutable), en la bitácora de auditoría y en el outbox (`reestructuras.solicitud_<estado>`). Un trigger congela las condiciones en `en_autorizacion` y `autorizada`, y congela todo en los estados finales. No hay DELETE.
Folio `RE-########` (Folios). Una sola solicitud abierta por crédito. Todos los créditos deben ser de la misma persona.

## 3. Simulación (`simulaciones_reestructura`, inmutable)
Cada simulación es una foto numerada: saldo por crédito y concepto (cotización viva de Créditos), condiciones anteriores, condiciones nuevas, nueva tabla del Motor Financiero, CAT anterior y nuevo (`SimuladorCredito::cat`, sin IVA), costo restante, costo nuevo y diferencia.
- `costo_restante_anterior` = Σ saldo de las cuotas vigentes + moratorio pendiente.
- `costo_total_nuevo`: reestructura = Σ tabla nueva + remanente exigible + cargos trasladados; crédito nuevo = Σ tabla nueva; condonación = restante − quita; castigo = sin cambio para el cliente.
- `diferencia` = nuevo − anterior. Si es positiva, es un costo para el cliente; si es negativa, un ahorro.
- Crédito nuevo: se simula con la versión de producto del crédito origen, con monto = Σ liquidación + dinero nuevo. Originación resuelve la tasa definitiva al capturar.

## 4. Evaluación (al simular, en `evaluacion`)
- **Bloqueos** de la persona (`VerificadorBloqueos`, operación renovación/reestructura): la solicitud queda NO APTA. Se vuelven a verificar al enviar a autorización y al aplicar.
- **Política del producto**: `reestructura_permitida` y `reestructura_maximo` (cuenta los registros previos); `renovacion_permitida`, cuotas pagadas mínimas y porcentaje de capital pagado.
- **Política de la empresa** (`politicas_reestructura`): si se permite capitalizar intereses o moratorios; para castigo, cartera vencida y `dias_minimos_castigo` (días desde el vencimiento más antiguo con saldo).
- **Capacidad de pago** (informativa, si se envían `ingreso_mensual` y `egreso_mensual`): cuota mensual equivalente = cuota × periodos por año / 12; capacidad = max(0, ingreso − egreso) × `ratio_capacidad_pago`.
- **Riesgo** (renovación, refinanciamiento y unificación, si `requiere_evaluacion_riesgo`): `EvaluacionRiesgoCredito`. Un resultado `rechazar`, o la falta de política publicada, deja la solicitud NO APTA.
Solo una solicitud APTA puede enviarse a autorización.

## 5. Autorización
- Permiso `reestructuras.<tipo>.autorizar` vía `Autorizador::verificarAprobacion`: ámbito de la sucursal, límite por monto y segregación (nadie autoriza lo propio).
- Monto evaluado: el monto de la quita en una condonación; en los demás tipos, total de liquidación + dinero nuevo.
- Autorización dual (2 personas distintas, ambas ≠ solicitante): condonación > `limite_dual_condonacion`, castigo > `limite_dual_castigo` (0 = siempre), reestructura si el producto tiene `reestructura_requiere_comite`. Un voto por persona (`autorizaciones_reestructura`, inmutable). Un rechazo cierra la solicitud.
- En la condonación, Créditos vuelve a verificar `creditos.condonacion.solicitar` (solicitante) y `creditos.condonacion.autorizar` (primer autorizador).

## 6. Aplicación (una transacción)
Orden de bloqueo: créditos por id ascendente, luego la solicitud. Es idempotente: una solicitud ya aplicada devuelve su resultado, y la API exige además `Idempotency-Key`.
- **Reestructura**: si el principal nuevo difiere del simulado → `reestructuras.simulacion_desactualizada` (hay que volver a simular). Se crean la relación `reestructura` (origen = destino) y el registro regulatorio.
- **Renovación, refinanciamiento y unificación**: requiere el crédito nuevo (`credito_nuevo`, o `solicitud_credito` de Originación lista para desembolso, con `crearDesdeSolicitud` idempotente). Validaciones: pendiente de desembolso, misma persona, `origen_credito = tipo`, sin otra solicitud ligada y desembolso neto ≥ Σ liquidación. Crea `relaciones_creditos` con `monto_cotizado` y emite `reestructuras.liquidacion_pendiente` con `LiquidacionCreditosAnteriores`.
- **Condonación**: `ServicioCredito::condonar` (operación `quita_reestructura`).
- **Castigo**: `ReestructuradorCredito::castigar`. Créditos contabiliza `castigo.aplicado` y las cuentas de orden.
- **Contabilidad**: `InstalarReglasContablesReestructura` instala, una sola vez, la regla `reestructura.capitalizada`, con estas cuentas de la plantilla base: interés 1.2.01/1.2.02, IVA 1.2.01/1.2.04, moratorio 1.2.01/1.2.03, IVA moratorio 1.2.01/2.2.02, y `_vencido` contra 1.3.01. **Plantilla: validarla con el contador.** No modifica archivos de Contabilidad.

## 7. Contrato con Desembolsos (`Contratos\ConsultaLiquidacionesRenovacion`)
- `cotizacionesParaRenovacion(solicitudUuid, ?fecha)`: devuelve `LiquidacionCreditosAnteriores` (créditos activos con cotización VIVA de `cotizarLiquidacion` a la fecha; por omisión, la fecha efectiva).
- `paraCreditoNuevo(creditoNuevoUuid, ?fecha)`: lo mismo, partiendo del crédito nuevo. Devuelve null si el crédito no viene de una reestructura.
- `registrarLiquidacion(anterior, nuevo, monto, movimientoUuid)`: completa `monto_liquidado` una sola vez (idempotente) y emite `reestructuras.credito_anterior_liquidado`. La escucha `RegistrarLiquidacionCreditoAnterior` lo hace sola ante `creditos.pago_aplicado_credito` con clase `DESCUENTO` cuando hay una única relación pendiente.

## 8. API v1 (`/api/v1/reestructuras`, permisos en `Permisos.php`)
`GET|POST /solicitudes` (POST con Idempotency-Key; filtros `estado`, `tipo`, `folio`, `numero_contrato`), `GET /solicitudes/{uuid}` (con historial y votos), `POST /{uuid}/simular` (condiciones ajustables + `ingreso_mensual` y `egreso_mensual`), `GET /{uuid}/simulaciones`, `POST /{uuid}/simulaciones/{sim}/pdf`, `POST /{uuid}/enviar-autorizacion|autorizar|rechazar|cancelar`, `POST /{uuid}/aplicar` (Idempotency-Key), `GET /{uuid}/liquidacion?fecha=`, `POST /{uuid}/convenio`, `GET /creditos/{uuid}/arbol`, `GET /creditos/{uuid}/registros`, `GET /recuperacion-castigada`, `GET|PUT /politica`.
Montos y tasas solo como cadena decimal (un float se rechaza con `reestructuras.monto_invalido`). Las respuestas usan solo uuid.

## 9. PDF
`pdf.reestructuras.convenio`: cliente, créditos, condiciones antes y después, saldos, comparativo, tabla, CAT, cláusulas y firmas. `pdf.reestructuras.simulacion` es la versión informativa para el cliente.
Las cláusulas se configuran por empresa (`clausulas_convenio`). Solo se sustituyen los marcadores de lista blanca `{{cliente}} {{empresa}} {{numero_contrato}} {{fecha}} {{nuevo_principal}} {{plazo}} {{frecuencia}} {{tasa}} {{cat}} {{folio}}`; los demás se eliminan, se quitan las etiquetas HTML al guardar y la vista escapa el texto.

**Caso verificado a mano** (pruebas `ReestructuraMismoCreditoTest`): 10,000 @ 1 % mensual, cuota 1 vencida al 01-mar.
- Sin capitalizar, 18 pagos: cuota = 10,000 × 0.01 / (1 − 1.01^−18) = 609.82 (interés 100.00, capital 509.82).
- Capitalizando 100.00 de interés, 12 pagos: 10,100 × 0.01 / (1 − 1.01^−12) = 897.37 (interés 101.00, capital 796.37).

## 10. Tablas
`politicas_reestructura` (1 por empresa), `solicitudes_reestructura`, `solicitudes_reestructura_creditos`, `historial_estado_reestructura`, `simulaciones_reestructura`, `autorizaciones_reestructura`, `relaciones_creditos` (CHECK: el tipo `reestructura` ⇔ origen = destino; la liquidación se escribe una sola vez) y `registros_reestructura`. Este último es el registro regulatorio: estado y días de atraso previos, cartera vencida al reestructurar y pagos sostenidos requeridos.

## 11. Limitaciones conocidas
- (Resuelto) El periodo partido tras la versión nueva se devenga una sola vez: la primera cuota nueva hereda lo devengado por la reemplazada hasta la fecha efectiva (docs/creditos.md §6). Créditos inicia además la medición del pago sostenido desde esa fecha (docs/creditos.md §5).
- El interés del castigo se aproxima con la porción atrasada del interés ordinario. El interés no devengado de cuotas futuras no se castiga.
- La contabilidad de la recuperación (`recuperacion.cobrada`) corresponde a Pagos; Reestructuras solo la consulta.
- No se reestructura si hay pagos adelantados a intereses de cuotas futuras: primero se revierten.
