# Desembolsos

Dominio dueño de `solicitudes_desembolso`, `descuentos_desembolso`, `historial_estado_solicitud_desembolso`,
`autorizaciones_desembolso`, `desembolsos`, `liquidaciones_desembolso`, `lotes_dispersion`, `intentos_desembolso`,
`conciliaciones_desembolso` y `recepciones_desembolso_campo` (migración `2026_01_10_000100`).
Código en `app/Dominios/Desembolsos`, API en `routes/api/v1/desembolsos.php`, PDFs en `resources/views/pdf/desembolsos`.

## 1. Flujo

1. **Originación → solicitud.** El escucha `CrearSolicitudDesdeOriginacion` consume el evento de crédito creado
   (pendiente de desembolso) y crea la solicitud de forma idempotente (una por crédito). Los conceptos del producto
   marcados `descontado_desembolso` (comisión de apertura, seguros, cargos iniciales, con su IVA) se copian como
   descuentos (`CalculadoraDescuentos`). `neto_a_entregar = monto − total_descuentos ≥ 0`, reforzado con CHECK y con
   un trigger diferido que exige `Σ descuentos = total_descuentos`.
2. **Ajustes.** Descuentos manuales (garantía líquida, otros, liquidación de crédito anterior), datos de entrega
   (método, caja, cuenta bancaria, CLABE del beneficiario cifrada + hash + últimos 4).
3. **Autorización.** `Autorizador::verificarAprobacion` con límite por monto (`desembolsos.solicitud.autorizar`),
   segregación (quien solicitó no autoriza) y autorización dual desde el monto configurado en
   `configuraciones['desembolsos.autorizacion_dual_desde']` (dos votos distintos por ronda). Se verifican los
   bloqueos vigentes de la persona.
4. **Ejecución** (los bloqueos se vuelven a verificar; un rechazo se registra en el historial con `momento = ejecucion`
   antes de lanzar el error):
   - **Efectivo**: `ServicioDesembolsos::ejecutarEfectivo` → `ServicioCaja::registrarMovimiento(desembolso_efectivo)`.
     Si la caja no tiene efectivo suficiente la solicitud queda `en_proceso` con observación (no se pierde).
   - **SPEI**: `ServicioDispersion::ejecutarSpei` en tres pasos: (a) transacción que crea el intento `enviado`;
     (b) llamada al `ProveedorDispersion` **fuera** de toda transacción; (c) transacción que registra la respuesta
     (exitoso → aplica; rechazado → `fallida`; pendiente → `en_proceso`). Una repetición consulta al banco antes de
     reenviar. `reintentar` crea un intento nuevo; un intento vivo por solicitud (índice único parcial).
   - **Layout bancario**: `exportarLayout` genera CSV/TXT (`empresas/{uuid}/desembolsos/layouts/…`, hash SHA-256)
     e intentos `pendiente_confirmacion`; `importarConfirmacion` aplica el archivo del banco
     (`referencia, estado, clave_rastreo, fecha, motivo`).
   - **Cheque / orden de pago**: `ejecutarDocumento` con la referencia del documento.
   - **Campo (ADR 0006)**: `ServicioDesembolsoCampo::registrarDesembolsoCampo` (para Sincronización):
     persiste primero (`INSERT … ON CONFLICT` por `uuid_operacion`), luego valida. Lo que no cuadra
     (monto distinto, solicitud inexistente o ya ejecutada, bloqueo, caja) queda `en_revision` con alerta
     (`desembolsos.entrega_campo_en_revision`); nunca se descarta.
     Manejador offline `ManejadorDesembolsoOffline` (tipo `desembolso_efectivo`, etiquetado en AppServiceProvider):
     `uuid_operacion` = uuid de servidor de la operación, gestor = usuario del dispositivo, fecha de entrega = fecha
     de captura (corregida) en la zona de la empresa; ruta/cobertura por uuid; metadatos sin PII (dispositivo,
     `operacion_uuid_cliente`, GPS, `folio_ticket`). Recepción `aplicada` / `aplicada_con_observacion` /
     `en_revision` → mismo estado de la operación, referencias `recepcion_uuid, desembolso_uuid, credito_uuid`.
     Carga (ver [sincronizacion.md](sincronizacion.md#tipos-pago-y-desembolso_efectivo-para-desarrolladores-de-la-app)):

     ```json
     { "solicitud_desembolso_uuid": "019…", "monto": "9650.00", "caja_uuid": null, "ruta_uuid": null,
       "cobertura_uuid": null, "folio_ticket": null, "latitud": 19.4, "longitud": -99.1, "precision_metros": 10 }
     ```

     `monto` = neto a entregar, como cadena decimal (un float ⇒ operación registrada en revisión `carga_invalida`).
     Una solicitud no autorizada, ya ejecutada o con persona bloqueada nunca se ejecuta desde campo: queda en revisión.
5. **Aplicación** (núcleo común, una transacción): lock `solicitud → créditos (id asc) → caja`; valida que la
   liquidación cotizada siga vigente (si no: `liquidacion_desactualizada`, se recotiza con nueva ronda);
   `ServicioCredito::activar` con la **fecha real** (el calendario se genera desde ella); liquidación de créditos
   anteriores con pago clase `DESCUENTO` a la cuenta puente; fondeo; póliza `desembolso.ejecutado`; registro
   inmutable en `desembolsos` (folio `DS`); outbox `desembolsos.desembolso_ejecutado` y
   `desembolsos.credito_liquidado_por_renovacion`.

**Reestructuras** (`ConsultaLiquidacionesRenovacion`): si la renovación/refinanciamiento/unificación se aplicó en
Reestructuras, sus créditos a liquidar entran como descuentos `liquidacion_credito` con `origen = reestructura`
(en el alta de la solicitud o por el escucha `IncorporarLiquidacionesReestructura` del evento
`reestructuras.liquidacion_pendiente`; solo en `pendiente`, si no deja observación). Al ejecutar, dentro de la
misma transacción, se llama `registrarLiquidacion(anterior, nuevo, monto, movimientoUuid)` por cada relación.

Toda ejecución usa `Idempotencia::ejecutar` (cabecera `Idempotency-Key`) y además es idempotente por solicitud
(`UNIQUE(solicitud_desembolso_id)` en `desembolsos`).

## 2. Máquina de estados

```
pendiente → autorizada → en_proceso → ejecutada
                                  └→ fallida → reintentada → en_proceso …
autorizada | fallida | reintentada → pendiente   (recotización)
todo estado no final → cancelada (en_proceso solo sin envío vivo)
```
Reforzada por el enum `EstadoSolicitudDesembolso` y el trigger `solicitudes_desembolso_validar`; cada transición
escribe historial, auditoría y outbox `desembolsos.solicitud_<estado>`.

## 3. Contabilidad

Regla `desembolso.ejecutado` (instalada por Contabilidad y completada por `InstalarReglasContablesDesembolsos`):
cartera (1.2.01) al cargo por el capital; medio de pago (caja 1.1.01 o bancos 1.1.02) al abono por el monto del
crédito y al cargo por los descuentos retenidos; cada descuento a su cuenta (comisión 2.4.01, seguro 2.3.01,
cargo inicial 4.2.02, IVA 2.2.01, garantía/otros/liquidación 2.3.05). Si falta la regla el desembolso no se
detiene: queda `contabilizacion = pendiente` con evento outbox.

## 4. Reportes e integraciones

- **Colocación compatible Lendus**: `FuenteColocacionDesembolsos` implementa `FuenteColocacionLendus`
  (73 columnas + fecha valor/registro, extemporáneo, UUIDs); enmascara PII sin permiso.
- **Cortes (ADR 0005)**: `Reportes\FuenteCorteDesembolsos` asigna `desembolsos.corte_id` (trigger
  `corelana_prohibir_modificacion_salvo_corte`).
- **Conciliación bancaria**: `FuenteDesembolsosConciliables` (tipo `desembolso`) y el escucha
  `RegistrarConciliacionDesembolsos` (`conciliaciones_desembolso`, activa → deshecha).
- **PDF**: comprobante (importe con letra, `Pagos\NumeroALetras`) y tabla de amortización definitiva
  (`GeneradorDocumentosDesembolso`, un documento por tipo).

## 5. API v1 (`/api/v1/desembolsos`)

Solicitudes: `GET/POST solicitudes`, `GET solicitudes/{uuid}`, `PATCH …/entrega`, `POST|DELETE …/descuentos`,
`POST …/autorizar|recotizar|cancelar|ejecutar-efectivo|ejecutar-spei|ejecutar-documento|reintentar|reaplicar`.
Dispersión: `POST intentos/{uuid}/confirmar|consultar`, `POST layouts`, `GET layouts/{uuid}/descargar`,
`POST confirmaciones`. Otros: `GET|POST campo`, `POST colocacion/exportar`, `POST reglas-contables/instalar`,
`GET {uuid}`, `GET {uuid}/comprobante[.pdf]`, `GET {uuid}/tabla-amortizacion.pdf`.
Montos siempre como cadena decimal (un número JSON se rechaza con 422). Permisos en `Permisos.php`
(`desembolsos.<recurso>.<accion>`, uno por acción).

## 6. Simulador SPEI (pruebas y sandbox)

Por centavos del neto: `.13` rechaza el primer intento, `.14` rechaza siempre, `.99` queda en tránsito, CLABE
inválida rechaza; el resto liquida con clave de rastreo determinista. Un adaptador real se enlaza en
`ProveedorDesembolsos` sobre `Contratos\ProveedorDispersion`.
