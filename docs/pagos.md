# Pagos

Dominio dueño de: `medios_pago`, `pagos`, `historial_estado_pago`, `aplicaciones_pago`, `recibos`, `reimpresiones_recibo`, `reversos_pago`, `conciliaciones_pago`, `importaciones_pago`, `filas_importacion_pago`, `documentos_pago`, `lotes_documentos_pago`. Migración: `2026_01_12_000100_crear_tablas_pagos.php`.

## 1. Regla de oro (ADR 0006)
Primero se persiste el pago (`registrado`) y después se aplica. Un pago nunca se rechaza ni se pierde por reglas de negocio:
- Excedente → saldo a favor (`aplicado_con_observacion`, observación `excedente_a_saldo_a_favor`).
- Crédito liquidado, cancelado o castigado → saldo a favor con observación.
- Caja del operador cerrada o en corte → sesión de continuidad de Caja (`cobro_en_continuidad`, alerta).
- Contrato desconocido, crédito inexistente o falla de aplicación → `en_revision` con alerta (`pagos.pago_en_revision`). Un supervisor lo resuelve con `POST /pagos/{uuid}/aplicar` y puede asignar el crédito.
- Solo se rechaza por seguridad (permiso) o por datos ilegibles (monto float o con más de 2 decimales, fecha inválida).

Estados: `registrado → aplicado | aplicado_con_observacion | en_revision`; `en_revision → aplicado*`; `aplicado* → reversado`. El trigger `pagos_proteger` refuerza las transiciones y la inmutabilidad de importes, folio y orígenes.

## 2. Aplicación (ServicioPagos)
Todo ocurre en una sola transacción, con candados en este orden: crédito (FOR UPDATE) → pago → sesión de caja.
- `ServicioCredito::aplicarPago(origenTipo 'pago', origenUuid = pago.uuid, cuentaMedioPago)`. Créditos genera la póliza `pago.aplicado` con `@medio_pago`: la cuenta de efectivo de la caja, la cuenta contable de la cuenta bancaria o, en su defecto, `medios_pago.cuenta_contable` o `1.1.02`.
- Caja: `sesionParaOperar` + `registrarMovimiento(IngresoPago, origen pago)` con `ruta_id` y `cobertura_id`.
- `aplicaciones_pago`: solo los detalles del libro con efecto `pago` o `saldo_a_favor`. Los ajustes de liquidación no son dinero del pago. Cada fila guarda clase de transacción, tramo S/A/V, días vencidos, pago adelantado/excedente y gestores KPI.
- Si la aplicación falla, se revierte el savepoint y el pago queda `en_revision`. Los errores de concurrencia (40001/40P01) se propagan para que el llamador reintente; la operación es idempotente.
- Recibo: se crea en la misma transacción, con folio `recibo_pago` por sucursal y una fotografía inmutable en `recibos.datos`. El PDF se genera en la cola `documentos` (`GenerarPdfRecibo`) y se registra una sola vez (sha256).
- Extemporáneo (ADR 0005): el pago es extemporáneo si existe un corte de cobranza `cerrando/cerrado` con `fecha_corte >= fecha_valor`.

Puntos de entrada:
- `registrarPagoCaja`: ventanilla.
- `registrarPagoCampo`: gestor. Es el contrato que usa Sincronización y es idempotente por `origen_offline_uuid`.
  - Manejador offline `ManejadorPagoOffline` (tipo `pago`, etiquetado en AppServiceProvider): `origen_offline_uuid` =
    uuid de servidor de la operación, operador = usuario del dispositivo, `dispositivo_id`, `capturado_en` corregido y
    `fecha_valor` = fecha de captura en la zona de la empresa. Estado del pago → estado de la operación
    (`aplicado` → `aplicada`, `aplicado_con_observacion` → `aplicada_con_observacion`, `en_revision` → `en_revision`);
    referencias `pago_uuid, pago_folio, recibo_uuid, recibo_folio, folio_ticket`. Sin `pagos.pago.registrar_campo`
    la operación queda en revisión sin crear el pago. `folio_ticket` se registra como uso del folio del dispositivo
    (`usos_folio_dispositivo`, por `operacion_uuid_cliente`), en la columna `pagos.folio_ticket` (con
    `pagos.dispositivo_id`; también en la respuesta de la API del pago) y en el historial del pago.
  - Carga (detalle y tabla de resultados en [sincronizacion.md](sincronizacion.md#tipos-pago-y-desembolso_efectivo-para-desarrolladores-de-la-app)):

    ```json
    { "credito_uuid": "019…", "monto": "350.00", "medio": "efectivo", "referencia_externa": null,
      "folio_ticket": "T-ORI-0042-000123", "caja_uuid": null, "ruta_uuid": "019…", "cobertura_uuid": "019…",
      "latitud": 19.43, "longitud": -99.13, "precision_metros": 8 }
    ```

    `credito_uuid` o `numero_contrato` (uno obligatorio); `monto` cadena decimal (un float ⇒ operación registrada en
    revisión `carga_invalida`); el resto opcional.
- `registrarPagoBancario`: movimiento bancario por referencia (`GeneradorReferenciaPago`). Es idempotente por movimiento.
- `simular`: transacción revertida, sin persistir nada.

Idempotencia:
- HTTP: `Idempotency-Key`.
- Dominio: único parcial por `origen_offline_uuid`, por `movimiento_bancario_id` y por `(importacion_id, fila_importacion)`.

KPI (`AtribucionKpi`):
- `gestor_vigente` es el titular de la ruta (KPI de ruta).
- `gestor_operativo` es quien cobró; en una cobertura es el volante.

## 3. Eventos outbox
| Evento | Carga |
|---|---|
| `pagos.pago_registrado` | |
| `pagos.pago_aplicado` | Exactamente: `pago_uuid`, `credito_uuid`, `monto`, `fecha`, `cliente_persona_id`, `credito_folio`, `folio_recibo`, `recibo_uuid` |
| `pagos.pago_en_revision` | |
| `pagos.recibo_emitido` | |
| `pagos.reverso_solicitado` | |
| `pagos.pago_reversado` | |
| `pagos.reverso_caja_pendiente` | |

## 4. Reversos (autorización dual)
1. `solicitar` (`pagos.reverso.solicitar`).
2. `autorizar` por otra persona (`verificarAprobacion(pagos.reverso.autorizar, ámbito, monto)`). Esto ejecuta:
   - `ServicioCredito::reversarAplicacion`, que restaura exactamente la proyección y contabiliza `pago.reversado`.
   - El reverso del movimiento de caja si la sesión sigue abierta. Si no, se registra la observación `reverso_caja_pendiente` y una alerta.
   - Filas de aplicación negadas (clase REVERSO).
   - El pago pasa a `reversado`.
3. `rechazar` (`pagos.reverso.rechazar`): cancela la solicitud.

Un CHECK de PostgreSQL impide que el autorizador sea el mismo que el solicitante.

## 5. Importación de nómina
CSV o XLSX con las columnas `numero_contrato`, `monto` y `fecha` (`referencia` es opcional).
1. Vista previa con errores por fila.
2. Confirmación.
3. Lotes en la cola `pagos` con progreso (`procesadas / total_filas`).

Reglas:
- Re-subir el mismo archivo (sha256) devuelve la misma importación.
- Contrato desconocido → pago en revisión.
- Monto o fecha ilegible → la fila queda marcada y no genera pago.

## 6. Documentos (Browsershot, `resources/views/pdf/pagos`)
- **Recibo oficial**:
  - Marca (`marca.logo_data_uri`, `marca.color_primario`).
  - Importe con letra (`NumeroALetras`).
  - Desglose, saldos y próximo pago.
  - Operador.
  - QR SVG con URL firmada `api.v1.pagos.recibos.validar`.
  - Leyendas `pagos.recibo.leyendas`.
  - Marca de agua «REIMPRESIÓN n» (bitácora en `reimpresiones_recibo`).
- **Estado de cuenta**:
  - Periodo, condiciones y CAT.
  - Saldos por concepto.
  - Movimientos con saldo corrido.
  - Cuotas con días de atraso y próximos vencimientos.
  - Cuenta de depósito y referencia (Tesorería).
  - Leyendas UNE/CONDUSEF (`pagos.estado_cuenta.leyendas`, `pagos.une.datos`).
- **Historial de pagos**.

Generación:
- Síncrona, con caché por huella del contenido (`documentos_pago`).
- Lote ZIP en la cola `documentos` (`lotes_documentos_pago`).

## 7. Comprobante de ticket (ADR 0007)
- `GET /pagos/{uuid}/comprobante` devuelve `DatosComprobantePago::aArreglo()`, con las llaves de la lista blanca de variables del ticket.
- `POST /pagos/simular` devuelve la misma estructura con `simulacion = true`.

## 8. Integraciones
- **Tesorería**: `FuentePagosConciliables` (tipo `pago`, etiquetada en AppServiceProvider).
- **Escuchas**:
  - `RegistrarConciliacionPagos` (`tesoreria.movimiento_conciliado` / `conciliacion_deshecha`).
  - `RegistrarPagosReferenciados` (`tesoreria.estado_cuenta_importado`; se desactiva con `pagos.banco.registro_automatico = false`).
- **Reportes**:
  - `FuenteIngresosCobranzaLendusPagos` (B.2): una fila por pago o reverso × cuota × grupo (PRINCIPAL / MORATORIOS / seguro / EXCEDENTE). La aplicación a cuotas futuras va en «Pago adelantado». Extras: Gestor vigente, Gestor operativo, Cobertura, Canal, Folio pago.
  - Fuentes de corte de cobranza:
    - `FuenteCortePagos` (por `aplicado_en`).
    - `FuenteCorteAplicacionesPago`.
    - `FuenteCorteReversosPago`.
- **Inmutabilidad**: `aplicaciones_pago` usa `corelana_prohibir_modificacion_salvo_corte()`. Pagos y reversos tienen triggers propios de máquina de estados, que permiten asignar `corte_id` una sola vez.

## 9. API v1 (`/api/v1/pagos`)
Pagos:
- `GET /`, `GET /{uuid}`.
- `POST caja`, `POST campo`, `POST bancarios`, `POST simular`.
- `GET {uuid}/comprobante`, `POST {uuid}/aplicar`.

Reversos:
- `POST {uuid}/reversos`.
- `GET reversos`, `POST reversos/{uuid}/autorizar`, `POST reversos/{uuid}/rechazar`.

Recibos:
- `GET recibos/{uuid}`, `GET recibos/{uuid}/pdf`, `POST recibos/{uuid}/reimpresiones`.
- `GET validar-recibo/{empresa}/{recibo}` (firmada, pública).

Documentos:
- `GET creditos/{uuid}/estado-cuenta`, `GET creditos/{uuid}/historial`.
- `POST documentos/lotes`, `GET documentos/lotes/{uuid}`, `GET documentos/lotes/{uuid}/descargar`.

Importaciones:
- `POST importaciones`, `GET importaciones/{uuid}`, `POST importaciones/{uuid}/confirmar`.

Medios de pago:
- `GET medios`, `POST medios`, `PATCH medios/{uuid}`.

App del cliente (solo los créditos del propio usuario, que debe ser tipo cliente):
- `GET cliente/pagos`.
- `GET cliente/recibos/{uuid}`, `GET cliente/recibos/{uuid}/pdf`.
- `GET cliente/creditos/{uuid}/estado-cuenta`, `GET cliente/creditos/{uuid}/historial`.

Cada acción tiene su permiso en `app/Dominios/Pagos/Permisos.php`.
