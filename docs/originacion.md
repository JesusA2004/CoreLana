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

- Falta la FK de `fuente_fondeo_id`/`grupo_id`, porque sus tablas se crean en `2026_01_20_*`. Hoy se validan en la aplicación.
- La exposición del cliente usa `ConsultaExposicionClienteNula` hasta que Créditos publique su implementación.
- Buró: por ahora solo un placeholder; la integración real corresponde a Riesgos.
