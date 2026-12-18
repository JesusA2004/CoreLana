# Auditoría: consulta de la bitácora

La bitácora `bitacoras_auditoria` (núcleo, migración `2026_01_01_000100`) se escribe con
`App\Nucleo\Auditoria\Auditoria::registrar()` en la misma transacción de cada operación sensible. Es
inmutable (trigger `corelana_prohibir_modificacion`), está particionada por mes (`creado_en`) con partición
DEFAULT y enmascara claves sensibles al escribir (`password`, `token`, `curp`, `rfc`, `clabe`, ...). Este
módulo permite **consultar** lo que pasó en el sistema; nunca modifica la bitácora.

Código: `app/Nucleo/Auditoria/{ConsultaBitacora,FiltrosBitacora,CatalogoEntidadesAuditables}.php`,
API en `app/Dominios/Auditoria/Http/Controladores/BitacoraControlador.php`, rutas en
`routes/api/v1/auditoria.php`, pruebas en `tests/Feature/Auditoria`.

## Permisos

| Permiso | Uso |
|---|---|
| `auditoria.bitacora.ver` | Búsqueda e historial de una entidad (sin valores antes/después) |
| `auditoria.bitacora.ver_detalle` | Detalle con valores antes/después y diferencias (sensible) |
| `auditoria.bitacora.exportar` | Reservado para la exportación asíncrona (ver abajo) |

Siempre en la empresa del contexto (token). Las filas de plataforma (`empresa_id` NULL) no son visibles
por esta API. El dominio Seguridad declaró antes `seguridad.bitacora.ver/exportar` sin endpoint; **se retiraron**
del catálogo. En una base ya sincronizada quedan como huérfanos (el sincronizador los reporta) y se
borran, junto con sus asignaciones a roles (cascada de spatie), con
`php artisan corelana:permisos:sincronizar --eliminar-huerfanos`.

## Endpoints (`/api/v1/auditoria`)

| Método y ruta | Descripción |
|---|---|
| `GET bitacora` | Búsqueda. `desde` y `hasta` **obligatorios**; rango máximo `corelana.auditoria.rango_maximo_dias` (93, env `CORELANA_AUDITORIA_RANGO_MAXIMO_DIAS`). Filtros: `usuario` (uuid), `accion` (prefijo, p. ej. `creditos.`), `entidad_tipo` + `entidad_uuid`, `ip` (dirección o red CIDR), `correlacion` (id de correlación), `por_pagina` (≤ 200), `cursor`. |
| `GET bitacora/{referencia}` | Detalle: `valores_antes`, `valores_despues`, `diferencias` (`[{campo, antes, despues}]`, claves anidadas en notación de punto), `metadatos`, `agente_usuario`. |
| `GET entidades/{tipo}/{uuid}` | Historial de una entidad (`credito`, `sesion_caja`, `persona`, `user`, ...). Rango opcional. |

- Fechas sin hora = días completos en la zona horaria de la empresa (`hasta` inclusivo); con hora, ISO-8601.
- `tipo` es el nombre del modelo en snake_case (`CatalogoEntidadesAuditables`); la API nunca expone
  nombres de clase ni ids internos. `referencia` y `cursor` son valores opacos cifrados con la APP_KEY.
- Errores: `rango_invalido`, `rango_excedido`, `ip_invalida`, `cursor_invalido`, `entidad_tipo_desconocido`
  (422); referencia ajena o manipulada → 404.

## Rendimiento: poda de particiones e índices

- El rango obligatorio sobre `creado_en` (llave de partición) hace que PostgreSQL solo abra las particiones
  del rango: un mes ⇒ una partición (la prueba `un rango de un mes poda las particiones` verifica el
  `EXPLAIN`). Sin rango, una búsqueda recorrería 24+ particiones.
- Paginación por cursor `(creado_en, id) DESC` (comparación de filas), nunca OFFSET.
- Índices (todos empiezan por `empresa_id`):
  `(empresa_id, creado_en DESC, id DESC)`, `(empresa_id, recurso_uuid, creado_en DESC) WHERE recurso_uuid IS NOT NULL`
  (historial de entidad: una búsqueda de índice por partición), `(empresa_id, usuario_id, creado_en DESC)`;
  dentro del rango. El prefijo de acción (`LIKE 'x%'`) se filtra recorriendo el índice por fecha: un índice
  `(empresa_id, accion varchar_pattern_ops, creado_en)` se midió y el planificador no lo usó (1,2 ms igual), así
  que no se creó.
  Se retiró `(recurso_tipo, recurso_id)` (sin empresa y sin lectores). La correlación y la IP se filtran
  dentro del rango (no justifican índice propio en una tabla de escritura intensiva).
- La consulta lee del primario: la bitácora se consulta justo después de los hechos en investigaciones.

## Particiones

`ParticionesAuditoria::crear()` crea el mes actual y siguientes. Si DEFAULT ya contiene filas del rango,
no las borra (inmutable): separa DEFAULT, crea las particiones y un DEFAULT nuevo, reinserta por la tabla
madre conservando `id` (`OVERRIDING SYSTEM VALUE`), verifica el conteo y elimina la tabla anterior.
El comando existente `corelana:auditoria:particiones` (routes/console.php) aún falla si DEFAULT tiene filas
del mes; debería delegar en `ParticionesAuditoria::crear()` (pendiente).

## Retención y archivo

Ver [retencion-datos.md](retencion-datos.md): las particiones con más de 24 meses se exportan a NDJSON
comprimido con manifiesto SHA-256, se verifican y solo entonces se separan y eliminan
(`corelana:auditoria:archivar`). La tabla en línea se mantiene pequeña; la conservación legal la cubre el archivo.

## Exportación

`auditoria.bitacora.exportar` queda declarado. La exportación debe ser asíncrona en la cola `reportes`
usando el motor del dominio Reportes (solicitudes_reporte/exportaciones, streaming por cursor, archivo en
`empresas/{uuid}/...`) cuando exista; no se implementa una exportación síncrona.
