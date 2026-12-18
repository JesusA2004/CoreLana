# Dominio Caja

Cajas y puntos de operación: sesiones de cajero, movimientos de efectivo y otros medios, arqueos,
cortes, cierre con diferencias, transferencias entre cajas y comprobantes. Código en
`app/Dominios/Caja`, migración `2026_01_11_000100_crear_tablas_caja.php`, API `routes/api/v1/caja.php`.

## Tablas

Todas llevan `empresa_id` (FK a empresas), `uuid` público, montos `NUMERIC(24,2)` y `timestamptz`.

| Tabla | Propósito | Notas |
|---|---|---|
| `denominaciones` | Billetes y monedas por moneda | `InstalarDenominacionesBase` (MXN) |
| `cajas` | Caja/punto de operación (tipo `boveda` = custodia) | `sucursal_id`, `nodo_operativo_id` (lo usa `ResolutorAmbito`), límites, `fondo_fijo`, `tolerancia_diferencia`, `cuenta_contable_efectivo` (1.1.01), `modalidad` fija/movil, `conserva_fondo_fijo` (false), `requiere_ciclo_diario` (true). Ciclo: `sesion_vigente_id`, `ultimo_evento_ciclo` (apertura/cierre), `ultimo_numero_ciclo`; trigger `cajas_validar_ciclo` |
| `asignaciones_caja` | Encargado (uno vigente, índice único parcial) y suplentes | historial inmutable (solo se cierra la vigencia); el encargado no cambia con la caja abierta (trigger) |
| `entregas_efectivo`, `entrega_denominaciones` | Entrega del efectivo de cierre a la coordinadora | `pendiente_recepcion → recibida \| rechazada`; CHECK `recibido_por <> entregado_por`; inmutable al recibir/rechazar (solo se registra una vez el destino del resguardo) |
| `dispositivos_caja` | Dispositivos autorizados por caja | aplica si `requiere_dispositivo_autorizado` |
| `sesiones_caja` | Sesión de cajero | `numero_ciclo` único y consecutivo por caja (trigger). Índices únicos parciales: una sesión viva por caja, una por usuario (si `exclusiva_usuario`). CHECKs: `cerrada` ⇒ `efectivo_final_cierre = efectivo_retenido`; trigger: al cerrar, saldo de efectivo = final y, si hubo efectivo entregado, entrega `recibida` |
| `historial_sesiones_caja` | Transiciones de estado | inmutable |
| `movimientos_caja` | Libro de caja; `ruta_id`/`cobertura_id` opcionales (dominio Rutas, sin FK) | **inmutable** (trigger `corelana_prohibir_modificacion`). Trigger `caja_validar_movimiento` exige sesión abierta/en_corte. Índice único por `(empresa, origen_tipo, origen_uuid, tipo)` |
| `arqueos_caja`, `arqueo_denominaciones` | Conteos (apertura, parcial, cierre) | inmutables |
| `cortes_caja` | Cortes parciales y final con totales congelados | inmutable |
| `diferencias_caja` | Sobrantes y faltantes con su flujo | `poliza_id` |
| `transferencias_caja` | Transferencia entre cajas en dos fases | |
| `comprobantes_caja`, `reimpresiones_comprobantes_caja` | Comprobantes (folio `comprobante_caja` por sucursal) y bitácora de reimpresiones | inmutables |

## Máquinas de estado

- Sesión: `abierta → en_corte → pendiente_entrega → cerrada`, `en_corte → cerrada` (sin efectivo por entregar o bóveda), `en_corte → abierta` (reanudar), `abierta → cancelada` (sin movimientos operativos y sin efectivo, salvo el fondo que la caja conserva). Una sesión cerrada nunca se reabre ni se vuelve a cerrar.
- Ciclo por caja (estricto): apertura → cierre → apertura → cierre. Segunda apertura: 409 `caja.sesion_ya_abierta`; con la anterior `pendiente_entrega`: 409 `caja.sesion_anterior_sin_cerrar`; segundo cierre: 409 `caja.sesion_ya_cerrada` (la misma `Idempotency-Key` devuelve la respuesta original). La cancelación cuenta como cierre.
- Entrega: `pendiente_recepcion → recibida | rechazada (motivo)`. Tras un rechazo el cajero registra una nueva (`POST sesiones/{s}/entregas`).
- Diferencia: `registrada → justificada → autorizada → contabilizada`. Quien autoriza no puede ser el responsable ni quien registró la diferencia.
- Transferencia: `enviada → recibida | rechazada`. Al rechazar se registra un reverso de la salida.

## Contrato público para otros dominios (Pagos, Desembolsos, Tesorería)

```php
new RegistroMovimientoCaja(
    string $sesionUuid,
    TipoMovimientoCaja $tipo,          // ingreso_pago | desembolso_efectivo | fondeo_entrada | remesa_salida | ingreso_otro | egreso_autorizado | retiro_autorizado | deposito_bancario
    BigNumber|int|string $monto,       // > 0, máximo 2 decimales; un float lanza InvalidArgumentException
    MedioCaja $medio,                  // efectivo | tarjeta | transferencia | cheque | ...
    User $usuario,
    ?string $origenTipo = null,        // obligatorio en pago/desembolso/fondeo/remesa
    ?string $origenUuid = null,        // uuid del hecho de origen (idempotencia)
    DateTimeInterface|string|null $fechaValor = null,
    ?string $concepto = null,
    ?User $autorizadoPor = null,       // egresos y retiros (supervisor distinto)
    ?string $cuentaContrapartida = null,
    ?string $moneda = null,
    array $metadatos = [],
    ?int $rutaId = null,               // ruta cobrada (dominio Rutas)
    ?int $coberturaId = null,          // cobertura de ruta del gestor volante
);

app(ServicioCaja::class)->registrarMovimiento($dto): MovimientoCaja;          // requiere DB::transaction abierta
app(ServicioCaja::class)->reversarMovimientoDeOrigen($origenTipo, $origenUuid, $tipo, $usuario, $motivo): MovimientoCaja;
app(ServicioCaja::class)->sesionAbiertaDeUsuario($usuario, ?$cajaUuid): ?SesionCaja;
app(ServicioCaja::class)->cajaOperativaDe($usuario): ?Caja;
app(ServicioCaja::class)->cajaDeRuta($rutaId): ?Caja;
```

- **Idempotencia:** mismo `(origen_tipo, origen_uuid, tipo)` con la misma sesión, monto y medio devuelve el movimiento existente. Si cambia alguno de esos datos responde 409 `caja.origen_duplicado`. Un índice único en BD lo respalda.
- **Orden de locks:** primero el agregado de quien llama (crédito o pago), después la sesión (`FOR UPDATE`). `cerrar()` toma el mismo lock, así que un pago concurrente queda en el corte o se rechaza con 409 `caja.sesion_no_abierta`.
- El efectivo nunca queda negativo (`caja.efectivo_insuficiente`). El límite de efectivo solo genera una alerta: outbox `caja.limite_efectivo_excedido` y `metadatos.alerta_limite_efectivo`.

## Cierre con entrega de efectivo (ninguna caja operativa queda con efectivo)

1. El cajero cuenta. Se retiene: todo en bóvedas/tesorería/principal; `fondo_fijo` si `conserva_fondo_fijo`; si no, 0. El resto se **entrega** a una coordinadora (`coordinadora_uuid`; `conteo_entrega` obligatorio si se conserva fondo). Sin coordinadora y con efectivo: 422 `caja.entrega_requerida`.
2. Coordinadora = usuario con `caja.entrega.recibir` en el ámbito de la caja, distinto del cajero (403 `caja.segregacion` / `caja.coordinadora_invalida`). La sesión queda `pendiente_entrega`.
3. Ella recibe con SU conteo (`Autorizador::verificarAprobacion`). En una sola transacción (candados: entrega → sesiones por id de caja ascendente → caja): `entrega_salida` en la sesión del cajero, `entrega_entrada` en la sesión abierta de su bóveda (encargada o suplente), póliza `caja.entrega_efectivo`, sesión `cerrada` con efectivo final 0 (o el fondo fijo). Un conteo distinto genera una diferencia de caja (`origen = entrega`) a cargo del cajero. La recepción repetida es idempotente.
4. Destino del resguardo: `entregas/{e}/depositar` (movimiento `deposito_bancario` en la bóveda con `origen_uuid` = entrega; outbox `caja.efectivo_depositado`) o `entregas/{e}/trasladar` (transferencia a otra caja). No existe un servicio público de remesas en Tesorería: Caja emite `caja.efectivo_resguardado` y `caja.efectivo_depositado` para que Tesorería concilie. Ambas exigen `caja.resguardo.destinar` en el ámbito de la bóveda (límite por el monto recibido) con segregación: quien entregó el efectivo no decide su destino (403); el servicio además exige `caja.boveda.depositar` / `caja.boveda.traspasar`.
5. Alerta: `corelana:caja:alertar-entregas` (programar cada 5 min) emite `caja.entrega_pendiente` (destinatarios: coordinadora, cajero, encargado) una vez por entrega pendiente más de N minutos (`configuraciones` clave `caja.entrega_alerta_minutos`, por omisión 30).
6. Comprobantes `entrega_efectivo` y `recepcion_entrega` (PDF con firmas Entregó / Recibió, monto y desglose).

## Operación continua (ADR 0006): un cobro nunca se rechaza por el estado de la caja

**Decisión: sesión de continuidad** (no partida "efectivo por aplicar"). Es una sesión real
(`es_continuidad = true`, `numero_ciclo` NULL, `sesion_origen_id` = la sesión normal en corte o
pendiente de entrega, si la había). Se eligió porque reutiliza todo lo existente sin un segundo
libro: saldo derivado de movimientos, contabilidad de Pagos/Desembolsos, conteo, entrega a la
coordinadora, comprobantes, diferencias y auditoría. Una partida aparte exigiría duplicar el
traslado a la siguiente sesión y su conciliación.

- `ingreso_pago` y `desembolso_efectivo` (`ServicioCaja::CONTINUABLES`) que llegan a una sesión en corte, pendiente de entrega, cerrada o de otra fecha operativa se registran en la sesión de continuidad ABIERTA de la caja (se crea si no existe; índice único: una abierta por caja). El movimiento lleva `metadatos.continuidad = true`.
- Cada registro emite `caja.cobro_en_continuidad` (destinatarios: supervisores y gerentes de sucursal con ámbito en la sucursal o la empresa, y el encargado). Abrirla emite `caja.sesion_continuidad_abierta`.
- `ServicioCaja::sesionParaOperar(usuario, ?cajaUuid, ?sucursalId)`: la sesión normal abierta del día o la de continuidad. Pagos/Desembolsos/Sincronización deben usarla para cobros de campo.
- **Caja provisional**: un usuario con `caja.efectivo.operar` pero sin caja asignada que cobra recibe una caja `es_provisional` (tipo gestor, móvil, encargado él mismo, sucursal de su asignación organizacional) y outbox `caja.caja_provisional_creada` para que el supervisor la regularice. Sin sucursal resoluble: 409 `caja.sin_sucursal` (la capa de sincronización retiene la operación en revisión).
- La continuidad se cierra con el flujo normal (conteo → entrega TOTAL a la coordinadora → recibida → cerrada). Ese es el "siguiente entrega" de su efectivo. No toca el ciclo estricto: el trigger `caja_validar_sesion_nueva` exime a las sesiones de continuidad (excepción documentada) y los índices "una viva por caja/usuario" solo cuentan sesiones normales. Doble apertura y doble cierre normales siguen siendo imposibles.
- Límites operativos (límite de efectivo, entrega pendiente demasiado tiempo, diferencias) solo alertan. En continuidad, un desembolso mayor al efectivo registrado se acepta con `alerta_efectivo_insuficiente` y outbox `caja.efectivo_insuficiente_continuidad`. En una sesión normal abierta se sigue rechazando: ahí el saldo es confiable.
- Siguen rechazando: seguridad (sin `caja.efectivo.operar`: 403; las operaciones offline las retiene Sincronización), movimientos administrativos (`ingreso_otro`, egresos, depósitos) en sesiones no abiertas, y la política de la caja (`permite_pagos`/`permite_desembolsos`).

## Bóvedas, encargados y efectivo por persona

- Bóveda = caja `tipo = boveda`: encargado + suplentes, límite de resguardo = `limite_efectivo` (alerta), saldo derivado de movimientos, arqueo de dos personas (quien cuenta + testigo, ambos `caja.boveda.arquear`). Traspasos bóveda→caja (transferencias, exige `caja.boveda.traspasar`), caja→bóveda (entregas), bóveda→banco (depósito, exige `caja.boveda.depositar`).
- Solo el encargado vigente o un suplente abren la caja (403 `caja.no_encargado`).
- `caja.efectivo.operar` es obligatorio para abrir caja y registrar movimientos en efectivo (cajero, coordinador_caja, gestor, gestor_volante). Los roles administrativos no lo tienen y no necesitan caja.
- `ServicioCaja::cajaOperativaDe(User)`: caja propia activa (encargado; si no, suplente; excluye custodia). Lo que cobra un gestor volante (0–3 por sucursal) entra a SU caja con `rutaId`/`coberturaId` en el DTO. `cajaDeRuta(rutaId)` lee `rutas.caja_id` cuando el dominio Rutas agregue la columna.
- `requiere_ciclo_diario`: una sesión de una fecha operativa anterior no admite movimientos (409 `caja.ciclo_diario_vencido`).

## Responsabilidad contable (sin doble contabilización)

| Movimiento | Quién contabiliza | Evento / regla |
|---|---|---|
| `ingreso_pago` | Pagos (medio de pago = cuenta de la caja, tercero `caja`) | — |
| `desembolso_efectivo` | Desembolsos | — |
| `fondeo_entrada`, `remesa_salida` | Tesorería (`tesoreria.fondeo_*`, `remesa_*`) | — |
| `fondo_inicial` | Nadie (continuidad del efectivo) | — |
| `ingreso_otro` | Caja | `caja.ingreso_otro`* |
| `egreso_autorizado`, `retiro_autorizado` | Caja | `caja.egreso_autorizado`* |
| `deposito_bancario` | Caja | `caja.deposito_bancario`* |
| transferencia (al recibirse) | Caja | `caja.transferencia`* |
| entrega recibida (caja → bóveda) | Caja | `caja.entrega_efectivo`* |
| diferencia (al autorizarse) | Caja | `caja.diferencia` (plantilla base) |
| reverso de un movimiento de Caja | Caja | `MotorContabilizacion::reversarPorOrigen` |
| `ajuste_*`, `reverso` de otros dominios | Nadie (lo contabiliza el dominio de origen) | — |

\* Reglas que no trae la plantilla base de Contabilidad. Las crea `Acciones/InstalarReglasContablesCaja` usando los modelos públicos `ReglaContabilizacion`/`LineaReglaContabilizacion`; es idempotente:
- `caja.ingreso_otro`: cargo @caja[caja], abono @contrapartida
- `caja.egreso_autorizado`: cargo @contrapartida, abono @caja[caja]
- `caja.deposito_bancario`: cargo @contrapartida[cuenta_bancaria], abono @caja[caja]
- `caja.transferencia`: cargo @caja_destino[caja_destino], abono @caja_origen[caja_origen]
- `caja.entrega_efectivo`: cargo @boveda[boveda], abono @caja[caja]

## API v1 (`/api/v1/caja`, Sanctum + contexto de empresa)

Las operaciones de dinero exigen `Idempotency-Key`; sin ella responden 428. Las autorizaciones de supervisor llegan en el encabezado `X-Autorizacion-Supervisor`, que contiene el token Sanctum del supervisor (de la misma empresa, vigente). Los montos van como cadena; un número JSON se rechaza con 422.

- `cajas` (CRUD, `estado`, `dispositivos`); `denominaciones` (`?caja_uuid=` para usuarios con ámbito), `denominaciones/instalar-base`
- `cajas/{caja}/sesiones` (abrir); `sesiones`, `sesiones/{s}` (saldos, cortes, arqueos), `…/movimientos`, `…/comprobantes`
- `sesiones/{s}/ingresos|egresos|transferencias|arqueos|cortes-parciales|diferencias|iniciar-corte|reanudar|cerrar|cancelar`
- `movimientos/{m}/reversar`; `transferencias`, `transferencias/{t}/recibir|rechazar`
- `diferencias`, `diferencias/{d}/justificar|autorizar`
- `entregas` (bandeja; por omisión las pendientes del usuario; paginación por cursor: `?por_pagina=` ≤ 200, `?cursor=<siguiente>`, respuesta estándar `{data, meta: {siguiente, anterior, por_pagina, hay_mas}}` + `siguiente` en la raíz por compatibilidad, sin total), `entregas/{e}`, `…/recibir|rechazar|depositar|trasladar|pdf`, `entregas/exportar` (CSV); `sesiones/{s}/entregas`. `cerrar` acepta `coordinadora_uuid` y `conteo_entrega`
- Entrega: además de `entregado_por_uuid`/`recibido_por_uuid` trae `entregado_por_nombre`, `recibido_por_nombre` y `caja_codigo`.
- `cajas/{c}/coordinadoras`: usuarias seleccionables al cerrar (con `caja.entrega.recibir` en el ámbito de la caja, asignación vigente que cubre su sucursal, no bloqueadas, distintas de quien consulta) con sus bóvedas; lo consulta quien tiene `caja.sesion.cerrar` o `caja.entrega.registrar` en la caja.
- Caja: `efectivo_por_aplicar` (Σ efectivo de sus sesiones de continuidad vivas, `ServicioCaja::efectivoPorAplicar`), `sesiones_continuidad_uuids`, `tiene_efectivo_por_aplicar`. Sesión: `es_continuidad`, `sesion_origen_uuid`.
- `cajas/{caja}/asignaciones` (GET/POST), `asignaciones/{a}/finalizar`, `mi-caja`; `bovedas` (con saldo y `excede_limite`), `bovedas/exportar`
- `comprobantes/{c}`, `comprobantes/{c}/pdf`, `comprobantes/{c}/reimprimir` (`formato=pdf` devuelve el PDF con la leyenda "REIMPRESIÓN n")

El ámbito se evalúa con `Caja::ambito()` (empresa, sucursal, nodo, caja). Los listados de sesiones, transferencias y diferencias sin `caja_uuid` exigen el permiso a nivel empresa. Permisos: `app/Dominios/Caja/Permisos.php`.

## Pendientes conocidos

- `sesiones_caja.corte_id` es un marcador para el futuro dominio de cortes operativos; todavía no tiene FK.
- `caja.diferencia` (plantilla) usa la cuenta fija 1.1.01. Las cajas con otra `cuenta_contable_efectivo` necesitan ajustar esa plantilla.
- El tercero `colaborador` de un faltante es el usuario (id/uuid), hasta que exista el catálogo de colaboradores.
- La doble autorización de egresos la decide la política de Seguridad (`dual`).
- Las 5 reglas propias deben validarse con contabilidad.
- Remesa/depósito: sin servicio público de Tesorería; integración por outbox (`caja.efectivo_resguardado`, `caja.efectivo_depositado`).
- `rutas.caja_id` lo agregará el dominio Rutas; mientras tanto `cajaDeRuta()` devuelve null.
