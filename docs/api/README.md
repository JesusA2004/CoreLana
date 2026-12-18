# Contrato OpenAPI de la API v1

`docs/api/openapi.json` (OpenAPI 3.1) se **genera** desde las rutas registradas; no se edita a mano.
Convenciones de la API: `docs/api.md`.

```bash
php artisan corelana:api:openapi              # regenera docs/api/openapi.json
php artisan corelana:api:openapi --verificar  # código 1 si el archivo no está al día (CI)
php artisan corelana:api:openapi --salida=/ruta/otro.json
```

Tipos TypeScript para la UI (interfaces de ruta, consulta y cuerpo por `operationId`, mapa
`operacionesApi` con método/ruta/permiso/idempotencia, `Decimal = string`, `Sobre<T>`, `PaginaCursor<T>`):

```bash
php artisan corelana:api:tipos              # escribe resources/js/types/api.generated.ts
php artisan corelana:api:tipos --verificar  # código 1 si no está al día (CI)
```

No requiere base de datos. Salida determinista (sin fechas ni hosts del entorno): el diff en git
muestra solo cambios del contrato. Regenerar en el mismo commit que cambia rutas o reglas.

## Qué se extrae y de dónde

Implementación: `app/Nucleo/Api/OpenApi/` (`GeneradorOpenApi`, `AnalizadorControlador` con
nikic/php-parser, `TraductorReglas`).

| Dato | Fuente |
|---|---|
| Rutas, verbos, `operationId` | Rutas `/api/v1/*` (nombre `api.v1.<x>` ⇒ `operationId` `<x>`); tag = primer segmento |
| Parámetros de ruta | `parameterNames()`; `whereUuid` ⇒ `format: uuid` |
| Cuerpo / query | Reglas de `$request->validate([...])`, `Validator::make`, `$this->validar*`, variable `$reglas`, o `rules()` de un FormRequest. GET/DELETE ⇒ parámetros de consulta |
| Tipos | `string/integer/boolean/array`, `uuid`, `email`, `date_format:Y-m-d` ⇒ `date`, `in:`/`Rule::in`/`Rule::enum`/`X::cases()` ⇒ `enum`, `min/max/size/between`, `regex` ⇒ `pattern`, `nullable` ⇒ `[tipo, "null"]`, `a.*.b` ⇒ objetos/arreglos anidados |
| Montos | `decimal:*`, regex decimal o `numeric` con nombre de monto/tasa ⇒ `type: string, format: decimal` (nunca number) |
| Permiso | `x-permiso` (primero) y `x-permisos`: constantes `Permisos::*` o literales que coinciden con un permiso de los catálogos `app/Dominios/<D>/Permisos.php` |
| Idempotencia | `x-idempotente` + cabecera `Idempotency-Key` requerida si la acción llama `idempotente()`/`claveIdempotencia()`, recibe `Idempotencia` o lee la cabecera |
| Seguridad | `auth:sanctum` ⇒ `bearerAuth`; rutas públicas `security: []`; `signed` ⇒ `x-url-firmada` |

Si la acción no muestra reglas/permiso/idempotencia directamente, se analiza un nivel de los
`$this->ayudante()` que invoca.

## Límites conocidos

- **Respuestas** genéricas (`{data: ...}` y el sobre de error); los recursos no se describen aún.
- **Permisos verificados en servicios** (p. ej. `SolicitudesDesembolsoControlador@autorizar`,
  `GastosControlador@*`, `ReestructurasControlador@*`) no aparecen en `x-permiso`: la autorización
  existe, pero ocurre fuera del controlador. Unas ~100 de ~730 operaciones.
- **Idempotencia por contenido**: `POST /sincronizacion/operaciones` y `POST /desembolsos/campo`
  son idempotentes por `uuid_operacion`/`origen_offline_uuid` del cuerpo (ADR 0006), no por la
  cabecera; no se marcan `x-idempotente`.
- Reglas construidas dinámicamente (dependientes del usuario o la ruta) se omiten.
