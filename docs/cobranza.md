# Cobranza

Dominio `app/Dominios/Cobranza`. Migraciones `2026_01_13_0005xx–0007xx`. API `routes/api/v1/cobranza.php`.
Pruebas `tests/Feature/Cobranza`, `tests/Unit/Cobranza`. Tablas que usa pero que son de otros dominios (no se
duplican): `asignaciones_cartera` y `movimientos_credito` (Créditos), `aplicaciones_pago` y `pagos` (Pagos),
`rutas`, `coberturas_ruta`, `puntos_ruta` y `visitas_campo` (Rutas).

## 1. Tablas

| Tabla | Contenido | Mutabilidad |
|---|---|---|
| `resultados_gestion` | Catálogo de resultados por empresa (contactado, promesa, pago, no_localizado, negativa, domicilio_incorrecto, recado, fallecido, otro). Se instala solo la primera vez que se usa. | Editable y auditado. `otro` no se desactiva. |
| `gestiones_cobranza` | Bitácora: crédito, persona, gestor, sucursal, ruta, cobertura de volante, canal (visita, llamada, whatsapp_manual, sms, correo, oficina), resultado, comentario, `geography(Point)` con precisión, visita de Rutas, `fecha_gestion`, offline, `uuid_cliente` único, siguiente acción con fecha. | Inmutable (trigger) |
| `promesas_pago` + `historial_promesas_pago` | Monto, fecha de registro, fecha de compromiso, días de tolerancia (copiados al registrar), estado, monto pagado. | Lo pactado no cambia. Un estado final no cambia (trigger). |
| `convenios_pago` + `pagos_convenio` + `historial_convenios_pago` | Calendario acordado (fecha y monto por pago), folio `CNV-000001`, quién creó, quién autorizó (≠ quien creó), PDF, liga a reestructura. | Los términos no cambian. Las transiciones las valida un trigger. |
| `periodos_cobranza` | Rango `[desde, hasta]` (puede ligarse a `periodos_reporte`). Estados abierto → cerrado. | Solo se puede cerrar. Un periodo cerrado no cambia. |
| `metas_cobranza_detalle` / `metas_cobranza` | Foto de la meta al abrir el periodo, por cuota y por gestor, ruta y sucursal. | Inmutable |
| `resultados_efectividad` | Foto de la efectividad al cerrar el periodo. | Inmutable |
| `asignaciones_tarea_cobranza` | Cuentas que el gerente asigna a un volante, con vigencia, cobertura y reflejo en `asignaciones_cartera` (rol `volante_temporal`). | Solo se puede revocar o vencer. |
| `alertas_cobranza` | `promesa_incumplida`, `convenio_roto`, `tramo_mora`, `sin_gestiones`. `clave_unica` por empresa: una alerta por hecho aunque el proceso corra varias veces. | Inmutable |

## 2. Gestiones y promesas

- **Gestión** (`ServicioGestiones`):
  - Es idempotente por `uuid_cliente`.
  - En línea, un resultado desconocido devuelve 422. Offline se guarda como `otro` con observación (ADR 0006).
  - Se atribuye al gestor que la registró, a la ruta del crédito y a la cobertura de volante vigente.
  - Puede traer una promesa: se registra en la misma transacción con un uuid derivado, para que sea idempotente.
- **Promesa** (`ServicioPromesas`):
  - Solo hay una pendiente por crédito. Una promesa nueva cancela la anterior con la observación `promesa_reemplazada`.
  - `fecha_limite = fecha_compromiso + dias_tolerancia`. La tolerancia sale de `cobranza.promesas.dias_tolerancia` y vale 1 por omisión.
- **Evaluación** (`EvaluadorCumplimiento`):
  - Lo pagado se calcula con la fuente de verdad de Créditos: Σ `movimientos_credito.monto` con tipo `pago`, clase PAGO, `fecha_valor ∈ [fecha_registro, fecha_limite]` y sin reverso.
  - Si lo pagado ≥ monto, la promesa queda `cumplida` en cuanto ocurre.
  - Si pasa la fecha límite con 0 < pagado < monto, queda `parcial`. Si no se pagó nada, queda `incumplida`. Ambos casos generan alerta.
  - Se dispara con estos eventos: `creditos.pago_aplicado_credito`, `creditos.aplicacion_reversada`, `pagos.pago_aplicado` y `pagos.pago_reversado`. Lo hace la escucha `EvaluarCumplimientoPorPago`, una vez por evento.
  - También corre en el proceso diario. Como reevalúa contra los pagos reales, recibir dos eventos del mismo pago no duplica lo pagado.
- **Recordatorio al cliente**:
  - Se envía `cobranza.promesas.dias_recordatorio` días antes del compromiso, una sola vez por promesa.
  - Se emite el evento outbox `cobranza.recordatorio_promesa`. `NotificarCobranza` lo entrega como push y correo a la persona, con categoría `recordatorio_pago`.

## 3. Convenios

- **Flujo**:
  1. `crear` deja el convenio en `pendiente_autorizacion`.
  2. `autorizar` lo pasa a `vigente` y genera el PDF.
  3. La evaluación lo deja `cumplido` o `roto`.
  4. Desde pendiente o vigente también se puede cancelar o escalar a reestructura (se guarda `solicitud_reestructura_uuid`).
- **Autorización**: `Autorizador::verificarAprobacion(autoriza, creador, cobranza.convenio.autorizar, sucursal, monto_total)`. Verifica el permiso, el ámbito, el límite por monto y que nadie autorice lo propio.
- **PDF**: lo genera `AlmacenDocumentos` con la vista `cobranza::convenio` (`app/Dominios/Cobranza/Vistas`), usando el layout de marca `pdf.layouts.documento`. Es idempotente: reutiliza el documento registrado.
- **Cumplimiento acumulado**: el pago *i* está cubierto si Σ pagado desde `fecha_inicio` ≥ Σ montos 1..*i*. Con tolerancia `cobranza.convenios.dias_tolerancia` (2 por omisión):
  - Un pago no cubierto después de su `fecha + tolerancia` queda incumplido y el convenio pasa a `roto`, con alerta.
  - Cuando todos los pagos están cubiertos, el convenio pasa a `cumplido`.
- El convenio no modifica el crédito. La reestructura formal pertenece al dominio Reestructuras.

## 4. Cola de cobranza ("cobros de hoy")

- **Cartera de un gestor** (`CarteraGestor`). Si un crédito llega por más de un origen, gana el primero de esta lista:
  1. titular en `asignaciones_cartera`, excepto rutas donde está suspendido por una cobertura de ausencia;
  2. `cobertura`: toda la ruta cubierta, solo si `cobranza.cola.volante_ve_ruta_completa` = true (por omisión false);
  3. `tarea`: cuentas asignadas por el gerente (`asignaciones_tarea_cobranza` vigente, con su cobertura vigente).
- **Cuándo entra un crédito a la cola**: tiene saldo vencido o que vence hoy, o una promesa pendiente con compromiso ≤ hoy, o una siguiente acción con fecha ≤ hoy.
- **Datos que se calculan**:
  - `dias_atraso` = hoy − vencimiento de la cuota vigente impaga más antigua.
  - `monto_exigible` = vencido + hoy (Σ saldo de conceptos).

```
puntaje = peso_dias_atraso × min(dias, tope_dias_atraso) + peso_monto_exigible × exigible/100
        + peso_promesa_hoy [promesa vence hoy] + peso_cuota_hoy [cuota vence hoy]
        + peso_sin_gestion [sin gestión en dias_sin_gestion días] + peso_siguiente_accion [acción ≤ hoy]
```
- El puntaje se redondea a 2 decimales (HalfUp).
- **Orden**: puntaje descendente, luego orden de la parada en `puntos_ruta` (las que no tienen parada van al final), luego número de contrato.
- **Pesos por omisión**: 1, 1, 50, 30, 20, 25. Además: días sin gestión 3, tope 120.
- **Ejemplo verificado a mano**: 28 días + 1,776.98 exigible + cuota hoy + sin gestión = 28 + 17.7698 + 30 + 20 = **95.77**.
- La API es `GET /cobranza/cola` (propia) y `GET /cobranza/cola/gestores/{uuid}` (equipo). La sección offline `cobranza_hoy` sale de `ProveedorCobranzaHoy`.

## 5. Metas y efectividad (paridad Lendus V12.9.4)

- **Meta**:
  - Se fotografía al **abrir** el periodo, para las cuotas vigentes con vencimiento en `[desde, hasta]` de créditos que no estén cancelados ni pendientes de desembolso.
  - Fórmula: `max(0, Σ saldo + Σ pagos aplicados con fecha_valor ≥ desde)` sobre capital, interés ordinario e IVA del interés. Es el saldo reconstruido al inicio del periodo.
  - Se asigna al gestor titular al inicio de `desde`, a su ruta y a la sucursal del crédito.
- **Cobrado**:
  - Se cuentan las mismas categorías, con clase PAGO o DESCUENTO, restando sus reversos, sobre cuotas con vencimiento ≤ `hasta`. Los adelantos a cuotas futuras no cuentan. El moratorio no cuenta.
  - Las filas salen de `aplicaciones_pago` (Pagos) cuando el pago tiene aplicaciones. Si no, salen de `detalles_movimiento_credito`, sin contar dos veces.
- **Tramo**:
  - **S** si `fecha_valor ≤ vencimiento de la cuota + dias_tolerancia_sano`.
  - **V** si `fecha_valor >` vencimiento del contrato.
  - **A** en los demás casos.
  - Si la fila viene de `aplicaciones_pago` se usa su tramo, con la misma tolerancia.
- **Atribución**:
  - Gestor: el gestor operativo, es decir quien cobró (el volante si estaba cubriendo). Si falta, `operado_por`.
  - Ruta: la ruta del pago.
  - Sucursal: la del crédito.
  - Los KPI históricos se quedan con quien los generó.
- **Porcentajes**: cobrado ÷ meta como fracción a 12 decimales. Son nulos cuando la meta es 0. `mora = meta − cobrado`.
- **Periodo destino (ADR 0005)**: un cobro cuenta en el periodo que contiene su `fecha_valor`. Si ese periodo ya estaba cerrado cuando se registró el cobro, cuenta en el primer periodo posterior que siguiera abierto.
- **Cierre**: escribe `resultados_efectividad`, que no se puede modificar. Consultar un periodo cerrado siempre devuelve la foto; un periodo abierto se calcula en vivo.
- **Ejemplo verificado a mano** (prueba `MetasEfectividadTest`):
  - Datos: R1 tiene meta 1,776.98; se cobraron sano 888.49 y atraso 398.03 (400.00 − moratorio 1.97).
  - Resultado: efectividad 0.723992391586 y mora 490.46.
- Reporte: `efectividad_cobranza` (permiso `cobranza.efectividad.exportar`), por gestor, ruta y sucursal.
- **Pendiente** (paridad Lendus): la regla de "traspaso de meta entre gestores a mitad de periodo". Hoy la meta queda con el titular al inicio del periodo y el cobro con quien cobró.

## 6. Alertas

- **`tramo_mora`**:
  - Se genera cuando un crédito vigente o vencido supera 30, 60 o 90 días (configurable en `cobranza.alertas.umbrales_tramo`).
  - Se crea una sola por (crédito, umbral, episodio). El episodio se identifica por la cuota impaga más antigua.
  - Si el crédito cruza varios umbrales a la vez, se registran todos pero solo el mayor notifica.
- **`promesa_incumplida`** y **`convenio_roto`**: los genera la evaluación.
- **`sin_gestiones`**: una por sucursal y día. Lista a los gestores con cartera titular exigible que tienen cero gestiones en la fecha de negocio.
- **Destinatarios**:
  - El gestor titular, y el volante si tiene una tarea vigente.
  - Los supervisores: usuarios con asignación vigente que cubre la sucursal (sucursal, nodo, zona o región) y cuyo rol tiene `cobranza.alerta.recibir`.
  - Si no hay supervisores, el responsable de la sucursal.
- **Entrega**: el evento outbox `cobranza.alerta_generada` llega a `NotificarCobranza`, que envía push y bandeja con prioridad alta.

## 7. Configuración (`configuraciones`, prefijo `cobranza.`)

`promesas.dias_tolerancia` (1), `promesas.dias_recordatorio` (1), `convenios.dias_tolerancia` (2),
`efectividad.dias_tolerancia_sano` (0, se copia al abrir el periodo), `cola.peso_*` (cadena decimal, se rechaza float),
`cola.dias_sin_gestion` (3), `cola.tope_dias_atraso` (120), `cola.volante_ve_ruta_completa` (false),
`alertas.umbrales_tramo` ([30, 60, 90]). Se consulta con `GET` y se modifica con `PUT /cobranza/configuracion`, que exige ámbito de toda la empresa.

## 8. API v1 (`/api/v1/cobranza`)

| Método y ruta | Permiso |
|---|---|
| GET/POST `gestiones`, GET `gestiones/{uuid}` | `gestion.ver` / `gestion.registrar` (+ `promesa.registrar` si trae promesa) |
| GET/POST `promesas`, POST `promesas/{uuid}/cancelar` | `promesa.ver` / `promesa.registrar` / `promesa.cancelar` |
| GET/POST `convenios`, GET `convenios/{uuid}`, POST `…/autorizar`, GET `…/pdf`, POST `…/cancelar`, POST `…/escalar` | `convenio.ver/crear/autorizar/pdf/cancelar/escalar` |
| GET `cola`, GET `cola/gestores/{uuid}` | `cola.ver_propia` / `cola.ver_equipo` |
| GET/POST `tareas-volante`, POST `tareas-volante/{uuid}/revocar` | `tarea.ver` / `tarea.asignar` |
| GET/POST `periodos`, GET `periodos/{uuid}`, POST `…/cerrar`, GET `…/efectividad`, GET `…/mi-efectividad` | `meta.ver` / `meta.configurar` / `periodo.cerrar` / `efectividad.ver_equipo` / `efectividad.ver_propia` |
| GET/POST/PATCH `resultados-gestion` | `resultado.ver` / `resultado.configurar` |
| GET `alertas` | `alerta.ver` |
| GET/PUT `configuracion` | `configuracion.ver` / `configuracion.editar` |

Todos los permisos llevan el prefijo `cobranza.`. Los listados se filtran por el alcance organizacional del usuario. Los montos viajan como cadena. Solo se exponen uuid.

**Offline** (`POST /api/v1/sincronizacion/operaciones`):
- Tipo `gestion`: carga `credito_uuid, canal, resultado, comentario?, latitud?, longitud?, precision_metros?, visita_uuid?, siguiente_accion?, siguiente_accion_fecha?, promesa?{monto, fecha_compromiso}`.
- Tipo `promesa_pago`: carga `credito_uuid, monto, fecha_compromiso, canal?, comentario?`.
- Las observaciones posibles son: `gestion_ya_registrada`, `resultado_desconocido`, `promesa_reemplazada` y `promesa_invalida`. Si el crédito no existe o el gestor no tiene permiso, la operación queda en revisión.

## 9. Eventos outbox emitidos

`cobranza.gestion_registrada`, `cobranza.promesa_registrada`, `cobranza.promesa_cumplida`, `cobranza.promesa_incumplida`
(también para parcial), `cobranza.promesa_cancelada`, `cobranza.recordatorio_promesa`, `cobranza.convenio_creado`,
`cobranza.convenio_autorizado`, `cobranza.convenio_cumplido`, `cobranza.convenio_roto`, `cobranza.convenio_cancelado`,
`cobranza.convenio_escalado`, `cobranza.tarea_asignada`, `cobranza.tarea_terminada`, `cobranza.periodo_abierto`,
`cobranza.periodo_cerrado`, `cobranza.alerta_generada`.

## 10. Programación (agregar en `routes/console.php`)

```php
Schedule::command('corelana:cobranza:evaluar-promesas --todas')->dailyAt('00:30')->onOneServer()->withoutOverlapping();
Schedule::command('corelana:cobranza:recordatorios-promesas --todas')->dailyAt('08:00')->onOneServer()->withoutOverlapping();
Schedule::command('corelana:cobranza:alertas-mora --todas')->dailyAt('06:00')->onOneServer()->withoutOverlapping();
Schedule::command('corelana:cobranza:resumen-supervisores --todas')->dailyAt('18:00')->onOneServer()->withoutOverlapping();
Schedule::command('corelana:cobranza:vencer-tareas --todas')->hourly()->onOneServer()->withoutOverlapping();
```
