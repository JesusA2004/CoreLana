# Revisiones — bandeja de mesa de control

Una sola bandeja para todo lo que los dominios dejan "en revisión" (ADR 0006: el servidor recibe y persiste
siempre; lo que no cuadra queda en revisión con alerta). Revisiones **no duplica** la lógica de nadie: cada
dominio dueño aporta una *fuente* que sabe listar sus pendientes y resolverlos con SUS servicios existentes.

## Contrato
`App\Dominios\Revisiones\Contratos\FuenteCasosRevision` (etiqueta de contenedor `revisiones.fuentes`,
registrada en `AppServiceProvider`). Cada fuente declara:

| Método | Para qué |
|---|---|
| `tipo()`, `descripcion()`, `slaHorasPorOmision()` | identidad del tipo de caso y SLA de fábrica |
| `eventos()`, `fuenteDesdeEvento()` | eventos outbox que crean/actualizan/cierran casos |
| `pendientes(FiltroCasosFuente)` | pendientes vigentes en la empresa en contexto (por cursor) — usado por la conciliación |
| `caso(uuid)` | foto actual (`CasoFuente`): pendiente, sucursal, ruta, monto (Decimal), quién la generó, involucrados, referencias por uuid |
| `detalle(uuid)` | detalle para la pantalla (solo uuids públicos) |
| `acciones(CasoFuente)` | `AccionCaso`: clave, etiqueta, reglas de validación, si cierra el caso, permiso del dueño |
| `resolver(caso, accion, datos, usuario)` | delega en el servicio del dominio dueño; los permisos/límites del dueño siguen aplicando |

Fuentes actuales (archivos nuevos en la carpeta del dueño, `app/Dominios/<D>/Revisiones/`):

| Tipo | Dueño | SLA h | Acciones → servicio dueño |
|---|---|---|---|
| `pagos.pago_en_revision` | Pagos | 4 | `aplicar` (credito_uuid si no hay crédito) → `ServicioPagos::aplicarEnRevision`; reprocesa la operación offline ligada |
| `sincronizacion.operacion_en_revision` | Sincronización | 8 | `reprocesar`, `resolver` (motivo) → `ServicioRevisiones::resolver` |
| `desembolsos.entrega_campo_en_revision` | Desembolsos | 4 | `cerrar_operacion` → Sincronización |
| `desembolsos.dispersion_fallida` | Desembolsos | 4 | `reintentar` → `ServicioDispersion`, `cancelar` → `ServicioSolicitudesDesembolso` |
| `caja.diferencia_caja` | Caja | 24 | `justificar`, `autorizar` → `ServicioDiferenciasCaja` |
| `caja.efectivo_por_aplicar` | Caja | 24 | informativo (sesión de continuidad viva); se atiende en el flujo de caja |
| `gastos.gasto_por_autorizar` | Gastos | 48 | `autorizar`, `rechazar` → `ServicioGastos` |

Para no duplicar: una operación offline cuyo pago o recepción sigue en revisión no aparece como caso de
Sincronización (el caso es el del pago/entrega).

## Tablas (2026_01_24_*)
- `casos_revision`: índice materializado (único `empresa_id, tipo, fuente_uuid`). Estados
  `abierto → asignado → resuelto | descartado`; `resuelto` se reabre si el origen vuelve a quedar pendiente;
  `descartado` es final (trigger). Nunca se borra.
- `historial_casos_revision`: inmutable (`corelana_prohibir_modificacion`).
- `politicas_sla_revision`: SLA por empresa y tipo (horas de atención, de escalamiento, prioridad).

Alimentación: escucha `IndexarCasosDesdeOutbox` (idempotente por evento) + conciliación periódica
`corelana:revisiones:conciliar` (crea faltantes, actualiza, cierra lo atendido en origen, reabre; idempotente).

## Reglas
- **Segregación**: quien generó la operación (`generado_por`) no puede tomar, recibir, resolver ni descartar su caso.
- Resolver y descartar exigen `Idempotency-Key`; se auditan y quedan en el historial.
- Si el origen ya fue atendido, resolver cierra el caso como `ya_atendido_en_origen` sin repetir la acción.
- Visibilidad: `ver_todas` (empresa), `ver_sucursal` (sucursales del alcance), `ver_propia` (asignados a mí).
  Un caso no visible responde 404.

## SLA y escalamiento
`vence_en = ocurrido_en + horas_atencion`. `corelana:revisiones:escalar`: nivel 1 al vencer → supervisor
(asignado o quien tenga `revisiones.caso.resolver` en la sucursal); nivel 2 a `vence_en + horas_escalamiento`
→ gerencia (`revisiones.escalamiento.recibir` y responsable de la sucursal). Notificaciones vía Comunicaciones
(in-app + push) con clave idempotente: nunca se duplica un aviso. `--resumen`: resumen diario por persona.

## Permisos
`revisiones.bandeja.ver_propia|ver_sucursal|ver_todas|exportar`, `revisiones.caso.asignar|tomar|resolver|descartar`,
`revisiones.metricas.ver`, `revisiones.sla.ver|editar`, `revisiones.indice.conciliar`, `revisiones.escalamiento.recibir`.

## API v1 (`/api/v1/revisiones`)
`GET casos` (cursor; filtros estado, tipo, sucursal_uuid, ruta_uuid, asignado=yo|sin_asignar|uuid, vencidos,
desde, hasta, monto_minimo, monto_maximo, fuente_uuid) · `GET casos/{uuid}` · `POST casos/{uuid}/asignar|tomar|resolver|descartar`
· `GET metricas` · `GET exportar` (CSV) · `GET tipos` · `PUT tipos/{tipo}/sla` · `POST conciliar`.

## Programación (routes/console.php, la agrega el dueño del archivo)
```php
Schedule::command('corelana:revisiones:conciliar')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('corelana:revisiones:escalar')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('corelana:revisiones:escalar --resumen')->dailyAt('08:00')->onOneServer();
```

## Pendientes en dominios dueños
- Desembolsos: no existe método para resolver/reintentar una recepción de entrega en campo en revisión (solo se cierra la operación offline).
- Caja: "efectivo por aplicar" no tiene resolución explícita; se atiende con el flujo normal de sesión/entrega.
- Riesgos y Cobranza aún no aportan fuentes.
- Seguridad: agregar `revisiones.*` a los roles base supervisor / gerente_sucursal / gerente_regional / mesa de control.
