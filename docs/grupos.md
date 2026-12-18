# Grupos solidarios

Dominio `app/Dominios/Grupos` · migración `2026_01_20_000200_crear_tablas_grupos.php` · API `routes/api/v1/grupos.php` ·
pruebas `tests/Feature/Grupos`, `tests/Unit/Grupos`. Paridad Lendus: columnas **H**, **M**, **Coordinador**, **Ciclo**,
**Hora reunión**, **Día reunión** (docs/analisis-lendus-reportes.md, secciones B y F).

## 1. Tablas

| Tabla | Propósito |
|---|---|
| `politicas_integrantes_grupo` | Mínimo/máximo de integrantes por `tipo_producto` (y opcionalmente producto) + `permite_multiples_grupos`. |
| `grupos_solidarios` | `clave` (folio `GS-000001`), nombre, `sucursal_id`/`nodo_id` (FK compuestas por empresa), producto, `promotor_usuario_id`, `coordinador_usuario_id`, `dia_reunion` (ISO 1–7), `hora_reunion`, `lugar_reunion`, `domicilio_reunion_id`, `ubicacion_reunion geography(Point,4326)` (GiST), `ciclo_actual`, `estado`, `fecha_formacion`/`fecha_disolucion`, banderas `garantia_solidaria` / `garantia_cruzada`. |
| `integrantes_grupo` | Persona (+ cliente si existe), `cargo` (presidenta, tesorera, secretaria, integrante), alta/baja con motivo, `ciclo_ingreso`/`ciclo_baja`, `garante_solidario`. Únicos parciales: **una membresía activa por persona en el grupo**; un titular por cargo directivo activo. |
| `ciclos_grupo` | Número, fechas, estado (abierto → cerrado/cancelado), producto, `solicitud_credito_id` sin FK (Originación) y `credito_grupal_id` con FK compuesta `(empresa_id, credito_grupal_id)` → `creditos`. Único parcial: un ciclo abierto por grupo. |
| `participaciones_ciclo` | Instantánea de integrantes al iniciar el ciclo, monto solicitado y `credito_id` individual (FK compuesta `(empresa_id, credito_id)` → `creditos`). |
| `historial_estado_grupo` | Transiciones, inmutable. |

H/M **no se almacenan**: `ServicioGrupos::conteoPorSexo()` / `conteosPorSexo([ids])` (una consulta) desde `personas_fisicas.sexo`.

## 2. Reglas

- Estados: `formacion → activo ⇄ suspendido`, cualquiera → `disuelto` (terminal). Activar exige mínimo de integrantes y presidenta.
  Disolver exige no tener ciclo abierto y da de baja a las integrantes activas.
- Altas: solo en `formacion`/`activo` y sin ciclo abierto; persona activa, sin bloqueos vigentes (`VerificadorBloqueos`,
  operación originación), sin rebasar el máximo, y sin membresía activa en otro grupo salvo que la política lo permita.
- Límites: política del producto → política del tipo (`grupal` por omisión) → `config('grupos.limites.<tipo>')` → 5 a 30.
- `validarElegibilidad(grupo, operacion)`: estado activo, sin ciclo abierto, integrantes en rango, presidenta, personas activas
  y **ninguna integrante con bloqueo vigente** (devuelve qué integrantes y qué bloqueos). Motivos: `estado, ciclo_abierto,
  integrantes_insuficientes, integrantes_excedidos, sin_presidenta, persona_inactiva, integrantes_bloqueadas`.
- `iniciarCiclo` exige grupo elegible; `cerrarCiclo(..., cancelar: true)` exige motivo; `asociarCreditos(ciclo, creditoGrupalId, [integranteId => creditoId])` para Créditos.
- Toda escritura bloquea la fila del grupo (FOR UPDATE); carreras residuales ⇒ índices únicos ⇒ 409 `grupos.conflicto_unicidad`.
- Eventos outbox: `grupos.grupo_formado|grupo_actualizado|grupo_estado_cambiado`, `grupos.integrante_agregado|integrante_dada_de_baja|cargo_cambiado`,
  `grupos.ciclo_iniciado|ciclo_cerrado|ciclo_cancelado`, `grupos.creditos_asociados`. Auditoría `grupos.<recurso>.<accion>`.

## 3. API v1 (`/api/v1/grupos`), ámbito = sucursal/nodo del grupo

| Método y ruta | Permiso |
|---|---|
| `GET /` (cursor; filtros `sucursal_uuid`, `estado`, `dia_reunion`, `buscar`) · `GET {uuid}` | grupo.ver |
| `POST /` (Idempotency-Key) · `PATCH {uuid}` · `POST {uuid}/estado` | grupo.formar · grupo.editar · grupo.cambiar_estado |
| `GET {uuid}/elegibilidad` | grupo.validar_elegibilidad |
| `GET {uuid}/integrantes` · `POST {uuid}/integrantes` (Idempotency-Key) · `POST {uuid}/integrantes/{uuid}/baja` · `POST {uuid}/integrantes/{uuid}/cargo` | integrante.ver · integrante.agregar · integrante.quitar · integrante.cambiar_cargo |
| `GET {uuid}/ciclos` · `POST {uuid}/ciclos` (Idempotency-Key) · `POST {uuid}/ciclos/{uuid}/cerrar` | ciclo.ver · ciclo.iniciar · ciclo.cerrar |
| `GET politicas` · `PUT politicas` | politica.ver · politica.gestionar |

Sin `sucursal_uuid`, el listado exige permiso a nivel empresa. Coordenadas y montos como cadenas (números JSON ⇒ 422).

## 4. Pendientes

- Créditos de ciclo (`ciclos_grupo.credito_grupal_id`, `participaciones_ciclo.credito_id`) → `creditos`.
- Hecho: esta migración agrega las FK compuestas `solicitudes_credito`/`condiciones_aprobadas`/`creditos.grupo_id → grupos_solidarios`
  (patrón de FK hacia atrás); Originación acepta y expone `grupo_uuid`.
- Coordinador como rol comercial de Personas (hoy usuario/colaborador).
