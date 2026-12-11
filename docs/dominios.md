# Dominios

Cada dominio agrega su sección. Propietarios de tablas y rangos de migración: ver `CLAUDE.md`.

## Organización

Código: `app/Dominios/Organizacion` · Migraciones `2026_01_02_*` · Rutas `routes/api/v1/organizacion.php`.

**Jerarquía configurable**: Corporativo → Empresa → Región → Zona → Sucursal → Nodo operativo (→ Caja, dominio Caja).
Región y zona son opcionales: una zona puede colgar directo de la empresa y una sucursal directo de la empresa, de una
región o de una zona. Las FK compuestas `(empresa_id, X_id)` impiden mezclar unidades de empresas distintas, y
`sucursales.region_id` se desnormaliza desde la zona (no se acepta una región incoherente con la zona).

| Tabla | Notas |
|---|---|
| `regiones`, `zonas` | clave única por empresa, responsable, estado `activa/inactiva`. |
| `sucursales` | código único por empresa, dirección, `ubicacion geography(Point,4326)` (GiST) con `latitud/longitud` generadas, zona horaria propia opcional, límites `limite_efectivo`, `limite_desembolso_diario` NUMERIC(24,2). |
| `tipos_nodo` | Tipos configurables por empresa sobre clases base: fijo, movil, ruta_cobranza, punto_atencion, punto_pago, modulo_temporal, oficina_auxiliar (`CrearTiposNodoBase`). |
| `nodos_operativos` | código, sucursal, tipo, responsable, ubicación y `cobertura geography(MultiPolygon)` opcionales, `limite_efectivo`, `estado_operativo` (activo ⇄ suspendido → inactivo → cerrado). |
| `historial_asignaciones_nodo` | Un renglón vigente por nodo (índice único parcial); cada cambio de responsable o de estado cierra el vigente y abre otro. |
| `geocercas` | Ver docs/geolocalizacion.md. |
| `horarios_operacion` | Por sucursal **o** nodo (CHECK), día ISO 1–7, apertura < cierre, zona horaria. |
| `dispositivos` | Equipos por empresa: HMAC del identificador, plataforma, usuario asignado, estado (pendiente → autorizado ⇄ bloqueado → revocado), última conexión. |
| `planes`, `modulos_plan`, `limites_plan` | Catálogo SaaS de plataforma (sin empresa). |
| `suscripciones`, `modulos_empresa` | Suscripción vigente por empresa y activación de módulos. |
| `configuraciones` | Clave/valor **tipado** por empresa (JSONB justificado: almacén tipado; los decimales se guardan como cadena). Servicio `ServicioConfiguracion`. |

**SaaS** (`ServicioSuscripcion`): sin suscripciones registradas la empresa opera como "plan interno" sin límites; con
suscripciones exige una vigente (`prueba`/`activa`). `moduloActivo()` usa `modulos_empresa` y, si no hay registros,
los módulos del plan. `limite($empresa, 'sucursales'|'nodos_operativos'|'dispositivos'|…)` toma la configuración
`saas.limite.<recurso>` o el límite del plan; las altas de sucursales, nodos y dispositivos lo verifican.

**Configuraciones usadas hoy**: `seguridad.dispositivos.autorizacion_automatica` (booleano, defecto `true`),
`seguridad.token.dias_vigencia` (entero, defecto 30), `seguridad.dual.<permiso>` (booleano),
`saas.limite.<recurso>` (entero).

**Para otros dominios**

- Caja: `cajas` debe tener `empresa_id`, `sucursal_id` y/o `nodo_operativo_id` (el resolutor de ámbitos usa esas
  columnas) y puede agregar la FK de `asignaciones_organizacionales.caja_id` en su migración.
- Para autorizar con ámbito desde un modelo: `AmbitosOrganizacion::de($sucursal|$nodo|$zona|$region)`.
- Cobranza: `geocercas.vinculo_tipo = 'ruta'` referencia `rutas.id`; `ServicioGeocercas::puntoDentro()` para alertas.
