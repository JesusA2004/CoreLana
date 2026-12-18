# API REST (v1)

Consumidores: apps Android/iOS (gestor y cliente) e integraciones. La UI web usa Inertia, no esta API.

## Convenciones generales

- **Versionado** en la ruta: `/api/v1/...`. Cambios incompatibles = nueva versión; dentro de una versión solo se
  agregan campos. Cada dominio publica sus rutas en `routes/api/v1/<dominio>.php` (nombres `api.v1.*`).
- **Autenticación**: `Authorization: Bearer <token>` (Sanctum), ligado a empresa + dispositivo (ver abajo).
- **Identificadores**: solo `uuid` (UUIDv7). Nunca se expone el `id` interno. Un uuid malformado responde 404; un uuid
  de otra empresa responde **404** (no se revela su existencia).
- **Montos**: cadenas decimales (`"1500.50"`), nunca números JSON. Tasas como fracción en cadena (`"0.600000000000"`).
- **Fechas**: ISO-8601 con zona (`2026-01-31T10:00:00-06:00`); fechas de negocio `YYYY-MM-DD`.
- **Idempotencia**: toda operación financiera (pagos, desembolsos, apertura/cierre de caja, transferencias, reversos,
  sincronización móvil) exige la cabecera `Idempotency-Key` (≤ 200 caracteres, p. ej. un UUID generado por el cliente).
  Un reintento con la misma llave y el mismo contenido devuelve la respuesta original; con distinto contenido → 409.
- **Correlación**: se acepta `X-Correlation-Id` (8 a 64 caracteres `[A-Za-z0-9-_.]`) o se genera; siempre vuelve en la
  respuesta y en `error.id_correlacion`.
- **Paginación por cursor**: `?por_pagina=25` (máximo 100) y `?cursor=<meta.next_cursor>`. Respuesta:
  `{ "data": [...], "links": {...}, "meta": { "per_page", "next_cursor", "prev_cursor", "path" } }`.
- **Recurso único**: `{ "data": { ... } }`. Creación → 201; eliminación → 204.

## Errores

Sobre uniforme:

```json
{ "error": { "codigo": "validacion", "mensaje": "Falta el correo electrónico.", "detalles": { "correo": ["Falta el correo electrónico."] },
             "errores": { "correo": ["Falta el correo electrónico."] }, "id_correlacion": "01J..." },
  "message": "Falta el correo electrónico.", "errors": { "correo": ["Falta el correo electrónico."] } }
```

- `mensaje` siempre es español claro para personas (qué falta o qué hacer); `codigo` es estable para las apps.
- 422: `error.errores` (y `errors` en la raíz, formato Laravel) trae los mensajes por campo para marcar cada campo.
- 429: cabecera `Retry-After` y `detalles.reintentar_en_segundos` cuando se conoce.
- 500: `codigo: error_interno`, `mensaje: "Algo no salió bien de nuestro lado. Ya quedó registrado; intenta de nuevo en un
  momento."` y `folio` (= `id_correlacion`) para soporte. Nunca incluye el texto de la excepción (solo en `depuracion`
  con `APP_DEBUG=true`, desarrollo local).
- Textos de validación: `lang/es/validation.php` (nombres de campo con artículo en `attributes`).

| HTTP | `codigo` (ejemplos) |
|---|---|
| 400 | `sin_token` |
| 401 | `no_autenticado`, `credenciales_invalidas`, `dispositivo_no_autorizado` |
| 403 | `no_autorizado`, motivo del Autorizador (`sin_permiso`, `fuera_de_ambito`, `monto_excede_limite`, `segregacion_funciones`…), `empresa_no_autorizada`, `usuario_bloqueado`, `dispositivo_pendiente_autorizacion`, `dispositivo_asignado_a_otro_usuario`, `suscripcion_inactiva`, `sin_contexto_empresa` |
| 404 | `no_encontrado` |
| 405 | `metodo_no_permitido` |
| 409 | `conflicto_idempotencia` |
| 419 | `sesion_expirada` (CSRF de la SPA) |
| 422 | `validacion`, `datos_invalidos`, `empresa_requerida`, `error_http` (reglas de negocio) |
| 429 | `demasiados_intentos`, `demasiadas_solicitudes` |
| 500 | `error_interno` (con `folio`) |

Implementación: `App\Dominios\Seguridad\Http\ErroresApi` (registrar en `bootstrap/app.php` con
`ErroresApi::registrar($exceptions)`) y `App\Dominios\Seguridad\Excepciones\ExcepcionApi` para errores de negocio
con código propio.

## Autenticación

| Método y ruta | Descripción |
|---|---|
| `POST /api/v1/autenticacion/token` | Inicio de sesión de dispositivo. Público, con límite de intentos. |
| `DELETE /api/v1/autenticacion/token` | Cierra la sesión actual (revoca el token). |
| `POST /api/v1/autenticacion/token/empresa` | `{empresa}`: emite un token para otra empresa del usuario con el mismo dispositivo y revoca el actual. |
| `GET /api/v1/autenticacion/sesiones` | Sesiones propias (uuid, dispositivo, empresa, último uso, vigencia, `actual`). |
| `DELETE /api/v1/autenticacion/sesiones/{uuid}` | Revoca una sesión propia (otra sesión ajena → 404). |
| `GET /api/v1/yo` | Perfil, empresa activa, empresas accesibles, roles, permisos efectivos, asignaciones y dispositivo. |

Solicitud de token:

```json
{
  "correo": "gestor@empresa.mx",
  "contrasena": "********",
  "empresa": "0193…",
  "dispositivo": { "identificador": "id-estable-del-equipo (≥16)", "plataforma": "android", "nombre": "Moto G", "modelo": "XT2", "version_app": "1.4.0" }
}
```

- `empresa` es opcional si el usuario tiene acceso a una sola; si tiene varias → 422 `empresa_requerida` con
  `detalles.empresas` (uuid, clave, nombre).
- Respuesta 201: `{ data: { token, tipo: "Bearer", expira_en, sesion_uuid, usuario, empresa, dispositivo: { uuid, estado } } }`.
- Un dispositivo nuevo puede quedar `pendiente` (403 `dispositivo_pendiente_autorizacion`) si la empresa exige
  autorización manual; un administrador lo autoriza en `POST /api/v1/organizacion/dispositivos/{uuid}/autorizar`.
- Límite: 5 intentos fallidos por minuto por correo e IP (429 `demasiados_intentos` con `detalles.reintentar_en_segundos`).

## Organización

Prefijo `/api/v1/organizacion` (todo requiere token y el permiso correspondiente, con ámbito):

| Recurso | Rutas |
|---|---|
| Regiones | `GET/POST regiones`, `GET/PATCH regiones/{uuid}`, `POST regiones/{uuid}/estado` |
| Zonas | `GET/POST zonas` (`?region=`), `GET/PATCH zonas/{uuid}`, `POST zonas/{uuid}/estado` |
| Sucursales | `GET/POST sucursales` (`?region= ?zona= ?estado=`), `GET sucursales/cercanas?latitud&longitud&radio_metros`, `GET/PATCH sucursales/{uuid}`, `POST sucursales/{uuid}/estado` |
| Tipos de nodo | `GET/POST tipos-nodo`, `PATCH tipos-nodo/{uuid}` |
| Nodos | `GET/POST nodos` (`?sucursal= ?estado_operativo=`), `GET/PATCH nodos/{uuid}`, `POST nodos/{uuid}/estado`, `POST nodos/{uuid}/responsable` |
| Geocercas | `GET/POST geocercas`, `GET geocercas/cercanas`, `GET/PATCH geocercas/{uuid}`, `POST geocercas/{uuid}/evaluar` |
| Horarios | `GET/POST horarios` (`?sucursal= ?nodo=`), `PATCH/DELETE horarios/{uuid}` |
| Dispositivos | `GET dispositivos`, `GET dispositivos/{uuid}`, `POST dispositivos/{uuid}/autorizar|bloquear|revocar|asignar` |

Los listados se filtran al alcance organizacional del usuario (una asignación de región ve las sucursales de su región).
