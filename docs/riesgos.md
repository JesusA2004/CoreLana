# Riesgos y buró

Dominio `app/Dominios/Riesgos`. Migraciones `2026_01_15_*`. API `/api/v1/riesgos/*` (`routes/api/v1/riesgos.php`).

## Tablas

| Migración | Tablas |
|---|---|
| 000100 | `proveedores_buro` (catálogo de plataforma + allowlist de hosts), `configuraciones_buro_empresa` (credenciales `encrypted:array`), `consultas_buro` (inmutable) |
| 000200 | `politicas_riesgo` + `reglas_politica_riesgo` (versionadas; las reglas solo cambian en borrador, por trigger), `evaluaciones_riesgo` (inmutable), `alertas_riesgo`, `listas_control`, `registros_lista_control` (GIN `pg_trgm`), `coincidencias_lista` |

## Consulta a buró (`ServicioConsultasBuro`)

`POST /consultas-buro` con `Idempotency-Key` y los campos `persona_uuid`, `consentimiento_uuid`, `tipo` (`prospector|informe_completo|score`), `solicitud_credito_uuid?`, `proveedor?` y `forzar?`.

El proceso tiene tres fases. **El proveedor nunca se llama dentro de una transacción** (ADR 0006): si se intenta, el servicio lanza `LogicException`.

1. **`preparar()`, transacción corta.** La abre `Idempotencia` junto con la clave. Pasos:
   - **Consentimiento obligatorio (falla cerrado)**: misma persona, tipo `consulta_buro`, no revocado, `otorgado_en` ≤ momento de la consulta y vigente (`otorgado_en + 1095 días`, `riesgos.buro.vigencia_consentimiento_dias`). Códigos: `riesgos.consentimiento_invalido`, `riesgos.consentimiento_revocado`, `riesgos.consentimiento_posterior` y `riesgos.consentimiento_vencido`.
   - Bloqueo breve de la configuración.
   - **Ventana de reutilización** (30 días por defecto). Devuelve la consulta `exitosa` o `sin_hit` que cubra el tipo pedido, con `reutilizada=true` y HTTP 200. Con `forzar=true` se consulta de nuevo; requiere `riesgos.consulta.forzar`.
   - **Límite diario** por configuración, contado en la zona horaria de la empresa. Al superarlo responde 429 `riesgos.limite_diario_excedido`.
   - Folio `BUR########`, fila en estado `pendiente` y auditoría `riesgos.consulta.solicitada`.
2. **Llamada HTTP**, fuera de toda transacción y sin locks retenidos.
3. **Conclusión, transacción corta.** Se bloquea la fila. Si sigue `pendiente`:
   - la respuesta cruda se guarda cifrada en `empresas/{uuid}/buro/AAAA/MM/{consulta_uuid}.enc` con su SHA-256;
   - se escriben el resumen y el estado final (`exitosa`, `sin_hit` o `fallida`);
   - se registran la auditoría y el evento `riesgos.consulta_buro_realizada`.

   Si otro intento ya la concluyó, este resultado se descarta.

La fila solo cambia mientras está `pendiente` (trigger `riesgos_consultas_buro_transicion`); después es inmutable. Una falla del proveedor deja la consulta `fallida` con costo 0.

**Idempotencia**. La clave guarda solo `consulta_uuid` y `reutilizada`; el estado se lee siempre de la base. Si la consulta ya concluyó, repetir la clave devuelve 200 sin llamar al proveedor. Si sigue en curso, responde 202 con `estado=pendiente`. Si la pendiente venció (más de 5 minutos, `riesgos.buro.minutos_pendiente_vencida`, típicamente porque el proceso cayó), se reclama (`intentos+1`, auditoría `riesgos.consulta.reintentada`) y se llama una sola vez.

Descarga del reporte completo: `GET /consultas-buro/{uuid}/reporte`. Usa el permiso `riesgos.consulta.descargar_reporte`, que es distinto de `riesgos.consulta.ver`. La descarga se audita y verifica el hash. Si el archivo fue alterado responde 409 `riesgos.reporte_corrupto`.

## Proveedores (`Contratos\ProveedorBuro`)

`FabricaProveedoresBuro::para($config)` entrega uno de estos adaptadores:

- **Simulador**: determinista, nunca usa datos reales y está prohibido en producción. Calcula `h = SHA-256("corelana-simulador-buro|" + llave)`, donde la llave es `curp:<CURP>`, si no `rfc:<RFC>`, si no `nombre:<nombre>|<fecha>`. Las reglas exactas están en el docblock de `ProveedorBuroSimulador`:
  - `b0<13` ⇒ sin hit
  - score = `450 + ((b1·256+b2) mod 401)`
  - el MOP se obtiene por banda de score
  - cuentas = `1 + b4 mod 8`
  - saldo = `cuentas × (5000 + ((b5·256+b6) mod 45001))`
  - consultas = `b7 mod 10`
  - hit PLD si `b8=255`

  Valores de prueba (calculados aparte con Python):
  - `PELJ900101HDFRPN09`: score 593, MOP 04, 4 cuentas, saldo 97580.00
  - `GOMA800202MDFRRR01`: sin hit
- **Buró de Crédito**: `POST {base}/v1/{reporte-de-credito|prospector|score}`, con las cabeceras `x-api-key`, `username` y `password`.
- **Círculo de Crédito**: `POST {base}/v2/{rcc|rccficoscore|ficoscore}`, con `x-api-key` y `x-signature` (ECDSA-SHA256). La firma es obligatoria en producción.

En los dos adaptadores HTTP, el mapeo de campos está marcado **TODO-verificar** contra la documentación del contrato con cada proveedor.

Comportamiento común de los adaptadores HTTP:

- Timeout de 20 s y de conexión de 5 s.
- 2 reintentos ante error de conexión, 429 o 5xx.
- No siguen redirecciones.
- mTLS opcional con `ruta_certificado` y `ruta_llave_privada`.
- En pruebas solo se usan con `Http::fake`.

**Anti-SSRF**. `endpoint_base` debe ser `https`, sin usuario/contraseña, query ni fragmento, y con puerto 443 o el que la allowlist declare. Su host debe estar exactamente en `proveedores_buro.hosts_permitidos[ambiente]`. Se valida al configurar y otra vez antes de cada llamada. Las rutas de certificados y llaves deben resolver dentro de `storage/app/secretos/buro` (`riesgos.buro.directorio_secretos`).

**Credenciales**. Se guardan con `encrypted:array` y están ocultas en la serialización. La API solo expone `credenciales_capturadas` (booleanos por llave) y la auditoría solo las llaves modificadas. Las pruebas verifican que no aparezcan en respuestas, auditoría, outbox, logs ni en claro en la base.

## Políticas y evaluación (`Contratos\EvaluacionRiesgoCredito`)

Ciclo de vida de una versión: `borrador → publicada → retirada`. Solo puede haber una publicada por clave (índice parcial). Para cambiar una política publicada se crea una nueva versión (`POST politicas/{uuid}/nueva-version`) y se publica, lo que retira la anterior.

Cada regla tiene la forma `variable operador valor` y expresa lo que **debe cumplirse**. Si no se cumple, aplica su `resultado_incumplimiento` (`revisar` o `rechazar`) con su `explicacion`. Si falta el dato, aplica `resultado_dato_faltante` (`revisar` por defecto). El resultado final es el más severo; sin motivos, `aprobar`.

Variables (`VariableRiesgo`):

- **Propias de Riesgos** (el llamador no puede enviarlas): `score`, `peor_atraso_dias`, `mop_maximo`, `consultas_6m`, `num_cuentas_abiertas`, `saldo_total_buro`, `sin_hit_buro` y `hit_pld` se toman de la consulta válida más reciente de la persona, de 90 días o menos. `en_lista_control` vale 1 si hay una coincidencia confirmada o un bloqueo PLD vigente; también se calcula `coincidencias_pendientes`.
- **Aportadas por la solicitud**: `endeudamiento`, `ratio_cuota_ingreso`, `edad`, `antiguedad_negocio_meses`, `anios_residencia`, `monto_solicitado` y `ciclo_cliente`.

Política aplicable: la publicada del producto; si no hay, la general. Si no existe ninguna responde 409 `riesgos.sin_politica_publicada` (falla cerrado). Cada evaluación se guarda en `evaluaciones_riesgo`.

**Integración con Originación** (implementada): `EvaluarSolicitud` consulta buró (opcional) con `ServicioConsultasBuro`
FUERA de transacción y luego llama a `evaluar()` dentro de su transacción; guarda en `evaluaciones_crediticias` la
evaluación de riesgo, la política (id/clave/versión), el resultado, los motivos, el score y la consulta usada
(ver docs/originacion.md). Las FK compuestas `evaluaciones_crediticias.consulta_buro_id → consultas_buro` (000100) y
`evaluacion_riesgo_id`/`politica_riesgo_id` (000200) las agregan las migraciones de Riesgos (FK hacia atrás); por eso
`consultas_buro`, `politicas_riesgo` y `evaluaciones_riesgo` tienen `UNIQUE (empresa_id, id)`.

## Alertas (`corelana:riesgos:alertas {empresa|--todas}`)

- **Cartera**: viene de `Contratos\FuenteCarteraRiesgo`. Por defecto usa `FuenteCarteraRiesgoNula`, que no devuelve cartera. **Créditos debe registrar** su implementación con `$app->bind(FuenteCarteraRiesgo::class, ...)`. Alertas que genera:
  - `multiples_creditos`: 2 o más créditos activos.
  - `atraso_creciente`: el atraso actual es mayor que el de hace 30 días y es de 8 días o más.
  - `concentracion`: la persona tiene 5 % o más de la cartera.
- **Garantía cruzada**: se calcula con las tablas de Personas y Grupos. Casos que detecta:
  - avales recíprocos;
  - una persona que es aval de 3 o más titulares;
  - una persona que es integrante activa de más de un grupo vigente.

Una alerta abierta con la misma huella no se duplica. Para atenderla: `POST alertas/{uuid}/atender`, con `estado` = `atendida` o `descartada`.

**Programación pendiente** (`routes/console.php` no es de este dominio):
`Schedule::command('corelana:riesgos:alertas --todas')->dailyAt('05:00')->withoutOverlapping()->onOneServer();`

## Listas de control PLD

`POST listas-control` recibe un CSV (multipart `archivo`, `tipo` = `interna|lista_negra|pep|ofac|uif|otra`, `nombre`, `fuente?`):

- Requiere encabezado con la columna `nombre`. Columnas opcionales: `fecha_nacimiento` (AAAA-MM-DD o DD/MM/AAAA), `curp`, `rfc`, `alias`, `referencia`, `pais`, `programa`.
- Separador `,` o `;`; codificación UTF-8 o Latin-1.
- CURP y RFC se guardan **solo como HMAC por empresa**, el mismo esquema que `personas_fisicas`.
- Las filas inválidas se cuentan y se reportan con número de línea, sin PII.

Cribado: se hace al importar y con `POST personas/{uuid}/cribado`. Criterios de coincidencia:

- por documento: hash de CURP o RFC idéntico (similitud 1);
- por nombre: `similarity()` de `pg_trgm` ≥ 0.6 (`riesgos.listas.umbral_similitud`), salvo que ambas fechas de nacimiento existan y sean distintas.

Toda coincidencia nace `pendiente`. Revisión: `POST coincidencias/{uuid}/revisar` con `decision` = `descartada` o `confirmada` y un `comentario`. Al **confirmar** se crea un bloqueo PLD con `Personas\Acciones\GestionarBloqueos`, con `origen=automatico`, `referencia_tipo=coincidencia_lista` y autorizado por quien revisa. Se emiten los eventos `riesgos.coincidencia_confirmada` o `riesgos.coincidencia_descartada`.

## Permisos (`app/Dominios/Riesgos/Permisos.php`)

| Recurso | Permisos |
|---|---|
| Proveedor | `riesgos.proveedor.ver`, `riesgos.proveedor.configurar` |
| Consulta | `riesgos.consulta.solicitar`, `riesgos.consulta.forzar`, `riesgos.consulta.ver`, `riesgos.consulta.descargar_reporte` |
| Política | `riesgos.politica.ver`, `riesgos.politica.crear`, `riesgos.politica.editar`, `riesgos.politica.publicar`, `riesgos.politica.retirar` |
| Evaluación | `riesgos.evaluacion.ejecutar`, `riesgos.evaluacion.ver` |
| Alerta | `riesgos.alerta.ver`, `riesgos.alerta.atender` |
| Lista | `riesgos.lista.ver`, `riesgos.lista.importar`, `riesgos.lista.cribar` |
| Coincidencia | `riesgos.coincidencia.ver`, `riesgos.coincidencia.revisar` |

## Parámetros

Los valores por defecto están en `Servicios\ParametrosRiesgos`. Se pueden sobrescribir con `config('riesgos.*')` si se publica `config/riesgos.php`.
