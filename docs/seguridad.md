# Seguridad

Dueño: dominio **Seguridad** (`app/Dominios/Seguridad`, migraciones `2026_01_03_*`). Permisos y autorización: ver
[permisos.md](permisos.md). API de autenticación: ver [api.md](api.md#autenticación).

## Tablas

| Tabla | Propósito |
|---|---|
| `permissions`, `roles`, `model_has_roles`, `model_has_permissions`, `role_has_permissions` | spatie/laravel-permission con teams = `empresa_id`. `permissions` es global, con metadatos (`dominio`, `descripcion`, `sensible`, `por_monto`, `dual`). |
| `asignaciones_organizacionales` | Dónde opera un usuario: `nivel` (empresa, region, zona, sucursal, nodo, caja) + id del nivel, rol opcional, vigencia y revocación. CHECK de coherencia nivel/ids y FK compuestas `(empresa_id, X_id)`. `caja_id` sin FK hasta que exista `cajas` (dominio Caja). |
| `limites_autorizacion` | Monto máximo por permiso para un rol **o** un usuario (CHECK). |
| `solicitudes_autorizacion`, `aprobaciones_autorizacion` | Autorización dual genérica. Las aprobaciones son inmutables (trigger). |
| `delegaciones`, `delegaciones_permisos` | Delegación temporal de permisos. |
| `users` (+columnas) | `uuid` (UUIDv7, `DEFAULT uuidv7()`), `es_superadministrador`, `bloqueado_en`, `motivo_bloqueo`, `ultimo_acceso_en`. |
| `personal_access_tokens` (+columnas) | `uuid` público de la sesión, `empresa_id`, `dispositivo_id`. |

## Multiempresa y contexto

- Un usuario puede pertenecer a varias empresas: tiene acceso a las empresas activas donde posee una asignación
  vigente (`AccesoEmpresas`). Los usuarios cliente de la app (`users.tipo_usuario = 'cliente'`, dominio Personas)
  acceden solo a su `users.empresa_id` y no tienen jerarquía organizacional.
- Middleware `App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa` (siempre después de `auth`/`auth:sanctum`):
  - **API**: la empresa es la del token. En cada solicitud valida que el dispositivo siga autorizado y asignado al
    usuario (si no, borra el token → 401), que el usuario no esté bloqueado y que conserve acceso a la empresa (403).
  - **Web**: empresa activa en sesión (`empresa_activa_id`) validada contra las asignaciones; si no hay o dejó de ser
    válida, toma la primera accesible. Selector: `POST /empresa-activa {empresa: uuid}` (regenera la sesión, auditado).
  - Fija `ContextoEmpresa` y el team de spatie (`setPermissionsTeamId`).
  - Si la empresa tiene suscripciones y ninguna está vigente → 403 `suscripcion_inactiva`.
- Empresa actual en código: `app(\App\Nucleo\Tenancy\ContextoEmpresa::class)->idRequerido()`.

## Superadministrador de plataforma

- Bandera `users.es_superadministrador` (no asignable masivamente; no hay endpoint que la active). No es un rol.
- Puede entrar a cualquier empresa activa, pero **debe elegirla** explícitamente (no hay empresa por defecto).
- Cada autorización concedida por esta vía se audita (`seguridad.superadministrador.autorizacion`), igual que la
  entrada a una empresa donde no tiene asignación (`seguridad.superadministrador.contexto_empresa`, `.token_empresa`).
- **No** omite la segregación de funciones: no puede aprobar lo que él mismo solicitó.
- `Gate::before` le concede los Gates de Laravel; la autorización de negocio pasa por el Autorizador.

## Dispositivos y tokens (apps móviles)

- Login: `POST /api/v1/autenticacion/token` con el identificador del dispositivo. El identificador se guarda solo
  como HMAC-SHA256 con la llave de la aplicación (`dispositivos.identificador_hash`).
- Primer inicio de sesión desde un equipo: se registra `autorizado` o `pendiente` según la configuración de empresa
  `seguridad.dispositivos.autorizacion_automatica` (por defecto `true`). Un equipo asignado a otro usuario,
  pendiente, bloqueado o revocado no recibe token.
- Un token por (usuario, dispositivo, empresa); vigencia `seguridad.token.dias_vigencia` (por defecto 30 días).
  Habilidades: `empresa:<uuid>`, `dispositivo:<uuid>` (informativas; la autorización usa permisos).
- Bloquear o revocar un dispositivo borra sus tokens. Bloquear un usuario (`BloquearUsuario`) borra todos sus tokens
  y sesiones web en toda la plataforma. La baja de colaborador usa `DarDeBajaUsuario` (ver abajo).
- `ProveedorSeguridad` registra `Sanctum::authenticateAccessTokensUsing`: un token de un usuario bloqueado o dado de
  baja se rechaza (401) aunque siguiera en la base (falla cerrado). El inicio de sesión de una cuenta bloqueada o dada
  de baja se niega con el mensaje genérico (ver "Inicio de sesión") y se audita `seguridad.autenticacion.denegada`;
  la escucha `DenegarAccesoUsuarioBloqueado` (evento `Validated`) cubre además cualquier `Auth::attempt` del guard web.

## Inicio de sesión

Web (Fortify, `POST /login`, campos `email`, `password`, `remember`) y apps (`POST /api/v1/autenticacion/token`,
campos `correo`, `contrasena`) comparten `App\Dominios\Seguridad\Servicios\GuardiaInicioSesion`. Capas, de la más
barata a la más cara (al entrar, `RespuestaInicioSesion` regresa a la ruta que se intentaba abrir —`url.intended`,
solo rutas locales, nunca `/login` ni `/api`— o a `fortify.home`; en JSON: `{"data": {"redireccion": "/...", "dos_pasos": false}}`):

1. **Validación de forma sin base de datos ni hash** (`GuardiaInicioSesion::reglas()`, en `SolicitudInicioSesionWeb`
   —enlazada en lugar del `LoginRequest` de Fortify— y `SolicitudEmitirToken`): correo `bail|required|string|max:254|email:rfc`
   (sin DNS), contraseña `bail|required|string|min:8|max:128` (una contraseña enorme nunca llega a bcrypt). Arreglos u
   otros tipos se rechazan. El correo se recorta y se pasa a minúsculas. Mensajes en `lang/es/validation.php`.
2. **Campo trampa** `sitio_web` (solo formulario web, oculto para personas): si llega con valor → 422 con el mismo
   mensaje genérico, sin consultar usuarios; solo se registra en el log (`seguridad.autenticacion.trampa`, hash de IP).
   Si el campo no viene, no pasa nada. En recuperación de contraseña responde la misma confirmación genérica sin enviar.
3. **Límites por ruta** (limitadores `login`, `login-api`, `recuperar-contrasena` en `FortifyServiceProvider`):
   5 por minuto por correo+IP y 20 por minuto por IP. Un acceso correcto reinicia el contador por correo+IP. 429 con
   `Retry-After` y mensaje en español ("Hiciste demasiados intentos. Espera N segundos/minutos…"); el formulario web
   (Inertia) regresa con el aviso en el campo `email` y la misma cabecera.
4. **Bloqueo temporal por cuenta** (por hash del correo, exista o no la cuenta, en caché): 10 fallos en 15 minutos
   bloquean 15 minutos; cada bloqueo dentro de las 24 h siguientes duplica la espera (30, 60… tope 24 h). Mientras
   dura, se responde 429 antes de consultar usuarios, aun con la contraseña correcta. Se audita
   `seguridad.autenticacion.cuenta_bloqueada_temporalmente` (hash del correo, canal, segundos, nivel) y, si la cuenta
   existe, se avisa en la bandeja (categoría `seguridad`) a los `administrador_empresa` de sus empresas.
5. **Verificación**: consulta Eloquent con parámetros enlazados; si el correo no existe se hace `Hash::check` contra
   un hash ficticio del mismo costo (tiempo parecido). Correo inexistente, contraseña equivocada y cuenta bloqueada o
   dada de baja responden **exactamente igual**: web 422 `"Correo o contraseña incorrectos."` en `email`; API 401
   `credenciales_invalidas`. Cada fallo audita `seguridad.autenticacion.fallida` (solo hash del correo, nunca la
   contraseña). El guard web conserva además la caja de tiempo de Fortify (`auth.timebox_duration`).

**Recuperación de contraseña** (`POST /forgot-password`, `POST /reset-password`): las rutas se redeclaran en
`routes/dominios/seguridad.php` con el limitador `recuperar-contrasena`; `SolicitudRecuperarContrasena` valida el
correo igual que el login; `RespuestaRecuperacionGenerica` responde siempre "Si el correo está registrado, te enviamos
un enlace…" (exista o no el correo, o aunque el broker lo limite). Pendiente: el correo de recuperación se envía en
línea; encolarlo igualaría también el tiempo de respuesta.

**Inyección SQL**: todas las consultas de autenticación usan Eloquent/Query Builder con parámetros enlazados. Las
interpolaciones en SQL crudo del resto de `app/` (geocercas, particiones, reportes de gastos/cortes, documentos de
pago) usan solo constantes del código o listas blancas, nunca datos del usuario.

## Módulo de sesiones

Vista unificada `SesionAcceso` (web Fortify + tokens Sanctum de las apps): `uuid`, `tipo` web|app, dispositivo
(nombre, modelo, plataforma, versión de app), navegador y SO (analizador simple `Datos\AgenteUsuario`), IP,
`iniciada_en`, `ultima_actividad_en`, `expira_en`, `es_actual`, `estado` activa|cerrada|revocada|expirada,
`cerrada_en`, `cerrada_por`, `motivo`.

- Historial durable `historial_sesiones` (migración 2026_01_03_000400). App: `uuid` = `personal_access_tokens.uuid`.
  Web: el uuid se guarda en la sesión (`_seguridad_sesion`, sobrevive a la regeneración de Fortify); sesiones sin esa
  clave reciben un uuid derivado (HMAC del id de sesión, nunca el id). Se registra en login/logout
  (`RegistrarInicioSesionWeb`/`RegistrarCierreSesionWeb`), emisión/reemplazo/cierre de tokens, revocación, baja y
  vencimiento. Un trigger `AFTER DELETE` en `personal_access_tokens` cierra la fila si alguien borra un token sin
  pasar por el servicio. Reconciliación perezosa al listar y comando `corelana:sesiones:conciliar`.
- Minimización: se guarda la IP truncada (IPv4 /24, IPv6 /48) y solo navegador/SO, no el user-agent completo. Sin
  `seguridad.sesion.ver_todas` la IP se muestra enmascarada (`a.b.*.*`).
- Estados (`EstadoSesion`): `activa → cerrada | revocada | expirada`, terminales. Motivos: `cerrada_por_usuario`,
  `revocada_por_administrador`, `cierre_de_sesion`, `reemplazada_por_nuevo_inicio`, `cambio_de_empresa`,
  `token_vencido`, `sesion_expirada`, `usuario_bloqueado`, `baja_usuario`, `dispositivo_no_autorizado`.
- Cerrar una sesión web borra su fila de `sessions` y rota el `remember_token` (la cookie «recordarme» deja de servir).
  Las sesiones activas no se eliminan (409 `sesion_activa`); solo se eliminan registros cerrados.
- Las sesiones web no tienen empresa: las ve la propia persona y un administrador de cualquier empresa donde el
  titular trabaje; los tokens se filtran a la empresa del administrador.

API (`/api/v1/seguridad`, también web en `/seguridad/sesiones`), paginación por cursor:

| Ruta | Permiso |
|---|---|
| `GET sesiones` | `seguridad.sesion.ver_propias` |
| `POST sesiones/{uuid}/cerrar`, `POST sesiones/cerrar-todas` (`excepto_actual`, por defecto `true`) | `seguridad.sesion.cerrar_propias` |
| `DELETE sesiones/{uuid}`, `DELETE sesiones` (cerradas) | `seguridad.sesion.eliminar_propias` |
| `GET usuarios/{uuid}/sesiones` | `seguridad.sesion.ver_todas` + ámbito |
| `POST usuarios/{uuid}/sesiones/{s}/cerrar`, `.../sesiones/cerrar-todas` | `seguridad.sesion.cerrar_todas` + ámbito |
| `DELETE usuarios/{uuid}/sesiones/{s}`, `DELETE usuarios/{uuid}/sesiones` | `seguridad.sesion.eliminar_todas` + ámbito |

Ámbito sobre el titular (`ServicioTitulares`): el actor debe tener el permiso en una asignación que cubra alguna de
las asignaciones del titular en la empresa (o nivel empresa para clientes); un titular sin relación con la empresa
da 404; un superadministrador solo lo administra otro superadministrador (`titular_protegido`).
Rutas antiguas `GET|DELETE /api/v1/autenticacion/sesiones` se conservan como alias de las propias.

## Baja y reactivación de usuarios

`DarDeBajaUsuario` (manual: `POST /api/v1/seguridad/usuarios/{uuid}/baja` con `motivo`, permiso
`seguridad.usuario.dar_de_baja`; automática: consumidor idempotente `ConsumirBajaColaborador` del evento
`personas.colaborador_dado_de_baja`). En **una transacción**: finaliza asignaciones de la empresa, retira sus roles y
delegaciones, revoca los tokens de la empresa, desactiva sus dispositivos push (`ServicioDispositivosPush::eliminar`)
y, si ya no le queda acceso a ninguna empresa (o es cliente), **baja total**: `bloqueado_en` + `dado_de_baja_en`,
borra todos los tokens y sesiones web y rota el `remember_token`. Protecciones: no a sí mismo, no al último
`administrador_empresa`, no a un superadministrador. Idempotente (`ya_estaba`).

Evento outbox `seguridad.usuario_dado_de_baja` (empresa del contexto), carga: `usuario_id`, `usuario_uuid`,
`fecha_baja`, `motivo`, `origen` (`manual` | `personas:<origen>`), `evento_origen_uuid`, `baja_total`, `cajas_ids`,
`sucursales_ids`, `nodos_ids` (de las asignaciones finalizadas; Caja/Organización deben cerrar o reasignar),
`asignaciones_finalizadas`, `tokens_revocados`, `sesiones_web_eliminadas`, `push_desactivados`.

`ReactivarUsuario` (`POST .../reactivar`, `seguridad.usuario.reactivar`, auditado, evento
`seguridad.usuario_reactivado`): quita el bloqueo y la baja, rota el `remember_token`, **no** restaura asignaciones,
roles ni sesiones; hay que asignar de nuevo. Una reactivación del colaborador en Personas no devuelve accesos.
`DesbloquearUsuario` rechaza a un usuario dado de baja (409 `usuario_dado_de_baja`).

**Sin autoeliminación de cuentas**: `DELETE /settings/profile` responde 403 ("pide a tu administrador que te dé de
baja"). Una cuenta del personal solo se da de baja por `DarDeBajaUsuario` (revoca cajas, dispositivos, tokens y deja la
cartera pendiente de traspaso, auditado).

## Administración de seguridad (API)

`/api/v1/seguridad`: `permisos`, `roles` (CRUD), `usuarios/{uuid}/roles` (asignar/retirar), `asignaciones` (CRUD),
`limites` (CRUD; montos como cadena), `delegaciones` (crear/listar/revocar). Reglas: nadie se otorga nada a sí mismo
(`segregacion_funciones`), nadie otorga permisos o límites que no tiene (`escalamiento_privilegios`),
`administrador_empresa` solo lo modifica un superadministrador (`rol_protegido`), los roles base no se eliminan
(`rol_base`) ni los roles en uso (`rol_en_uso`), y no se puede quitar al último administrador (`ultimo_administrador`).
El consumidor `AsignarRolClienteRegistrado` (`personas.cliente_registrado_en_app`) asigna el rol `cliente`.

**Directorio** `GET /api/v1/seguridad/usuarios` (`seguridad.usuario.ver`): usuarios no bloqueados con asignación vigente
en la empresa **dentro del alcance del actor**; filtros `q` (nombre), `permiso` (el rol de la asignación lo otorga),
`rol`, `sucursal` (uuid; incluye asignaciones de empresa/zona/región que la cubren). Devuelve `uuid`, `nombre`,
`roles`, `sucursales[{uuid,nombre}]`, `alcance_empresa`; nunca correo ni id interno. Paginación por cursor estándar.

## Auditoría

Toda escritura de Seguridad y Organización se registra con `Auditoria::registrar()` en la misma transacción, por
ejemplo: `seguridad.asignacion.creada|revocada`, `seguridad.limite.configurado`, `seguridad.delegacion.creada|revocada`,
`seguridad.usuario.bloqueado|dado_de_baja|reactivado`, `seguridad.sesion.cerrada|eliminada`, `seguridad.rol.creado|editado|eliminado|asignado|retirado`,
`seguridad.autenticacion.denegada`, `seguridad.token.emitido|rechazado|revocado`, `seguridad.autenticacion.fallida` (solo el
hash del correo), `seguridad.solicitud_autorizacion.*`, `seguridad.roles_base.sincronizados`.

## Pendientes conocidos

- Restricción por **horario** de operación en el Autorizador (los horarios ya existen en `horarios_operacion`).
- API de solicitudes de autorización dual (las acciones existen).
