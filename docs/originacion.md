# Originación

Dominio dueño de prospectos, solicitudes de crédito, mesa de control, investigación, evaluación,
dictamen, comité, aprobaciones, condiciones aprobadas y contratos. Migraciones `2026_01_08_*`.

## Tablas

| Migración | Tablas |
|---|---|
| 000100 | `documentos_generados` (infra PDF compartida, ver abajo) |
| 000200 | `prospectos`, `solicitudes_credito`, `etiquetas_solicitud`, `historial_estado_solicitud` (inmutable), `verificaciones_solicitud`, `avales_solicitud`, `garantias_solicitud`, `garantias_documentos` |
| 000300 | `estudios_socioeconomicos`, `visitas_investigacion` (PostGIS `geography(Point,4326)`), `evidencias_visita`, `reglas_evaluacion` (versionadas), `parametros_evaluacion`, `evaluaciones_crediticias` (inmutables) |
| 000400 | `dictamenes`, `comites`, `miembros_comite`, `sesiones_comite`, `solicitudes_sesion_comite`, `votos_comite`, `aprobaciones_credito`, `excepciones_politica`, `contrapropuestas`, **`motivos_rechazo`**, **`rechazos_solicitud`** (inmutable), **`devoluciones_solicitud`** (inmutable) |
| 000500 | `condiciones_aprobadas`, `cuotas_preliminares`, `conceptos_condiciones` (snapshot inmutable), `plantillas_contrato`, `contratos`, `firmas_contrato` |

Campos de paridad con Lendus en `solicitudes_credito`: `promotor_usuario_id`, `coordinador_usuario_id`,
`origen_credito`, `fuente_fondeo_id`, `grupo_id`, `ruta_id`, `subestatus`, más las etiquetas en una tabla hija.
`contratos.numero_reca` admite NULL.

**FK hacia atrás** (patrón acordado cuando la tabla referenciada es de un dominio con migración posterior): la
restricción compuesta `(empresa_id, x_id) → tabla(empresa_id, id)` la agrega la migración del dominio referenciado con
`ALTER TABLE ... ADD CONSTRAINT` (y la quita en su `down()`):

| Columna | Restricción agregada en |
|---|---|
| `solicitudes_credito.fuente_fondeo_id`, `condiciones_aprobadas.fuente_fondeo_id`, `creditos.fuente_fondeo_id` | Fondeo `2026_01_20_000100` |
| `solicitudes_credito.grupo_id`, `condiciones_aprobadas.grupo_id`, `creditos.grupo_id` | Grupos `2026_01_20_000200` |
| `solicitudes_credito.ruta_id`, `creditos.ruta_id` | Rutas `2026_01_13_000100` |
| `evaluaciones_crediticias.consulta_buro_id` | Riesgos `2026_01_15_000100` |
| `evaluaciones_crediticias.evaluacion_riesgo_id`, `.politica_riesgo_id` | Riesgos `2026_01_15_000200` |

**API solo con uuid**: alta y edición (en captura/devuelta) aceptan `fuente_fondeo_uuid`, `grupo_uuid` y `ruta_uuid`
(resueltos dentro de la empresa; uno de otra empresa ⇒ 422) y la respuesta los expone igual; nunca ids internos.
`ValidadorReferenciasSolicitud`: fuente `activa`; grupo `formacion|activo` de la misma sucursal; ruta `activa` de la misma
sucursal. `condiciones_aprobadas` expone `version_producto_uuid`, `fuente_fondeo_uuid` y `grupo_uuid`.
Créditos (`crearDesdeSolicitud`) copia `fuente_fondeo_id`/`grupo_id` de las condiciones aprobadas y `ruta_id` de la solicitud.

**Fondeo**: `GET solicitudes/{uuid}/fuentes-fondeo` (permisos `originacion.solicitud.ver` + `fondeo.fuente.evaluar_elegibilidad`)
devuelve `AsignadorFuenteFondeo::evaluar()` con el contexto de la solicitud (`ContextoElegibilidadSolicitud`:
plazo en días = ⌈plazo × 365 / periodos por año⌉) y marca la fuente `seleccionada`. Originación solo registra la fuente
elegida; la **asignación** (`AsignadorFuenteFondeo::asignar`, con bloqueo de la fuente) la hace Desembolsos al activar el
crédito y, si falla, queda como observación `fondeo_no_asignado` sin detener el desembolso (ADR 0006).

## Máquina de estados

```
captura ─► en_mesa_control ─► en_investigacion ─► en_analisis ─► dictaminada ─┬► aprobada
                │  ▲                │                 │              │        ├► en_comite ─► aprobada | rechazada | contrapropuesta
                │  └── devuelta_a_promotor ◄──────────┴──────────────┘        ├► contrapropuesta ─► aceptada_por_cliente ─► aprobada
                └──► rechazada (también desde investigación, análisis y dictaminada)  └► rechazada_por_cliente
aprobada ─► contrato_generado ─► contrato_firmado ─► lista_para_desembolso
cancelada / expirada: desde cualquier estado no final
```

Cada transición se hace dentro de `DB::transaction` con `lockForUpdate`. También escribe en el
historial, en la auditoría y un evento outbox `originacion.<estado>`. Un trigger impide editar
condiciones fuera de `captura`/`devuelta_a_promotor` e impide reabrir estados finales.

## Mesa de control (analistas administrativos, sin caja)

- **Devolver** (`POST solicitudes/{uuid}/devolver`, `observaciones`): la solicitud vuelve a
  `devuelta_a_promotor`. El promotor corrige con `PATCH solicitudes/{uuid}` y reenvía
  (`enviar_a_revision`).
- **Rechazar** (`POST solicitudes/{uuid}/rechazar`, `motivo_rechazo` + `comentario`): toma el
  motivo del catálogo por empresa (`GET/POST/PATCH motivos-rechazo`). Categorías: `perfil_crediticio`,
  `documentacion`, `capacidad_pago`, `buro`, `pld`, `otro`. Cada rechazo es una fila inmutable
  con quién, cuándo, motivo, categoría, instancia (`mesa_control`/`analisis`/`comite`) y estado
  de origen. Los rechazos por votación de comité se registran sin motivo de catálogo.
- **Historial por persona**: `GET personas/{uuid}/rechazos`. El detalle de una solicitud trae
  `rechazos_previos` (los de la misma persona), `rechazo` y `devoluciones`.
- **Permisos para el rol `mesa_control`**: `originacion.expediente.capturar`, `originacion.solicitud.ver`,
  `originacion.solicitud.validar_mesa`, `originacion.solicitud.devolver`, `originacion.solicitud.rechazar`,
  `originacion.solicitud.evaluar`, `originacion.solicitud.dictaminar`, `originacion.solicitud.aprobar` (sujeto a límite por monto),
  `originacion.motivo_rechazo.ver`, `originacion.historial_rechazos.ver`, `originacion.aval.gestionar`,
  `originacion.garantia.gestionar`, `originacion.visita.registrar`. Ninguno requiere caja.

## Evaluación (fórmulas)

Cálculo de la capacidad de pago (`EvaluadorCapacidadPago`):

```
disponible = ingresos − egresos (− deudas si aplica)
cuota_mensual = cuota_max × periodos_año / 12
capacidad = max(0, disponible) × ratio_maximo
cumple = disponible > 0 ∧ cuota_mensual ≤ capacidad
```

La cuota se obtiene del Motor financiero. No se usa float. Las reglas son versionadas y llevan
operadores y puntaje. Las visitas calculan la distancia al domicilio con `ST_Distance`.

### Integración con Riesgos (`EvaluarSolicitud`)

`POST solicitudes/{uuid}/evaluar` acepta `consultar_buro` (bool estricto), `consentimiento` (uuid, opcional) y
`tipo_consulta` (`informe_completo` por defecto).

1. Si `consultar_buro=true` (exige además `riesgos.consulta.solicitar`), **antes de abrir la transacción** y sin bloquear
   filas se valida que la solicitud esté `en_analisis` con estudio, y se llama a `ServicioConsultasBuro::consultar()`
   (Riesgos). Si se invoca dentro de una transacción lanza `LogicException` (ADR 0006). Consentimiento: el indicado o
   el más reciente ya otorgado y no revocado de la persona; sin él responde 409 `sin_consentimiento_buro`; Riesgos
   verifica que sea válido, vigente y previo (falla cerrado, `riesgos.consentimiento_*`). Se respetan la ventana de
   reutilización y el límite diario. Una falla del proveedor deja la consulta `fallida` y la evaluación continúa.
2. En la transacción (con la solicitud bloqueada) se calculan capacidad y pre-scoring (`decision_reglas`) y se llama a
   `EvaluacionRiesgoCredito::evaluar()` con `ratio_cuota_ingreso`, `endeudamiento` = (pagos de deudas + cuota mensual
   equivalente) / ingreso total (escala 12; NULL sin ingreso), `edad`, `antiguedad_negocio_meses`, `anios_residencia`,
   `monto_solicitado` y `ciclo_cliente`. Buró y listas los obtiene Riesgos (última consulta válida ≤ 90 días).
   Sin política publicada: 409 `riesgos.sin_politica_publicada` (falla cerrado, no se crea evaluación).
3. `evaluaciones_crediticias` guarda (inmutable): `evaluacion_riesgo_id`, `politica_riesgo_id`, `politica_riesgo_clave`,
   `politica_riesgo_version`, `resultado_riesgo`, `motivos_riesgo` (clave, variable, operador, umbral, observado,
   resultado, explicación), `score_buro`, `consulta_buro_id`, `decision_reglas` y `decision_sugerida` = la más severa
   de ambas (CHECK en PostgreSQL). Sigue siendo **solo sugerencia**: no cambia el estado.

La API expone en cada evaluación `riesgo` (`evaluacion_riesgo`, `politica{uuid,clave,version}`, `resultado`, `motivos`,
`score_buro`, `consulta_buro`) por uuid. El dictamen trae `evaluacion` (resumen con `riesgo`) y la agenda de la sesión
de comité trae la evaluación vigente de cada solicitud. Bloqueos de persona y listas de control (una coincidencia
confirmada crea un bloqueo PLD) siguen siendo **controles duros** de `VerificadorSolicitud` en captura, aprobación y
lista para desembolso, independientes de la sugerencia.

## Número de contrato

Formato `<PREFIJO_SUCURSAL><YY><LETRA><consecutivo>`, por ejemplo `ORI26S0001`.

- `YY` es el año de la formalización (cuando se genera el contrato) en la zona horaria de la empresa.
- Letras por frecuencia (`NumeroContrato::MAPA`): S semanal, C catorcenal, Q quincenal, M mensual,
  D diaria, B bimestral, T trimestral, U pago único, E semestral, A anual.
- La letra se puede sobrescribir en `config/originacion.php`:
  - `numero_contrato.letras_frecuencia`
  - `numero_contrato.letra_por_producto` (por clave de producto, porque Productos no tiene ese campo)
- El consecutivo sale de `Folios::siguiente('contrato', "{sucursal_id}:{YY}:{letra}")` dentro de
  la transacción del contrato. Lleva 4 dígitos y pasa a 5 o más al superar 9999. Al cambiar de
  año empieza otra serie.
- Si la sucursal no tiene `prefijo_contrato`, la API responde 422 con `codigo = sucursal_sin_prefijo_contrato`.
- En la base de datos:
  - `UNIQUE (empresa_id, numero_contrato)`
  - CHECK `^[A-Z]{3}[0-9]{2}[A-Z][0-9]{4,}$`
  - índice GIN `pg_trgm`
- Búsqueda:
  - `GET contratos?numero_contrato=ORI26S0001` busca el número exacto.
  - Agregar `&prefijo=1` busca por prefijo.
  - `GET solicitudes?numero_contrato=` filtra por prefijo.
- Créditos reutiliza el mismo número.

## Contrato con Créditos / Desembolsos

Cuando la solicitud pasa a `lista_para_desembolso`, el outbox emite
**`originacion.solicitud_lista_para_desembolso`** con esta carga:

```
{solicitud_uuid, folio, condiciones_aprobadas_uuid, contrato_uuid, numero_contrato,
 cliente_uuid, sucursal_id, monto, fecha_desembolso_estimada}
```

- `condiciones_aprobadas` es un snapshot inmutable con:
  - la versión del producto
  - la regla de tasa aplicada
  - los conceptos
  - la tabla preliminar
- Créditos recalcula el calendario definitivo con la fecha real del desembolso.
- Los montos se envían como cadenas decimales.

## Infraestructura PDF compartida (`app/Nucleo/Documentos`)

- `GeneradorPdf`: interfaz. Implementación `GeneradorPdfBrowsershot`; en pruebas se usa `GeneradorPdfFalso`.
- `AlmacenDocumentos::generar()`:
  - renderiza el PDF
  - lo guarda en `empresas/{uuid}/...` (`AlmacenDocumentos::ruta()`)
  - registra `documentos_generados` con su sha256
- `GenerarDocumentoPdf`: job para lotes, en la cola `documentos`.
- Plantillas Blade:
  - layout base `resources/views/pdf/layouts/documento.blade.php`
  - `EncabezadoDocumento::datos()`
  - `FormatoDocumento` para dar formato a cifras sin float
  - `OpcionesPdf` para la página, los márgenes y el pie con numeración
- Requisito: `npx puppeteer browsers install chrome-headless-shell`.
- La prueba real está en `tests/Feature/Originacion/PdfRealTest.php` (`--group=pdf-real`). Se omite si Chrome no está instalado.

## Pendientes

- La exposición del cliente usa `ConsultaExposicionClienteNula` hasta que Créditos publique su implementación.
- `evaluar` no usa Idempotency-Key: la ventana de reutilización de Riesgos evita cobrar dos veces la misma consulta.
