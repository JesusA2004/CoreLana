# Personas, clientes, colaboradores y bloqueos

Dominio `app/Dominios/Personas`. Decisiones de diseño: [ADR 0004](adr/0004-modelo-personas.md).

## Tablas (migraciones `2026_01_04_*`)
| Tabla | Propósito |
|---|---|
| personas, personas_fisicas, personas_morales | Party: una persona por empresa; CURP/RFC cifrados + hash |
| identificaciones, contactos | Número/valor cifrado + hash |
| domicilios | `ubicacion geography(Point,4326)` (GiST), solo con consentimiento de geolocalización (CHECK) |
| referencias, relaciones_personas | Referencias y roles relacionales (aval, representante legal…) |
| documentos | Solo metadatos; archivo en disco `empresas/{uuid}/personas/{uuid}/documentos/{uuid}.{ext}` |
| consentimientos | Tipo, versión + SHA-256 del texto, medio, otorgado/revocado, evidencia |
| solicitudes_fusion_personas | Fusión con autorización dual |
| puestos, clientes, colaboradores | Roles; `clientes.numero_cliente` por Folios (serie `cliente`, prefijo `C`) |
| bloqueos_personas | Bloqueos con vigencia, alcance empresa/corporativo; nunca se borran |
| invitaciones_registro | QR de registro en app; solo SHA-256 del token |
| integraciones_people | Mapeo empresa ↔ People y marca incremental |
| users (+persona_id, empresa_id, tipo_usuario) | Usuario cliente ligado a persona (único por persona) |

## Contratos para otros dominios
```php
// Bloqueos (Originación, Renovación, Reestructura, Desembolso): array vacío = sin bloqueo
app(VerificadorBloqueos::class)->verificar($personaId, OperacionBloqueo::Desembolso->value);
app(VerificadorBloqueos::class)->verificarPorDocumento('curp', $curp, 'originacion'); // prospecto sin persona

// Conflictos de interés (Cobranza, Pagos, Originación)
app(ConflictosDeInteres::class)->usuarioEsTitular($usuario, $personaId); // gestor = titular → denegar
app(ConflictosDeInteres::class)->conflictosDeInteres($personaId);

// Cliente por uuid (alcance de empresa automático)
Cliente::query()->where('uuid', $uuid)->firstOrFail();
```
- **ConsultaCreditosCliente** (`tieneCreditoVigente(int $clienteId)`): por defecto falla cerrado
  (`false`). Créditos debe registrar `$app->bind(ConsultaCreditosCliente::class, SuImpl::class)`.
- **Vista integral**: implementar `SeccionVistaIntegralCliente` y etiquetar con
  `SeccionVistaIntegralCliente::ETIQUETA` (`personas.vista_integral`).
- `clientes.ciclo` lo mantiene Créditos (créditos liquidados).

## Eventos outbox
`personas.cliente_creado`, `personas.colaborador_dado_de_alta`, `personas.colaborador_dado_de_baja`
(Seguridad revoca accesos, cajas y dispositivos; carga: colaborador_uuid, persona_uuid,
usuario_id, fecha_baja, origen), `personas.colaborador_reactivado`, `personas.persona_bloqueada`,
`personas.bloqueo_levantado`, `personas.personas_fusionadas`,
`personas.cliente_registrado_en_app` (Seguridad asigna el rol `cliente`).

## Registro de cliente por QR
1. Gestor: `POST /api/v1/clientes/{uuid}/invitaciones` (`personas.invitacion.emitir`). Exige crédito
   vigente y sin bloqueo `registro_app`. Devuelve `url` (deep link `token`, `empresa`, `codigo`) y
   `qr_svg` (bacon/bacon-qr-code). Vigencia `PERSONAS_INVITACION_HORAS` (72 h). Una nueva revoca la anterior.
2. App: `POST /api/v1/registro-cliente/validar` y `/completar` (públicas, 10/min por IP).
   `completar` pide correo, contraseña, fecha de nacimiento (segundo factor; 5 fallos bloquean)
   y dispositivo. Un solo uso; repetir desde el mismo dispositivo es idempotente.

## People (RR. HH.)
People expone la API `people-integracion/1` en `/api/integracion/v1` (proyecto `capacitaciones`, ver su
`docs/API_INTEGRACION_SISTEMAS.md`). Se autentica con Bearer `ppl_int_…` (`PEOPLE_API_URL`, `PEOPLE_API_TOKEN`).

**Habilidades del token:**
- `colaboradores:leer`;
- **`colaboradores:identificacion`**: es sensible y no entra por perfil. Sin ella no llega la CURP/RFC y no se puede
  deduplicar a la persona;
- `catalogos:leer`: es opcional; sin ella los catálogos se omiten (`sin_permiso`);
- `movimientos:leer`.

**Adaptador** (`ClientePeople`):
- Reintentos: con 429 espera `Retry-After` (segundos o fecha HTTP, tope `PEOPLE_API_ESPERA_MAXIMA_429`=60 s); con
  5xx o fallo de red espera 300 ms·2^n. Los 4xx no se reintentan.
- ETag/`If-None-Match` solo en las respuestas no sensibles (catálogos, movimientos). Un 304 significa sin cambios.
  Con `incluir=identificacion` no hay ETag.
- Los errores llegan en español con su `codigo` (`ErrorPeople`) y nunca incluyen el token.

**Orden de una corrida** (`SincronizadorColaboradores`):
1. Catálogos `/sucursales`, `/puestos` y `/departamentos` con `actualizado_desde` (el server_time de su respuesta)
   y su ETag. Se guardan en `sucursales_people`, `puestos` (`people_id`) y `departamentos_people`.
2. Incremental: `/movimientos/bajas` y `/movimientos/altas` desde `movimientos_hasta` − 7 días hasta hoy. Solo se pide el
   detalle `/colaboradores/{id}` de quien cambia algo. La baja guarda `forma_salida`, `clasificacion_salida` y `causal`.
3. `/colaboradores?empresa_id&estatus=todos&actualizado_desde&por_pagina&incluir=identificacion`: los filtros quedan
   **fijos** durante todo el cursor; cambiarlos da 422 `parametros_invalidos`. `ultimo_server_time` es el de la
   **primera** página y se guarda en UTC, solo si la paginación terminó. Ante un error se guarda `ultimo_error` y la
   marca no avanza.

**Aplicación:**
- Alta: liga a la persona existente por hash de CURP/RFC o la crea. El colaborador manual con el mismo número se liga.
- Cambio: se detecta por huella SHA-256 (incluye sucursal, clave NOI, tipo de contratación, empresa y departamento).
- Baja (`activo=false`): `bajaColaborador` y el evento `personas.colaborador_dado_de_baja`, que revoca accesos, cajas y
  dispositivos. También se pueden reactivar colaboradores.
- Los datos laborales (`clave_noi`, `tipo_contratacion`, empresa, sucursal y departamento de People) se guardan en
  `colaboradores_people`.

**Mapeo de sucursales (configurable):**
- La sucursal de CoreLana sale de `sucursales_people.sucursal_id`. Nunca se adivina por nombre.
- `GET /api/v1/integraciones/people/sucursales` lista el catálogo.
- `PUT /api/v1/integraciones/people/sucursales/{people_id} {sucursal_uuid|null}` mapea la sucursal (queda auditado) y
  aplica el cambio a los colaboradores de People de esa sucursal.
- Ambas rutas requieren el permiso `personas.colaborador.sincronizar_people`.

**Independencia:** el CRUD manual de colaboradores sigue funcionando sin People.

**Operación:**
- `corelana:people:sincronizar {empresa|--todas} [--completa]` se ejecuta cada hora. `--completa` ignora la marca y
  los movimientos.
- Webhook `POST /api/v1/integraciones/people/webhook/{empresa_uuid}`. Firma:
  `X-People-Firma: sha256=HMAC("{X-People-Timestamp}.{cuerpo}")` (`PEOPLE_WEBHOOK_SECRETO`). Es idempotente por
  `id_evento`.
  - **People hoy solo emite avisos a Inventario**: hay que registrar este destino allá.
- Hay que configurar `integraciones_people` (empresa ↔ `people_empresa_id`) en cada empresa.

## Permisos
Catálogo completo en `app/Dominios/Personas/Permisos.php` (`personas.<recurso>.<accion>`).
