# Comunicaciones

Dominio `app/Dominios/Comunicaciones` (migración `2026_01_16_000100_crear_tablas_comunicaciones.php`).
Push a las apps (gestor/ejecutivo/supervisor y cliente), correo al cliente, bandeja in-app y recordatorios
de pago programables.

## Tablas
| Tabla | Propósito |
|---|---|
| `dispositivos_push` | Token FCM **cifrado** (`token_cifrado`) + `token_hash` (HMAC, UNIQUE por empresa), plataforma android/ios, `app` (gestor, cliente, ejecutivo, supervisor), `dispositivo_id` (FK compuesta a `dispositivos` de Organización, tomado del token de sesión), `activo`, `motivo_desactivacion` (rotacion, token_invalido, baja_usuario). |
| `preferencias_notificacion` | Opt-in/out por usuario × categoría × canal (sin fila = habilitado). CHECK: `seguridad` y `transaccional` no se pueden desactivar. |
| `horarios_silencio_notificacion` | Horario de silencio personal (hora local de la empresa); reemplaza al de la empresa. |
| `plantillas_mensaje` | Plantillas versionadas por (clave, canal, idioma). Índice único parcial: una sola versión activa. |
| `notificaciones` | Notificación lógica por evento + destinatario (`usuario_id` y/o `persona_id`), bandeja (`visible_en_bandeja`, `leida_en`), `datos` JSONB = carga de enlace profundo para la app (pantalla + uuids, sin PII). `UNIQUE (empresa_id, clave_idempotencia)`. |
| `envios_notificacion` | Un intento por canal: proveedor, estado `pendiente/enviado/fallido/descartado`, intentos, error, `id_externo`, destino **enmascarado**, `programado_para` (silencio), `bloqueado_hasta` (reclamo del worker). `UNIQUE (empresa_id, clave_idempotencia)` y `UNIQUE (notificacion_id, canal)`. |
| `programaciones_recordatorio` | Plantilla, canales, audiencia (JSONB validado), periodicidad diaria/semanal/mensual + hora, ventana de envío, límite por cliente por día, vigencia, pausa, creada/actualizada por. |
| `ejecuciones_recordatorio` | Bitácora de corridas con contadores. **Índice único parcial `(programacion_id, programada_para) WHERE NOT es_prueba`**: una corrida por ocurrencia aunque el comando corra dos veces o en varios servidores. |

## API pública del dominio
```php
app(ServicioNotificaciones::class)->notificar(
    DestinatarioNotificacion::persona($personaId),        // o ::usuario($usuarioId)
    'recibo_pago',                                          // clave de plantilla o new ContenidoNotificacion(...)
    ['pago' => ['monto' => '$1,250.00'], 'credito' => ['folio' => 'CR-1']],  // solo marcadores de la lista blanca
    [CanalNotificacion::Email, CanalNotificacion::Push, CanalNotificacion::InApp],
    'pagos.pago_aplicado:'.$pagoUuid,                       // idempotencia del hecho de negocio
    PrioridadNotificacion::Normal, ['pantalla' => 'pago', 'pago_uuid' => $pagoUuid], origen: 'evento:pagos.pago_aplicado',
); // → ResultadoNotificacion { notificacion, duplicada, estadosPorCanal }
```
Requiere empresa en contexto. Flujo: resuelve usuario ⇄ persona (usuario cliente de la persona; persona del
usuario) y verifica que pertenezcan a la empresa → plantilla por canal → categoría → por canal: sin usuario
(push/bandeja), preferencia, **consentimiento** (Personas: `comunicaciones` para `recordatorio_pago`,
`comunicaciones_comerciales` para `comercial`; solo si el destinatario es persona) → silencio → en una
transacción crea notificación + envíos y encola `EnviarNotificacion` (cola `notificaciones`, after commit).
Clave de notificación = clave + destinatario; clave de envío = la anterior + canal.

### Categorías
`seguridad`, `transaccional` (obligatorias), `recordatorio_pago`, `alerta_operativa` (no se difiere por silencio),
`cuenta`, `comercial`.

### Horario de silencio
Personal (`PUT /preferencias`) o de la empresa (`comunicaciones.silencio.inicio/fin`), evaluado en
`empresas.zona_horaria`. Durante el silencio push/correo/SMS se crean `pendiente` con `programado_para` = fin
del silencio y el job se encola con ese retraso; la bandeja es inmediata. `seguridad` y `alerta_operativa` no esperan.

## Canales y proveedores
- **Push (`CanalPush` + `ClienteFcm`)**: FCM HTTP v1 sin SDK.
  - Autenticación: JWT RS256 firmado con openssl (`iss`=client_email, `scope`=firebase.messaging). `aud` es fijo,
    `https://oauth2.googleapis.com/token`, y el `token_uri` del JSON se ignora (evita SSRF). El access token se
    cachea cifrado por empresa durante `min(comunicaciones.fcm.minutos_cache_token = 50 min, expires_in − 5 min)`.
  - Cuenta de servicio: primero la de la empresa (`PUT /comunicaciones/configuracion/fcm`). Si no hay, la de plataforma
    (`FCM_HABILITADO=true`, `FCM_CREDENCIALES_RUTA`, fuera del repositorio; `FCM_PROJECT_ID` la sobrescribe).
  - Mensaje: `notification` (título y cuerpo) más `data`, que lleva solo ids en texto: `notificacion_uuid`,
    `pantalla`, `*_uuid`, `destino` y `enlace`.
  - Android: `priority` high (alta/crítica) o normal, y `notification.channel_id` = `FCM_CANAL_ANDROID` (`avisos`).
    La app debe crear ese canal.
  - iOS: bloque `apns` (`apns-priority` 10/5). Web: bloque `webpush` (`Urgency`, `fcm_options.link` = `/notificaciones?abrir=`).
  - Destinatarios: un mensaje por token activo de las apps del tipo de usuario (cliente → app `cliente`;
    interno → `gestor`, `ejecutivo` y `supervisor`).
  - Errores: `UNREGISTERED`, `SENDER_ID_MISMATCH`, 404 o token inválido desactivan el token. Con 429, 5xx o 401 se
    reintenta: **3 intentos** con espera 15 s, 60 s y 240 s (`comunicaciones.push.max_intentos|esperas_segundos`).
    El envío guarda `id_externo` (message name), `intentos`, `ultimo_intento_en` y `codigo_error`
    (errorCode o status de Google).
  - En pruebas: `Http::fake` + `preventStrayRequests`. Nunca se llama a Google.
- **Enlaces profundos (`ResolutorDestinoApp`)**: `pantalla` + ids → `{destino, ruta, enlace}` por app
  (`APP_GESTOR_ESQUEMA`=`corelana-gestor`, `APP_CLIENTE_ESQUEMA`=`corelana-cliente`).
  - Gestor: `pago`, `recibo`, `credito`, `alerta_ruta`/`alerta_cobranza` → `alertas/{uuid}`, `revision`/`caso_revision`,
    `ruta_dia` → `ruta/hoy`, `cobertura`, `cartera`, `promesa` y `entrega_caja`.
  - Cliente: `pago`, `recibo` y `credito`.
  - Una pantalla desconocida, una que no existe en esa app o un id inseguro llevan a la `bandeja`.
    El recurso de notificaciones incluye `destino` y `enlace`.
- **Registro de las apps**: `POST /api/v1/dispositivos/push {fcm_token, plataforma: android|ios|web,
  identificador_dispositivo?, version_app?, app?}` (30/min).
  - La app se deduce del tipo de usuario (cliente → `cliente`; si no, `gestor`).
  - Un token nuevo del mismo `identificador_dispositivo` y app desactiva los anteriores (`rotacion`).
  - `DELETE /api/v1/dispositivos/push {fcm_token | identificador_dispositivo}` al cerrar sesión responde 204 y es
    idempotente.
  - La ruta anterior `comunicaciones/dispositivos-push` sigue disponible.
- **Correo (`CanalCorreo`)**: Mailable `CorreoNotificacion`, vistas `resources/views/correos/*` (tablas + estilos
  en línea, sin CDN, marca petróleo/teal). El texto de la plantilla y los datos se **escapan completos**
  (htmlspecialchars + nl2br). Destino: contacto `correo` vigente de la persona (cifrado) o `users.email`.
  Remitente/responder-a por empresa. En desarrollo usar Mailpit (`MAIL_MAILER=smtp`, `MAIL_PORT=1025`).
- **Bandeja (`CanalInApp`)** y **SMS (`CanalSms`)**: SMS por el contrato `ProveedorSms` (por defecto
  `ProveedorSmsBitacora`, solo log con teléfono enmascarado; no hay proveedor contratado).
- **Límite de tasa** por empresa y proveedor (`comunicaciones.limite.{push|email|sms}_por_minuto`; por defecto
  600/120/60): al excederlo el job se libera sin consumir intento.
- `corelana:notificaciones:despachar-pendientes` re-encola envíos pendientes atascados (job idempotente).

## Plantillas
Marcadores `{{grupo.campo}}` **solo de la lista blanca** (`CatalogoMarcadores`; `GET /plantillas/marcadores`):
`empresa.nombre`, `usuario.nombre`, `cliente.nombre`, `credito.folio`, `cuota.numero|monto|fecha|dias_atraso`,
`cuenta_deposito.clabe_enmascarada|banco`, `referencia_pago`, `pago.monto|fecha|folio_recibo`,
`alerta.gestor|descripcion|hora`. Un marcador desconocido o sintaxis Blade/PHP se rechaza al guardar (422
`plantilla_invalida`). Nunca se evalúa Blade sobre contenido de usuarios. Editar crea versión nueva.
Resolución: empresa (canal) → sistema (canal) → empresa (otro canal) → sistema (otro canal). Claves de sistema:
`bienvenida_app`, `recibo_pago`, `recordatorio_pago`, `alerta_fuera_de_ruta_gestor`,
`alerta_fuera_de_ruta_responsable`, `alerta_ruta_cerrada`.

## Recordatorios programables
- Comando `corelana:recordatorios:ejecutar` (cada minuto). **Programar en `routes/console.php`:**
  `Schedule::command('corelana:recordatorios:ejecutar')->everyMinute()->withoutOverlapping()->onOneServer();`
  y `Schedule::command('corelana:notificaciones:despachar-pendientes')->everyTenMinutes()->onOneServer();`
- Por empresa activa y en su zona horaria: la ocurrencia del día (fecha local + `hora`) está pendiente desde su
  hora hasta `ventana_fin` (recupera caídas cortas; fuera de ventana no envía). Se reclama con
  `INSERT … ON CONFLICT DO NOTHING` y solo quien inserta encola `ProcesarEjecucionRecordatorio`.
- Audiencia vía **`ConsultaCuotasParaRecordatorio`** (perezosa). Comunicaciones vuelve a aplicar el filtro
  (defensa), el consentimiento y `limite_por_cliente_dia` (contando notificaciones de la programación por
  persona y `fecha_local`). Clave: `recordatorio:{programación}:{cuota}:{fecha local}`.
- Prueba al propio usuario (`POST /programaciones/{uuid}/prueba`) con datos de ejemplo; queda como ejecución `es_prueba`.

### Contrato para Créditos
```php
#[Bind(ConsultaCuotasParaRecordatorioNula::class)]   // devuelve [] hasta que Créditos registre la suya
interface ConsultaCuotasParaRecordatorio {
    /** @return iterable<CuotaParaRecordatorio> */
    public function cuotas(FiltroAudienciaRecordatorio $filtro, CarbonImmutable $fechaReferencia): iterable;
}
// Créditos: $this->app->bind(ConsultaCuotasParaRecordatorio::class, CuotasParaRecordatorio::class);
```
`FiltroAudienciaRecordatorio`: `sucursales`, `productos`, `grupos` (uuid), `segmentos`, `estadosCredito`
(AND; vacío = todos) y `diasAntesVencimiento` (0 = hoy), `diasDespuesVencimiento`, `atrasoMinimo/Maximo`
(OR; al menos uno). `CuotaParaRecordatorio`: cuotaUuid, creditoUuid, creditoFolio, personaId, clienteNombre,
monto (cadena decimal), fechaVencimiento (Y-m-d), diasAtraso, estadoCredito, numeroCuota, sucursalUuid,
productoUuid, grupoUuid, segmento, referenciaPago, clabeEnmascarada, bancoDeposito.

## Eventos consumidos (`Escuchas/`, `ProcesadorIdempotente::unaVez`)
| Evento | Acción | Carga esperada |
|---|---|---|
| `rutas.alerta_fuera_de_ruta` | push + bandeja (alta) al gestor y a responsables | `alerta_uuid`, `gestor_usuario_uuid`, `destinatarios_usuarios_uuids[]`, `descripcion?`, `ocurrida_en?` (ISO-8601). Se aceptan también `destinatarios: [{usuario_uuid, rol}]` (rol `gestor` = gestor), `gerentes_usuarios_uuids`, `supervisores_usuarios_uuids`, `usuario_uuid`. |
| `rutas.alerta_cerrada` | aviso de cierre a los mismos | misma carga (`cerrada_en?`) |
| `personas.cliente_registrado_en_app` | bienvenida bandeja + push + correo | `usuario_id`, `persona_uuid`, `cliente_uuid` |
| `pagos.pago_aplicado` | recibo correo + push + bandeja (transaccional) | `pago_uuid`, `credito_uuid`, `monto` ("1250.00"), `fecha` (Y-m-d), `cliente_persona_id` (o `cliente_persona_uuid`), `credito_folio?`, `folio_recibo?`, `recibo_uuid?`. Sin persona en la empresa → no hace nada. |

| `rutas.gestor_asignado` | push + bandeja «Nueva ruta asignada» al gestor (`gestor_ruta_asignada`, pantalla `ruta_dia`) | `ruta_uuid, ruta_clave, rol, gestor_uuid` |
| `rutas.cobertura_autorizada` | al volante: «Cobertura de ruta autorizada» (`cobertura`) | `cobertura_uuid, ruta_uuid, gestor_volante_uuid, desde, hasta` |
| `rutas.rotacion_ejecutada` | a cada `gestor_entrante_uuid`: nueva ruta | `movimientos[]` |
| `creditos.cartera_traspasada` | al gestor destino: «Cartera traspasada» (`cartera`) | `traspaso_uuid, folio, destino_usuario_id, procesados` |
| `cobranza.recordatorio_promesa` | al gestor titular del crédito, **solo si vence hoy** en la zona de la empresa (`promesa`) | `promesa_uuid, credito_uuid, monto, fecha_compromiso` |
| `sincronizacion.revision_resuelta` | al gestor: «Operación revisada» (`revision`) | `operacion_uuid, tipo, gestor_uuid` |
| `caja.entrega_pendiente` | prioridad alta a `destinatarios[]`: «Entrega de efectivo pendiente» (`entrega_caja`) | `entrega, caja, monto, minutos, destinatarios[]` |

Los avisos al gestor (`NotificarOperacionGestor`) van por push y bandeja con la clave idempotente
`tipo:uuid:usuario`. Un evento repetido no duplica la notificación.

Los consumidores se descubren con `handle(EventoOutbox $evento)` y filtran por `tipo`.
**Pendiente de Núcleo**: `PublicarEventoOutbox` despacha el evento por su nombre (`Event::dispatch($tipo, [$evento])`);
el autodescubrimiento de Laravel registra estos listeners por la clase `EventoOutbox`. Núcleo debe además
despachar el objeto (`Event::dispatch($this->evento)`) o puentear los nombres hacia los listeners.

## Configuración por empresa (tabla `configuraciones`, vía API `/comunicaciones/configuracion`)
`comunicaciones.fcm.cuenta_servicio` (JSON de cuenta de servicio, **cifrado** con `Crypt`; `PUT /configuracion/fcm`,
permiso `comunicaciones.integracion.configurar`; nunca se devuelve la llave), `comunicaciones.correo.remitente|nombre_remitente|responder_a`,
`comunicaciones.silencio.inicio|fin`, `comunicaciones.limite.*_por_minuto`.

## API v1 (`/api/v1/comunicaciones`, auth:sanctum + contexto de empresa)
| Método y ruta | Permiso |
|---|---|
| `POST dispositivos-push` · `DELETE dispositivos-push/{uuid}` | `comunicaciones.dispositivo_push.registrar_propio` · `.eliminar_propio` |
| `GET notificaciones` (cursor, `solo_no_leidas`, `categoria`) · `GET notificaciones/no-leidas` | `comunicaciones.notificacion.ver_propio` |
| `POST notificaciones/{uuid}/leida` · `POST notificaciones/leidas` | `comunicaciones.notificacion.marcar_leida_propio` |
| `GET preferencias` · `PUT preferencias` | `comunicaciones.preferencia.ver_propio` · `.editar_propio` |
| `GET plantillas[/{uuid}]`, `GET plantillas/marcadores` · `POST plantillas` · `PUT plantillas/{uuid}` · `POST plantillas/{uuid}/desactivar` · `POST plantillas/previsualizacion` | `comunicaciones.plantilla.ver/crear/editar/desactivar/previsualizar` |
| `GET programaciones[/{uuid}]` · `POST` · `PUT` · `POST …/pausar` · `POST …/reanudar` · `POST …/prueba` | `comunicaciones.programacion.ver/crear/editar/pausar/reanudar/probar` |
| `GET programaciones/{uuid}/ejecuciones` | `comunicaciones.ejecucion.ver` |
| `GET envios[/{uuid}]` (filtros estado, canal, desde, hasta, usuario, programacion) | `comunicaciones.envio.ver` |
| `GET configuracion` · `PUT configuracion` · `PUT configuracion/fcm` | `comunicaciones.configuracion.ver/editar`, `comunicaciones.integracion.configurar` |

Los permisos sobre lo propio terminan en `_propio`. **Pendiente de Seguridad**: los roles base solo dan
`*.*.ver_propio` al cliente; para la app cliente y las apps operativas hay que agregar `comunicaciones.*.*_propio`
(registrar token, marcar leídas, editar preferencias) a `cliente`, `gestor`, `ejecutivo`, `supervisor` y demás
roles internos (hoy `administrador_empresa` excluye `*.*.ver_propio`).
