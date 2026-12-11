# Motor de reportes

Dominio `Reportes`. Cortes, calendarios y KPI: ver docs/cortes.md.

## 1. Flujo asíncrono
`POST /api/v1/reportes/solicitudes {tipo, formato: xlsx|csv|pdf, parametros, vista?, diseno?}` → **202** con la solicitud `en_cola`.
1. `ServicioSolicitudesReporte::solicitar`:
   - verifica el permiso del tipo (`reportes.<tipo>.solicitar`);
   - valida los parámetros con `DefinicionReporte::reglas()`, combinados con los filtros por omisión de la vista;
   - resuelve y **congela el diseño**;
   - calcula una huella sha256: si el mismo usuario ya tiene una solicitud activa idéntica, devuelve esa (**dedupe**, con índice único parcial);
   - crea la solicitud con su historial y auditoría, y despacha `Trabajos\GenerarReporte` después del commit.
2. El trabajo corre en la cola `reportes`, con `tries 1`, `timeout 1800` y `MantenerContextoEmpresa`.
3. **Semáforo en BD** (`reclamar`): candado consultivo y conteo de solicitudes `procesando` con latido vigente, contra dos límites:
   - por empresa: `corelana.reportes.concurrencia_por_empresa`, 2 por omisión, configurable por empresa con `reportes.concurrencia_maxima`;
   - global: 6.

   Sin cupo, el trabajo termina y la solicitud sigue `en_cola`. Al terminar cada trabajo se llama `despacharSiguientes()`, que despacha en orden de llegada. `corelana:reportes:despachar` es el respaldo y además recupera huérfanos (latido vencido, máximo 3 intentos).
4. `MotorReportes`:
   - cuenta las filas para el progreso;
   - lee **solo de la conexión `reportes`** (réplica) en streaming, con un cursor del servidor PostgreSQL (`DECLARE … NO SCROLL CURSOR` + `FETCH 1000`) en una transacción `REPEATABLE READ READ ONLY`;
   - pasa las filas por `ProcesadorFilas` (grupos, subtotales y total con BigDecimal) y de ahí al escritor;
   - cada `progreso_cada` filas actualiza progreso y latido, y atiende la cancelación (borra el archivo parcial);
   - sube el archivo a `empresas/{empresa_uuid}/reportes/{yyyy}/{mm}/{solicitud_uuid}.{ext}` y guarda su sha256;
   - completa la solicitud con `expira_en = +7 días` y registra el outbox `reportes.reporte_completado`.
5. `Escuchas\NotificarReporteListo` envía «Tu reporte está listo» por in-app y push al solicitante (Comunicaciones).

Endpoints de seguimiento y descarga:
- `GET /solicitudes` (`?todas=1` requiere `solicitud.ver_todas`) y `GET /{uuid}`.
- `GET /{uuid}/progreso`: ETag/304, `Cache-Control: private, max-age=2` y posición en cola.
- `POST /{uuid}/cancelar`.
- `POST /{uuid}/enlace`: en S3 devuelve una URL prefirmada; en disco local, una URL firmada de `GET /reportes/descargas/{uuid}` que vence en `minutos_enlace` (5). La descarga se audita.
- `corelana:reportes:limpiar-expirados` borra los archivos vencidos.

## 2. Registro (`DefinicionReporte`, etiqueta `reportes.definiciones`)
Reportes propios:
- `gastos_lendus` (layout fijo);
- `gastos_detallado`;
- `gastos_por_caja`;
- `costo_por_colaborador` y `costo_por_sucursal`, que delegan en `ConsultasGastos::costoPorColaborador/costoPorSucursal` (atribución directa + prorrateos);
- `opex_por_periodo` (P01–P13 del calendario);
- `bitacora_reportes`;
- `cartera_corte`;
- layouts Lendus: `colocacion_lendus`, `ingresos_cobranza_lendus`, `saldos_lendus`, `empleados_lendus`.

Otros dominios pueden etiquetar sus propias definiciones; una clave etiquetada reemplaza a la propia. `GET /api/v1/reportes/tipos` lista los tipos permitidos al usuario. `GET /tipos/{tipo}` devuelve columnas, ordenables, parámetros y diseño por omisión.

**Exportación compatible Lendus** (`Lendus\LayoutsLendus`):
- Usa los encabezados exactos de docs/analisis-lendus-reportes.md B.1–B.5 y agrega al final: fecha valor, registrado en, corte y Extemporáneo.
- Los layouts son FIJOS: sin vistas, sin diseño y sin hoja Filtros.
- Las filas vienen de proveedores con implementación nula por omisión (`#[Bind]`); cada dominio dueño enlaza la suya:
  - `FuenteColocacionLendus`: Créditos/Desembolsos.
  - `FuenteIngresosCobranzaLendus`: Pagos.
  - `FuenteEmpleadosLendus`: Personas.
  - `FuenteSaldosLendus`: por omisión `FuenteSaldosLendusSnapshot`, que lee `snapshots_cartera` de un corte cerrado.
- Los catálogos se traducen con `equivalencias_lendus` (API CRUD `/equivalencias`).
- La PII se enmascara salvo con el permiso `reportes.exportacion_lendus.pii`.

## 3. Vistas personalizables (`vistas_reporte`)
Una vista puede ser compartida (`usuario_id` NULL, permiso `vista.gestionar_compartidas`) o privada (`vista.gestionar_propias`). Formato de `configuracion`:
```json
{"columnas": ["sucursal", {"clave": "monto", "titulo": "Importe", "formato": "moneda|fecha|porcentaje|texto|numero|entero"}],
 "agrupar": ["sucursal", "caja", "categoria"], "orden": [["total", "desc"]], "totales": true,
 "filtros": {"solo_aplicados": true},
 "pdf": {"orientacion": "horizontal|vertical", "papel": "Letter|A4", "titulo": "…", "subtitulo": "…"}}
```
- Hasta 3 niveles de agrupación. Los grupos se anteponen al ORDER BY para que los subtotales salgan en streaming.
- Los filtros de la vista son valores por omisión que el usuario sobrescribe al solicitar.
- La configuración se valida contra el catálogo de columnas al guardar la vista y al solicitar el reporte.

## 4. Formatos
**XLSX** (openspout, streaming):
- fila de marca con el color de la empresa (`marca.color_primario`), título y subtítulo con filtros y fecha de generación;
- encabezado con el color de marca y fila congelada;
- autofiltro, anchos por tipo y formatos numéricos y de fecha;
- filas de grupo, subtotal y total con estilo propio;
- hoja «Filtros».

**CSV**: UTF-8 con BOM y decimales exactos.

**PDF**: Blade `pdf/reportes/tabla` + Browsershot (`Nucleo\Documentos\GeneradorPdf`):
- se arma en bloques de 500 filas;
- encabezado de marca con logo (`marca.logo_data_uri`), resumen de filtros y pie «página x de y»;
- límite `limite_filas_pdf` (5000); si se excede, falla con un mensaje que pide usar Excel.

**Inyección de fórmulas**: a todo texto que empiece por `= + - @ tab CR` se le antepone `'`. Las celdas se construyen a mano, sin autodetección de fórmulas.

**Números sin float (compromiso)**: XLSX solo guarda doubles.
- Un monto (cadena decimal) se escribe como número si es entero, o si tiene ≤ 15 dígitos significativos y el double reproduce exactamente el decimal.
- En cualquier otro caso se escribe como texto exacto.
- Los totales se calculan con BigDecimal, nunca en Excel ni con float de PHP.

## 5. Configuración (`config/corelana.php` → `reportes`; hoy se usan los valores por omisión)
| Clave | Por omisión |
|---|---|
| `disco` | `filesystems.default` |
| `conexion` | `reportes` |
| `conexion_cola` | sin valor (p. ej. `redis-largos` en Linux) |
| `concurrencia_por_empresa` | 2 |
| `concurrencia_global` | 6 |
| `dias_expiracion` | 7 |
| `limite_filas_pdf` | 5000 |
| `progreso_cada` | 500 |
| `minutos_huerfano` | 10 |
| `minutos_enlace` | 5 |
| `color_marca` | `0F766E` |

## 6. Programación (`routes/console.php`, la agrega el coordinador)
```php
Schedule::command('corelana:reportes:despachar')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('corelana:reportes:limpiar-expirados')->hourly()->onOneServer();
Schedule::command('corelana:reportes:particiones --meses=3')->monthlyOn(1, '01:00')->onOneServer();
Schedule::command('corelana:cortes:cerrar --tipo=cartera,cobranza')->dailyAt('00:30')->withoutOverlapping()->onOneServer();
```

## 7. Permisos
`app/Dominios/Reportes/Permisos.php` define un permiso por acción:
- calendario, periodo, corte, snapshot, kpi, equivalencia y vista;
- solicitud: `ver_propias`, `ver_todas`, `descargar`, `cancelar`, `cancelar_todas`;
- `exportacion_lendus.pii`;
- `reportes.<tipo>.solicitar` para cada tipo de reporte.
