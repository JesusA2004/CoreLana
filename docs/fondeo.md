# Fondeo: fuentes de fondeo de la cartera y pasivo con fondeadores

Dominio `app/Dominios/Fondeo` · migración `2026_01_20_000100_crear_tablas_fondeo.php` · API `routes/api/v1/fondeo.php` ·
pruebas `tests/Feature/Fondeo`, `tests/Unit/Fondeo`.

> **No confundir** con `fondeos` de Tesorería (traslado de efectivo de tesorería a sucursales/cajas). Aquí «fondeo» es
> quién financia la cartera (Lendus: columna **Fondo**) y el pasivo que la empresa tiene con ese fondeador.

## 1. Tablas

| Tabla | Propósito |
|---|---|
| `fuentes_fondeo` | Fondeador / fondo: `clave`, `tipo` (capital_propio, linea_bancaria, inversionista, programa_gubernamental, fideicomiso, otro), `estado` (activa ⇄ suspendida → cerrada), `moneda`, `persona_id` opcional. **Condiciones**: `tipo_tasa` (fija/variable + `tasa_referencia`), `tasa_pasiva_anual NUMERIC(20,12)`, `convencion_dias`, comisiones de apertura/disposición/no disposición (fracciones), `garantia_requerida`, `porcentaje_garantia_liquida`, `aforo`, `porcentaje_cartera_elegible`, `limite_exposicion`. **Criterios tipados**: `monto_minimo_credito`, `monto_maximo_credito`, `plazo_maximo_dias`, `prioridad`. |
| `productos_elegibles_fondeo` / `sucursales_elegibles_fondeo` | Listas de productos / sucursales admitidos (sin filas = todos). |
| `lineas_fondeo` | `monto_autorizado`, `monto_dispuesto` (acumulado), `monto_amortizado`, **`monto_disponible` columna GENERADA** (autorizado − dispuesto [+ amortizado si `revolvente`]), CHECK disponible ≥ 0, vigencia, estado. |
| `disposiciones_fondeo` | Drawdown: fecha, monto, comisión, tasa, método, frecuencia, plazo, convención, `saldo_capital`, `interes_devengado`, `interes_pagado`, `devengado_hasta`, estado vigente → liquidada (CHECK ⇔ saldo 0), cuenta bancaria (Tesorería) / cuenta contable del banco. |
| `cuotas_pasivo_fondeo` | Calendario del pasivo generado con `GeneradorTablaAmortizacion` (Motor). CHECK total = capital + interés y saldo_final = saldo_inicial − capital. |
| `pagos_pasivo` | Pagos al fondeador (capital, interés, parte del interés ya devengada, comisión). **Inmutable** (trigger). |
| `devengos_interes_pasivo` | Devengo por rango de días. **Inmutable**, único por (disposición, fecha_hasta). |
| `asignaciones_cartera_fondeo` | Crédito asignado (`asignado`) o cedido en garantía (`garantia`) a una fuente. `credito_id` con FK compuesta `(empresa_id, credito_id)` → `creditos` (la migración de Fondeo corre después de Créditos); índice único parcial: un crédito con a lo más UNA asignación activa. Instantáneas de producto/sucursal/cliente/monto para concentración. |

## 2. Servicios para otros dominios

```php
use App\Dominios\Fondeo\Datos\ContextoElegibilidad;
use App\Dominios\Fondeo\Servicios\AsignadorFuenteFondeo;

$ctx = new ContextoElegibilidad(productoId: $p, sucursalId: $s, monto: '25000.00', plazoDias: 180, moneda: 'MXN', fecha: '2026-03-01');
$elegibles = app(AsignadorFuenteFondeo::class)->fuentesElegibles($ctx);  // list<ResultadoElegibilidad>, por prioridad
$todas     = app(AsignadorFuenteFondeo::class)->evaluar($ctx);           // con motivos de rechazo
app(AsignadorFuenteFondeo::class)->asignar($creditoId, $fuente, $ctx);  // dentro de la transacción del llamador
app(AsignadorFuenteFondeo::class)->liberar($asignacion, 'Crédito liquidado');
app(AsignadorFuenteFondeo::class)->fuenteDeCredito($creditoId);          // «Fondo» del crédito para reportes
app(AsignadorFuenteFondeo::class)->concentracion();                      // list<ConcentracionFuente>
```

Criterios (todos): fuente activa, misma moneda, producto/sucursal en lista (vacía = todos), monto en [mín, máx],
plazo ≤ máximo, exposición + monto ≤ `limite_exposicion`, (exposición + monto) / (cartera asignada total + monto) ≤
`porcentaje_cartera_elegible`, y si la fuente genera pasivo, al menos una línea activa y vigente. Motivos estables:
`estado, moneda, producto, sucursal, monto_minimo, monto_maximo, plazo, limite_exposicion, porcentaje_cartera, sin_linea_vigente`.
`asignar()` bloquea la fila de la fuente (FOR UPDATE) para que dos asignaciones simultáneas no rebasen juntas los límites.

**Exposición** = Σ `monto_asignado` de asignaciones activas tipo `asignado` (instantánea; se sustituirá por el saldo vivo
cuando exista Créditos). **Concentración** = exposición / cartera asignada total (escala 6), con desglose por sucursal y
producto (por uuid). **Aforo**: cobertura = cartera en garantía / pasivo vigente, comparada con `aforo`.

`ServicioDisposiciones`: `calendario()`, `disponer(linea, datos)`, `devengar(disposicion, fecha)`, `devengarTodas(fecha)`,
`pagar(disposicion, datos)`. `ServicioFuentesFondeo`: `crear`, `actualizar`, `cambiarEstado`, `crearLinea`, `cambiarEstadoLinea`.

## 3. Reglas de dinero y concurrencia

- `disponer` bloquea la **línea** (FOR UPDATE) y valida el disponible después del bloqueo: dos disposiciones simultáneas
  se serializan; el CHECK de PostgreSQL es la garantía final (el disponible nunca es negativo).
- `pagar` bloquea línea → disposición (orden consistente). Antes devenga hasta la fecha del pago; el interés pagado se
  aplica primero contra el interés devengado pendiente (cancela pasivo) y el excedente va a gasto.
  El capital se aplica a las cuotas en orden; la línea revolvente recupera disponible.
- Devengo: saldo × tasa del periodo (`CalculadoraTasa`, convención real/360, real/365, 30E/360 o real/real), redondeo HalfUp a 2.
- Idempotencia: la API exige `Idempotency-Key` en altas de fuente/línea, disposiciones y pagos (`Idempotencia::ejecutar`).
- Auditoría y outbox en la misma transacción. Eventos: `fondeo.fuente_registrada|fuente_actualizada|fuente_estado_cambiado`,
  `fondeo.linea_registrada|linea_estado_cambiado`, `fondeo.disposicion_registrada`, `fondeo.interes_pasivo_devengado`,
  `fondeo.pago_pasivo_registrado`, `fondeo.cartera_asignada|cartera_liberada`.

## 4. Contabilidad (`InstalarReglasFondeo`, plantilla `es_plantilla = true`)

La plantilla base de Contabilidad no trae eventos de fondeo; `InstalarReglasFondeo::ejecutar()` (idempotente, también en
`POST /api/v1/fondeo/reglas-contables/instalar`) los inserta con los modelos públicos de Contabilidad:

| Evento | Póliza | Concepto: cargo / abono |
|---|---|---|
| `fondeo.disposicion` | ingreso | capital: @banco / 2.1.01[fuente_fondeo] · comision: 5.4.01 / @banco |
| `fondeo.pago_pasivo` | egreso | capital: 2.1.01[fuente_fondeo] / @banco · interes_devengado: 2.1.01[fuente_fondeo] / @banco · interes (no devengado): 5.4.01 / @banco · comision: 5.4.01 / @banco |
| `fondeo.interes_pasivo_devengado` | diario | interes: 5.4.01 / 2.1.01[fuente_fondeo] |

`@banco` = cuenta contable de la cuenta bancaria de Tesorería (`cuenta_bancaria_uuid`) o `cuenta_contable_banco` explícita.
Tercero del lado banco: `cuenta_bancaria` si se informa; si no, la fuente. **Validar con el contador**: interés devengado
dentro de 2.1.01 (no hay subcuenta de intereses por pagar en el catálogo base) y comisiones a 5.4.01.

## 5. API v1 (`/api/v1/fondeo`)

| Método y ruta | Permiso |
|---|---|
| `GET fuentes` (cursor) · `GET fuentes/{uuid}` | fuente.ver |
| `POST fuentes` (Idempotency-Key) · `PATCH fuentes/{uuid}` · `POST fuentes/{uuid}/estado` | fuente.crear · fuente.editar · fuente.cambiar_estado |
| `POST elegibilidad` | fuente.evaluar_elegibilidad (ámbito sucursal) |
| `GET exposicion` · `GET fuentes/{uuid}/exposicion` | exposicion.ver |
| `POST fuentes/{uuid}/lineas` (Idempotency-Key, por monto) · `GET lineas` · `GET lineas/{uuid}` · `POST lineas/{uuid}/estado` | linea.crear · linea.ver · linea.cambiar_estado |
| `POST lineas/{uuid}/disposiciones` (Idempotency-Key, por monto) · `GET disposiciones` · `GET disposiciones/{uuid}` (con calendario) · `POST disposiciones/simular` | disposicion.registrar · disposicion.ver |
| `POST disposiciones/{uuid}/pagos` (Idempotency-Key, por monto) · `GET disposiciones/{uuid}/pagos` | pago_pasivo.registrar · pago_pasivo.ver |
| `POST devengos` | devengo.ejecutar |
| `GET asignaciones` · `POST asignaciones/{uuid}/liberar` | asignacion.ver · asignacion.liberar (ámbito sucursal) |
| `POST reglas-contables/instalar` | reglas_contables.instalar |

`fondeo.asignacion.asignar` lo verifica el dominio que asigna (Créditos/Originación) hasta que exista un endpoint con `credito_uuid`.
Montos y tasas como cadenas (números JSON ⇒ 422). Errores de negocio `fondeo.<motivo>` (422/409/404).

## 6. Pendientes

- FK `asignaciones_cartera_fondeo.credito_id → creditos` (las pruebas de elegibilidad usan ids de crédito ficticios).
- Hecho: esta migración agrega las FK compuestas `solicitudes_credito`/`condiciones_aprobadas`/`creditos.fuente_fondeo_id → fuentes_fondeo`
  (patrón de FK hacia atrás). Originación expone `GET /api/v1/originacion/solicitudes/{uuid}/fuentes-fondeo`; Desembolsos asigna al activar.
- Exposición con saldo vivo del crédito (hoy instantánea al asignar).
- Multimoneda en pasivo (tipo de cambio por póliza), reverso de pagos de pasivo, comisión por no disposición periódica, tasa variable (revisión de tasa).
