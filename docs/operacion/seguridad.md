# Seguridad operativa

Modelo de permisos, multiempresa, tokens y bajas: `docs/seguridad.md` y `docs/permisos.md`.
Aquí: secretos, llaves, autenticación de administradores y red.

## 1. Secretos

- Fuente única: un **gestor de secretos** (AWS Secrets Manager / SSM, GCP Secret Manager, Vault,
  Doppler o equivalente). El orquestador inyecta variables al contenedor al arrancar; la imagen no
  lleva secretos y `config:cache` se genera en el arranque (docker/bin/entrypoint.sh).
- `.env.produccion.example` lista todas las variables con marcadores `CAMBIAR_*`. Nunca commitear
  valores reales; `.env*` está en `.gitignore` y `.dockerignore`.
- Acceso a secretos de producción: solo el rol de despliegue y dos personas de plataforma, con
  registro de acceso. Ningún desarrollador necesita secretos de producción para trabajar.
- Secretos por empresa (API keys de buró, credenciales de proveedores) viven **en la base**,
  cifrados con `APP_KEY` (cast `encrypted:array`, ocultos en serialización), no en variables.

## 2. Llaves y rotación

| Llave | Protege | Rotación |
|---|---|---|
| `APP_KEY` | Cookies/sesión, PII cifrada (`*_cifrado`, cast `encrypted`), credenciales de buró por empresa | Anual o ante sospecha (ver §2.1) |
| `PERSONAS_CLAVE_HASH` | HMAC de búsqueda de CURP/RFC/teléfono (dedupe de personas) | Solo ante compromiso (ver §2.2) |
| `PEOPLE_API_TOKEN`, `PEOPLE_WEBHOOK_SECRETO` | Integración con People | Semestral, coordinada con People |
| Credenciales de BD (`DB_PASSWORD`, `DB_REPORTES_PASSWORD`) | PostgreSQL | Semestral, con doble usuario o `ALTER ROLE` + reinicio escalonado |
| `REDIS_PASSWORD`, S3, SMTP | Infraestructura | Semestral |
| Frase pgBackRest | Respaldos | No se rota en sitio: un respaldo nuevo con la frase nueva, y la vieja se conserva mientras existan respaldos con ella |

### 2.1 Rotar `APP_KEY` (PII cifrada y API keys de buró)

1. Generar la llave nueva (`php artisan key:generate --show`) en una máquina segura.
2. Desplegar con `APP_KEY=<nueva>` y `APP_PREVIOUS_KEYS=<anterior>` (Laravel descifra con
   cualquiera de las dos y cifra con la nueva). Se cierran las sesiones web.
3. Recifrar en segundo plano todas las columnas cifradas (PII de personas y
   `configuraciones_buro_empresa.credenciales_cifradas`) leyendo y guardando cada fila por lotes,
   **con auditoría** del proceso (no de los valores). *Pendiente*: comando
   `corelana:seguridad:recifrar` (no existe aún).
4. Cuando el recifrado termine y se verifique, quitar la llave anterior de `APP_PREVIOUS_KEYS`.

### 2.2 `PERSONAS_CLAVE_HASH` — crítico

`config/personas.php` usa `PERSONAS_CLAVE_HASH` y, **si no está definida, cae a `APP_KEY`**. En
producción debe definirse siempre, distinta de `APP_KEY`: si cae a `APP_KEY`, rotar `APP_KEY`
invalida todos los hashes de búsqueda y rompe la deduplicación de personas (una persona podría
duplicarse por empresa). Rotarla exige recalcular todos los hashes en una ventana controlada;
solo hacerlo ante compromiso.

### 2.3 API keys de buró por empresa

- Se capturan por la UI/API con permiso específico, se guardan cifradas y nunca se devuelven ni
  se registran. Rotación: el administrador de la empresa captura la nueva; la anterior se revoca
  en el proveedor el mismo día. La consulta al buró ocurre fuera de transacciones que bloquean filas.
- Simulador sandbox en pruebas; nunca credenciales reales fuera de producción.

## 3. Autenticación de administradores

- **2FA opcional, elección de cada usuario.** Decisión del dueño del producto: no se fuerza por
  rol ni por política para ningún rol (incluidos superadministrador y administrador de empresa).
  Si se habilita la función de Fortify (`Features::twoFactorAuthentication`, hoy no activa en
  `config/fortify.php`), cada usuario decide si la activa en su perfil.
- Controles que sí aplican a todos: límite de intentos de inicio de sesión (Laravel + `limit_req`
  de nginx), bloqueo de usuario, tokens de dispositivo revocables, baja que revoca accesos/cajas/
  dispositivos, y auditoría de inicios de sesión y cambios de permisos.
- El rol superadministrador es por consola auditada (no asignable por API); mantener ≤ 3 cuentas
  nominativas, nunca compartidas.
- Tokens Sanctum: `expiration` es `null` en `config/sanctum.php`; la vigencia la fija el emisor
  de tokens de dispositivo (`expira_en` en la respuesta de `POST /api/v1/autenticacion/token`).
  Revisar esa vigencia al activar producción.

## 4. Red y plataforma

- TLS 1.2+ en el balanceador; HSTS al confirmar que todo el tráfico es HTTPS.
- PostgreSQL, Redis, MinIO/S3 y PgBouncer en red privada; sin puertos públicos. En el compose de
  staging los puertos solo se publican en `127.0.0.1`.
- `TRUSTED_PROXIES` limitado a las subredes del balanceador.
- Contenedores como usuario no root (uid 10001); sistema de archivos de solo lectura salvo
  `storage/` y `/run`; sin `--privileged`. Chrome corre con `BROWSERSHOT_SIN_SANDBOX=true` solo
  dentro del contenedor aislado (ver si el runtime permite user namespaces para quitarlo).
- `composer audit` / `npm audit` semanales (`.github/workflows/auditoria-dependencias.yml`) y
  escaneo de la imagen antes de cada release.
- Webhooks entrantes (People) con firma HMAC y tolerancia de tiempo (`PEOPLE_WEBHOOK_*`).
