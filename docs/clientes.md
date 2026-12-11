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
API `people-integracion/1` en `/api/integracion/v1` (proyecto `capacitaciones`). Bearer `ppl_int_…`
(`PEOPLE_API_URL`, `PEOPLE_API_TOKEN`). Habilidades del token: `colaboradores:leer`,
`colaboradores:identificacion`. `GET /colaboradores?empresa_id&estatus=todos&actualizado_desde&cursor&incluir=identificacion`.
- Alta: liga a persona existente por hash de CURP/RFC o la crea. Cambio: por huella SHA-256.
  Baja (`activo=false` + `fecha_baja`): baja + evento. Reactivación soportada.
- `corelana:people:sincronizar {empresa|--todas} [--completa]`, programado cada hora.
- Webhook `POST /api/v1/integraciones/people/webhook/{empresa_uuid}`: firma
  `X-People-Firma: sha256=HMAC("{X-People-Timestamp}.{cuerpo}")` (`PEOPLE_WEBHOOK_SECRETO`),
  idempotente por `id_evento`. **People hoy solo emite avisos a Inventario**: hay que registrar este destino allá.
- Configurar `integraciones_people` (empresa ↔ `people_empresa_id`) por empresa.

## Permisos
Catálogo completo en `app/Dominios/Personas/Permisos.php` (`personas.<recurso>.<accion>`).
