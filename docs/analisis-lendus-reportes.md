# Análisis de paridad con Lendus y con el sistema «Reportes»

- Fecha: 2026-12-11
- Alcance: qué tiene Lendus (el sistema comercial que se va a sustituir), qué archivos exporta Lendus hoy, cómo los usa el sistema interno **Reportes** (`C:\wamp64\www\Reportes`, solo lectura) y qué debe tener CoreLana para producir esos mismos datos (con todos sus campos) de forma nativa.
- Fuentes revisadas:
  - El código de Reportes: `ColumnMapService`, los importadores de `app/Services/Imports`, `BranchRadiographyCalculator`, `RadiographySnapshotBuilder`, `SaveheartsRuleService`, `OpexClassificationService`, `Efectividad/V12`, el manual `docs/MANUAL-DESARROLLADOR.md` y 145 migraciones.
  - Los archivos reales subidos en `storage/app/public/reports`: 207 archivos, de los que se leyeron solo los encabezados y el **formato** de las celdas.
  - El sitio público de Lendus.
  - En CoreLana: `CLAUDE.md`, `docs/roadmap.md`, `docs/adr/0005-cortes-fecha-valor-y-reportes.md`, las migraciones existentes y el motor financiero.
- **Este documento no contiene datos personales.** Las columnas se describen por nombre, tipo y formato.

---

## A. Resumen de Lendus y lista de paridad

### A.1 Qué es Lendus

Lendus (lendus.com.mx) es una empresa de software fundada en 2016 en Tuxtla Gutiérrez, Chiapas, con unas 15 personas. Atiende a SOFOM, SOFIPO, SOCAP, arrendadoras, financieras y fintech reguladas en México. Su lema comercial es «soluciones, no licencias». No publica precios ni modelo de despliegue. Fuentes: https://www.lendus.com.mx · https://mx.linkedin.com/company/lendusmx · https://www.lendus.com.mx/financieras

**Productos (confirmados en su sitio):**

- **Lendus Core** (https://www.lendus.com.mx/core):
  - Solicitudes de crédito individual y de grupo solidario, con consulta del FICO Score de Buró de Crédito.
  - Expediente digital de personas físicas y morales, con domicilio geolocalizado y perfil transaccional.
  - Expediente de crédito: contratos, pagarés y firma electrónica (https://www.lendus.com.mx/sofomLendus).
  - Productos y subproductos configurables: tasas, plazos, montos, periodos y políticas.
  - Cuentas de crédito: individual, grupal, nómina, revolvente/líneas de crédito, PyME, arrendamiento, factoraje y crédito con fondeo externo.
  - Ciclo de vida: reestructuras, refinanciamientos, unificación de créditos y castigos.
  - Cobranza con prioridad configurable y rutas optimizadas por promotor.
  - Caja/Bóveda y administración de proveedores.
  - PLD/FT: listas UIF, OFAC, PEP y GAFI; operaciones inusuales y relevantes; matriz de riesgo EBR; reportes a la UIF. Viene incluido sin costo adicional.
  - **18 categorías de reportes** (colocación, cobranza, cartera vencida, PLD-FT, CONDUSEF) y tablero de dirección (colocación, saldo, recuperación, normalidad de cartera).
  - CONDUSEF: **REUNE** (trimestral) y **REDECO** (mensual) enviados por API.
  - Reportes regulatorios CNBV para SOFIPO bajo la LACP (https://www.lendus.com.mx/sofipos).
  - Multisucursal con consolidación central.
  - Interfaz contable: exporta pólizas a **CONTPAQi**; no tiene contabilidad propia (https://www.lendus.com.mx/arrendadoras).
  - Módulos de fideicomiso, gestión social y migración de cartera.
- **Lendus Find**, originación digital de marca blanca (https://www.lendus.com.mx/find):
  - Alta en línea con validación de identidad y firma.
  - Buró: reporte de persona física, consolidado y FICO.
  - Pagos referenciados en OXXO y tiendas.
  - Crédito web y de nómina.
- **Lendus Mobile**, app del promotor (https://www.lendus.com.mx/mobile):
  - Prospección, captura de identificaciones, domicilio geolocalizado y solicitudes.
  - Cobranza en campo, gastos y cartera asignada.
  - Geocercas con alertas, historial de rutas y ubicación en tiempo real.
  - **Operación sin conexión** con sincronización posterior.
- **Lendus Me**, app del cliente (https://www.lendus.com.mx/me): contratos, saldo insoluto, tabla de amortización y estado de cuenta descargable, con la marca de la financiera.
- **Lendus PUI**: conexión con la Plataforma Única de Identidad (Llave MX/JWT, e.firma). https://pui.lendus.com.mx
- **Integraciones** (https://www.lendus.com.mx/marketplace):

  | Tipo | Proveedores |
  |---|---|
  | Listas PLD y burós | Quién es Quién, GSW, Buró de Crédito, Círculo de Crédito |
  | Pagos y corresponsales | STP (SPEI), Paynet, Conekta, Stripe, Billpocket, Mexpei |
  | Firma electrónica | Weetrust |
  | Validación de identidad | Nubarium, Meta |
  | Mensajería | Twilio |
  | Timbrado CFDI | SW |

- **No se encontró confirmado en su sitio**: métodos de amortización, moratorios, seguros, IVA, reporte mensual a buró (INTL), R04, contabilidad electrónica SAT, API pública ni la lista con los nombres de cada reporte. No hay documentación pública ni reseñas en Capterra o G2. El soporte es por tickets (https://soporte.lendus.com.mx/).

**Lo que sí sabemos con certeza de Lendus** viene de los cinco reportes Excel que la operación descarga hoy (sección B). Con esos campos se hace la paridad funcional exacta.

### A.2 Lista de paridad por dominio de CoreLana

Leyenda:
- ✅ Previsto en CLAUDE.md o el roadmap y alcanza para la paridad.
- 🟡 Previsto, pero el modelo acordado no tiene todos los campos que exige Lendus o Reportes.
- ❌ **Falta en el plan.**

| Dominio CoreLana | Capacidad de Lendus / Reportes | Estado | Qué falta exactamente |
|---|---|---|---|
| Organización | Sucursal, zona, región, oficina/ruta | 🟡 | Lendus distingue **Oficina** (ruta/oficina operativa), **Zona** y **Sucursal**, y Reportes agrupa 13 rutas en 11 sucursales. CoreLana tiene regiones, zonas, sucursales y nodos: hace falta que el crédito guarde `sucursal_id` y `nodo_id` (ruta) al originarse, y un catálogo de **código corto de sucursal** (3 letras) que se use en el folio del contrato. |
| Organización | Corporativo como unidad no operativa | 🟡 | Marcar sucursales/nodos como `operativa=false` (corporativo), para que los gastos de corporativo queden fuera del OPEX de sucursal. |
| Personas | Cliente, acreditado, aval, ciclo, actividad, georreferencia | ✅ | Ya existen `clientes.numero_cliente`, `clientes.ciclo`, `personas_fisicas.actividad_economica`, `domicilios` con geo y `avales_solicitud`. |
| Personas | Coordinador, comisionista, distribuidor, empleador | ❌ | Roles comerciales de Lendus: **coordinador** de grupo, **comisionista**, **distribuidor**. **Empleador** (`Código empleador`, `Empleador`, `Número de empleado`) para crédito de nómina. |
| Personas | Directorio de empleados (código promotor, puesto, área, estatus, fecha inicio) | ✅ | `colaboradores` + `puestos`. Falta un **código de promotor** visible (equivale a `Promotor` en Lendus). |
| Productos | Producto de crédito, tipo de crédito, financiamiento, línea, RECA, tasa, plazo, periodicidad | 🟡 | Faltan `versiones_producto.registro_reca` (número RECA de CONDUSEF, obligatorio en los contratos), `productos_crediticios.linea` o familia, la **clave corta** del producto (CRECE12, I30, S12) y la «financiación» o subproducto. |
| Productos | Cargos: primer pago, calendario, vencimiento, evento; seguro; apertura; garantía líquida | 🟡 | `TipoConcepto` hoy tiene `cargo_inicial`, `cargo_adicional`, `comision`, `seguro` e `interes_moratorio`. Lendus separa **Cargos primer pago**, **Cargos calendario** (por cuota), **Otros cargos vencimiento** (penalización fija por atraso), **Cargos evento** y **Garantía líquida**, cada uno con su IVA. Faltan esos códigos o subtipos y la **garantía líquida** como depósito, no como ingreso. |
| Productos | Seguros de terceros (Savehearts, Comadres, CRECE) con participación de la empresa | ❌ | Hace falta `seguros_producto.porcentaje_ingreso_empresa` (CRECE = 30 %) y `aseguradora_id`. Las primas son un **pasivo puente** hacia la aseguradora y solo la comisión es ingreso. |
| Originación | Solicitud, origen del crédito, destino, canal y medio de divulgación, autorizado por, etiquetas | 🟡 | Ya están `solicitudes_credito.destino` y `canal`. Faltan **origen del crédito** (DESEMBOLSO, REFINANCIAMIENTO, REESTRUCTURA, UNIFICACION), **medio de divulgación** (código y nombre), **etiquetas** de solicitud y contrato, «adquisición de bienes» y **renovado/nuevo**. |
| Originación | Grupos solidarios: grupo, ciclo de grupo, día y hora de reunión, integrantes H/M | ❌ | `productos_crediticios.tipo` admite «grupal», pero no hay tablas `grupos` ni `integrantes_grupo`. |
| Créditos | Contrato, estatus y subestatus, tasas, fechas, cuota, plazo, saldos por concepto, pagado, condonado, ajustado, pendiente, atrasado, días mora/atraso/vencido | 🟡 | La tabla `saldos_credito` debe tener, por concepto, las columnas **total, pagado, condonado, ajustado, saldo, pendiente y atrasado** (ver F). Faltan las **tres definiciones de días** y `subestatus`. |
| Créditos | Fondo (fondeador del crédito) | ❌ | Lendus filtra cartera por **Fondo**. Reportes tiene créditos fondeados (LEROM, BBVA). Hace falta `fuentes_fondeo` y `creditos.fuente_fondeo_id`. El `fondeos` actual de Tesorería es otra cosa: mueve efectivo a sucursales. |
| Créditos | Castigos | 🟡 | Solo existe un tipo de bloqueo «castigo». Falta la operación de crédito `castigo` (baja contable de la cartera, con su estado y su póliza). |
| Desembolsos | Monto desembolsado vs efectivo entregado («$ Desembolsado»), descuentos por refinanciamiento o subproductos, método de desembolso, dispersado, fecha de dispersión | 🟡 | `desembolsos` debe separar **monto del crédito**, **descuentos** (liquidación del crédito anterior, subproductos, personalizados, seguro, apertura, garantía) y **neto entregado**, además de **método** y **fecha de dispersión**. |
| Caja | Cuenta/Caja que recibe el pago y usuario que lo registra | ✅ | `movimientos_caja` y `sesiones_caja`. El pago debe guardar `caja_id` o `cuenta_bancaria_id` y `usuario_id`. |
| Caja | **Gastos operativos** (empleado, categoría, concepto, estatus, autorización, monto aplicado en caja, observación, justificación) | ❌ | Lendus tiene un módulo de **gastos** que Reportes usa para el OPEX y la Nómina/Capital Humano. CoreLana no tiene `solicitudes_gasto` ni `categorias_gasto`, y solo se previeron «otros movimientos» de caja (ver F.6). |
| Pagos | Transacción (PAGO, DESCUENTO, CONDONACION), operación (PAGO A CONTRATO, COMISIÓN POR APERTURA, ACUERDO CON CLIENTE, UNIFICACIÓN…), concepto, fecha y número de cuota, desglose por concepto, excedente, pago adelantado, días vencidos del pago, estatus del pago | 🟡 | `aplicaciones_pago` debe guardar por fila la cuota, el concepto, la fecha valor y la **clase de transacción** y de **operación** (ver F.3). |
| Cobranza | Promotor vs **gestor de cobranza** (pueden ser distintos), transferencias de cartera entre gestores, efectividad | 🟡 | `asignaciones_cartera` con vigencia y **dos roles** (promotor/originador y gestor de cobranza). Historial de reasignaciones con fecha (lo pide la regla 24 de Efectividad). |
| Reestructuras | Reestructura, refinanciamiento, unificación, condonación, acuerdo con cliente | ✅/🟡 | Ya están previstos. Falta la **unificación** (varios créditos se liquidan con uno nuevo) como tipo de `relaciones_creditos`, y el «acuerdo con cliente» (convenio que genera cargos). |
| Tesorería | Préstamos entre sucursales, envío de excedentes a corporativo | 🟡 | `fondeos` y `remesas` cubren el efectivo. Falta tipificar **préstamo intersucursal** (con sucursal origen y destino) y **envío de utilidad a corporativo**, para que no cuenten como OPEX. |
| Tesorería | Fondeadores pasivos (créditos que recibe la empresa: tabla de amortización, intereses) | ❌ | Reportes los carga a mano para el Estado de Resultados. Hace falta `pasivos_fondeo` con tabla de amortización y devengo de intereses. |
| Contabilidad | Pólizas, CONTPAQi | ✅ | CoreLana tiene contabilidad propia, que es mejor que la de Lendus. Hay que agregar la **exportación de pólizas en formato CONTPAQi** (transición) y la contabilidad electrónica SAT (catálogo, balanza, pólizas XML). |
| Riesgos/Buró | Consulta a Buró y Círculo, FICO | ✅ | Ya previsto. |
| Riesgos/Buró | **Reporte mensual a buró** (formato INTL / Círculo) | ❌ | No está en el plan: solo está la consulta. |
| Riesgos/Buró | **PLD/FT**: listas UIF, OFAC, PEP, GAFI; operaciones relevantes, inusuales e internas preocupantes; matriz EBR; reportes a la UIF | 🟡 | `listas_control` está previsto; los **reportes a la UIF** y la **matriz EBR** no. |
| Riesgos/Buró | **Regulatorio CONDUSEF**: RECA, REUNE (trimestral), REDECO (mensual) | ❌ | No está en el plan. |
| Riesgos/Buró | **Regulatorio CNBV** (R04 / SITI, según la figura) y reservas preventivas | 🟡 | `frontend-modulos.md` menciona «reservas por metodología» y «reportes regulatorios» sin detalle ni fase. |
| Comunicaciones | SMS, WhatsApp (Twilio), recordatorios | ✅ | Ya previsto (push y correo). Falta un adaptador de **SMS/WhatsApp**. |
| Cortes y Reportes | Los 5 reportes Excel de Lendus + gastos | 🟡 | Ya están previstos los cortes, los snapshots y los reportes asíncronos, pero **no está definida la «Exportación compatible Lendus»** (sección C.2). |
| Cortes y Reportes | Periodos operativos de 4 semanas (13 por año, P01-P13), mes natural, semanas lunes a domingo | ❌ | Reportes trabaja con meses operativos de 28 días. CoreLana debe soportar **calendarios de periodo de reporte** configurables por empresa (ver D). |
| App móvil | App del promotor offline con geocercas | ✅ | Ya previsto (Tandas 3 y 4). |
| App móvil | App del cliente | ✅ | Ya previsto (solo la API). |
| App móvil | Gastos del promotor desde la app | ❌ | Depende del módulo de gastos. |
| App móvil | Originación digital (Find), pagos referenciados OXXO/Paynet/SPEI/STP | 🟡 | La referencia de pago ya existe (`referencias_pago`). Faltan los adaptadores de corresponsales (Paynet/OXXO) y la conciliación automática del archivo del corresponsal. |
| Seguridad | Firma electrónica, validación de identidad (PUI/Llave MX) | ❌ | La firma de contratos (`firmas_contrato`) existe, pero sin proveedor. No está prevista la conexión con PUI o Llave MX. |

---

## B. Diccionario de los archivos Excel de Lendus

### B.0 Archivos encontrados y cómo los usa Reportes

Encabezado común de todos los reportes Lendus:
- Fila 1: razón social.
- Fila 2: «Sucursal: …», con la lista de sucursales filtradas.
- Fila 3: título del reporte con el rango («DEL aaaa-mm-dd AL aaaa-mm-dd») o la fila de filtros («Promotor: TODOS | Tipo de cliente: TODOS | Fondo: TODOS | Tipo de crédito: TODOS [| Cuenta: TODAS]»).
- Fila 4 o 5: encabezados.

Las fechas vienen como **fecha Excel** (número de serie), salvo «Fecha creación» de Colocación, que es texto `dd/mm/aaaa hh:mm`. Los montos son numéricos con 2 decimales (enteros cuando no hay centavos) y las tasas son decimales.

| # | Reporte Lendus (título en el archivo) | Hoja | Fila de encabezados | Columnas | Fuente en Reportes | Importador | Uso |
|---|---|---|---|---|---|---|---|
| 1 | «REPORTE DE COLOCACIÓN POR PERIODO DEL … AL …» | `Colocación` | 4 | **73** | `lendus_ministraciones` | `LendusMinistracionesImportService` → `fact_placements` | Colocación |
| 2 | «REPORTE DE INGRESOS DEL PERIODO: DEL … AL …» | `Ingresos Cobranza` | 4 | **35** | `lendus_ingresos_cobranza` | `LendusIngresosCobranzaImportService` → `fact_recoveries` | Recuperación, ingresos, EBITDA, efectividad |
| 3 | «ANALÍTICO DE SALDOS DE CLIENTES AL aaaa-mm-dd» | `Saldos` | 5 | **155 / 156** | `lendus_saldos_cliente` (cierre mensual) y `lendus_saldos_cliente_foto` (foto diaria) | `LendusSaldosClienteImportService` → `fact_portfolios`; `LendusCarteraFotoImportService` → `portfolio_snapshot_rows` | Cartera, mora y buckets; efectividad V12 |
| 4 | «REPORTE DE GASTOS DEL PERIODO: DEL … AL …» | `Gastos` (también en PDF) | 4 | **13** | `gastos_lendus_excel` / `gastos_lendus` (PDF) | `GastosLendusExcelImportService`, `GastosLendusPdfImportService` → `fact_expenses` | OPEX, Nómina y Capital Humano, fondeos y excedentes |
| 5 | «REPORTE DE EMPLEADOS» | `Employees` | 4 | **9** (+3 vacías) | `lendus_empleados` | `LendusEmployeeDirectoryImportService` → `lendus_employee_directory` | Directorio promotor → sucursal |

Cuentas:
- Columnas con nombre de los reportes Lendus: 73 + 35 + 156 + 13 + 9 = **286**.
- Hay además dos variantes de Ingresos:
  - Una «legacy» de 14 columnas sin fecha de transacción ni de cuota. El manual dice que no sirve para Efectividad.
  - Una reducida de **16 columnas** (78 archivos en `public/reports`): Promotor, Contrato, Producto de crédito, Operación, Concepto, Transacción, Capital, Interés, Impuesto, Cargos calendario, Cargos vencimiento, Excedente, Total, Dias vencidos pago, Fecha transacción, Fecha cuota. Por sus montos enteros y las fechas en texto ISO, parecen archivos de prueba generados. Los encabezados son un subconjunto exacto del layout de 35.
- **No es de Lendus**: el layout de 26 columnas de requisiciones del ERP (Folio, Estatus, Tipo, Corporativo, Sucursal, Código sucursal, Solicitante, Proveedor, RFC proveedor, Concepto, Observaciones, fechas, partidas con IVA, ajuste neto, total final). Se menciona porque es la otra fuente de egresos que hoy se cruza con Lendus.

**Frecuencia de carga en Reportes**: los archivos se suben a mano en «Histórico General» **una vez por mes operativo** (4 semanas, lunes a domingo). Después se pulsa «Actualizar BD», que corre un job en cola con los importadores dentro de una transacción. Las fotos diarias de Saldos (domingo base, lunes a sábado y domingo de corte) se suben para la Efectividad semanal. Al reemplazar un archivo se borran los `fact_*` del archivo anterior (dedupe por carga, no por fila). Solo NOI tiene `UNIQUE (report_upload_id, source_row_key)`.

**Cómo se leen los encabezados**:
- Se normalizan: ASCII, minúsculas, cualquier carácter no alfanumérico se vuelve `_` (`ColumnMapService::normalizeHeader`).
- Cada campo se busca por una lista de alias en orden de prioridad y una columna solo se asigna una vez.
- Una columna obligatoria que falta genera una incidencia crítica (Colocación: promotor, producto y monto; Ingresos y Saldos: promotor).
- Los montos con coma de miles se interpretan con `MoneyText`.
- Las fechas aceptan número de serie de Excel o texto.

**Sucursal del movimiento** (la misma regla en los tres importadores), en este orden:
1. **Prefijo del contrato** (formato `AAXXX######`: dos dígitos del año, código de sucursal de 3 letras y consecutivo; por ejemplo, «ORI» se resuelve a la sucursal de Orizaba).
2. Código del promotor, si parece código.
3. Columna Oficina/Ruta vía alias.

En CoreLana esto debe ser **explícito** (`creditos.sucursal_id` / `nodo_id`), nunca deducido del folio.

### B.1 Colocación (73 columnas): «Reporte de colocación por periodo»

Una fila por crédito desembolsado en el rango.

Notación de la columna CoreLana:
- `(pend.)` = tabla acordada en CLAUDE.md que todavía no está construida.
- `NUEVO` = falta en el modelo.

| # | Columna original | Significado | Tipo / formato | Origen en CoreLana |
|---|---|---|---|---|
| 1 | Cliente | Número de cliente | código alfanumérico (9-10) | `clientes.numero_cliente` |
| 2 | Nombre del cliente | Nombre del titular | texto | `personas_fisicas.nombres + primer_apellido + segundo_apellido` (o `personas_morales.razon_social`) |
| 3 | Acreditado | Clave del acreditado; en grupal es el integrante | código | `clientes.numero_cliente` del integrante. En grupal: NUEVO `integrantes_grupo` |
| 4 | Nombre acreditado | Nombre del acreditado | texto | `personas_fisicas.*` del integrante |
| 5 | Fecha de nacimiento | Fecha de nacimiento | texto dd/mm/aaaa | `personas_fisicas.fecha_nacimiento` |
| 6 | Teléfono | Teléfono principal | texto | `contactos` (tipo teléfono, principal), enmascarado según permiso |
| 7 | Actitividad económica (sic) | Actividad económica (catálogo) | texto | `personas_fisicas.actividad_economica` |
| 8 | Actitividad económica personalizada (sic) | Descripción libre de la actividad | texto | NUEVO `personas_fisicas.actividad_economica_detalle` |
| 9 | Ocupación | Ocupación | texto | `personas_fisicas.ocupacion` |
| 10 | Vigencia INE | Vigencia de la identificación | texto (año o fecha) | `identificaciones.vigencia` (tipo INE) |
| 11 | Ciclo acreditado | Ciclo del cliente (número de crédito) | texto/entero | `clientes.ciclo`, congelado en `creditos.ciclo_cliente` (pend.) |
| 12 | Municipio | Municipio del domicilio | texto | `domicilios.municipio` (vigente, particular) |
| 13 | Estado | Entidad federativa | texto | `domicilios.estado` |
| 14 | Avales | Avales del crédito | texto (lista) | `avales_solicitud` → nombres |
| 15 | H | Integrantes hombres (grupal) | entero | NUEVO, derivado de `integrantes_grupo` + `personas_fisicas.sexo` |
| 16 | M | Integrantes mujeres (grupal) | entero | NUEVO, ídem |
| 17 | Oficina | Oficina o ruta operativa | texto | `nodos_operativos.nombre` (ruta) o `sucursales.nombre`, vía `creditos.nodo_id` (pend.) |
| 18 | Zona | Zona | texto | `zonas.nombre` |
| 19 | Coordinador | Clave del coordinador | código | NUEVO, rol `coordinador` (colaborador) en `asignaciones_cartera` o `grupos` |
| 20 | Nombre coordinador | Nombre del coordinador | texto | NUEVO |
| 21 | Promotor | Clave del promotor que originó | código (8) | NUEVO `colaboradores.codigo_promotor`, vía `solicitudes_credito.ejecutivo_usuario_id` / `creditos.promotor_colaborador_id` (pend.) |
| 22 | Nombre promotor | Nombre del promotor | texto | `colaboradores` → `personas` |
| 23 | Distribuidor | Distribuidor (canal) | código | NUEVO, rol `distribuidor` |
| 24 | Tipo cliente | Nuevo, renovación, etc. | texto | `clientes.segmento`/`clasificacion`. NUEVO `creditos.tipo_cliente` congelado al originar |
| 25 | Tipo crédito | Individual, grupal, nómina… | texto | `productos_crediticios.tipo` |
| 26 | Producto de crédito | Clave del producto (CRECE12, I30, S12…) | código (3-12) | `productos_crediticios.clave` |
| 27 | Financiamiento | Subproducto o esquema de financiamiento | texto | NUEVO `versiones_producto.subproducto` o `creditos.esquema_financiamiento` |
| 28 | Linea de crédito | Línea de crédito | texto | NUEVO `productos_crediticios.linea` |
| 29 | Código empleador | Empleador (nómina) | código | NUEVO `empleadores.codigo` |
| 30 | Empleador | Nombre del empleador | texto | NUEVO `empleadores.nombre` |
| 31 | RECA | Registro de contrato de adhesión en CONDUSEF | texto | NUEVO `versiones_producto.registro_reca` |
| 32 | Origen crédito | DESEMBOLSO / REFINANCIAMIENTO / REESTRUCTURACION / UNIFICACION | código | NUEVO `creditos.origen` (enum) + `relaciones_creditos` |
| 33 | Concepto banco | Concepto o referencia bancaria de la dispersión | texto | `desembolsos.referencia_bancaria` (pend.) |
| 34 | Cuenta banco | Cuenta de origen o destino de la dispersión | texto | `desembolsos.cuenta_bancaria_id` → `cuentas_bancarias.alias` / últimos 4 |
| 35 | Contrato | Número de contrato/crédito | código (12-13) | `creditos.folio` (pend.) / `contratos.folio` |
| 36 | Estatus | Estatus del crédito | código | `creditos.estado` (pend.) |
| 37 | Substatus | Subestatus | código | NUEVO `creditos.subestado` |
| 38 | Ciclo | Ciclo del crédito o grupo | entero | `creditos.ciclo_cliente` / NUEVO `grupos.ciclo` |
| 39 | Hora reunión | Hora de reunión (grupal) | hora | NUEVO `grupos.hora_reunion` |
| 40 | Día reunión | Día de reunión (grupal) | texto | NUEVO `grupos.dia_reunion` |
| 41 | Tasa anual | Tasa ordinaria anual | decimal (fracción) | `versiones_condiciones_credito.tasa_anual` (pend.) |
| 42 | Fecha creación | Alta del crédito o solicitud | texto `dd/mm/aaaa hh:mm` | `solicitudes_credito.created_at` / `creditos.created_at` |
| 43 | Fecha desembolso | Fecha de desembolso | fecha | `desembolsos.fecha_valor` / `creditos.fecha_desembolso` (pend.) |
| 44 | Fecha primer pago | Primer vencimiento | fecha | `calendarios_pago` → `cuotas.fecha_vencimiento` (n=1) |
| 45 | Fecha vencimiento | Vencimiento del contrato | fecha | `creditos.fecha_vencimiento` (= última cuota) |
| 46 | No. Pagos | Número de cuotas | entero | `versiones_condiciones_credito.numero_cuotas` |
| 47 | Periodicidad | DIARIO / SEMANAL / CATORCENAL / QUINCENAL / MENSUAL | código | `versiones_condiciones_credito.frecuencia` |
| 48 | Renovados | 1 si es renovación | entero 0/1 | NUEVO, derivado de `creditos.origen` / `relaciones_creditos` |
| 49 | Nuevos | 1 si es cliente nuevo | entero 0/1 | NUEVO, derivado (`ciclo_cliente = 1`) |
| 50 | Cuota | Cuota ordinaria (capital + interés + IVA) | monto 2 dec | `cuotas` (importe ordinario típico) / `versiones_condiciones_credito.cuota` |
| 51 | Cuota cargos calendario | Cargo periódico por cuota | monto | `conceptos_cuota` (concepto `cargo_calendario`, NUEVO código) |
| 52 | Cuota total | Cuota + cargos calendario | monto | derivado |
| 53 | Pago por cada mil | Cuota por cada $1,000 prestados | decimal | derivado: cuota_total ÷ monto × 1000 |
| 54 | Monto desembolsado | Monto del crédito (capital otorgado) | monto | `creditos.monto_principal` / `desembolsos.monto_credito` |
| 55 | $ Desembolsado | Efectivo realmente entregado (neto de descuentos) | monto | NUEVO `desembolsos.monto_neto_entregado` |
| 56 | Interés | Interés total del plan | monto | Σ `cuotas` concepto `interes_ordinario` |
| 57 | Impuesto | IVA total del plan | monto | Σ conceptos `iva_*` |
| 58 | Adeudo Total | Capital + interés + IVA + cargos del plan | monto | Σ `conceptos_cuota` |
| 59 | Garantia | Garantía líquida retenida | monto | NUEVO `desembolsos.descuento_garantia_liquida` / `garantias_liquidas` |
| 60 | Seguro | Prima de seguro financiada o descontada | monto | `conceptos_cuota` / descuento concepto `seguro` |
| 61 | Apertura | Comisión por apertura | monto | descuento o cargo concepto `comision` (subtipo apertura) |
| 62 | Descuentos por refinanciamiento | Saldo del crédito anterior liquidado con este | monto | NUEVO `desembolsos.descuento_refinanciamiento` (→ pago al crédito anterior) |
| 63 | Descuentos por subproductos | Descuentos de subproductos | monto | NUEVO `desembolsos.descuento_subproductos` |
| 64 | Descuentos personalizados | Otros descuentos | monto | NUEVO `desembolsos.descuento_otros` |
| 65 | Autorizado por | Quién aprobó | texto | `aprobaciones_credito` → usuario |
| 66 | Comentario | Comentario libre | texto | NUEVO `creditos.comentario` |
| 67 | Etiquetas de contrato | Etiquetas | texto (SI/NO o lista) | NUEVO `etiquetas` + `etiquetas_credito` |
| 68 | Código medio de divulgación | Código del canal de captación | texto | NUEVO `medios_divulgacion.codigo` |
| 69 | Medio de divulgación | Canal de captación | texto | NUEVO / `solicitudes_credito.canal` |
| 70 | Adquisición de bienes | Crédito para comprar bienes | SI/NO | NUEVO `creditos.adquisicion_bienes` |
| 71 | Método de desembolso | Efectivo, transferencia, cheque, orden de pago | texto | `desembolsos.medio` (pend.) |
| 72 | Dispersado | Si ya se dispersó | SI/NO | derivado de `desembolsos.estado` |
| 73 | Fecha dispersión | Fecha de dispersión real | fecha | `desembolsos.dispersado_en` (pend.) |

**Columnas que usa Reportes**:
- Para la colocación: Nombre promotor (o Promotor), Producto de crédito, Monto desembolsado, Origen crédito, Fecha desembolso, No. Pagos y Periodicidad (para normalizar el producto), y Seguro (informativo de CRECE/COMADRES).
- Solo para auditoría: Cuota, Interés, Impuesto, Adeudo Total, Apertura, Descuentos y $ Desembolsado.

### B.2 Ingresos Cobranza (35 columnas): «Reporte de ingresos del periodo»

Una fila por **aplicación** de una transacción a un concepto o cuota de un contrato (un pago genera varias filas).

| # | Columna original | Significado | Tipo / formato | Origen en CoreLana |
|---|---|---|---|---|
| 1 | Oficina | Oficina o ruta del crédito | texto | `creditos.nodo_id` / `sucursal_id` → nombre |
| 2 | Zona | Zona | texto | `zonas.nombre` |
| 3 | Promotor | Clave o nombre del promotor o gestor del crédito | texto/código | `asignaciones_cartera` vigente a la `fecha_valor` (gestor de cobranza) o promotor original (pend.) |
| 4 | Cliente | Número de cliente | código | `clientes.numero_cliente` |
| 5 | Nombre del cliente | Nombre | texto | `personas_*` |
| 6 | Acreditado | Clave del acreditado | código | `clientes.numero_cliente` del integrante |
| 7 | Nombre Acreditado | Nombre del acreditado | texto | `personas_*` |
| 8 | Contrato | Contrato | código (12-13) | `creditos.folio` |
| 9 | Producto de crédito | Producto | texto | `productos_crediticios.clave` |
| 10 | Número de pagos | Cuotas del crédito | entero | `versiones_condiciones_credito.numero_cuotas` |
| 11 | Periodicidad | Frecuencia | código | `versiones_condiciones_credito.frecuencia` |
| 12 | Fecha desembolso | Fecha de desembolso del crédito | fecha | `creditos.fecha_desembolso` |
| 13 | Fecha vencimiento | Vencimiento del contrato | fecha | `creditos.fecha_vencimiento` |
| 14 | Monto desembolsado | Monto del crédito | monto | `creditos.monto_principal` |
| 15 | Cuenta / Caja | Caja o cuenta bancaria donde entró el dinero | código | `pagos.caja_id` → `cajas.codigo`, o `pagos.cuenta_bancaria_id` → alias |
| 16 | Operación | Tipo de operación: PAGO A CONTRATO, COMISIÓN POR APERTURA, ACUERDO CON CLIENTE, UNIFICACION DE CARTERA, SEGUROS, REESTRUCTURA, GASTOS DE COBRANZA… | texto | NUEVO `pagos.operacion` (enum) o `movimientos_credito.tipo_operacion` |
| 17 | Concepto | Concepto: PRINCIPAL, MORATORIOS, COBERTURA SAVEHEARTS, COBERTURA CREDITO GRUPAL… | código/texto | `aplicaciones_pago.concepto` (`TipoConcepto`) + nombre del concepto de producto |
| 18 | Transacción | Clase: **PAGO**, **DESCUENTO**, **CONDONACION** | código | NUEVO `aplicaciones_pago.clase_transaccion` (pago real / descuento por refinanciamiento / condonación) |
| 19 | Fecha transacción | Fecha en que se registró el pago | fecha | `pagos.fecha_valor` (y `registrado_en`) |
| 20 | Fecha cuota | Vencimiento de la cuota a la que se aplicó | fecha | `cuotas.fecha_vencimiento` vía `aplicaciones_pago.cuota_id` |
| 21 | Número cuota | Número de la cuota | entero | `cuotas.numero` |
| 22 | Capital | Capital aplicado | monto | Σ `aplicaciones_pago.monto` donde concepto = `capital` |
| 23 | Interés | Interés ordinario aplicado (Lendus incluye el moratorio solo si Concepto = MORATORIOS) | monto | concepto = `interes_ordinario` (+ `interes_moratorio` en su propia fila) |
| 24 | Impuesto | IVA aplicado | monto | conceptos `iva_*` |
| 25 | Cargos de inicio | Cargos de primer pago o inicio aplicados | monto | concepto `cargo_inicial` |
| 26 | Cargos calendario | Cargo periódico por cuota aplicado | monto | NUEVO concepto `cargo_calendario` |
| 27 | Cargos vencimiento | Penalización por atraso (Reportes la trata como «moratorios/multas») | monto | NUEVO concepto `cargo_vencimiento` (y/o `interes_moratorio`) |
| 28 | Cargos por evento | Cargos por evento (reposición, gestión…) | monto | NUEVO concepto `cargo_evento` |
| 29 | Pago adelantado | Parte aplicada a cuotas futuras | monto | NUEVO, derivado: aplicación a cuota con `fecha_vencimiento > fecha_valor` |
| 30 | Excedente | Sobrante del pago (saldo a favor) | monto | `ResultadoAplicacionPago.excedente` → NUEVO `pagos.excedente` / `saldos_a_favor` |
| 31 | Total | Total de la fila | monto | Σ de 22..30 |
| 32 | Días de atraso | Días de atraso del contrato al pagar | entero | NUEVO `aplicaciones_pago.dias_atraso_contrato` (foto al aplicar) |
| 33 | Usuario | Usuario que registró | texto | `pagos.registrado_por` → `users.name` |
| 34 | Dias vencidos pago | Días entre el vencimiento de la cuota y la fecha de pago | entero | NUEVO `aplicaciones_pago.dias_vencido_cuota` = `max(0, fecha_valor − cuotas.fecha_vencimiento)` |
| 35 | Estatus pago | Estatus del pago (aplicado, cancelado o reversado) | código | `pagos.estado` + `reversos_pago` |

**Columnas que usa Reportes**:
- Para recuperación y EBITDA: Promotor, Contrato, Producto, Operación, Concepto, Transacción, Capital, Interés, Impuesto, Cargos calendario, Cargos vencimiento, Excedente, Total, Dias vencidos pago, Oficina, Nombre del cliente, Acreditado, Fecha transacción, Fecha cuota, Número cuota y Fecha vencimiento.
- Efectividad V12 exige además Operación, Transacción, Fecha transacción, Fecha cuota y Capital/Interés/Impuesto, e intenta leer `ID cuota` e `ID movimiento`.

⚠️ El importador **no mapea** «Cargos de inicio», «Cargos por evento» ni «Pago adelantado». Esos montos solo aparecen dentro de «Total» y Reportes los reparte en un residual («otros_recuperacion») o en reglas por texto (`operation = 'COMISIÓN POR APERTURA'`, `'ACUERDO CON CLIENTE'`). CoreLana debe exportarlos como columnas propias y además **agregar** `ID movimiento` (uuid del pago) e `ID cuota`.

### B.3 Analítico de saldos de clientes (156 columnas): «Saldos por Cliente»

Una fila por contrato (o integrante) con su estado a la **fecha de corte**. La versión de 155 columnas no trae la columna 156: un segundo encabezado «Fecha dispersión», duplicado, con valores SI/NO. CoreLana debe producir la de 156 y dar a esa columna el nombre «Fecha dispersión», igual que Lendus, porque los consumidores buscan por nombre y toman la primera coincidencia.

Notación: «saldos» = `saldos_credito` (pend.) como fotografía por crédito, concepto y fecha de corte, o `snapshots_cartera` cuando el corte está cerrado. Los grupos 55-67 y 78-140 salen de la misma estructura **por concepto** (ver F.2).

| # | Columna original | Significado | Tipo / formato | Origen en CoreLana |
|---|---|---|---|---|
| 1 | Cliente | Número de cliente (en exportes viejos = contrato) | código | `clientes.numero_cliente` |
| 2 | Nombre del cliente | Nombre o razón social | texto | `personas_*` |
| 3 | Acreditado | Clave del acreditado | texto | `clientes.numero_cliente` (integrante) |
| 4 | Apellido paterno | — | texto | `personas_fisicas.primer_apellido` |
| 5 | Apellido materno | — | texto | `personas_fisicas.segundo_apellido` |
| 6 | Nombre(s) | — | texto | `personas_fisicas.nombres` |
| 7 | Nombre completo | — | texto | derivado |
| 8 | Ciclo acreditado | Ciclo del cliente | texto | `creditos.ciclo_cliente` |
| 9 | Actividad | Actividad económica | texto | `personas_fisicas.actividad_economica` |
| 10 | Concepto actividad | Detalle de la actividad | texto | NUEVO `personas_fisicas.actividad_economica_detalle` |
| 11 | Dirección | Domicilio particular | texto | `domicilios` (particular, vigente) |
| 12 | Municipio | — | texto | `domicilios.municipio` |
| 13 | Estado | — | texto | `domicilios.estado` |
| 14 | Latitud | — | decimal en texto | `domicilios.ubicacion` (PostGIS) → ST_Y |
| 15 | Longitud | — | decimal en texto | ST_X |
| 16 | Direccion del negocio | Domicilio del negocio | texto | `domicilios` (tipo negocio) |
| 17 | Teléfono | — | texto | `contactos` |
| 18 | Nombre aval | — | texto | `avales_solicitud` → persona |
| 19 | Dirección aval | — | texto | domicilio del aval |
| 20 | Teléfono aval | — | texto | contacto del aval |
| 21 | H | Integrantes hombres | entero | NUEVO (grupal) |
| 22 | M | Integrantes mujeres | entero | NUEVO (grupal) |
| 23 | Oficina | Oficina o ruta | texto | `creditos.nodo_id` / `sucursal_id` |
| 24 | Zona | — | texto | `zonas.nombre` |
| 25 | Coordinador | — | código | NUEVO rol coordinador |
| 26 | Nombre coordinador | — | texto | NUEVO |
| 27 | Promotor | Clave del promotor (originador) | código (8) | NUEVO `colaboradores.codigo_promotor` |
| 28 | Nombre promotor | — | texto | `colaboradores` → persona |
| 29 | RFC Promotor | — | texto | `personas_fisicas.rfc_cifrado` del colaborador (enmascarado según permiso) |
| 30 | Gestor de cobranza | Clave del gestor asignado | código (7) | `asignaciones_cartera` (rol gestor_cobranza) vigente al corte |
| 31 | Nombre gestor de cobranza | — | texto | ídem |
| 32 | Comisionista | — | código | NUEVO rol comisionista |
| 33 | Tipo cliente | — | texto | `creditos.tipo_cliente` (NUEVO) |
| 34 | Tipo de crédito | — | texto | `productos_crediticios.tipo` |
| 35 | Producto de crédito | — | texto | `productos_crediticios.clave` |
| 36 | Financiamiento | — | texto | NUEVO `versiones_producto.subproducto` |
| 37 | Destino de crédito | — | texto | `solicitudes_credito.destino` |
| 38 | Código Empleador | — | código | NUEVO `empleadores.codigo` |
| 39 | Empleador | — | texto | NUEVO |
| 40 | Número de empleado | Número de empleado del acreditado en su empleador | texto | NUEVO `creditos_nomina.numero_empleado` |
| 41 | RECA | — | texto | NUEVO `versiones_producto.registro_reca` |
| 42 | Origen crédito | — | código | NUEVO `creditos.origen` |
| 43 | Ciclo | — | entero | `creditos.ciclo_cliente` / `grupos.ciclo` |
| 44 | Contrato | — | código | `creditos.folio` |
| 45 | Estatus | VIGENTE / VENCIDO / LIQUIDADO / CERRADO / CASTIGADO… | código | `creditos.estado` |
| 46 | Substatus | Subestatus (al corriente, atrasado, en convenio…) | código | NUEVO `creditos.subestado` |
| 47 | Tasa anual | — | decimal | `versiones_condiciones_credito.tasa_anual` |
| 48 | Tasa mensual | — | decimal | derivado (anual ÷ 12, según la convención del producto) |
| 49 | Fecha desembolso | — | fecha | `creditos.fecha_desembolso` |
| 50 | Fecha primer pago | — | fecha | `cuotas.fecha_vencimiento` n=1 |
| 51 | Fecha vencimiento | — | fecha | `creditos.fecha_vencimiento` |
| 52 | Cuota | Cuota ordinaria | monto | `versiones_condiciones_credito.cuota` |
| 53 | Cuota cargos calendario | — | monto | concepto `cargo_calendario` por cuota |
| 54 | Cuota total | — | monto | derivado |
| 55 | Capital | Capital total del plan | monto | saldos.concepto=`capital`.total |
| 56 | Interés | Interés total del plan | monto | `interes_ordinario`.total |
| 57 | Impuesto | IVA del interés total | monto | `iva_interes_ordinario`.total |
| 58 | Cargos primer pago | — | monto | `cargo_inicial`.total |
| 59 | Impuesto cargos primer pago | — | monto | `iva_cargo` (de cargo_inicial).total |
| 60 | Cargos calendario | — | monto | `cargo_calendario`.total |
| 61 | Impuesto cargos calendario | — | monto | iva de cargo_calendario |
| 62 | Interés moratorio | Moratorio generado | monto | `interes_moratorio`.total (devengado) |
| 63 | Impuesto interés moratorio | — | monto | `iva_interes_moratorio`.total |
| 64 | Otros cargos vencimiento | — | monto | `cargo_vencimiento`.total |
| 65 | Impuesto otros cargos vencimiento | — | monto | iva de cargo_vencimiento |
| 66 | Cargos evento | — | monto | `cargo_evento`.total |
| 67 | Impuesto cargos evento | — | monto | iva de cargo_evento |
| 68 | Total a pagar | Σ de 55..67 | monto | derivado |
| 69 | Total pagado | Σ pagado | monto | Σ saldos.pagado |
| 70 | Total condonado | Σ condonado | monto | Σ saldos.condonado |
| 71 | Total ajustado | Σ ajustes | monto | Σ saldos.ajustado |
| 72 | Saldo actual | Total a pagar − pagado − condonado ± ajustado | monto | Σ saldos.saldo |
| 73 | Tasa Moratoria | Tasa moratoria | decimal | `versiones_condiciones_credito.tasa_moratoria_anual` |
| 74 | Plazo meses | Plazo en meses | decimal | derivado de cuotas y frecuencia |
| 75 | Periodicidad | — | código | frecuencia |
| 76 | Pagos | Número de cuotas | entero | numero_cuotas |
| 77 | Pagos realizados | Cuotas totalmente pagadas | entero | count(cuotas estado = pagada) |
| 78-81 | Capital pagado / condonado / ajustado / **Saldo capital** | — | monto | `capital`.{pagado, condonado, ajustado, saldo} |
| 82-85 | Interés pagado / condonado / ajustado / Saldo interés | — | monto | `interes_ordinario`.{…} |
| 86-89 | Impuesto pagado / condonado / ajustado / Saldo impuesto | — | monto | `iva_interes_ordinario`.{…} |
| 90-93 | Cargos primer pago pagado / condonado / ajustado / Saldo | — | monto | `cargo_inicial`.{…} |
| 94-97 | Impuesto cargos primer pago pagado / condonado / ajustado / Saldo | — | monto | iva `cargo_inicial`.{…} |
| 98-101 | Cargos calendario pagado / condonado / ajustado / Saldo | — | monto | `cargo_calendario`.{…} |
| 102-105 | Impuesto cargos calendario pagado / condonado / ajustado / Saldo | — | monto | iva `cargo_calendario`.{…} |
| 106-109 | Interés moratorio pagado / condonado / ajustado / Saldo | — | monto | `interes_moratorio`.{…} |
| 110-113 | Impuesto interés moratorio pagado / condonado / ajustado / Saldo | — | monto | `iva_interes_moratorio`.{…} |
| 114-116 | Otros cargos vencimiento pagado / condonado / Saldo | sin «ajustado» en Lendus | monto | `cargo_vencimiento`.{pagado, condonado, saldo} |
| 117-119 | Impuesto otros cargos vencimiento pagado / condonado / Saldo | — | monto | iva `cargo_vencimiento` |
| 120-122 | Cargos evento pagado / condonado / Saldo | — | monto | `cargo_evento`.{…} |
| 123-125 | Impuesto cargos evento pagado / condonado / Saldo | — | monto | iva `cargo_evento` |
| 126 | Excedente pagado | Excedentes cobrados (saldo a favor) | monto | Σ `pagos.excedente` del crédito |
| 127 | Pagos pendientes | Cuotas con saldo | entero | count(cuotas con saldo > 0) |
| 128 | Capital pendiente | Capital por vencer **sin atrasos** (cuotas no vencidas) | monto | saldos `capital`.pendiente |
| 129 | Interés pendiente | Interés por vencer | monto | `interes_ordinario`.pendiente |
| 130 | Impuesto pendiente | — | monto | `iva_interes_ordinario`.pendiente |
| 131 | Cargos calendario pendiente | — | monto | `cargo_calendario`.pendiente |
| 132 | Impuesto cargos calendario pendiente | — | monto | iva .pendiente |
| 133 | Total pendiente | Σ 128..132 | monto | derivado |
| 134 | Pagos atrasados | Cuotas vencidas no pagadas | entero | count(cuotas vencidas con saldo) |
| 135 | Capital atrasado | Capital exigible vencido | monto | saldos `capital`.atrasado |
| 136 | Interés atrasado | — | monto | `interes_ordinario`.atrasado |
| 137 | Impuesto atrasado | — | monto | `iva_interes_ordinario`.atrasado |
| 138 | Cargos calendario atrasado | — | monto | `cargo_calendario`.atrasado |
| 139 | Impuesto cargos calendario atrasado | — | monto | iva .atrasado |
| 140 | Total atrasado | Σ 135..139 | monto | derivado |
| 141 | Fecha primer pago realizado | — | fecha | min(`pagos.fecha_valor`) |
| 142 | Fecha última transacción | Última transacción de cualquier tipo | fecha | max(`movimientos_credito.fecha_valor`) |
| 143 | Fecha último pago realizado | — | fecha | max(`pagos.fecha_valor`) no reversado |
| 144 | Número siguiente pago | Número de la siguiente cuota exigible | entero | min(`cuotas.numero`) con saldo |
| 145 | Fecha siguiente pago | — | fecha | su `fecha_vencimiento` |
| 146 | Días mora | Días desde la cuota vencida más antigua no pagada (criterio Lendus «mora») | entero | NUEVO `saldos_credito.dias_mora` |
| 147 | Días Atraso | Días de atraso contra el calendario (criterio «atraso») | entero | NUEVO `saldos_credito.dias_atraso` |
| 148 | Días Vencido | **Columna oficial de buckets en Reportes**: días de la cuota impaga más antigua | entero | NUEVO `saldos_credito.dias_vencido` (documentar la fórmula exacta de cada uno, ver D) |
| 149 | Garantía Líquida | Saldo de garantía líquida retenida | monto | NUEVO `garantias_liquidas.saldo` |
| 150 | Comentario | — | texto | `creditos.comentario` |
| 151 | Etiquetas de solicitud | — | texto | NUEVO `etiquetas_solicitud` |
| 152 | Etiquetas de contrato | — | texto | NUEVO `etiquetas_credito` |
| 153 | Adquisición de bienes | — | SI/NO | NUEVO |
| 154 | Dispersado | — | SI/NO | `desembolsos.estado` |
| 155 | Fecha dispersión | — | fecha | `desembolsos.dispersado_en` |
| 156 | Fecha dispersión (duplicada) | En el archivo trae SI/NO | texto | replicar por compatibilidad |

**Columnas que usa Reportes**:
- Cartera y mora: Contrato, Promotor, Nombre promotor, Gestor de cobranza, Producto, Días Vencido, Saldo actual (alias prioritario de `balance`), Capital, Capital/Interés/Impuesto atrasado, Saldo interés moratorio, Saldo impuesto interés moratorio, Cargos calendario atrasado e impuesto, Saldo interés, Saldo impuesto, Saldo cargos calendario, Estatus, Substatus, Fecha primer pago, Fecha siguiente pago, Fecha vencimiento, Cuota total, Pagos atrasados, Total atrasado, Total pendiente, Pagos, Periodicidad, Oficina y Cliente.
- Efectividad V12 usa además Cuota, Pagos pendientes, Capital/Interés/Impuesto pendiente, Número siguiente pago y Fecha última transacción (para validar la fecha de la foto).

⚠️ Ambigüedad en Reportes: el comentario del importador dice «valor de cartera = Saldo capital», pero el alias que gana con el archivo real es **Saldo actual**. CoreLana debe exportar ambos y definir en el reporte «Cartera = saldo de capital insoluto» y «Saldo total = saldo actual».

### B.4 Gastos (13 columnas): «Reporte de gastos del periodo»

| # | Columna | Significado | Tipo | Origen en CoreLana |
|---|---|---|---|---|
| 1 | Empleado | Quién solicita el gasto | texto | NUEVO `solicitudes_gasto.solicitante_colaborador_id` |
| 2 | Categoría | Pagos y Servicios, Protocolares, Emergentes, Deducciones, Gastos Operativos, Pólizas, Nómina y Capital Humano, Préstamos Intersucursales, Envío de utilidad a corporativo… | texto | NUEVO `categorias_gasto.nombre` (con `tipo_kpi`: opex, nómina, fondeo, excedente, pólizas) |
| 3 | Concepto | Concepto del gasto | texto | NUEVO `conceptos_gasto.nombre` |
| 4 | Estatus | Pendiente, autorizado, aplicado, cancelado | código | NUEVO `solicitudes_gasto.estado` |
| 5 | Fecha Creación | Alta | fecha | `solicitudes_gasto.created_at` / `fecha_valor` |
| 6 | Monto Gasto | Monto solicitado | monto | `solicitudes_gasto.monto` |
| 7 | Monto pagado empleado | Parte que paga el empleado | monto | NUEVO `solicitudes_gasto.monto_empleado` |
| 8 | Monto pagado empresa | Parte que paga la empresa | monto | NUEVO `solicitudes_gasto.monto_empresa` |
| 9 | Fecha de autorización | — | fecha | `solicitudes_autorizacion` / `aprobaciones_autorizacion` |
| 10 | Monto aplicado en caja | Lo que salió de caja | monto | `movimientos_caja.monto` (origen = solicitud de gasto) |
| 11 | Autorizado por | — | texto | aprobador |
| 12 | Observación | — | texto | `solicitudes_gasto.observacion` |
| 13 | Justificación | — | texto | `solicitudes_gasto.justificacion` (+ evidencia/comprobante) |

El PDF «Reporte de gastos» trae lo mismo agrupado por **sucursal** (encabezado de sección), con fecha, empleado, monto, concepto, estatus y categoría. Reportes usa el PDF porque el Excel no trae sucursal. En CoreLana el gasto debe tener `sucursal_id` y `centro_costos_id` desde el origen.

### B.5 Reporte de empleados (9 columnas)

| Columna | Significado | Origen en CoreLana |
|---|---|---|
| CODIGO | Clave del empleado/promotor en Lendus | NUEVO `colaboradores.codigo_promotor` (o `numero_empleado`) |
| NOMBRE | — | `personas_fisicas` |
| TELÉFONO | 10 dígitos | `contactos` |
| PUESTO | — | `puestos.nombre` |
| ÁREA | — | NUEVO `colaboradores.area` / `centros_costos` |
| PROMOTOR | SI/NO, si funge como promotor | derivado del rol o puesto (`puestos.rol_sugerido = gestor`) |
| DISTRIBUIDOR | SI/NO | NUEVO rol |
| ESTATUS | ACTIVO/BAJA | `colaboradores.estado` |
| FECHA INICIO | — | `colaboradores.fecha_alta` |

---

## C. Catálogo de reportes a replicar

### C.1 Reportes que produce Reportes (deben existir de forma nativa en CoreLana)

Para todos estos reportes:
- Alcance: general, sucursal o colaborador.
- Periodo: semana, mes operativo de 4 semanas, bimestre, trimestre, semestre, año o mes natural.
- Formato: Excel (OpenSpout streaming) y PDF (Browsershot), salvo que se indique otra cosa.
- Acceso: permiso `reportes.<reporte>.ver/exportar` con ámbito por sucursal.

| # | Reporte | Propósito | Filtros | Agrupación | Columnas y medidas | Fórmulas | Frecuencia / usuarios |
|---|---|---|---|---|---|---|---|
| R1 | **Colocación** (hoja COLOCACIÓN) | Lo prestado | Periodo, sucursal, promotor, producto, origen | Sucursal → promotor → producto (normalizado) | Créditos colocados, monto, seguro CRECE/COMADRES informativo | **Colocación = Σ Monto desembolsado con Origen ∈ {DESEMBOLSO, REFINANCIAMIENTO}**. Excluye REESTRUCTURA y UNIFICACION. El seguro **no se resta** (es dato informativo) | Mensual / dirección, gerentes |
| R2 | **Recuperación / Ingresos** (INGRESOS, RECUP.) | Lo cobrado y su composición | Periodo, sucursal, gestor, producto | Sucursal, producto, gestor | Capital, interés, IVA, moratorios (cargos vencimiento), cargos adicionales (cargos calendario), excedente, comisión por apertura, cargos de inicio (acuerdo con cliente), seguro CRECE reconocido 30 %, otros por concepto, total | Ver D.2 | Mensual y semanal / dirección, finanzas |
| R3 | **Ingreso base EBITDA** | Ingreso real (sin capital) | ídem | ídem | — | **Ingreso base = interés + IVA + moratorios + comisión apertura + cargos adicionales + excedente + 30 % seguro CRECE**. Nunca incluye capital | Mensual |
| R4 | **Valor de cartera** (VALOR CARTERA, VAL. CART) | Saldo al cierre | Fecha de corte, sucursal, gestor, producto | Sucursal → gestor | Contratos, valor de cartera, préstamo activo (capital) | Σ saldo (ver la ambigüedad en B.3) | Cierre mensual |
| R5 | **Cartera vencida y mora por buckets** (MORAS, CARTERA Y MORA, MORA) | Antigüedad | Corte, sucursal, gestor, producto | Sucursal × bucket | Por bucket: monto, número, capital, interés, IVA, moratorio, IVA moratorio | **Vencido = capital atrasado + interés atrasado + IVA atrasado + saldo moratorio + IVA moratorio**, con Días Vencido > 0. Buckets **1-30, 31-60, 61-90, 91-120, >120**. **Mora % = cartera vencida ÷ cartera total** (se excluye la sucursal Aguascalientes) | Cierre mensual / dirección, cobranza |
| R6 | **Efectividad histórica** (EFECT. COBRANZA) | Composición de lo cobrado | Periodo, sucursal, gestor | Bucket | Vigente/atrasado/vencido × capital, interés, IVA, moratorios, total, contratos | DPD del pago (o del contrato al cierre): 0 o nulo → vigente; 1-90 → atrasado; >90 → vencido. **% efectividad = (atrasado + vencido cobrado) ÷ cartera vencida del cierre del mes anterior** (nulo si no hay mes previo) | Mensual |
| R7 | **Efectividad de cobranza V12.9.4** | Cobrado ÷ exigible sano | Corte semanal, diario, acumulado o mensual; sucursal; gestor | Gestor × bucket S/A/V | Sano por cobrar, cobrado sano, atraso, vencido, % sano, % atraso, % vencido, % efectividad (sin tope), mora | Ver D.4 | Semanal / gerentes, gestores |
| R8 | **Gastos / OPEX** (GASTOS) | Egresos operativos | Periodo, sucursal, categoría | Sucursal × concepto canónico | Cargado, excluidos (pólizas, fondeo, excedentes, nómina), OPEX | Ver D.5 | Mensual |
| R9 | **Nómina y Capital Humano** (NÓMINA, NOMINAS, IMSS, ROTACIÓN) | Costo de personal | Periodo, sucursal | Sucursal, colaborador | Percepciones NOI por categoría, IMSS patronal, gastos de empleado (motos, finiquito, médicos), rotación | Viene de NOI (fuera de Lendus); CoreLana solo aporta los gastos de empleado y el roster | Mensual |
| R10 | **Radiografía / EBITDA por sucursal y por gestor** (GLOBAL, hoja por sucursal, EMPLEADOS, SUCURSALES, CATEGORÍA EBITDA) | Rentabilidad | Periodo, alcance | Sucursal, gestor | Ingreso base, OPEX, nómina, EBITDA, margen, categoría (JUNIOR, SENIOR…) | **EBITDA = ingreso base − (OPEX + nómina y capital humano)**; **margen = EBITDA ÷ ingreso base × 100**. Consolidado = Σ sucursales + aporte corporativo (diferencia 0) | Mensual / dirección |
| R11 | **Préstamos intersucursales y fondeo corporativo** (P. INTERSUC., FOND CORP) | Movimientos de fondeo | Periodo | Sucursal origen → destino | Montos | Son informativos: **no son OPEX** | Mensual |
| R12 | **Productos** (PRODUCTOS) | Mezcla por producto | Periodo | Producto normalizado (familia CRECE12/CRECE24 [+SAC], I20/I30/I40/I60, S12…) | Colocación, recuperación y cartera por producto | La recuperación usa las mismas reglas que R2: global = Σ sucursales = Σ productos | Mensual |
| R13 | **Incidencias de datos** (INCIDENCIAS) | Calidad de datos | Periodo | Tipo | Promotores sin sucursal, contratos sin sucursal, etc. | En CoreLana deja de existir por construcción (todo crédito tiene sucursal y gestor) | — |
| R14 | **Comparativo y tendencia (Dashboard)** | KPIs en el tiempo | Rango de periodos | Periodo | EBITDA, OPEX, colocación, recuperación, mora %, cartera total/vencida/vigente, rotación | Igual que arriba; vigente = total − vencida | Bajo demanda |
| R15 | **API de KPIs** (`/financial/metrics`, `/periods/{id}/employees`, `/branches`, `/weekly-activity`, `/calendar-months`) | Consumo por People y Auditoría | Periodo o mes natural | Colaborador, sucursal, semana | Ídem | Paridad 1:1 con el Excel | Continua |

Reportes que CoreLana agrega por exigencia regulatoria u operativa (Lendus los tiene y Reportes no):
- Cartera por fondeador.
- Antigüedad de saldos con reservas.
- Cobranza esperada contra real por día y gestor.
- Pagos extemporáneos por corte (ADR 0005).
- Seguros por aseguradora (prima cobrada, pasivo puente, comisión).
- Intereses devengados contra cobrados.
- Cargos iniciales y adicionales.
- Condonaciones y castigos.
- Reestructuras.
- PLD (operaciones relevantes e inusuales).
- CONDUSEF (REUNE, REDECO).
- Reporte mensual a buró.

### C.2 «Exportación compatible Lendus» (contrato de salida obligatorio)

**Objetivo**: que el sistema Reportes actual y las hojas de cálculo de los usuarios sigan funcionando **sin cambios** al cambiar Lendus por CoreLana. CoreLana genera, como reporte asíncrono (`solicitudes_reporte`), cinco archivos `.xlsx` con **exactamente** la misma estructura.

**Formato común (obligatorio)**

| Elemento | Regla |
|---|---|
| Nombre de la hoja | `Colocación`, `Ingresos Cobranza`, `Saldos`, `Gastos`, `Employees` (con acentos, tal cual). Debe ser la primera hoja del libro (los importadores leen la hoja 0). |
| Fila 1 | Razón social de la empresa (`empresas.razon_social`). En Saldos, Ingresos y Gastos va en la fila 1; en Colocación la fila 1 es la de sucursales (ver la fila 2). |
| Fila 2 | `Sucursal: <lista separada por ", ">` de las sucursales incluidas. En Colocación esta línea va en la fila 1 y la fila 2 lleva los filtros. |
| Fila 3 | **Colocación**: `REPORTE DE COLOCACIÓN POR PERIODO DEL: aaaa-mm-dd AL aaaa-mm-dd` + `Fecha de impresión:` + fecha. **Ingresos**: `REPORTE DE INGRESOS DEL PERIODO: DEL aaaa-mm-dd AL aaaa-mm-dd`. **Gastos**: `REPORTE DE GASTOS DEL PERIODO: DEL aaaa-mm-dd AL aaaa-mm-dd`. **Saldos**: fila de filtros `Promotor: TODOS`, `Tipo de cliente: TODOS`, `Fondo: TODOS`, `Tipo de crédito: TODOS` en celdas separadas (columnas 1, 6, 11, 12). **Employees**: `REPORTE DE EMPLEADOS`. |
| Fila 4 | Encabezados en Colocación, Ingresos, Gastos y Employees. En Saldos, la fila 4 es `ANALÍTICO DE SALDOS DE CLIENTES AL aaaa-mm-dd`. |
| Fila 5 | Encabezados en Saldos. |
| Encabezados | Texto **idéntico** al de las tablas B.1-B.5, incluidas las erratas («Actitividad económica»), las mayúsculas y los acentos («Interés», «Transacción», «Días Vencido»), y los duplicados (columna 156 de Saldos). El orden es el de esas tablas. |
| Fechas | Celda de **fecha Excel** (número de serie) con formato `dd/mm/yyyy`. La excepción es «Fecha creación» de Colocación: **texto** `dd/mm/aaaa hh:mm`. Rangos de título en ISO `aaaa-mm-dd`. |
| Montos | Celda numérica con 2 decimales (`#,##0.00`), sin símbolo, signo negativo nativo. Se escribe desde `Decimal` como cadena convertida a número **en el escritor**. Nunca float en el cálculo. |
| Tasas | Numéricas decimales en la misma unidad que Lendus. Verificar con un archivo real antes de liberar si Lendus exporta 0.6 o 60 y fijarlo en una prueba de contrato. |
| Enteros | Numéricos (cuotas, días, ciclo, H/M). |
| SI/NO | Texto `SI`/`NO`. |
| Códigos | Texto, conservando los ceros a la izquierda. |
| Estatus y catálogos | Valores en MAYÚSCULAS con el vocabulario de Lendus: Transacción ∈ {PAGO, DESCUENTO, CONDONACION}; Origen ∈ {DESEMBOLSO, REFINANCIAMIENTO, REESTRUCTURACION, UNIFICACION}; Operación ∈ {PAGO A CONTRATO, COMISIÓN POR APERTURA, ACUERDO CON CLIENTE, UNIFICACION DE CARTERA, SEGUROS, …}; Periodicidad ∈ {DIARIO, SEMANAL, CATORCENAL, QUINCENAL, MENSUAL}. Se obtienen de una **tabla de equivalencias** `mapeos_exportacion_lendus` (empresa, catálogo, valor CoreLana → valor Lendus) configurable. |
| Seguridad | Todo texto que empiece con `= + - @ \t \r` se escribe como cadena (anti-inyección de fórmulas). Las columnas de PII (teléfono, dirección, RFC) se incluyen solo con el permiso `reportes.exportacion_lendus.pii`; sin él salen enmascaradas. |
| Granularidad | Colocación: una fila por crédito desembolsado en el rango (`desembolsos.fecha_valor`). Ingresos: una fila por **aplicación** de pago a cuota y concepto agrupado por cuota (como Lendus: una fila por pago × cuota, con las columnas de concepto en paralelo). Las condonaciones y los descuentos por refinanciamiento salen como filas con su Transacción. Saldos: una fila por crédito vivo o cerrado en el corte. Gastos: una fila por solicitud. Employees: una fila por colaborador. |
| Corte | El rango o la fecha se resuelve contra **cortes cerrados** (ADR 0005). Si el rango coincide con cortes cerrados, la exportación se arma desde `snapshots_cartera` y es reproducible. |
| Columnas extra | Se permiten **solo a la derecha** de la última columna Lendus y con encabezados nuevos que no colisionen (`ID movimiento`, `ID cuota`, `UUID crédito`, `Fecha valor`, `Registrado en`, `Corte`, `Extemporáneo`). Reportes ignora las columnas que no conoce. |

**Pruebas de contrato obligatorias**:
1. Encabezados byte a byte contra una plantilla anonimizada derivada de los archivos reales.
2. Leer la exportación con `ColumnMapService::resolveHeader()` de Reportes sin `missingRequired`.
3. Cuadre: Σ Total (Ingresos) = Σ pagos aplicados del rango; Σ Saldo capital = cartera del snapshot.

---

## D. Reglas de negocio detectadas y su relación con el ADR 0005

### D.1 Periodos y cortes

- **Reportes**:
  - **Mes operativo** = 4 semanas de lunes a domingo (28 días, 20 jornadas), 13 por año (P01-P13); P13 va del 7 de diciembre al 3 de enero.
  - Los agrupados (bimestre, trimestre, semestre, año) toman la **cartera del último mes componente**.
  - El **mes natural** se arma por la fecha propia de cada fila (`operation_date`, `payment_date`).
  - Cada fila pertenece a un solo periodo, el del archivo subido.
  - La **efectividad** se corta en semana de domingo a domingo (domingo base y domingo de corte).
- **Alineación con el ADR 0005**: el ADR habla de cortes «diarios, semanales o por periodo configurado». **Falta** que el ADR fije que la empresa define un **calendario de periodos de reporte** (semanas lunes a domingo, mes operativo de 4 semanas, P13 y mes natural) y que cada `corte_cartera` de tipo periodo referencie sus cortes semanales o diarios componentes.
- **Conflicto aparente**: Reportes asigna los movimientos al periodo por su **fecha propia** (fecha valor), mientras que el ADR 0005 asigna un movimiento tardío al **siguiente corte abierto**. Recomendación:
  - Mantener el ADR (reproducibilidad).
  - Exportar en cada fila tanto `Fecha transacción` (= `fecha_valor`) como el corte en que se reportó.
  - Ofrecer dos vistas: «por corte de registro» (oficial y cerrada) y «por fecha valor» (analítica, puede cambiar mientras haya extemporáneos).
  - La exportación compatible Lendus usa **fecha valor dentro de cortes cerrados**. Si hay extemporáneos se marcan con la columna extra `Extemporáneo = SI`.

### D.2 Recuperación (regla oficial `recoveryExclusionSql()`, validada contra cifras reales)

1. Solo cuentan las filas con **Transacción ∈ {PAGO, DESCUENTO}**. CONDONACION (que incluye unificación, reestructura, acuerdo y castigo condonados) queda fuera por definición.
2. **Seguros**: una fila es seguro si Operación contiene SEGURO, SEGUROS, POLIZA o COBERTURA, o si Concepto contiene SAVEHEARTS o COBERTURA (incluida COBERTURA CREDITO GRUPAL), o si Producto contiene SEGURO, SAVEHEARTS o COBERTURA.
   - Seguro **no CRECE** (Savehearts, Comadres): se excluye al 100 %.
   - Seguro de producto **CRECE**: solo entra el **30 % del Total** (`round(total × 0.30, 2)`) como «Seguro CRECE reconocido». Sus columnas de capital, interés e IVA no se suman.
3. **Recuperación total** = Σ Total (PAGO/DESCUENTO, no seguro) + Σ 30 % CRECE.
4. Componentes:
   - capital, interés, IVA;
   - moratorios = **Cargos vencimiento**;
   - cargos adicionales = **Cargos calendario**;
   - excedente;
   - **comisión por apertura** = Σ Total donde Operación = «COMISIÓN POR APERTURA»;
   - **cargos de inicio** = Σ Cargos vencimiento donde Operación = «ACUERDO CON CLIENTE», PAGO/DESCUENTO, no seguro.
5. **Otros** = recuperación − Σ componentes, desglosado por concepto real (por ejemplo, GASTOS DE COBRANZA). La suma siempre cuadra.
6. Informativos: unificación excluida (CONDONACION con Operación UNIFICACION), condonación excluida, seguro bruto Savehearts/Comadres/CRECE.
7. Defecto conocido: Reportes tiene **tres** versiones de la regla (la oficial, la del detalle con LIKE '%SEGURO%' y la de efectividad con `!= CONDONACION`). CoreLana debe tener **una sola** definición declarativa: cada `concepto` y cada `clase_transaccion`/`operacion` lleva una bandera `cuenta_recuperacion` y `porcentaje_ingreso`, sin depender de texto libre.

**Relación con el ADR 0005**: el punto 5 del ADR (conceptos configurables desglosados) cubre los componentes. Agregar que **la clase de transacción** (pago real, descuento por refinanciamiento, condonación, castigo, ajuste) y la **operación** son atributos estructurados del movimiento, y que el porcentaje de ingreso de seguros de terceros es configuración del seguro de producto.

### D.3 Cartera y mora

- **Días**: Lendus entrega **Días mora**, **Días Atraso** y **Días Vencido**. Reportes usa **Días Vencido** para buckets y vigente/vencida, y prohíbe usar los otros dos.
- **Cartera vencida** = contratos con Días Vencido > 0. Monto = capital atrasado + interés atrasado + IVA atrasado + saldo interés moratorio + IVA moratorio.
- El importador mensual suma también los cargos calendario atrasados y su IVA en `past_due_balance`. La radiografía no los suma: es una **inconsistencia** que CoreLana debe resolver con una definición única configurable.
- **Buckets**: 1-30, 31-60, 61-90, 91-120, >120. El manual menciona 121-180 y 180+ agrupados en 120+, y la efectividad histórica usa 0 / 1-90 / >90.
- **Mora %** = vencida ÷ cartera. Se excluye la sucursal Aguascalientes, una regla fija que en CoreLana debe ser la bandera `sucursales.incluir_en_mora`.
- **Filas excluidas de la cartera**: productos de seguro, y filas con saldo ≤ 0, sin mora y sin capital activo.
- **Relación con el ADR 0005**: el punto 4 del ADR (mora con `fecha_valor` sin recalcular cortes cerrados) es compatible. Hay que **definir las tres métricas de días** con fórmula en el motor y guardarlas en el snapshot:
  - `dias_vencido` = fecha de corte − vencimiento de la cuota impaga más antigua;
  - `dias_atraso` y `dias_mora`: fórmula a validar con un archivo real de Lendus. Hay que documentarla en una prueba con un caso de cada tipo antes de liberar.
- Los rangos de bucket deben ser configurables por empresa (`politicas_riesgo`).

### D.4 Efectividad de cobranza V12.9.4 (motor vigente en Reportes)

- **Entradas**: fotos diarias de Saldos (domingo base, lunes a sábado y domingo de corte), Ingresos del corte e historial de ingresos de semanas previas. Si hay dos cargas, gana la más reciente por contrato + fecha de transacción.
- **Sano por cobrar** = cuota neta exigible del periodo: `neto = max(0, cuota − previo)`, donde previo son los anticipos y pagos anteriores. Los cobros del propio periodo nunca reducen la meta.
- **Cobranza reconocida**:
  - Entran los PAGO de operaciones de contrato, reestructura, unificación o refinanciamiento, y los DESCUENTO de refinanciamiento solo sobre la cuota del día o atrasada.
  - Nunca entran seguros, coberturas, condonaciones ni moratorios.
  - Importe = capital + interés + IVA.
- **Bucket del cobro**: se fecha en `max(fecha transacción, fecha cuota)` y se clasifica así:
  - **V** si es posterior al vencimiento del contrato;
  - **A** si es posterior a la fecha de la cuota;
  - **S** en cualquier otro caso.
- **Porcentajes**: % S, % A y % V se calculan contra Sano por cobrar. % Efectividad = su suma, sin tope. Mora = Sano − cobrado (puede ser negativa). Sin base (≤ 0.005) el porcentaje queda nulo.
- **Transferencias de gestor**: solo la meta pendiente pasa al gestor nuevo.
- **Modalidades**: semanal, diario, acumulado y mensual. La mensual suma montos, nunca promedia porcentajes.
- **Estado del reporte**: PRELIMINAR si hay metas inferidas o diferencias; CONCILIADO en otro caso.
- **En CoreLana**: el motor deja de inferir porque tiene el calendario real. Sano por cobrar = Σ saldo exigible de las cuotas con `fecha_vencimiento` en el periodo, al inicio del periodo. Hace falta el historial de **asignación de gestor con vigencia** y la foto diaria (`snapshots_cartera` diario por crédito o tabla agregada).

### D.5 Egresos (OPEX) a partir de los gastos de Lendus y del ERP

- **Clasificación de los gastos de Lendus** (`OpexClassificationService`):

  | Categoría o concepto | Tratamiento |
  |---|---|
  | Envío de utilidad a corporativo | Excedente: no es OPEX |
  | Préstamos Intersucursales | Fondeo: no es OPEX |
  | Pólizas | Seguros puente: no es OPEX |
  | Nómina y Capital Humano: Pago finiquito, Gastos médicos | Pasan a Nómina y Capital Humano |
  | Financiamiento moto, Compra de cascos, Enganche | Pasan a Nómina y Capital Humano |
  | NÓMINA, PAGO DE IMSS, DEDUCCIONES, PAGO PRÉSTAMO | Ya cubiertos por NOI: no suman a ningún KPI |
  | Anticipo de nómina | No suma a ningún KPI |
  | Resto | OPEX |

- **ERP**: entra completo a OPEX, salvo pólizas.
- Se excluyen los gastos de corporativo y los cancelados.
- Monto = `COALESCE(NULLIF(monto_pagado,0), monto)`.
- **En CoreLana**: cada categoría o concepto de gasto lleva su `tipo_kpi` y su cuenta contable, y la clasificación sale de la configuración, no de listas de texto en el código.

### D.6 Colocación y productos

- Colocación bruta = DESEMBOLSO + REFINANCIAMIENTO por «Monto desembolsado». Para REFINANCIAMIENTO, «$ Desembolsado» (el efectivo neto) es la colocación «real» y se guarda para auditoría.
- **Normalización de productos**:
  - CRECE + plazo (en el nombre o por número de pagos) se convierte en CRECE12 o CRECE24, con el sufijo SAC si aplica.
  - CREDITO DIARIO + número de pagos se convierte en I20, I30, I40 o I60.
  - SEMANAL se convierte en S12.
  - En CoreLana esto desaparece: el producto tiene **clave** y versión, y la familia o clave corta es un atributo del producto.

### D.7 Atribución a sucursal y gestor

- Reportes deduce la sucursal del prefijo del contrato y concilia personas por nombre (Levenshtein ≤ 2) porque Lendus no entrega identificadores estables del gestor entre reportes.
- **En CoreLana**: `creditos.sucursal_id`, `nodo_id` y `promotor_colaborador_id`, y `asignaciones_cartera` con vigencia, todo por FK. Con eso desaparecen las incidencias de «promotor sin sucursal».

---

## E. Mejoras propuestas para CoreLana (frente a Lendus + Reportes)

1. **Tiempo real en lugar de carga manual mensual**: los KPIs salen del libro de movimientos y de los snapshots por corte, sin subir archivos, sin «Actualizar BD» y sin reprocesos de 4 a 5 minutos (el archivo de Saldos de ~7,900 × 156 tarda unos 267 s en Reportes).
2. **Una sola definición de cada regla**: recuperación, ingreso base, mora y buckets como configuración versionada (`definiciones_kpi` con versión y vigencia) y con pruebas de cuadre global = Σ sucursales = Σ productos = Σ gestores.
3. **Identidad fuerte**: FK a crédito, cliente, gestor, sucursal, cuota y concepto. Sin deducir la sucursal del folio ni conciliar personas por nombre.
4. **Libro mayor**: cada aplicación de pago genera partidas contables, con lo que la recuperación concilia con contabilidad. Los seguros de terceros se registran como pasivo puente y la comisión como ingreso.
5. **Conceptos completos** (cargos de inicio, de calendario, de vencimiento y por evento, garantía líquida, pago adelantado, excedente) como columnas de primera clase, sin residual «otros».
6. **Reproducibilidad**: los cortes cerrados son inmutables (ADR 0005) y las exportaciones se arman desde snapshots. Hoy en Reportes reemplazar un archivo cambia cifras históricas.
7. **Exportaciones asíncronas y seguras**: cola `reportes`, streaming, anti-inyección de fórmulas, PII enmascarada por permiso y URL temporal. Reportes tiene exportes síncronos, inyección de fórmulas y llegó a tener el repositorio público con datos reales.
8. **Efectividad sin inferencias**: con el calendario real y las asignaciones con vigencia el reporte siempre queda «CONCILIADO».
9. **Días de atraso explícitos**: las tres métricas de días quedan documentadas y probadas, más un historial diario de DPD por crédito para la antigüedad, las reservas y el buró.
10. **Regulatorio integrado**, que Lendus vende aparte o no detalla: reporte mensual a buró, CONDUSEF (RECA, REUNE, REDECO), PLD/UIF y contabilidad electrónica SAT.
11. **Módulo de gastos con flujo de autorización**, límites por monto, evidencia fotográfica desde la app, centro de costos y póliza automática, en lugar del PDF agrupado por sucursal.
12. **Transición**: la «Exportación compatible Lendus» (C.2) en paralelo durante la migración, además de un **importador inverso** (migración de cartera de Lendus a CoreLana) que reutilice estos mismos layouts.
13. **API de KPIs** con paridad 1:1 a la actual de Reportes (`/financial/metrics`, empleados y sucursales por periodo, actividad semanal, meses naturales) para que People y Auditoría Operativa migren sin cambios.

---

## F. Requisitos de modelo de datos por dominio pendiente

Lista para los agentes de cada dominio. Todo con `empresa_id`, montos `NUMERIC(24,2)`, tasas `NUMERIC(20,12)`, `fecha_valor` + `registrado_en` + `corte_id` en movimientos (ADR 0005). Nombres orientativos: el dominio dueño decide el nombre final, pero debe cubrir el concepto.

### F.0 Transversal (Productos y Motor financiero)

- [ ] Ampliar `TipoConcepto` (o subtipos por `cargos_producto.clave`) con:
  - `cargo_calendario` (cargo fijo por cuota);
  - `cargo_vencimiento` (penalización fija por atraso, distinta del interés moratorio);
  - `cargo_evento`;
  - el IVA de cada uno;
  - `garantia_liquida` (depósito, **no** ingreso: pasivo con el cliente);
  - `excedente` / `saldo_a_favor`.
- [ ] `cargos_producto`: `momento` ∈ {inicio/primer pago, calendario, vencimiento, evento}. Bandera `se_descuenta_del_desembolso` (apertura, seguro, garantía) frente a `se_financia_en_cuotas`.
- [ ] `seguros_producto`: `aseguradora_id`, `porcentaje_ingreso_empresa` (CRECE = 0.30), `cuenta_pasivo_puente` y `excluir_de_recuperacion`.
- [ ] `productos_crediticios`: `clave_corta`/familia (CRECE12, I30, S12), `linea`. `versiones_producto`: `registro_reca`, `subproducto`/financiamiento.
- [ ] Conceptos con banderas de reporte: `cuenta_en_recuperacion`, `cuenta_en_ingreso_base` y `etiqueta_exportacion_lendus` (columna destino).

### F.1 Créditos (`2026_01_09_*`)

- [ ] `creditos`:
  - `folio` (contrato), `sucursal_id`, `nodo_id` (oficina/ruta), `zona_id` congelada, `producto_crediticio_id` + `version_producto_id`, `cliente_id`, `grupo_id` (nullable);
  - `promotor_colaborador_id` (originador), `coordinador_colaborador_id`, `comisionista_id`, `distribuidor_id` (nullable);
  - **`origen`** ∈ {desembolso, refinanciamiento, reestructura, unificacion, renovacion};
  - `tipo_cliente` (nuevo/renovación) y `ciclo_cliente` congelados;
  - `fuente_fondeo_id` (**Fondo**), `empleador_id` + `numero_empleado` (nómina);
  - `adquisicion_bienes` (bool), `comentario`;
  - `fecha_desembolso`, `fecha_primer_pago`, `fecha_vencimiento`;
  - `estado` + **`subestado`** (máquina de estados con historial), `castigado_en`.
- [ ] `versiones_condiciones_credito`: `tasa_anual`, `tasa_moratoria_anual`, `frecuencia`, `numero_cuotas`, `plazo_meses`, `cuota` ordinaria, `cuota_cargos_calendario`, `cuota_total`, `monto_principal`, regla de tasa aplicada.
- [ ] `cuotas`: `numero`, `fecha_vencimiento`, estado (pendiente, parcial, pagada, condonada), `pagada_en`. `conceptos_cuota` con importe por concepto (capital, interés, IVA, cargo calendario + IVA, seguro, comisión…).
- [ ] **`saldos_credito`** (vista materializada o tabla por crédito × concepto, actualizada por evento) con, **por cada concepto** (capital, interés ordinario, IVA interés, cargo inicial + IVA, cargo calendario + IVA, interés moratorio + IVA, cargo vencimiento + IVA, cargo evento + IVA):
  - `total` (generado o plan), `pagado`, `condonado`, `ajustado`, `saldo`;
  - **`pendiente`** (por vencer, sin atraso) y **`atrasado`** (exigible vencido).
- [ ] Contadores por crédito: `pagos_realizados`, `pagos_pendientes`, `pagos_atrasados`, `numero_siguiente_pago`, `fecha_siguiente_pago`, `fecha_primer_pago_realizado`, `fecha_ultimo_pago`, `fecha_ultima_transaccion`, `excedente_pagado`, `garantia_liquida_saldo`.
- [ ] **Días**: `dias_vencido`, `dias_atraso` y `dias_mora`, cada uno con fórmula documentada y probada. Historial diario de DPD (para buckets, efectividad y buró).
- [ ] `movimientos_credito` inmutables con `tipo_operacion` (pago a contrato, comisión por apertura, acuerdo con cliente, unificación, seguros, reestructura, gastos de cobranza, castigo, ajuste) y `clase_transaccion` (pago, descuento, condonación, ajuste, castigo, reverso).
- [ ] `relaciones_creditos` con tipos `refinancia`, `reestructura`, `unifica` (N→1) y `renueva`.
- [ ] Grupos: `grupos` (nombre, ciclo, `dia_reunion`, `hora_reunion`, coordinador, sucursal) e `integrantes_grupo` (persona, rol, crédito individual del integrante). H/M se derivan del sexo de los integrantes.
- [ ] Etiquetas: `etiquetas` + `etiquetas_credito` + `etiquetas_solicitud`.
- [ ] Índices por (`empresa_id`, `sucursal_id`), (`empresa_id`, `promotor_colaborador_id`), (`empresa_id`, `estado`, `dias_vencido`) y (`empresa_id`, `fuente_fondeo_id`).

### F.2 Desembolsos (`2026_01_10_*`)

- [ ] `desembolsos`:
  - `monto_credito` (= «Monto desembolsado»);
  - descuentos desglosados: `descuento_refinanciamiento` (aplicado como pago al crédito anterior, con su `credito_relacionado_id`), `descuento_subproductos`, `descuento_otros`, `descuento_seguro`, `descuento_apertura` y `descuento_garantia_liquida`;
  - **`monto_neto_entregado`** (= «$ Desembolsado»), con el CHECK neto = crédito − Σ descuentos.
- [ ] `medio`/`metodo` (efectivo, transferencia SPEI, cheque, orden de pago), `cuenta_bancaria_id` (cuenta banco), `referencia_bancaria` (concepto banco), `caja_id`/`sesion_caja_id` si es en efectivo.
- [ ] Estado (`solicitado → autorizado → dispersado → conciliado | cancelado`), **`dispersado_en`** (fecha de dispersión), `autorizado_por`, `fecha_valor`, `registrado_en`, `corte_id`.
- [ ] `medios_divulgacion` (código y nombre), referenciado desde la solicitud. `autorizado_por` del crédito viene de `aprobaciones_credito`.

### F.3 Pagos (`2026_01_12_*`)

- [ ] `pagos`:
  - `folio`, `credito_id`, `monto`, `fecha_valor` (= «Fecha transacción»), `registrado_en`, `registrado_por` (= «Usuario»), `corte_id`;
  - `caja_id`/`sesion_caja_id` o `cuenta_bancaria_id` (= «Cuenta / Caja»), `medio_pago_id`;
  - **`operacion`** (catálogo: pago a contrato, comisión por apertura, acuerdo con cliente, unificación de cartera, seguros, gastos de cobranza, refinanciamiento);
  - `estado` (= «Estatus pago»): aplicado, reversado o cancelado;
  - **`excedente`** y destino del excedente (saldo a favor, devolución, aplicación a cuotas futuras);
  - `es_extemporaneo` (registrado después del cierre de su corte natural), `origen` (caja, app gestor offline, referencia bancaria, corresponsal, domiciliación).
- [ ] `aplicaciones_pago`: una fila por pago × cuota × concepto, con:
  - `cuota_id` (da «Fecha cuota» y «Número cuota»), `concepto` (`TipoConcepto`), `monto`;
  - **`clase_transaccion`** (PAGO, DESCUENTO, CONDONACION);
  - **`es_pago_adelantado`** (cuota con vencimiento > `fecha_valor`);
  - **`dias_vencido_cuota`** (= «Dias vencidos pago»), **`dias_atraso_contrato`** (= «Días de atraso» al aplicar);
  - **`bucket_cobranza`** S/A/V (= `max(fecha_valor, fecha_cuota)` contra vencimiento de cuota y de contrato);
  - `gestor_colaborador_id` vigente a la `fecha_valor` (para efectividad y recuperación por gestor sin recalcular).
- [ ] Banderas derivadas del concepto o seguro: `es_seguro_tercero`, `porcentaje_ingreso_empresa` (snapshot) y `monto_ingreso_reconocido` (30 % CRECE).
- [ ] Las condonaciones (de Reestructuras) y los descuentos por refinanciamiento (de Desembolsos) **también** generan `aplicaciones_pago` con su clase, para que el reporte de Ingresos salga de una sola tabla.
- [ ] `reversos_pago` referenciando el original. El reporte muestra el reverso en el corte en que se registró.

### F.4 Cobranza (`2026_01_13_*`)

- [ ] `asignaciones_cartera` con **vigencia** (`vigente_desde`, `vigente_hasta`) y **rol** (`promotor`, `gestor_cobranza`, `coordinador`), por crédito o por cartera o ruta. Historial completo (regla de transferencia de meta de la efectividad).
- [ ] `colaboradores.codigo_promotor` (clave visible, única por empresa) y un rol o atributo `es_promotor`/`es_distribuidor` (requisito para Personas).
- [ ] Metas y efectividad: tabla `metas_cobranza` (corte, gestor, cuota, sano por cobrar neto) generada al **abrir** cada corte semanal o diario, y `resultados_efectividad` (cobrado S/A/V, porcentajes, mora) al cerrarlo. Modalidades semanal, diaria, acumulada y mensual (suma de importes).
- [ ] Promesas y convenios ligados a crédito y cuota. «Acuerdo con cliente» como convenio que genera cargos de inicio.

### F.5 Reestructuras (`2026_01_14_*`)

- [ ] `condonaciones` por concepto y cuota, con autorización, que generan `aplicaciones_pago` de clase CONDONACION y operación (unificación de cartera, reestructura, acuerdo con cliente, castigo).
- [ ] Unificación N→1 y refinanciamiento con liquidación del crédito anterior vía `descuento_refinanciamiento`.
- [ ] Castigo: operación de crédito con estado `castigado`, póliza, y exclusión de la cartera vigente y vencida (con su reporte propio).

### F.6 Caja / gastos (nuevo subdominio, dueño propuesto: Caja `2026_01_11_*` o un dominio Gastos nuevo)

- [ ] `categorias_gasto` (nombre, **`tipo_kpi`** ∈ {opex, nomina_empleado, nomina_cubierta_noi, fondeo_intersucursal, excedente_corporativo, polizas, otro_excluido}, cuenta contable).
- [ ] `conceptos_gasto` (categoría, nombre, `tipo_kpi` que sobrescribe el de la categoría).
- [ ] `solicitudes_gasto`:
  - `folio`, `solicitante_colaborador_id`, `sucursal_id`, `centro_costos_id`, `concepto_gasto_id`, `proveedor` (opcional, RFC cifrado);
  - `monto`, `monto_empleado`, `monto_empresa`, IVA, `estado`;
  - `fecha_valor`, `autorizado_por`, `autorizado_en`;
  - `movimiento_caja_id` (monto aplicado en caja), `observacion`, `justificacion`, evidencias;
  - `sucursal_destino_id` (para préstamos intersucursales).

### F.7 Tesorería (complementos)

- [ ] `fuentes_fondeo` / fondeadores (nombre, tipo: propio, banca, fondo) + `pasivos_fondeo` (crédito recibido, tabla de amortización, devengo de intereses para el gasto financiero del Estado de Resultados).
- [ ] Tipos de traslado: `prestamo_intersucursal` (origen y destino) y `envio_utilidad_corporativo`, marcados como no-OPEX.

### F.8 Cortes y Reportes (`2026_01_17_*`)

- [ ] `calendarios_reporte` por empresa:
  - semanas lunes a domingo;
  - **mes operativo de 4 semanas** con numeración P01-P13 y nombre manual;
  - mes natural;
  - agrupados (bimestre, trimestre, semestre, año) con la regla «cartera = último mes componente».
- [ ] `cortes_cartera` (tipo cobranza, cartera o contable; periodicidad diaria, semanal o de periodo; componentes).
- [ ] **`snapshots_cartera`** por corte × crédito con **todas** las columnas de B.3, saldos por concepto (total, pagado, condonado, ajustado, saldo, pendiente, atrasado), las tres métricas de días, gestor, promotor, sucursal, nodo, producto, fondo, estatus y subestatus. Más un agregado por corte × sucursal × gestor × producto × bucket.
- [ ] Snapshot diario ligero (crédito, saldo exigible, DPD, gestor) para la efectividad diaria o semanal y la «foto» que hoy se descarga de Lendus a diario.
- [ ] `definiciones_kpi` versionadas: recuperación, ingreso base, colocación, cartera, cartera vencida, mora %, buckets, efectividad. Cada reporte guarda la versión con que se calculó.
- [ ] `solicitudes_reporte` + `exportaciones` con el tipo **`exportacion_lendus`** (cinco layouts de C.2) y la tabla **`mapeos_exportacion_lendus`** (catálogo, valor CoreLana → texto Lendus).
- [ ] Banderas organizacionales que consumen los reportes: `sucursales.operativa` (corporativo = false) y `sucursales.incluir_en_mora` (hoy Aguascalientes se excluye a mano).
- [ ] Pruebas de cuadre: global = Σ sucursal = Σ producto = Σ gestor. Ingresos = Σ aplicaciones del corte. Cartera = Σ snapshot. EBITDA consolidado − Σ sucursales − aporte corporativo = 0.

### F.9 Riesgos/Buró y regulatorio (fuera del plan actual: agregar a la Tanda 4)

- [ ] Reporte mensual a buró (INTL / Círculo), que usa el historial de DPD, los saldos y los estados.
- [ ] PLD: operaciones relevantes (por umbral), inusuales e internas preocupantes; matriz EBR; reportes a la UIF; listas UIF, OFAC, PEP y GAFI.
- [ ] CONDUSEF: RECA por producto, REUNE trimestral y REDECO mensual.
- [ ] CNBV (según la figura): R04/SITI y reservas preventivas por metodología.
