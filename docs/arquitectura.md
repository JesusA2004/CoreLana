# Arquitectura de CoreLana

Este documento describe solo lo que hay en el código a la fecha de su redacción. Cada afirmación cita el archivo de donde sale. Si el código cambia, este documento debe actualizarse en el mismo commit (CLAUDE.md).

## 1. Estilo: monolito modular

Decisión registrada en `docs/adr/0001-monolito-modular.md`: un solo artefacto Laravel y una base PostgreSQL. Los dominios viven aislados en `app/Dominios/<Dominio>`, cada tabla tiene un dominio dueño y el núcleo compartido está en `app/Nucleo`. Los dominios se comunican de dos maneras:

- **Síncrona**: un dominio llama a Servicios o Acciones públicos de otro dentro de la misma transacción cuando la invariante lo exige. Ejemplo: `app/Dominios/Pagos/Servicios/ServicioPagos.php` inyecta `ServicioCredito` y `ServicioCaja`, y `app/Dominios/Desembolsos/Servicios/ServicioDesembolsos.php` inyecta `ServicioCredito`, `ServicioCaja` y `ContabilizadorDesembolsos`.
- **Asíncrona**: los efectos derivados viajan por el outbox transaccional (`app/Nucleo/Outbox`). Ver la §5.

El mismo artefacto corre con varios roles de proceso: web, workers, reportes, Reverb y scheduler (`docs/arquitectura-distribuida.md`, `infra/systemd/`, `infra/supervisor/corelana.conf`).

## 2. Núcleo (`app/Nucleo`)

| Carpeta | Clases principales | Propósito (según el docblock de cada clase) |
|---|---|---|
| `Auditoria/` | `Auditoria`, `ParticionesAuditoria`, `ArchivadorAuditoria`, `ConsultaBitacora`, `FiltrosBitacora`, `CatalogoEntidadesAuditables` | Bitácora inmutable en la tabla particionada `bitacoras_auditoria`. Crea particiones mensuales (con partición DEFAULT), archiva sin borrar filas y ofrece una consulta de solo lectura. |
| `Dinero/` | `Decimal`, `CastDecimal` | Punto único de aritmética decimal (brick/math) y cast Eloquent para columnas NUMERIC. |
| `Documentos/` | `GeneradorPdf` (contrato, `#[Bind(GeneradorPdfBrowsershot)]`), `GeneradorPdfBrowsershot`, `GeneradorPdfFalso`, `AlmacenDocumentos`, `DocumentoGenerado`, `GenerarDocumentoPdf` (job), `OpcionesPdf`, `EncabezadoDocumento`, `FormatoDocumento`, `ErrorGeneracionPdf` | PDF con Browsershot a partir de vistas Blade. El archivo se guarda bajo `empresas/{uuid}/...` y se registra en `documentos_generados`. Para lotes hay un job en la cola `documentos`. |
| `Folios/` | `Folios` | Folios de negocio consecutivos por empresa, serie y ámbito. |
| `Idempotencia/` | `Idempotencia`, `ResultadoOperacion`, `ResultadoIdempotente`, `ConflictoIdempotencia` | Ejecución idempotente de operaciones financieras (`claves_idempotencia`). |
| `Identificadores/` | `TieneUuidPublico` | UUIDv7 público en la columna `uuid`. |
| `Observabilidad/` | `Correlacion` (middleware), `ControladorSalud` | Correlation ID (`X-Correlation-Id`) y readiness `/listo` (`bootstrap/app.php`). |
| `Outbox/` | `Outbox`, `RelevoOutbox`, `PublicarEventoOutbox` (job), `EventoOutbox`, `ProcesadorIdempotente` | Outbox transaccional, relevo con `FOR UPDATE SKIP LOCKED`, entrega a los escuchas y consumo una sola vez (`eventos_procesados`). |
| `Rendimiento/` | `PrecargaUuids` | Elimina el N+1 al traducir llaves internas a uuid en los presentadores. |
| `Retencion/` | `EjecutorRetencion`, `PoliticaRetencion`, `GuardiaInmutabilidad`, `RegistrosRetencion`, `ResultadoRetencion`, `RetencionRechazada` | Aplica las políticas de `config/retencion.php` por lotes sin tocar registros financieros ni inmutables, y deja registro en `registros_retencion`. |
| `Seguridad/` | `Autorizador` (contrato), `AmbitoOperacion`, `CatalogoPermisos` | Contrato de autorización de negocio, implementado en el dominio Seguridad. Cada dominio publica su catálogo de permisos. |
| `Tenancy/` | `ContextoEmpresa`, `PerteneceAEmpresa`, `AlcanceEmpresa`, `MantenerContextoEmpresa`, `SinContextoEmpresa` | Contexto de empresa por solicitud, job o comando; scope global multiempresa que falla cerrado; middleware de jobs. |

## 3. Mapa de dominios (`app/Dominios`)

Las tablas salen de `Schema::create(...)` y `CREATE TABLE` en `database/migrations`, agrupadas por prefijo de fecha.

| Dominio | Prefijo de migración (real) | Tablas |
|---|---|---|
| (Laravel base) | `0001_01_01_*` | users, password_reset_tokens, sessions, cache, cache_locks, jobs, job_batches, failed_jobs, personal_access_tokens |
| (Núcleo) | `2026_01_01_000100`, `_000200` | corporativos, empresas, claves_idempotencia, secuencias_folios, eventos_outbox, eventos_procesados, bitacoras_auditoria (+ bitacoras_auditoria_default), registros_retencion |
| Auditoria | — (no crea tablas; consulta `bitacoras_auditoria` del Núcleo) | — |
| Organizacion | `2026_01_02_000100`–`_000300` | planes, modulos_plan, limites_plan, suscripciones, modulos_empresa, configuraciones, regiones, zonas, sucursales, tipos_nodo, nodos_operativos, historial_asignaciones_nodo, horarios_operacion, geocercas, dispositivos |
| Seguridad | `2026_01_03_000100`–`_000400` (+ `2026_01_04_000400_agregar_persona_a_usuarios`) | permissions, roles, model_has_permissions, model_has_roles, role_has_permissions, asignaciones_organizacionales, limites_autorizacion, solicitudes_autorizacion, aprobaciones_autorizacion, delegaciones, delegaciones_permisos, historial_sesiones; además amplía `users` y los tokens (`_000200`) |
| Personas | `2026_01_04_000100`–`_000300` | personas, personas_fisicas, personas_morales, identificaciones, domicilios, contactos, referencias, relaciones_personas, consentimientos, documentos, solicitudes_fusion_personas, puestos, clientes, colaboradores, bloqueos_personas, invitaciones_registro, integraciones_people |
| Productos | `2026_01_05_000100` | productos_crediticios, calendarios_operativos, dias_inhabiles, versiones_producto, politicas_producto, niveles_autorizacion_producto, reglas_tasa |
| Contabilidad | `2026_01_06_000100` | catalogos_contables, cuentas_contables, centros_costos, periodos_contables, cierres_contables, polizas, partidas_contables, reglas_contabilizacion, lineas_reglas_contabilizacion |
| Tesoreria | `2026_01_07_000100`–`_000300` | configuraciones_tesoreria, bancos, cuentas_bancarias, cuentas_deposito_clientes, referencias_pago, layouts_estado_cuenta, estados_cuenta_bancarios, movimientos_bancarios, conciliaciones_bancarias, partidas_conciliacion, historial_traslados_tesoreria, fondeos, remesas (las dos últimas se crean en un `foreach`) |
| Originacion | `2026_01_08_000100`–`_000500` | documentos_generados (la crea Originación para el Núcleo de Documentos, según el docblock de `_000100`), prospectos, solicitudes_credito, etiquetas_solicitud, historial_estado_solicitud, verificaciones_solicitud, avales_solicitud, garantias, garantias_documentos, parametros_evaluacion, reglas_evaluacion, estudios_socioeconomicos, evaluaciones_crediticias, resultados_reglas_evaluacion, visitas_investigacion, evidencias_visita, dictamenes, comites, miembros_comite, sesiones_comite, solicitudes_sesion_comite, votos_comite, contrapropuestas, excepciones_politica, aprobaciones_credito, motivos_rechazo, rechazos_solicitud, devoluciones_solicitud, condiciones_aprobadas, conceptos_condiciones_aprobadas, tabla_preliminar_cuotas, tabla_preliminar_conceptos, plantillas_contrato, contratos, firmas_contrato |
| Creditos | `2026_01_09_000100`–`_000500` | creditos, historial_estado_credito, versiones_condiciones_credito, calendarios_pago, cuotas, conceptos_cuota, movimientos_credito, detalles_movimiento_credito, devengos, saldos_credito, saldos_credito_conceptos, traspasos_cartera, asignaciones_cartera, detalle_traspaso_cartera |
| Desembolsos | `2026_01_10_000100` | solicitudes_desembolso, descuentos_desembolso, historial_estado_solicitud_desembolso, autorizaciones_desembolso, desembolsos, liquidaciones_desembolso, lotes_dispersion, intentos_desembolso, conciliaciones_desembolso, recepciones_desembolso_campo |
| Caja | `2026_01_11_000100` | denominaciones, cajas, dispositivos_caja, sesiones_caja, asignaciones_caja, historial_sesiones_caja, movimientos_caja, arqueos_caja, arqueo_denominaciones, cortes_caja, diferencias_caja, transferencias_caja, comprobantes_caja, entregas_efectivo, entrega_denominaciones, reimpresiones_comprobantes_caja |
| Pagos | `2026_01_12_000100` | medios_pago, importaciones_pago, filas_importacion_pago, pagos, historial_estado_pago, reversos_pago, aplicaciones_pago, recibos, reimpresiones_recibo, conciliaciones_pago, documentos_pago, lotes_documentos_pago |
| Rutas | `2026_01_13_000100`, `_000110`, `_000120`, `_000200`, `_000300` | rutas, historial_asignaciones_ruta, puntos_ruta, coberturas_ruta, planes_rotacion_ruta, movimientos_plan_rotacion, jornadas_campo, puntos_rastreo (+ puntos_rastreo_default), alertas_geocerca, visitas_campo, evidencias |
| Cobranza | `2026_01_13_000500`–`_000700` | resultados_gestion, gestiones_cobranza, promesas_pago, historial_promesas_pago, convenios_pago, pagos_convenio, historial_convenios_pago, periodos_cobranza, metas_cobranza_detalle, metas_cobranza, resultados_efectividad, asignaciones_tarea_cobranza, alertas_cobranza |
| Reestructuras | `2026_01_14_000100` | politicas_reestructura, solicitudes_reestructura, solicitudes_reestructura_creditos, historial_estado_reestructura, simulaciones_reestructura, autorizaciones_reestructura, relaciones_creditos, registros_reestructura |
| Riesgos | `2026_01_15_000100`, `_000200` | proveedores_buro, configuraciones_buro_empresa, consultas_buro, politicas_riesgo, reglas_politica_riesgo, evaluaciones_riesgo, alertas_riesgo, listas_control, registros_lista_control, coincidencias_lista |
| Comunicaciones | `2026_01_16_000100` | dispositivos_push, preferencias_notificacion, horarios_silencio_notificacion, plantillas_mensaje, programaciones_recordatorio, ejecuciones_recordatorio, notificaciones, envios_notificacion |
| Reportes (cortes y reportes) | `2026_01_17_000100`–`_000300` | calendarios_reporte, periodos_reporte, definiciones_kpi, cortes, historial_estados_corte, snapshots_corte, agregados_corte_cartera, snapshots_cartera (+ snapshots_cartera_default), vistas_reporte, solicitudes_reporte, historial_estados_reporte, equivalencias_lendus |
| Sincronizacion | `2026_01_18_000100`–`_000300` | dispositivos_sincronizacion, paquetes_sincronizacion, estado_elementos_dispositivo, cambios_pendientes_entrega, intentos_rechazados_sincronizacion, operaciones_offline, intentos_operacion_offline, bloques_folio_dispositivo, usos_folio_dispositivo, bitacora_impresiones |
| Gastos | `2026_01_19_000100` | clasificaciones_gasto, categorias_gasto, proveedores_gasto, plantillas_gasto_recurrente, gastos, autorizaciones_gasto, historial_estados_gasto, comprobantes_gasto, prorrateos_gasto |
| Fondeo | `2026_01_20_000100` | fuentes_fondeo, productos_elegibles_fondeo, sucursales_elegibles_fondeo, lineas_fondeo, disposiciones_fondeo, cuotas_pasivo_fondeo, pagos_pasivo, devengos_interes_pasivo, asignaciones_cartera_fondeo |
| Grupos | `2026_01_20_000200` | politicas_integrantes_grupo, grupos_solidarios, integrantes_grupo, ciclos_grupo, participaciones_ciclo, historial_estado_grupo |
| Regulatorio | `2026_01_21_*`: **no existe** ninguna migración ni la carpeta `app/Dominios/Regulatorio` | — |
| Impresion | `2026_01_22_000100` | recursos_ticket, plantillas_ticket, versiones_plantilla_ticket |
| MotorFinanciero | — (biblioteca de cálculo sin tablas ni `Permisos.php`) | — |
| (en construcción, sin commit al 2026-12-18) Migración Lendus | `2026_01_23_000100` | lotes_migracion, historial_lotes_migracion, filas_migracion, mapeos_migracion, conciliaciones_migracion, colocaciones_migracion, pagos_historicos_migracion |
| (en construcción, sin commit al 2026-12-18) Revisiones | `2026_01_24_000100` | casos_revision, historial_casos_revision, politicas_sla_revision |

Todos los dominios tienen `Permisos.php` menos `MotorFinanciero`. Los prefijos `2026_01_23_*` y `2026_01_24_*` todavía no figuran en la tabla de propietarios de CLAUDE.md; los agentes que los crean deben registrarlos ahí en su commit.

## 4. Contratos entre dominios y registro en el contenedor

### 4.1 Proveedores registrados

En `bootstrap/providers.php` están: `AppServiceProvider`, `FortifyServiceProvider`, `App\Dominios\Seguridad\ProveedorSeguridad`, `App\Dominios\Creditos\ProveedorCreditos` y `App\Dominios\Desembolsos\ProveedorDesembolsos`. No hay otros proveedores dentro de `app/Dominios`.

### 4.2 `app/Providers/AppServiceProvider.php` → `register()`

| Tipo | Contrato o abstracto | Implementación |
|---|---|---|
| `scoped` | `App\Nucleo\Tenancy\ContextoEmpresa` | (la misma clase) |
| `scoped` | `App\Nucleo\Seguridad\Autorizador` | `Seguridad\Servicios\AutorizadorCoreLana` |
| `tag` | `Tesoreria\Contratos\FuenteOperacionesConciliables::ETIQUETA` | `Gastos\Servicios\FuenteGastosConciliables`, `Pagos\Servicios\FuentePagosConciliables`, `Desembolsos\Servicios\FuenteDesembolsosConciliables` |
| `tag` | `Sincronizacion\Contratos\ProveedorPaqueteSincronizacion::ETIQUETA` | `Impresion\Servicios\ProveedorPlantillasTicket`, `Cobranza\Proveedores\ProveedorCobranzaHoy` |
| `tag` | `Sincronizacion\Contratos\ManejadorOperacionOffline::ETIQUETA` | `Cobranza\Manejadores\ManejadorGestionOffline`, `Cobranza\Manejadores\ManejadorPromesaOffline`, `Pagos\Manejadores\ManejadorPagoOffline`, `Desembolsos\Manejadores\ManejadorDesembolsoOffline` |
| `tag` | `Reportes\Contratos\DefinicionReporte::ETIQUETA` | `Cobranza\Reportes\EfectividadCobranzaReporte` |
| `tag` | `Reportes\Contratos\FuenteMovimientosCorte::ETIQUETA` | `Creditos\Reportes\FuenteCorteMovimientosCredito`, `Caja\Reportes\FuenteCorteMovimientosCaja`, `Gastos\Reportes\FuenteCorteGastos`, `Desembolsos\Reportes\FuenteCorteDesembolsos`, `Pagos\Reportes\FuenteCortePagos`, `Pagos\Reportes\FuenteCorteAplicacionesPago`, `Pagos\Reportes\FuenteCorteReversosPago` |
| `tag` | `Reportes\Contratos\ProveedorSnapshotCorte::ETIQUETA` | `Creditos\Reportes\ProveedorSnapshotCarteraCreditos` |
| `bind` | `Reportes\Contratos\FuenteIngresosCobranzaLendus` | `Pagos\Reportes\FuenteIngresosCobranzaLendusPagos` |
| `bind` | `Sincronizacion\Contratos\FuenteCarteraDispositivo` | `Creditos\Consultas\CarteraDispositivoCreditos` |

En `boot()`: `Gate::before` para el superadministrador, `Model::shouldBeStrict` fuera de producción, `TrustProxies` desde `config('corelana.proxies_confianza')` y los valores por defecto (`CarbonImmutable`, `prohibitDestructiveCommands`, política de contraseñas).

### 4.3 Proveedores de dominio

| Proveedor | Registro |
|---|---|
| `app/Dominios/Creditos/ProveedorCreditos.php` | `bind` `Tesoreria\Contratos\ContextoCreditoDeposito` → `ContextoCreditoDepositoCreditos`; `Comunicaciones\Contratos\ConsultaCuotasParaRecordatorio` → `CuotasParaRecordatorioCreditos`; `Originacion\Contratos\ConsultaExposicionCliente` → `ExposicionClienteCreditos`; `Personas\Contratos\ConsultaCreditosCliente` → `ExposicionClienteCreditos` |
| `app/Dominios/Desembolsos/ProveedorDesembolsos.php` | `bind` `Reportes\Contratos\FuenteColocacionLendus` → `FuenteColocacionDesembolsos` |
| `app/Dominios/Seguridad/ProveedorSeguridad.php` | Sin bindings. En `boot()` invalida los tokens Sanctum de usuarios bloqueados o dados de baja (`Sanctum::authenticateAccessTokensUsing`). |

### 4.4 Implementaciones por defecto declaradas con `#[Bind]` en la interfaz

Un `bind` explícito tiene prioridad sobre el atributo (lo dicen los docblocks de los contratos).

| Contrato | `#[Bind]` por defecto | ¿Se sobrescribe? |
|---|---|---|
| `Nucleo\Documentos\GeneradorPdf` | `GeneradorPdfBrowsershot` | No |
| `Comunicaciones\Contratos\ConsultaCuotasParaRecordatorio` | `ConsultaCuotasParaRecordatorioNula` | Sí (ProveedorCreditos) |
| `Comunicaciones\Contratos\ProveedorSms` | `ProveedorSmsBitacora` | No |
| `Desembolsos\Contratos\ProveedorDispersion` | `SimuladorDispersion` | No |
| `Originacion\Contratos\ConsultaExposicionCliente` | `ConsultaExposicionClienteNula` | Sí (ProveedorCreditos) |
| `Personas\Contratos\ConsultaCreditosCliente` | `ConsultaCreditosClienteNula` | Sí (ProveedorCreditos) |
| `Reestructuras\Contratos\ConsultaLiquidacionesRenovacion` | `ServicioLiquidacionesRenovacion` | No |
| `Reportes\Contratos\FuenteColocacionLendus` | `FuenteColocacionLendusNula` | Sí (ProveedorDesembolsos) |
| `Reportes\Contratos\FuenteEmpleadosLendus` | `FuenteEmpleadosLendusNula` | **No**: la exportación Lendus de Empleados usa la implementación nula |
| `Reportes\Contratos\FuenteIngresosCobranzaLendus` | `FuenteIngresosCobranzaLendusNula` | Sí (AppServiceProvider) |
| `Reportes\Contratos\FuenteSaldosLendus` | `FuenteSaldosLendusSnapshot` | No |
| `Riesgos\Contratos\EvaluacionRiesgoCredito` | `EvaluadorRiesgo` | No |
| `Riesgos\Contratos\FuenteCarteraRiesgo` | `FuenteCarteraRiesgoNula` | **No**: se usa la implementación nula |
| `Sincronizacion\Contratos\FuenteCarteraDispositivo` | `FuenteCarteraDispositivoNula` | Sí (AppServiceProvider) |
| `Tesoreria\Contratos\ContextoCreditoDeposito` | `ContextoCreditoDepositoNulo` | Sí (ProveedorCreditos) |

### 4.5 Contratos por etiqueta y otros que se resuelven sin contenedor

| Contrato | Quién consume la etiqueta | Implementaciones |
|---|---|---|
| `Tesoreria\Contratos\FuenteFlujoProyectado` | `Tesoreria\Servicios\ProyeccionFlujoEfectivo` | Solo la interna `FuenteFlujoTraslados`. **Nadie usa la etiqueta.** |
| `Personas\Contratos\SeccionVistaIntegralCliente` | `Personas\Http\Controladores\ClientesControlador` | **Ninguna registrada.** |
| `Sincronizacion` (secciones y manejadores propios) | `Sincronizacion\Servicios\RegistroSincronizacion` | Lista interna: `ProveedorCatalogosOrganizacion`, `ProveedorRutas`, `ProveedorProductos`, `ProveedorCuentaDeposito`, `ProveedorCartera`, `ProveedorCobrosHoy`, `ManejadorVisita`, `ManejadorImpresionTicket`, más lo etiquetado |
| `Riesgos\Contratos\ProveedorBuro` | `Riesgos\Servicios\FabricaProveedoresBuro` (instancia directa) | `ProveedorBuroHttp`, `ProveedorBuroSimulador` |
| `MotorFinanciero\Contratos\CalendarioHabil` | instancia directa (p. ej. `Productos\Servicios\ConsultaDiasInhabiles`) | `CalendarioHabilEnMemoria`, `Productos\Servicios\CalendarioHabilOperativo` |
| `Comunicaciones\Contratos\CanalEntrega` | `Comunicaciones\Servicios\RegistroCanales` | `CanalCorreo`, `CanalInApp`, `CanalPush`, `CanalSms` |

### 4.6 Carga automática de rutas, escuchas y comandos

- **API**: `routes/api.php` envuelve todo en `Route::prefix('v1')->name('api.v1.')` y hace `require` de cada `routes/api/v1/*.php` (glob). `bootstrap/app.php` le pone el prefijo `api`.
- **Web (Inertia)**: `routes/web.php` hace `require` de cada `routes/dominios/*.php` (glob). Existen `originacion.php` y `productos.php`, solo con comentarios y sin rutas, y `seguridad.php`, con 9 rutas: empresa activa y sesiones.
- **Escuchas**: `bootstrap/app.php` → `withEvents(discover: glob('app/Dominios/*/Escuchas'))`.
- **Comandos**: `bootstrap/app.php` → `withCommands(glob('app/Dominios/*/Consola'))`. Los comandos del Núcleo (`corelana:outbox:publicar` y `corelana:auditoria:particiones`) se definen en `routes/console.php`.
- **Middleware**: `Correlacion` se antepone a todo. `EstablecerContextoEmpresa` (Seguridad) va antes de `SubstituteBindings` para que el route-model binding ya tenga contexto de empresa. Errores de la API con un sobre único (`Seguridad\Http\ErroresApi`). `SinContextoEmpresa` se responde como 403.

### 4.7 Paginación de listados (API v1)

Forma única por cursor (`App\Nucleo\Api\Paginacion\PaginaCursor`), sin conteo total:

```json
{ "data": [ ... ], "meta": { "siguiente": "<cursor>|null", "anterior": "<cursor>|null", "por_pagina": 50, "hay_mas": true } }
```

La página siguiente se pide con `?cursor=<meta.siguiente>` (y `?por_pagina=` donde se admite).
Compatibilidad: los listados que devolvían `siguiente` en la raíz (Caja, Pagos, Desembolsos, Reportes) lo
conservan (`PaginaCursor::conAliasRaiz`) y los que usaban `meta.siguiente_cursor` (Revisiones,
Sincronización) también (`conAliasCursor`). Pendientes de migrar a la forma estándar (los editan otros
equipos): Rutas, Seguridad (asignaciones, sesiones) y Comunicaciones. Los listados con paginación por
página (`meta.total`, p. ej. Cobranza tareas) no se cambiaron. Tipos: `PaginaCursor<T>` en
`resources/js/types/api.generated.ts` (`php artisan corelana:api:tipos`, generado desde `docs/api/openapi.json`).

## 5. Catálogo de eventos (outbox)

**Mecanismo.** `Outbox::registrar($tipo, $agregadoTipo, $agregadoId, $carga)` inserta en `eventos_outbox` dentro de la transacción y lanza `LogicException` si no hay transacción. Cada minuto el comando `corelana:outbox:publicar` ejecuta `RelevoOutbox::publicarLote`, que encola `PublicarEventoOutbox` en la cola `eventos`. Ese job despacha el objeto `EventoOutbox` y también el nombre del evento (`Event::dispatch($tipo, ...)`). Los escuchas auto-descubiertos reciben `EventoOutbox`, filtran por `$evento->tipo` y envuelven el trabajo en `ProcesadorIdempotente::unaVez(clave, uuid, ...)`. No hay ningún `Event::listen` por nombre en el código.

En el código hay 143 líneas con `->registrar(` sobre el outbox (grep a la fecha; algunos tipos se arman dinámicamente desde enums). "Sin consumidor" significa que ningún escucha de `app/Dominios/*/Escuchas` filtra ese tipo.

### 5.1 Eventos con consumidor

| Evento | Productor | Consumidor(es) (clave `unaVez`) |
|---|---|---|
| `originacion.solicitud_lista_para_desembolso` | `Originacion\Acciones\MarcarListaParaDesembolso` | `Creditos\Escuchas\CrearCreditoDesdeOriginacion` (`creditos.crear_desde_originacion`); `Desembolsos\Escuchas\CrearSolicitudDesdeOriginacion` (`desembolsos.crear_desde_originacion`) |
| `pagos.pago_aplicado` | `Pagos\Servicios\ServicioPagos` | `Cobranza\Escuchas\EvaluarCumplimientoPorPago` (`cobranza.cumplimiento_por_pago`); `Comunicaciones\Escuchas\NotificarPagoAplicado` |
| `pagos.pago_reversado` | `Pagos\Servicios\ServicioReversosPago` | `Cobranza\Escuchas\EvaluarCumplimientoPorPago` |
| `creditos.pago_aplicado_credito` | `Creditos\Servicios\ServicioCredito` | `Cobranza\Escuchas\EvaluarCumplimientoPorPago`; `Reestructuras\Escuchas\RegistrarLiquidacionCreditoAnterior` (`reestructuras.liquidacion_credito_anterior`) |
| `creditos.aplicacion_reversada` | `Creditos\Servicios\ServicioCredito` | `Cobranza\Escuchas\EvaluarCumplimientoPorPago` |
| `cobranza.alerta_generada` | `Cobranza\Servicios\ServicioAlertasCobranza` | `Cobranza\Escuchas\NotificarCobranza` (`cobranza.notificar`) |
| `cobranza.recordatorio_promesa` | `Cobranza\Servicios\ServicioPromesas` | `Cobranza\Escuchas\NotificarCobranza` |
| `rutas.alerta_fuera_de_ruta`, `rutas.alerta_cerrada`, `rutas.inconsistencia_detectada` | `Rutas\Servicios\ServicioAlertas` | `Comunicaciones\Escuchas\NotificarAlertaRuta` |
| `rutas.rotacion_ejecutada` | `Rutas\Servicios\ServicioRotaciones` | `Creditos\Escuchas\AplicarRotacionRutas` (`creditos.rotacion_rutas`) |
| `personas.cliente_registrado_en_app` | `Personas\Servicios\RegistroClienteApp` | `Comunicaciones\Escuchas\NotificarBienvenidaCliente`; `Seguridad\Escuchas\AsignarRolClienteRegistrado` (`seguridad.rol_cliente_app`) |
| `personas.colaborador_dado_de_baja` | `Personas\Acciones\GestionarRoles` | `Creditos\Escuchas\MarcarCarteraPorBaja` (`creditos.cartera_por_baja`); `Seguridad\Escuchas\ConsumirBajaColaborador` (`seguridad.baja_colaborador`) |
| `reestructuras.liquidacion_pendiente` | `Reestructuras\Acciones\AplicarReestructura` | `Desembolsos\Escuchas\IncorporarLiquidacionesReestructura` |
| `tesoreria.movimiento_conciliado`, `tesoreria.conciliacion_deshecha` | `Tesoreria\Servicios\ConciliadorBancario` | `Pagos\Escuchas\RegistrarConciliacionPagos` (`pagos.conciliacion`); `Desembolsos\Escuchas\RegistrarConciliacionDesembolsos` (`desembolsos.conciliacion`) |
| `tesoreria.estado_cuenta_importado` | `Tesoreria\Servicios\ImportadorEstadoCuenta` | `Pagos\Escuchas\RegistrarPagosReferenciados` (`pagos.pagos_referenciados`) |
| `reportes.reporte_completado` | `Reportes\Servicios\ServicioSolicitudesReporte` | `Reportes\Escuchas\NotificarReporteListo` |

Todo evento que filtra algún consumidor tiene al menos un productor en el código.

Comunicaciones tiene la base abstracta `Comunicaciones\Escuchas\ConsumidorOutbox`. Sus subclases son `NotificarAlertaRuta`, `NotificarBienvenidaCliente` y `NotificarPagoAplicado`, con clave `comunicaciones.<Clase>`.

Escuchas de eventos de Laravel que no vienen del outbox: `Auditoria\Escuchas\AplicarLimitesConexion`, `Seguridad\Escuchas\DenegarAccesoUsuarioBloqueado`, `RegistrarInicioSesionWeb` y `RegistrarCierreSesionWeb`.

### 5.2 Eventos sin consumidor en el código

| Dominio | Eventos | Productor(es) |
|---|---|---|
| Caja | `caja.encargado_asignado`, `caja.cobro_en_continuidad`, `caja.efectivo_insuficiente_continuidad`, `caja.limite_efectivo_excedido`, `caja.sesion_abierta`, `caja.sesion_cerrada`, `caja.sesion_continuidad_abierta`, `caja.caja_provisional_creada`, `caja.diferencia_registrada`, `caja.entrega_registrada`, `caja.entrega_recibida`, `caja.entrega_rechazada`, `caja.entrega_pendiente`, `caja.efectivo_resguardado`, `caja.efectivo_depositado`, `caja.transferencia_enviada`, `caja.transferencia_recibida`, `caja.transferencia_rechazada` | `Caja\Servicios\ServicioAsignacionesCaja`, `ServicioCaja`, `ServicioCicloCaja`, `ServicioContinuidadCaja`, `ServicioDiferenciasCaja`, `ServicioEntregasEfectivo`, `ServicioSesionesCaja`, `ServicioTransferenciasCaja` |
| Cobranza | `cobranza.promesa_registrada`, `cobranza.promesa_cancelada`, `cobranza.promesa_cumplida`, `cobranza.promesa_incumplida`, `cobranza.convenio_creado`, `cobranza.convenio_autorizado`, `cobranza.convenio_cancelado`, `cobranza.convenio_escalado`, `cobranza.convenio_cumplido`, `cobranza.convenio_roto`, `cobranza.gestion_registrada`, `cobranza.periodo_abierto`, `cobranza.periodo_cerrado`, `cobranza.tarea_asignada`, `cobranza.tarea_terminada` | `Cobranza\Servicios\ServicioPromesas`, `ServicioConvenios`, `EvaluadorCumplimiento`, `ServicioGestiones`, `ServicioMetas`, `ServicioTareasVolante` |
| Creditos | `creditos.credito_creado`, `creditos.credito_activado`, `creditos.credito_cancelado`, `creditos.credito_liquidado`, `creditos.credito_regularizado`, `creditos.credito_vencido`, `creditos.credito_castigado`, `creditos.credito_reestructurado`, `creditos.calendario_recalculado`, `creditos.cargo_registrado`, `creditos.condonacion_aplicada`, `creditos.pago_con_observacion`, `creditos.cartera_traspasada`, `creditos.cartera_pendiente_traspaso`, `creditos.contabilizacion_pendiente`, `creditos.saldo_a_favor_aplicado`, `creditos.pago_sostenido_iniciado`, `creditos.pago_sostenido_alcanzado` | `Creditos\Servicios\ServicioCredito`, `ServicioDevengo`, `ServicioPagoSostenido`, `ReestructuradorCredito`, `ServicioCartera`, `ContabilizadorCreditos` |
| Desembolsos | `desembolsos.solicitud_creada`, `desembolsos.solicitud_preautorizada`, `desembolsos.solicitud_<estado>` (estado ∈ `pendiente, autorizada, en_proceso, ejecutada, fallida, reintentada, cancelada`), `desembolsos.desembolso_ejecutado`, `desembolsos.credito_liquidado_por_renovacion`, `desembolsos.dispersado_sin_aplicar`, `desembolsos.dispersion_sin_solicitud_activa`, `desembolsos.entrega_campo_en_revision`, `desembolsos.rechazado_por_bloqueo`, `desembolsos.contabilizacion_pendiente` | `Desembolsos\Servicios\ServicioSolicitudesDesembolso`, `BitacoraSolicitud`, `ServicioDesembolsos`, `ServicioDispersion`, `ServicioDesembolsoCampo`, `ContabilizadorDesembolsos` |
| Fondeo | `fondeo.fuente_registrada`, `fondeo.fuente_actualizada`, `fondeo.fuente_estado_cambiado`, `fondeo.linea_registrada`, `fondeo.linea_estado_cambiado`, `fondeo.disposicion_registrada`, `fondeo.pago_pasivo_registrado`, `fondeo.interes_pasivo_devengado`, `fondeo.cartera_asignada`, `fondeo.cartera_liberada` | `Fondeo\Servicios\ServicioFuentesFondeo`, `ServicioDisposiciones`, `AsignadorFuenteFondeo` |
| Gastos | `gastos.gasto_preautorizado`, `gastos.gasto_<estado>` (estado ∈ `borrador, solicitado, autorizado, pagado, comprobado, rechazado, cancelado, reversado`) | `Gastos\Servicios\ServicioGastos` |
| Grupos | `grupos.grupo_formado`, `grupos.grupo_actualizado`, `grupos.grupo_estado_cambiado`, `grupos.integrante_agregado`, `grupos.integrante_dada_de_baja`, `grupos.cargo_cambiado`, `grupos.ciclo_iniciado`, `grupos.ciclo_cerrado`, `grupos.ciclo_cancelado`, `grupos.creditos_asociados` | `Grupos\Servicios\ServicioGrupos` |
| Impresion | `impresion.plantilla_publicada`, `impresion.plantilla_archivada` | `Impresion\Servicios\PublicadorPlantillas`, `Impresion\Acciones\ArchivarPlantillaTicket` |
| Originacion | `originacion.prospecto_creado`, `originacion.prospecto_convertido`, `originacion.<estado destino>` (valores de `EstadoSolicitud`: `en_mesa_control`, `en_investigacion`, `en_analisis`, `dictaminada`, `en_comite`, `aprobada`, `rechazada`, `contrapropuesta`, `aceptada_por_cliente`, `rechazada_por_cliente`, `contrato_generado`, `contrato_firmado`, `lista_para_desembolso`, `cancelada`, `expirada`, `devuelta_a_promotor`, …) | `Originacion\Acciones\GestionarProspectos`, `Originacion\Servicios\MaquinaEstadosSolicitud` (`EstadoSolicitud::evento()`) |
| Pagos | `pagos.pago_registrado`, `pagos.pago_en_revision`, `pagos.recibo_emitido`, `pagos.reverso_solicitado`, `pagos.reverso_caja_pendiente` | `Pagos\Servicios\ServicioPagos`, `ServicioRecibos`, `ServicioReversosPago` |
| Personas | `personas.cliente_creado`, `personas.colaborador_dado_de_alta`, `personas.colaborador_reactivado`, `personas.persona_bloqueada`, `personas.bloqueo_levantado`, `personas.personas_fusionadas` | `Personas\Acciones\GestionarRoles`, `GestionarBloqueos`, `FusionarPersonas` |
| Productos | `productos.version_publicada`, `productos.version_retirada`, `productos.producto_estado_cambiado` | `Productos\Acciones\PublicarVersion`, `RetirarVersion`, `CambiarEstadoProducto` |
| Reestructuras | `reestructuras.solicitud_creada`, `reestructuras.solicitud_<estado>` (estado ∈ `borrador, simulada, en_autorizacion, autorizada, rechazada, aplicada, cancelada`), `reestructuras.credito_anterior_liquidado` | `Reestructuras\Acciones\CrearSolicitudReestructura`, `Servicios\MaquinaEstadosReestructura`, `Servicios\ServicioLiquidacionesRenovacion` |
| Reportes | `reportes.corte_cerrado` | `Reportes\Servicios\ServicioCortes` |
| Riesgos | `riesgos.consulta_buro_realizada`, `riesgos.politica_publicada`, `riesgos.coincidencia_confirmada`, `riesgos.coincidencia_descartada` | `Riesgos\Servicios\ServicioConsultasBuro`, `ServicioPoliticasRiesgo`, `RevisionCoincidencias` |
| Rutas | `rutas.cobertura_autorizada`, `rutas.cobertura_finalizada`, `rutas.jornada_iniciada`, `rutas.jornada_cerrada`, `rutas.visita_registrada` | `Rutas\Servicios\ServicioCoberturas`, `ServicioJornadas`, `ServicioVisitas` |
| Seguridad | `seguridad.usuario_dado_de_baja`, `seguridad.usuario_reactivado`, `seguridad.solicitud_autorizacion_creada`, `seguridad.solicitud_autorizacion_aprobada`, `seguridad.solicitud_autorizacion_rechazada` | `Seguridad\Acciones\DarDeBajaUsuario`, `ReactivarUsuario`, `Servicios\ServicioAutorizacionDual` |
| Sincronizacion | `sincronizacion.operacion_aplicada`, `sincronizacion.operacion_en_revision`, `sincronizacion.revision_resuelta` | `Sincronizacion\Servicios\AplicadorOperaciones`, `ServicioRevisiones` |
| Tesoreria | `tesoreria.movimiento_registrado`, `tesoreria.cuenta_deposito_cambiada`, `tesoreria.contabilizacion_pendiente`, `tesoreria.fondeo_{solicitado, autorizado, enviado, recibido, rechazado, cancelado}`, `tesoreria.remesa_{registrada, autorizada, enviada, confirmada, rechazada, cancelada}` | `Tesoreria\Servicios\ServicioMovimientos`, `ServicioCuentasDeposito`, `ContabilizadorTesoreria`, `ServicioTraslados` (`TipoTraslado::evento()`) |

La contabilidad no se alimenta de eventos. Los contabilizadores de cada dominio (`ContabilizadorCaja`, `ContabilizadorCreditos`, `ContabilizadorDesembolsos`, `ContabilizadorFondeo`, `ContabilizadorGastos`, `ContabilizadorTesoreria`) llaman de forma síncrona a `Contabilidad\Servicios\MotorContabilizacion`. Cuando no hay regla contable, registran `<dominio>.contabilizacion_pendiente`, y ese evento no tiene consumidor.

## 6. Colas

**Conexión por defecto**: `QUEUE_CONNECTION` (por omisión `database`) en `config/queue.php`. Para Linux están definidas las conexiones `redis` (`after_commit: true`) y `redis-largos` (cola `reportes`, `retry_after` 1900).

| Cola | Jobs (archivo) |
|---|---|
| `eventos` | `Nucleo\Outbox\PublicarEventoOutbox` |
| `documentos` (`config('documentos.cola')`) | `Nucleo\Documentos\GenerarDocumentoPdf`, `Pagos\Trabajos\GenerarPdfRecibo`, `Pagos\Trabajos\GenerarLoteDocumentosPago` |
| `notificaciones` | `Comunicaciones\Trabajos\EnviarNotificacion`, `Comunicaciones\Trabajos\ProcesarEjecucionRecordatorio` |
| `reportes` | `Reportes\Trabajos\GenerarReporte` (timeout 1800 s; conexión `config('corelana.reportes.conexion_cola')` si está definida) |
| `geolocalizacion` | `Rutas\Trabajos\EvaluarPuntosJornada` |
| `operaciones` | `Creditos\Trabajos\EjecutarTraspasoCartera`, `Rutas\Trabajos\EjecutarPlanRotacion` |
| `devengos` | `Creditos\Trabajos\DevengarCreditos`, `Creditos\Trabajos\AplicarSaldosAFavor` |
| `pagos` | `Pagos\Trabajos\ProcesarImportacionPagos` |
| `sincronizacion` | `Sincronizacion\Trabajos\AplicarOperacionesOffline` (lotes mayores a `sincronizacion.lote.max_en_linea`, 50 por defecto) |

**Workers de infraestructura.** Horizon no está instalado. Su configuración de referencia está en `infra/laravel-config/horizon.php` y los equivalentes en `infra/systemd/colas/*.env` y `infra/supervisor/corelana.conf`. Hay seis supervisores:

| Supervisor | Colas |
|---|---|
| financiero | `financiero` |
| eventos | `eventos` |
| operacion | `integraciones, conciliaciones, notificaciones, geolocalizacion, default` |
| documentos | `documentos` |
| reportes | `reportes`, en `redis-largos` |
| segundo-plano | `analitica, mantenimiento`, en `redis-largos` |

> Las colas **`operaciones`, `devengos`, `pagos` y `sincronizacion`**, que usan los jobs, no aparecen en ningún supervisor ni unidad de infraestructura. A la inversa, `financiero`, `integraciones`, `conciliaciones`, `analitica` y `mantenimiento` tienen workers, pero ningún job las usa.

## 7. Tareas programadas (`routes/console.php`)

Todas llevan `onOneServer()`. **Zona horaria**: `config/app.php` fija `schedule_timezone` = `env('SCHEDULE_TIMEZONE', 'America/Mexico_City')`, así que todas las horas de esta tabla son hora del centro de México salvo que se cambie la variable. Las dos últimas además fijan `->timezone('America/Mexico_City')` explícitamente.

| Comando | Frecuencia | Otras opciones |
|---|---|---|
| `corelana:outbox:publicar` | cada minuto | withoutOverlapping |
| `corelana:auditoria:particiones` | diaria (00:00) | — |
| `corelana:rutas:particiones --depurar` | diaria (00:00) | — |
| `corelana:people:sincronizar --todas` | cada hora | withoutOverlapping |
| `corelana:riesgos:alertas --todas` | diaria 05:00 | withoutOverlapping |
| `corelana:gastos:generar-recurrentes` | diaria 05:00 | withoutOverlapping |
| `corelana:sincronizacion:reprocesar` | cada 5 min | withoutOverlapping |
| `corelana:reportes:despachar` | cada minuto | withoutOverlapping |
| `corelana:reportes:limpiar-expirados` | cada hora | — |
| `corelana:reportes:particiones --meses=3` | mensual, día 1 01:00 | — |
| `corelana:creditos:devengar` | diaria 00:05 | withoutOverlapping |
| `corelana:creditos:aplicar-saldo-a-favor` | diaria 00:45 | withoutOverlapping |
| `corelana:cortes:cerrar --tipo=cartera,cobranza` | diaria 01:30 (después del devengo) | withoutOverlapping |
| `corelana:creditos:verificar-integridad` | diaria 04:30 | withoutOverlapping |
| `corelana:cobranza:evaluar-promesas --todas` | diaria 00:45 | withoutOverlapping |
| `corelana:cobranza:recordatorios-promesas --todas` | diaria 08:00 | withoutOverlapping |
| `corelana:cobranza:alertas-mora --todas` | diaria 06:00 | withoutOverlapping |
| `corelana:cobranza:resumen-supervisores --todas` | diaria 18:00 | withoutOverlapping |
| `corelana:cobranza:vencer-tareas --todas` | cada hora | withoutOverlapping |
| `corelana:recordatorios:ejecutar` | cada minuto | withoutOverlapping |
| `corelana:notificaciones:despachar-pendientes` | cada 10 min | withoutOverlapping |
| `corelana:retencion:ejecutar --ejecutar` | diaria 03:30 (timezone explícita) | withoutOverlapping(180) |
| `corelana:auditoria:archivar --ejecutar` | mensual, día 3 04:00 (timezone explícita) | withoutOverlapping(360) |

Comandos de `app/Dominios/*/Consola` que existen pero **no están programados**: `corelana:caja:alertar-entregas`, `corelana:originacion:expirar`, `corelana:sesiones:conciliar` y `corelana:permisos:sincronizar` (este último es de despliegue). `corelana:idempotencia:purgar` se retiró: la purga de claves vencidas la hace la política de retención `claves_idempotencia`.

## 8. Flujos de datos

### 8.1 Originación → crédito → desembolso → pagos → contabilidad

```mermaid
flowchart LR
    O[Originación<br/>MarcarListaParaDesembolso] -- outbox: originacion.solicitud_lista_para_desembolso --> C1[Créditos<br/>CrearCreditoDesdeOriginacion]
    O -- mismo evento --> D1[Desembolsos<br/>CrearSolicitudDesdeOriginacion]
    D1 --> D2[ServicioDesembolsos<br/>ejecutar]
    D2 -- síncrono --> CR[ServicioCredito<br/>activación]
    D2 -- síncrono --> CJ[ServicioCaja]
    D2 -- síncrono --> CD[ContabilizadorDesembolsos]
    P[ServicioPagos] -- síncrono, lock crédito→pago→sesión --> CR2[ServicioCredito<br/>aplicación]
    P -- síncrono --> CJ
    CR2 -- síncrono --> CC[ContabilizadorCreditos]
    CD --> MC[MotorContabilizacion<br/>pólizas/partidas]
    CC --> MC
    P -- outbox: pagos.pago_aplicado --> CO[Cobranza / Comunicaciones]
    MC -. sin regla .-> PEND[outbox: *.contabilizacion_pendiente<br/>sin consumidor]
```

### 8.2 Cobro en campo offline → sincronización → pagos → caja

```mermaid
flowchart LR
    APP[App del gestor<br/>offline] -- POST operaciones --> REC[Sincronizacion<br/>ReceptorOperaciones<br/>persiste operaciones_offline]
    REC -- lote ≤ max_en_linea --> APL[AplicadorOperaciones]
    REC -- lote mayor --> JOB[Job AplicarOperacionesOffline<br/>cola sincronizacion]
    JOB --> APL
    APL -- tag ManejadorOperacionOffline --> MP[Pagos<br/>ManejadorPagoOffline]
    MP --> SP[ServicioPagos]
    SP --> SC[Créditos<br/>ServicioCredito]
    SP --> CJ[Caja<br/>ServicioCaja / sesión de continuidad]
    APL -- outbox --> EV[sincronizacion.operacion_aplicada<br/>sincronizacion.operacion_en_revision]
    CRON[corelana:sincronizacion:reprocesar<br/>cada 5 min] --> APL
```

### 8.3 Cortes → snapshots → reportes

```mermaid
flowchart LR
    CR[corelana:cortes:cerrar<br/>diario 01:30] --> SC[Reportes<br/>ServicioCortes]
    SC -- tag FuenteMovimientosCorte --> F[Fuentes de Créditos, Caja,<br/>Gastos, Desembolsos, Pagos<br/>asignan corte_id]
    SC -- tag ProveedorSnapshotCorte --> S[ProveedorSnapshotCarteraCreditos<br/>→ snapshots_corte]
    SC -- outbox --> CC[reportes.corte_cerrado<br/>sin consumidor]
    U[Solicitud de reporte API] --> SR[ServicioSolicitudesReporte]
    DES[corelana:reportes:despachar<br/>cada minuto] --> SR
    SR --> GR[Job GenerarReporte<br/>cola reportes]
    GR -- lee snapshots / réplica --> ARCH[Archivo empresas/uuid/...]
    SR -- outbox: reportes.reporte_completado --> N[NotificarReporteListo]
```
