# Cortes, calendarios de reporte y KPI

Dominio `Reportes` (`app/Dominios/Reportes`), migraciones `2026_01_17_*`. Decisión base: ADR 0005.

## 1. Calendarios de reporte (`calendarios_reporte`, `periodos_reporte`)
Tipos (`TipoCalendarioReporte`):

| Tipo | Clave | Regla |
|---|---|---|
| `mes_natural` | `M01-2026`… | meses del calendario |
| `mes_operativo_4_semanas` | `P01-2026`…`P13-2026` | inicio del año = día `dia_inicio_semana` (1 = lunes) más cercano al mes/día de `fecha_ancla`; 13 periodos de 4 semanas; en años de 53 semanas la semana extra va al `periodo_semana_extra` (13 por omisión) |
| `semanal` | `S01-2026`… | semana ISO (la semana pertenece al año de su jueves) |
| `quincenal` | `Q01-2026`…`Q24-2026` | 1–15 y 16–fin de mes |

Ejemplo (ancla 5-ene, lunes): 2026 = 2026-01-05..2027-01-03 (52 semanas); 2028 = 2028-01-03..2029-01-07 (53 semanas, P13 de 35 días).
Un calendario por empresa es `es_principal` (índice único parcial); los cortes se ligan a su periodo. Los periodos no se traslapan (EXCLUDE gist) y uno `cerrado` es inmutable (trigger). Cuando un calendario ya tiene periodos, sus reglas de fechas no se pueden cambiar (409): se crea otro calendario.

API: `GET/POST /api/v1/reportes/calendarios`, `PATCH /{uuid}`, `POST /vista-previa`, `POST /{uuid}/generar {anio}` (idempotente), `GET /{uuid}/periodos?anio=`, `POST /{uuid}/periodos/{clave}/cerrar`.

## 2. Cortes (`cortes`, `historial_estados_corte`)
Tipos: `cartera`, `cobranza`, `caja`, `contable`. Estados: `abierto → cerrando → cerrado`. Un corte cerrado nunca se reabre.

> Nombre de tabla: `cortes` (cubre los cuatro tipos; CLAUDE.md ya lo refleja).

Cierre (`ServicioCortes::cerrar(tipo, fecha, usuario, ?corrige)`):
1. Transacción corta con candado consultivo por (empresa, tipo): crea o toma el corte abierto, valida que la fecha sea posterior al último cerrado, fija `cerrado_en = now()` (**instante de cierre**), versiones de KPI vigentes y periodo; pasa a `cerrando`.
2. Cada `FuenteMovimientosCorte` del tipo asigna `corte_id` a sus movimientos **sin corte** con `registrado_en <= cerrado_en`, por lotes (una transacción por lote).
3. Cada `ProveedorSnapshotCorte` del tipo genera su foto (idempotente); se guarda la cabecera en `snapshots_corte` (filas y sumas de control). En cartera se arma `agregados_corte_cartera` (corte × sucursal × gestor × producto × bucket).
4. Pasa a `cerrado` con `finalizado_en`, resumen, historial, auditoría y evento outbox `reportes.corte_cerrado`.

Si falla entre 2 y 4 el corte queda `cerrando` y una nueva ejecución lo **reanuda con el mismo instante**. Cerrar otra vez una fecha ya cerrada devuelve el mismo corte.
**Movimientos extemporáneos:** si un movimiento se registra después del instante de cierre, aunque su `fecha_valor` sea anterior, conserva `corte_id` NULL y lo toma el siguiente corte. Un reporte de un corte pasado da siempre el mismo resultado.
**Corrección:** un corte nuevo con `corte_corrige_id` (permiso `reportes.corte.correctivo`).

Triggers: en `cortes`, uno cerrado es inmutable, solo se borra uno abierto, se validan las transiciones y `cerrado_en` no cambia mientras está `cerrando`. `reportes_proteger_corte_cerrado()` protege `snapshots_corte`, `snapshots_cartera` y `agregados_corte_cartera` de un corte cerrado.

Comando: `php artisan corelana:cortes:cerrar {--empresa=clave|uuid} {--tipo=cartera,cobranza} {--fecha=Y-m-d}`. Sin `--fecha` cierra AYER en la zona de cada empresa.
API: `GET /api/v1/reportes/cortes`, `GET /{uuid}` (historial y snapshots), `GET /{uuid}/agregados?por=sucursal_id|gestor_colaborador_id|producto_id|bucket`, `POST /cortes/cerrar` (requiere `Idempotency-Key`).

## 3. Contratos para otros dominios (etiquetas)
| Contrato | Etiqueta | Quién lo implementa |
|---|---|---|
| `Contratos\FuenteMovimientosCorte` (`clave`, `tipoCorte`, `asignarCorte(empresaId, corteId, hastaInstante): int`) | `reportes.fuentes_movimientos_corte` | Créditos (`movimientos_credito`), Pagos, Caja (`movimientos_caja`, `sesiones_caja`), Gastos, Contabilidad |
| `Contratos\ProveedorSnapshotCorte` (`clave`, `tiposCorte`, `generar(Corte): ResultadoSnapshot`) | `reportes.proveedores_snapshot_corte` | Créditos (cartera: snapshot de saldos por crédito), Cobranza |

Ayudas: `Servicios\FuenteMovimientosCorteTabla` (basta con implementar `tabla()`, `clave()` y `tipoCorte()`) y `Servicios\EscritorSnapshotCartera::reemplazar($corte, iterable $filas)`, que valida columnas, crea la partición, inserta por lotes y devuelve sumas de control.

**Inmutabilidad y asignación de corte (implementado):**
- `corelana_prohibir_modificacion_salvo_corte()` vive en la migración del Núcleo (2026_01_01_000100): el UPDATE solo pasa si la ÚNICA columna que cambia es `corte_id` y va de NULL a un valor; todo lo demás y todo DELETE fallan.
- La usan `movimientos_credito` (Créditos) y `movimientos_caja` (Caja). Sus FK `(empresa_id, corte_id) → cortes` las agrega la migración 2026_01_17_000200 (dueña de `cortes`).
- `gastos` tiene `corte_id` con FK propia e índice `(empresa_id, corte_id)`; `gastos_validar` solo admite `corte_id` NULL → valor en gastos aplicados (pagado/comprobado/reversado) y sin otros cambios.

**Fuentes y proveedores registrados** (AppServiceProvider, etiquetas):
| Clase | Clave | Tipo de corte | Instante |
|---|---|---|---|
| `Creditos\Reportes\FuenteCorteMovimientosCredito` | `creditos.movimientos_credito` | cartera | `registrado_en` |
| `Caja\Reportes\FuenteCorteMovimientosCaja` | `caja.movimientos_caja` | caja | `registrado_en` |
| `Gastos\Reportes\FuenteCorteGastos` | `gastos.gastos` | contable | `pagado_en` (solo gastos aplicados) |
| `Creditos\Reportes\ProveedorSnapshotCarteraCreditos` (snapshot) | `creditos.cartera` | cartera | — |

El snapshot de cartera se reconstruye desde el libro: solo movimientos con `corte_id` de cortes de cartera con secuencia ≤ la del corte; plan al corte = cuotas del calendario más reciente con cargos asentados; días/tramo con `MetricasDias` a la fecha de corte; estado del historial a `cerrado_en`; gestor = titular vigente a `cerrado_en`. Seguros se suman a «Cargos calendario» (desglose en `datos_extra`). No copia domicilio, teléfonos ni aval (PII).

## 4. Definiciones de KPI (`definiciones_kpi`)
Están versionadas por `clave`: `version`, `formula` legible, `parametros` JSON y vigencia (`vigente_desde/hasta`).
- Estados: `borrador` (editable) → `publicada` (inmutable por trigger, sin traslape de vigencias) → `retirada`.
- Al publicar se cierra la vigencia de la versión anterior.
- Cada corte guarda en `versiones_kpi` las versiones `{clave: version}` vigentes a su fecha.
- `POST /api/v1/reportes/kpi/instalar-base` instala la v1 de: recuperacion (clases PAGO/DESCUENTO; seguros de terceros CRECE 0.30), ingreso_base, colocacion, cartera, cartera_vencida, mora, buckets y efectividad (docs/analisis-lendus-reportes.md §D).

## 5. Snapshots de cartera (`snapshots_cartera`)
- Una fila por crédito y corte.
- Contiene las columnas del Analítico de Saldos Lendus con tipo: montos `NUMERIC(24,2)`, tasas `NUMERIC(20,12)`, SI/NO `BOOLEAN`.
- Incluye llaves de agrupación (región/zona/sucursal/nodo/producto/promotor/gestor/fuente de fondeo), `bucket`, `cartera_vencida` y devengos `NUMERIC(30,12)`.
- **Particionada por RANGE (fecha_corte), una partición por mes.** Con cortes diarios de cartera de 10⁵–10⁶ créditos, una partición mensual queda en decenas de millones de filas, que aún se mantienen bien (VACUUM, índices). Además permite podar particiones al consultar un corte, y archivar o retener por mes con DETACH. Particiones anuales serían demasiado grandes, y particionar por empresa no poda las consultas por fecha.
- La PK es `(fecha_corte, id)`, y el único `(empresa_id, corte_id, credito_id, fecha_corte)`.
- Existen las particiones 2026-01..2027-12 más una DEFAULT. `corelana:reportes:particiones --meses=3` crea las futuras.
