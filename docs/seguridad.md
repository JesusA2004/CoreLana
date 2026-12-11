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
  en toda la plataforma: la baja de colaborador (Personas) debe invocar esta acción.
- Límite de intentos de inicio de sesión: 5 por minuto por correo e IP, además de 20 por minuto por IP en la ruta.

## Auditoría

Toda escritura de Seguridad y Organización se registra con `Auditoria::registrar()` en la misma transacción, por
ejemplo: `seguridad.asignacion.creada|revocada`, `seguridad.limite.configurado`, `seguridad.delegacion.creada|revocada`,
`seguridad.usuario.bloqueado`, `seguridad.token.emitido|rechazado|revocado`, `seguridad.autenticacion.fallida` (solo el
hash del correo), `seguridad.solicitud_autorizacion.*`, `seguridad.roles_base.sincronizados`.

## Pendientes conocidos

- Restricción por **horario** de operación en el Autorizador (los horarios ya existen en `horarios_operacion`).
- API de administración de roles, asignaciones, límites, delegaciones y solicitudes (las acciones existen; faltan las
  rutas, que llegan con la UI).
- Prevención de escalamiento de privilegios al asignar roles (que un administrador no otorgue más de lo que tiene).
