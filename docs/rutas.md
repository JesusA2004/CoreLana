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
| `rutas.gestor_asignado` | `ruta_uuid, ruta_clave, rol, gestor_uuid, vigente_desde` (asignación manual, no por rotación) |
| `rutas.rotacion_ejecutada` | `plan_uuid, folio, fecha_efectiva, cartera_sigue_a: "ruta", movimientos[{orden, ruta_uuid, ruta_clave, gestor_saliente_uuid, gestor_entrante_uuid}], ciclos` |

## Contrato móvil de rastreo (app del gestor)

Tomado de auditoria (`UbicacionesTrabajo`, `recorrido-nativo`) y adaptado a PostGIS. Solo hay rastreo con una
jornada abierta y el aviso de rastreo aceptado. Fuera de la jornada no se guarda nada.

**Antes de salir:** `GET /api/v1/rastreo/estado` devuelve:
- `intervalo_sugerido_s`: `foreground` 15, `background` 60 y `distancia_background_metros` 50;
- `ventana`: fuente `horario_operacion`, `ventana_empresa`, `sin_restriccion` o `sin_horario`, más `activa_ahora`,
  `proximo_inicio_en` y `proximo_fin_en`. Las ventanas que cruzan la medianoche están soportadas;
- `aviso`: `version`, `aceptado` y `exigible`;
- `ultima_posicion`, con su `frescura`.

**Aviso de consentimiento versionado** (`avisos_rastreo` y `aceptaciones_aviso_rastreo`, ambas inmutables):
- `GET rastreo/aviso` devuelve el texto vigente. Si la empresa no publicó uno, se usa el aviso del sistema `sistema-1`.
- `POST rastreo/aviso/aceptar {version, acepta: true}` registra la aceptación. Guarda el SHA-256 del texto aceptado,
  el dispositivo y el origen.
- `POST rastreo/avisos {version, titulo, texto}` publica un aviso nuevo. Requiere `rutas.aviso_rastreo.publicar`.
  Si la versión ya existe responde 409.
- Iniciar jornada acepta la versión vigente. Si el aviso de la empresa es exigible y la versión no coincide,
  responde `rutas.aviso_desactualizado`.

**Lote de puntos:** `POST jornadas/{uuid}/puntos {lote?, puntos: [...]}` acepta 30 lotes por minuto y hasta 50 puntos
por lote (más de 50 devuelve 422 `lote_excedido`). Cada punto lleva:
- obligatorios: `uuid` (generado en el dispositivo), `latitud`, `longitud` y `capturado_en` (ISO-8601);
- opcionales: `precision_metros` (alias `precision_m`), `rumbo`, `velocidad` (alias `velocidad_mps`), `altitud`
  (alias `altitud_m`), `bateria`, `estado_app` (`foreground` | `background`, por omisión `foreground`) y `fuente`
  (`gps`, `red`, `fusionado`… en minúsculas con guion bajo).

Un lote nunca se rechaza por un punto malo. La respuesta es 200/201 con `aceptados`, `duplicados`, `rechazados[]` y los
intervalos sugeridos. Cada rechazado trae `{indice, uuid, codigo, motivo, detalle?}`. Códigos posibles:

| codigo | Cuándo |
|---|---|
| `punto_invalido` | el elemento no es un objeto |
| `uuid_invalido` | falta el `uuid` o no es válido |
| `coordenadas_invalidas` | lat/lon fuera de rango o (0,0) |
| `precision_invalida` | la precisión es negativa o no numérica |
| `estado_app_invalido` | el valor no es `foreground` ni `background` |
| `fecha_invalida` | `capturado_en` no se puede interpretar |
| `fecha_futura` | más de 120 s en el futuro (`rutas.rastreo.segundos_tolerancia_futuro`) |
| `fecha_antigua` | más de 24 h de antigüedad (`rutas.rastreo.horas_antiguedad_maxima`) |
| `fuera_de_jornada` | `detalle`: `antes_de_jornada`, `despues_de_jornada` o `jornada_cerrada` |
| `fuera_de_horario` | fuera de la ventana de operación |

La idempotencia es por `uuid` del punto: un reenvío cuenta como `duplicado`, y también los duplicados dentro del mismo lote.
El dispositivo borra sus puntos solo después de recibir la respuesta (acuse de dos fases, ADR 0006).

**Última posición conocida:** `ultimas_posiciones_rastreo` guarda una fila por usuario. Solo un punto más reciente la
reemplaza, y cada lote actualiza `ultima_comunicacion_en`. `GET` en vivo agrega `estado_app` y `frescura`:
`reciente` hasta 2 min, `antigua` hasta 15 min y `sin_posicion_reciente` después
(`rutas.rastreo.segundos_frescura_reciente|antigua`).

**Difusión en vivo:** el evento `UbicacionGestorActualizada` se emite así:
- se transmite como `rutas.ubicacion_actualizada`, en la cola `geolocalizacion`;
- se emite después del commit, a lo más una vez cada 10 s por usuario (`rutas.rastreo.segundos_difusion_minima`);
- usa el canal privado `empresas.{empresa_uuid}.sucursales.{sucursal_uuid}.rastreo`. La autorización está en
  `CanalRastreoSucursal`: pide `rutas.ubicacion.ver_equipo` en el ámbito de esa sucursal y, si no puede
  comprobarlo, niega el acceso;
- si la difusión falla, el lote no se cae.

**Configuración** (`configuraciones`, prefijo `rutas.rastreo.`): `max_puntos_por_lote` (50), `intervalo_foreground_s`,
`intervalo_background_s`, `distancia_background_metros`, `ventana_inicio`, `ventana_fin` (HH:MM, ventana de la empresa
cuando la ruta no tiene horario), `permitir_sin_horario`, los segundos de frescura y de difusión, y `aviso.version_vigente`.

## Particiones y retención

`corelana:rutas:particiones [--meses=3] [--depurar] [--retencion=N]`, diario `onOneServer` (routes/console.php). Crea las
particiones del mes actual y siguientes, mueve filas de DEFAULT y adjunta. `--depurar` elimina particiones más antiguas que
la retención (por omisión 6 meses). La retención es global por partición (no por empresa): se usa el máximo configurado.
`--depurar` también borra las últimas posiciones de jornadas cerradas con más de `rutas.retencion.dias_ultima_posicion`
días (7). Los avisos y sus aceptaciones no se depuran, porque son la prueba del consentimiento.

## Permisos

`rutas.ruta.(ver|crear|editar|desactivar|asignar|ver_propia|exportar|ver_cobertura)`,
`rutas.cobertura.(crear|autorizar|autorizar_entre_sucursales|finalizar|ver)`,
`rutas.rotacion.(crear|validar|autorizar|ejecutar|ver)`, `rutas.jornada.(iniciar|cerrar|ver_propia|ver|cerrar_equipo|exportar)`,
`rutas.rastreo.registrar`, `rutas.ubicacion.ver_equipo`, `rutas.recorrido.(ver|exportar)`, `rutas.alerta.(ver|gestionar|exportar)`,
`rutas.visita.(registrar|planear|ver|exportar)`, `rutas.evidencia.(subir|ver)`. Privacidad: lo propio con `*_propia`; lo
de otros con el permiso de equipo y el ámbito del registro; consultas de ubicación y recorridos se auditan.
Los roles base de Seguridad todavía no incluyen estos permisos.
