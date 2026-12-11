# Dominio Tesorería

Código: `app/Dominios/Tesoreria`. API: `routes/api/v1/tesoreria.php` (`/api/v1/tesoreria`, `auth:sanctum` + contexto de empresa).
Migraciones: `2026_01_07_000100..000300`. Pruebas: `tests/Feature/Tesoreria`, `tests/Unit/Tesoreria`.

## Tablas

| Tabla | Notas |
|---|---|
| `configuraciones_tesoreria` | Una por empresa: prefijo/longitud de referencias, umbrales de autorización dual (fondeo/remesa), tolerancia de días de conciliación. |
| `bancos` | Catálogo por empresa (clave Banxico de 3 dígitos). `POST bancos/instalar-catalogo` carga 17 bancos y es idempotente. |
| `cuentas_bancarias` | Número y CLABE **cifrados** (`encrypted`), más hash HMAC (sal por empresa) para unicidad y búsqueda, más últimos 4 para mostrar. La CLABE se valida con dígito de control 3-7-1 y con el prefijo del banco. **El saldo no se guarda**: saldo = `saldo_apertura` + Σ(abono − cargo). Las credenciales de integración van cifradas; nunca se aceptan contraseñas de banca en línea. |
| `cuentas_deposito_clientes` | Cuenta que ve el cliente, versionada por ámbito (empresa, región, producto, sucursal, producto+sucursal) y vigencia en `timestamptz` (fin exclusivo). Las versiones solo se cierran, nunca se editan (trigger). |
| `referencias_pago` | Referencia por crédito (u otro referenciable): prefijo + secuencia + ISO 7064 MOD 97-10. Única por empresa. |
| `layouts_estado_cuenta` | Layouts CSV/XLSX: mapeo de columnas, formato de fecha, separadores, filas de encabezado. |
| `estados_cuenta_bancarios` | Un registro por archivo importado (hash del archivo, reporte de validación, saldos). |
| `movimientos_bancarios` | **Inmutables** (`corelana_prohibir_modificacion`). Dedupe con `UNIQUE(cuenta, hash_linea)`. Las correcciones se hacen con reverso. |
| `conciliaciones_bancarias`, `partidas_conciliacion` | Grupos N:M de movimientos contra operaciones. Una excepción es una fila. Deshacer desactiva las partidas (`activa` true→false); nunca se borran. |
| `fondeos`, `remesas`, `historial_traslados_tesoreria` | Máquina de estados, segregación y autorización dual, reforzadas además con CHECK en la BD. El historial es inmutable. |

## Contratos públicos para otros dominios

- **`ResolutorCuentaDeposito`**
  - `paraCredito(int $creditoId, ?instante)` y `paraContexto(?sucursalId, ?productoId, ?instante)` devuelven `CuentaDepositoResuelta` (`aArreglo(bool $completa)`), o null si no hay cuenta.
  - Elige el ámbito más específico; un empate es imposible por índice.
  - No usa caché: un cambio aplica en el instante.
  - Créditos debe enlazar `Contratos\ContextoCreditoDeposito`, que devuelve `sucursal_id`, `producto_id` y `credito_uuid`. Hoy está enlazado a un nulo.
- **`GeneradorReferenciaPago`**
  - `generar(tipo, id, ?uuid)` es idempotente por agregado.
  - También ofrece `vigente`, `buscar`, `esValida`, `analizar` y `revocar`.
- **Conciliación**
  - Pagos y Caja implementan `Contratos\FuenteOperacionesConciliables` y la etiquetan con `FuenteOperacionesConciliables::ETIQUETA`. Deben exponer las operaciones que afectan una cuenta bancaria: uuid, sentido, monto, fecha y referencia.
  - `ConciliadorBancario::conciliacionDeOperacion(tipo, uuid)` indica si una operación ya está conciliada.
  - Eventos: `tesoreria.movimiento_conciliado` y `tesoreria.conciliacion_deshecha`. Ambos incluyen los uuid de las operaciones.
- **Flujo proyectado**: `Contratos\FuenteFlujoProyectado` con la etiqueta `tesoreria.fuentes_flujo`. Cartera debe aportar su calendario de cobros.

## Conciliación automática

Las reglas se aplican en este orden:

1. **Referencia normalizada exacta**, buscando ±45 días.
   - 1:1 si coinciden referencia y monto.
   - 1:N y N:1 si las sumas cuadran.
   - En cualquier otro caso queda **excepción**.
2. **Monto exacto + fecha** dentro de ± `tolerancia_dias_conciliacion`. Concilia solo si hay unicidad mutua; si no, queda **excepción**.

Nunca se elige en silencio. Para conciliar manualmente se usan `POST conciliaciones/manual` (el permiso `tesoreria.conciliacion.conciliar_manual`) y `POST conciliaciones/{uuid}/deshacer`. Ambas operaciones quedan auditadas.

## Importación de estados de cuenta

- `POST estados-cuenta` (multipart + `Idempotency-Key`). Si el mismo archivo ya fue importado, devuelve el registro existente.
- Hay dos pasadas:
  1. Validación. Cualquier error rechaza el archivo completo; se reporta línea por línea y no se importa nada.
  2. Inserción por bloques de 500 con `insertOrIgnore`.
- Los saldos inicial y final declarados (o deducidos de la columna saldo) deben cuadrar.

## Fondeos y remesas

- Flujo de estados: `solicitado → autorizado → enviado → recibido`, más `rechazado` y `cancelado` antes del envío.
- **Autorización dual**: aplica si el monto es ≥ al umbral, y deben ser dos personas distintas.
- **Segregación**:
  - Quien solicita no autoriza.
  - Quien envía no confirma la recepción.
- Todas las acciones exigen `Idempotency-Key` y usan `lockForUpdate`.
- Eventos de fondeo: `tesoreria.fondeo_{solicitado,autorizado,enviado,recibido,rechazado,cancelado}`.
- Eventos de remesa: `tesoreria.remesa_{registrada,autorizada,enviada,confirmada,rechazada,cancelada}`.

## Contabilidad

`ContabilizadorTesoreria` arma un `EventoContable` y lo pasa a `MotorContabilizacion` dentro de la misma transacción.

- **Formato del evento**:
  - Concepto: `importe`.
  - Variables: `banco_origen`, `banco_destino` y `destino`; toman el código de la `cuenta_contable` de la cuenta bancaria.
  - Terceros: `principal`, `cuenta_bancaria`, `caja` y `sucursal`.
- **Si no existe regla**: se registra el evento outbox `tesoreria.contabilizacion_pendiente` con el evento completo, para reprocesarlo después.

**Reglas que debe agregar Contabilidad** en `InstalarCatalogoBase::REGLAS`:

| Evento | Póliza | Cargo | Abono |
|---|---|---|---|
| `tesoreria.fondeo_enviado` | egreso | 1.1.03 Efectivo en tránsito | `@banco_origen` |
| `tesoreria.fondeo_recibido` | diario | `@destino` (respaldo 1.1.01 Caja) | 1.1.03 |
| `tesoreria.remesa_enviada` | diario | 1.1.03 | 1.1.01 Caja |
| `tesoreria.remesa_confirmada` | ingreso | `@banco_destino` | 1.1.03 |

## Endpoint planeado para la app del cliente

Pendiente: lo implementará el dominio App cliente usando `ResolutorCuentaDeposito::paraCredito`.

- **Ruta**: `GET /api/v1/app-cliente/creditos/{credito_uuid}/cuenta-deposito`
- **Autenticación**: cliente dueño del crédito.
- **Respuesta 200**:

  ```json
  {"data": {"banco": "BBVA", "clabe": "012180001234567899", "beneficiario": "...", "convenio": null,
            "instrucciones": "...", "referencia_pago": "00010000000146", "vigente_desde": "..."}}
  ```

- **Respuesta 404**: `tesoreria.sin_cuenta_deposito`.
- **Caché**: se envía `Cache-Control: no-store, private`. La app no debe cachear la respuesta, porque un cambio de cuenta aplica de inmediato.
