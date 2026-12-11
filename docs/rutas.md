# Dominio Rutas ("Rutas y campo")

Código: `app/Dominios/Rutas` (namespace `App\Dominios\Rutas`). API: `routes/api/v1/rutas.php` → `/api/v1/rutas/...`,
nombres `api.v1.rutas.*`. Migraciones `2026_01_13_000100`–`000300` (el rango `0005xx`+ es de Cobranza).
Antes se llamaba "Territorio"; todo prefijo `territorio.*` pasó a `rutas.*`.

## Tablas

| Tabla | Contenido |
|---|---|
| `rutas` | clave única por empresa, sucursal/nodo, titular y suplente, `dias_operacion`, geocerca, **caja** (una por ruta: único parcial `(empresa_id, caja_id)`), `trayecto_planeado` (LineString) + `corredor` (MultiPolygon, GiST), tolerancia, radio de visita, `titular_exclusivo`. Restricción diferible `rutas_titular_una_ruta` (EXCLUDE gist, `DEFERRABLE INITIALLY DEFERRED`). |
| `historial_asignaciones_ruta` | Quién tuvo la ruta y cuándo: `rol` titular/suplente/volante, `vigente_desde/hasta`, `cobertura_id`, `plan_rotacion_id`. Un renglón vigente por (ruta, rol). |
| `puntos_ruta` | Paradas planeadas (orden, cliente/domicilio, ventana, días). |
| `coberturas_ruta` | Gestor volante: ruta, titular ausente, volante, `sucursal_volante_id`, `entre_sucursales`, motivo, `[desde, hasta)`, estado, solicitante/autorizador. EXCLUDE gist: sin traslape por ruta (programada/activa). |
| `planes_rotacion_ruta`, `movimientos_plan_rotacion` | Rotaciones de titulares (folio `ROT-`), orden calculado, progreso. |
| `jornadas_campo` | Una abierta por usuario (único parcial), aviso de privacidad aceptado, `cobertura_id`, totales al cierre. |
| `puntos_rastreo` | Particionada por mes (`capturado_en`) + DEFAULT. BRIN, GiST, único `(jornada_id, capturado_en, huella)`. |
| `alertas_geocerca` | `fuera_de_ruta`, `velocidad_imposible`, `ubicacion_simulada`, `inactividad`; una abierta por (jornada, tipo). |
| `visitas_campo`, `evidencias` | Visitas (uuid del dispositivo, validación contra domicilio, `referencia_tipo/id` para Cobranza) y evidencias inmutables con SHA-256. |

## Reglas

- **Caja por ruta**: misma empresa y sucursal, activa, no asignada a otra ruta (409 `rutas.caja_asignada`). Si el
  titular ≠ `cajas.responsable_usuario_id` el recurso devuelve la advertencia `gestor_distinto_encargado_caja` (no bloquea).
  Pendiente: validar `cajas.modalidad` cuando Caja la agregue.
- **Jornada**: solo en una ruta propia (titular/suplente no suspendido) o cubierta como volante, dentro del horario
  (nodo, si no sucursal; sin horario ⇒ no se rastrea salvo `rutas.rastreo.permitir_sin_horario`), con la versión vigente
  del aviso (`rutas.aviso_privacidad.version_vigente`). Al cerrar: distancia (`ST_Length` del recorrido, sin puntos de baja
  precisión), tiempo activo y visitas. Un tercero solo cierra con motivo.
- **Rastreo**: `POST /jornadas/{uuid}/puntos` con `Idempotency-Key` (428 sin ella). Rechaza por punto: antes de la jornada,
  futuro, fuera de horario, jornada cerrada (salvo `offline` dentro de `horas_gracia_sincronizacion`). Lotes >
  `lote_sincrono_max` se evalúan en la cola `geolocalizacion`.
- **Geocerca/corredor**: ver docs/geolocalizacion.md (sección Rutas y campo).
- **Visitas**: `dentro_radio` / `fuera_radio` / `sin_referencia` / `sin_ubicacion` con `ST_Distance` al domicilio; radio de
  la ruta o `rutas.visitas.radio_metros`. Idempotente por uuid del dispositivo. Evidencias en `empresas/{uuid}/evidencias/{visita_uuid}/...`,
  URL temporal auditada.

## Gestor volante (coberturas)

Crear (`rutas.cobertura.crear`) → autorizar (`rutas.cobertura.autorizar`, distinto del solicitante) → finalizar/cancelar.
El volante pertenece a su sucursal (asignación organizacional) y cubre rutas de ella; una ruta de otra sucursal marca
`entre_sucursales` y exige además `rutas.cobertura.autorizar_entre_sucursales` sobre ambas sucursales (gerente regional o
superior). Puede cubrir varias rutas a la vez (`rutas.cobertura.volante_multiples_rutas`, por omisión `true`). Motivos
incapacidad/enfermedad/vacaciones/baja suspenden al gestor fijo en esa ruta durante la vigencia; permiso/otro no.
Las alertas del volante van a él, a los supervisores/gerentes de la sucursal de la ruta y a los de su propia sucursal.

**Contrato** `App\Dominios\Rutas\Servicios\ResolutorCoberturaRuta`:
- `coberturaVigente(Ruta|int, instante): ?CoberturaRuta`
- `gestorOperativo(Ruta, instante): ?int`: quién opera la ruta (volante si hay cobertura, si no el titular).
- `rutasQueOperaHoy(User, ?instante): list<{ruta, rol, cobertura}>`: propias no suspendidas + cubiertas (paquete offline;
  también `GET /api/v1/rutas/mias`).
- "Gestor vigente" (asignación) = `ServicioRutas::gestorVigente(ruta, instante, rol)`; "quién cobró" = `jornadas_campo.usuario_id`
  + `cobertura_id` de la jornada en la que se registró el cobro.

## Rotaciones

`POST /rotaciones` (borrador) → `/validar` (orden, cadenas, ciclos, errores y advertencias) → `/autorizar` (≠ creador) →
`/ejecutar` (`Idempotency-Key`; 200 en línea, 202 en cola `operaciones` si > `rutas.rotacion.movimientos_sincronos_max`)
→ `/progreso`. Errores que bloquean: titular cambió, entrante es suplente, gestor en varias rutas (con
`rutas.gestor_una_ruta`), ruta sin titular sin `permite_sin_asignar`, jornada abierta o caja abierta de un gestor involucrado.
La ejecución bloquea plan y rutas (orden de id), revalida, aplica en orden y fuerza `SET CONSTRAINTS rutas_titular_una_ruta
IMMEDIATE`; cualquier fallo revierte todo y deja el plan `fallido`. La cartera sigue a la ruta: Cobranza consume
`rutas.rotacion_ejecutada`. Historial del colaborador: `GET /colaboradores/historial-rutas?usuario_uuid=|persona_uuid=`
(`ServicioRotaciones::historialRutasDeColaborador`).

## Eventos Outbox (todos con `version: 1`)

| Evento | Carga |
|---|---|
| `rutas.alerta_fuera_de_ruta`, `rutas.inconsistencia_detectada`, `rutas.alerta_cerrada` | `empresa_uuid, alerta_uuid, tipo, estado, jornada_uuid, ruta{uuid,clave,nombre}, sucursal_uuid, gestor_uuid, destinatarios{gestor:[uuid], supervisores:[uuid]}, mensajes{gestor, supervisores}, ubicacion{latitud,longitud,precision_metros}, distancia_fuera_metros, tolerancia_aplicada_metros, ocurrido_en` |
| `rutas.jornada_iniciada` / `rutas.jornada_cerrada` | `jornada_uuid, gestor_uuid, ruta_uuid, cobertura_uuid, inicio_en` / `… cerrada_por_uuid, fin_en, distancia_recorrida_metros, tiempo_activo_segundos, visitas_realizadas` |
| `rutas.visita_registrada` | `visita_uuid, gestor_uuid, estado, resultado, cliente_uuid, referencia{tipo,id}, validacion_ubicacion, capturado_en, offline` |
| `rutas.cobertura_autorizada` / `rutas.cobertura_finalizada` | `cobertura_uuid, ruta_uuid, gestor_titular_uuid, gestor_volante_uuid, motivo, entre_sucursales, estado, desde, hasta, destinatarios[]` |
| `rutas.rotacion_ejecutada` | `plan_uuid, folio, fecha_efectiva, cartera_sigue_a: "ruta", movimientos[{orden, ruta_uuid, ruta_clave, gestor_saliente_uuid, gestor_entrante_uuid}], ciclos` |

## Particiones y retención

`corelana:rutas:particiones [--meses=3] [--depurar] [--retencion=N]`, diario `onOneServer` (routes/console.php). Crea las
particiones del mes actual y siguientes, mueve filas de DEFAULT y adjunta. `--depurar` elimina particiones más antiguas que
la retención (por omisión 6 meses). La retención es global por partición (no por empresa): se usa el máximo configurado.

## Permisos

`rutas.ruta.(ver|crear|editar|desactivar|asignar|ver_propia|exportar|ver_cobertura)`,
`rutas.cobertura.(crear|autorizar|autorizar_entre_sucursales|finalizar|ver)`,
`rutas.rotacion.(crear|validar|autorizar|ejecutar|ver)`, `rutas.jornada.(iniciar|cerrar|ver_propia|ver|cerrar_equipo|exportar)`,
`rutas.rastreo.registrar`, `rutas.ubicacion.ver_equipo`, `rutas.recorrido.(ver|exportar)`, `rutas.alerta.(ver|gestionar|exportar)`,
`rutas.visita.(registrar|planear|ver|exportar)`, `rutas.evidencia.(subir|ver)`. Privacidad: lo propio con `*_propia`; lo
de otros con el permiso de equipo y el ámbito del registro; consultas de ubicación y recorridos se auditan.
Los roles base de Seguridad todavía no incluyen estos permisos.
