# CoreLana — Core financiero multiempresa

Contrato obligatorio para cualquier agente o persona que modifique este repositorio.
Si algo aquí contradice el código, el código está mal o este archivo debe actualizarse en el mismo commit.

## Stack
- Laravel 13, PHP 8.4, Inertia v3 + Vue 3.5 + TypeScript estricto, Tailwind v4, shadcn-vue (reka-ui), Pest 5.
- PostgreSQL 18 + PostGIS 3.7 (desarrollo: portable en `C:\Users\Jesus\corelana-runtime`, ver docs/infraestructura.md). **Nunca SQLite/MySQL.**
- Paquetes base: spatie/laravel-permission, laravel/sanctum, laravel/fortify, brick/math, spatie/browsershot (+ puppeteer) para PDF, predis, maplibre-gl.
- Redis / Horizon / Reverb: solo en infraestructura Linux (docker/VPS). En Windows local: colas y caché `database`.
- UI: especificación en docs/diseno-ui.md y docs/frontend-modulos.md. La UI se construye al final; primero dominio, API y pruebas.
- Apps Android/iOS (Expo) son otra fase: **por ahora solo la API** que consumirán.

## Estructura
```
app/Nucleo/                 Núcleo compartido (NO duplicar): Dinero, Tenancy, Idempotencia, Folios, Auditoria, Outbox, Observabilidad, Seguridad (contratos)
app/Dominios/<Dominio>/
    Modelos/  Enums/  Datos/ (DTOs readonly)  Acciones/ (casos de uso, 1 clase = 1 operación)
    Servicios/  Politicas/  Eventos/  Escuchas/ (auto-descubiertos)  Consola/ (comandos auto-registrados)
    Http/Controladores/  Http/Solicitudes/  Http/Recursos/   Permisos.php (catálogo de permisos del dominio)
routes/dominios/<dominio>.php   rutas web (Inertia) — se cargan solas
routes/api/v1/<dominio>.php     rutas API — se cargan solas bajo /api/v1, nombre api.v1.*
database/migrations/            nombres descriptivos en español, rango de fecha por dominio (abajo)
tests/Unit/<Dominio>  tests/Feature/<Dominio>
docs/                           documentación permanente en español
```
Nombres de dominio, tablas, columnas, clases y métodos de negocio: **en español**. Infra de Laravel conserva sus nombres.

## Dominios, propietarios de tablas y rango de migraciones
Cada tabla tiene UN dominio dueño. Solo el dueño crea/edita su migración. Para referenciar tablas de otro dominio se usa FK al nombre acordado aquí. Mientras no haya despliegue persistente se **editan** las migraciones originales (no migraciones correctivas).

| Prefijo de migración | Dominio | Tablas principales |
|---|---|---|
| 0001_01_01_* | Laravel base | users, cache, jobs, personal_access_tokens |
| 2026_01_01_* | Núcleo | corporativos, empresas, claves_idempotencia, secuencias_folios, bitacoras_auditoria (particionada), eventos_outbox, eventos_procesados |
| 2026_01_02_* | Organización + SaaS | regiones, zonas, sucursales, tipos_nodo, nodos_operativos, geocercas, horarios_operacion, dispositivos, planes, suscripciones, modulos_empresa, configuraciones |
| 2026_01_03_* | Seguridad | tablas spatie (teams = empresa_id), asignaciones_organizacionales, limites_autorizacion, solicitudes_autorizacion, aprobaciones_autorizacion, delegaciones |
| 2026_01_04_* | Personas | personas, personas_fisicas, personas_morales, identificaciones, domicilios, contactos, clientes, colaboradores, puestos, referencias, avales, relaciones_personas, documentos, consentimientos, bloqueos_personas, invitaciones_registro (QR), integraciones_people |
| 2026_01_05_* | Productos | productos_crediticios, versiones_producto, reglas_tasa (condicionales), cargos_producto, seguros_producto, politicas_producto, calendarios_operativos, dias_inhabiles |
| 2026_01_06_* | Contabilidad | catalogos_contables, cuentas_contables, centros_costos, periodos_contables, polizas, partidas_contables, reglas_contabilizacion, cierres_contables |
| 2026_01_07_* | Tesorería | bancos, cuentas_bancarias (incl. cuentas de depósito para clientes), movimientos_bancarios, estados_cuenta_bancarios, conciliaciones_bancarias, remesas, fondeos |
| 2026_01_08_* | Originación | prospectos, solicitudes_credito, evaluaciones_crediticias, visitas_investigacion, dictamenes, comites, sesiones_comite, aprobaciones_credito, contratos |
| 2026_01_09_* | Créditos | creditos, versiones_condiciones_credito, calendarios_pago, cuotas, conceptos_cuota, movimientos_credito, devengos, saldos_credito, historial_estado_credito |
| 2026_01_10_* | Desembolsos | solicitudes_desembolso, desembolsos, intentos_desembolso, conciliaciones_desembolso |
| 2026_01_11_* | Caja | cajas, sesiones_caja, movimientos_caja, transferencias_caja, arqueos_caja, denominaciones, cortes_caja, diferencias_caja |
| 2026_01_12_* | Pagos | medios_pago, pagos, detalles_pago, aplicaciones_pago, recibos, reversos_pago, conciliaciones_pago |
| 2026_01_13_* | Rutas y campo (dominio `Rutas`, _0001xx–_0004xx) + Cobranza (_0005xx+) | rutas, coberturas_ruta (gestor volante), planes_rotacion_ruta, gestiones_cobranza, visitas_cobranza, promesas_pago, convenios_pago, jornadas_campo, puntos_rastreo (particionada), alertas_geocerca, evidencias |
| 2026_01_14_* | Reestructuras | solicitudes_reestructura, simulaciones_reestructura, reestructuras, condonaciones, relaciones_creditos |
| 2026_01_15_* | Riesgos y buró | politicas_riesgo, consultas_buro, proveedores_buro, alertas_riesgo, listas_control |
| 2026_01_16_* | Comunicaciones | plantillas_mensaje, programaciones_recordatorio, notificaciones, dispositivos_push, envios_notificacion, preferencias_notificacion |
| 2026_01_17_* | Cortes y reportes | cortes (cartera/cobranza/caja/contable), snapshots_cartera, solicitudes_reporte, exportaciones |
| 2026_01_18_* | Sincronización móvil | paquetes_sincronizacion, cambios_sincronizacion, operaciones_offline |
| 2026_01_19_* | Gastos (egresos/OPEX) | categorias_gasto (con clasificación KPI/OPEX), gastos, autorizaciones de gasto, comprobantes; aplicación en caja vía ServicioCaja |
| 2026_01_20_* | Fondeo y grupos | fuentes_fondeo (fondeadores/fondos), lineas_fondeo, pasivos de fondeo; grupos_solidarios, integrantes_grupo (día/hora de reunión, ciclo) |
| 2026_01_21_* | Regulatorio (POSPUESTO por el dueño del producto; no implementar hasta que lo pida) | reportes regulatorios (buró mensual, CONDUSEF REUNE/REDECO, PLD/UIF) como layouts generados desde cortes |
| 2026_01_22_* | Impresión | plantillas_ticket, recursos_ticket, versiones de plantilla |
| 2026_01_23_* | Migración (importación desde Lendus) | lotes_migracion, filas de staging, conciliaciones de migración |
| 2026_01_24_* | Revisiones (bandeja de mesa de control) | casos_revision, asignaciones y resoluciones de casos (las fuentes las aporta cada dominio dueño) |

## Paridad con Lendus (obligatoria)
CoreLana reemplaza a Lendus. `docs/analisis-lendus-reportes.md` contiene el diccionario de las 286 columnas de sus exportaciones (Colocación, Ingresos Cobranza, Analítico de Saldos, Gastos, Empleados), las reglas de negocio detectadas y los **requisitos de datos por dominio (sección F)**: todo agente de Créditos, Desembolsos, Pagos, Cobranza, Gastos y Reportes debe leerla y cubrir esos campos desde su migración original.
- Se debe producir una **"Exportación compatible Lendus"** con los mismos layouts (sección C.2) para que el sistema Reportes y las hojas de cálculo de los usuarios sigan funcionando, más los reportes mejorados propios.
- Clase de transacción en aplicaciones de pago (PAGO / DESCUENTO / CONDONACION / ...), excedentes y pagos adelantados explícitos, porcentaje de ingreso de seguros de terceros configurable por producto.
- Calendario de periodos de reporte configurable por empresa (p. ej. mes operativo de 4 semanas, P01–P13) además de meses naturales.
- Diferencia con Lendus: un pago extemporáneo se reporta en el siguiente corte abierto (ADR 0005) y la exportación incluye ambas fechas y la marca "Extemporáneo".

## Reglas no negociables
1. **Dinero**: nunca float/double. PHP: `App\Nucleo\Dinero\Decimal` (brick/math). Eloquent: `CastDecimal::class.':2'`. PostgreSQL: montos `NUMERIC(24,2)`, tasas `NUMERIC(20,12)` (fracción: 0.6 = 60 %), devengos/acumulados `NUMERIC(30,12)`. Intermedios en memoria con escala 20. JSON/API: montos como **cadena** decimal. El frontend nunca es autoridad de cálculo.
2. **Multiempresa**: toda tabla de negocio tiene `empresa_id` NOT NULL con FK, índices compuestos que empiezan por `empresa_id`, y su modelo usa `PerteneceAEmpresa` (falla cerrado sin contexto). Únicos de negocio incluyen `empresa_id`. Jobs transportan `empresaId` y usan `MantenerContextoEmpresa`. Llaves de caché, archivos (`empresas/{uuid}/...`), exportaciones y eventos incluyen la empresa.
3. **Identificadores**: PK interna bigint; `uuid` público (UUIDv7, trait `TieneUuidPublico`) en entidades expuestas. Nunca exponer `id` interno en API/URLs.
4. **Transacciones financieras**: `DB::transaction` + `lockForUpdate()` sobre la fila del agregado (crédito, sesión de caja, cuenta) en orden consistente para evitar deadlocks; invariantes reforzados con CHECK/UNIQUE/triggers en PostgreSQL. Redis nunca es fuente de verdad ni mecanismo final de integridad.
5. **Idempotencia**: toda operación financiera expuesta (pago, desembolso, apertura/cierre de caja, transferencia, reverso, sincronización móvil) usa `App\Nucleo\Idempotencia\Idempotencia::ejecutar()` con la cabecera `Idempotency-Key`.
6. **Folios**: `App\Nucleo\Folios\Folios::siguiente(serie, ambito)` dentro de la transacción. Nunca `MAX(id)+1`.
7. **Auditoría**: `App\Nucleo\Auditoria\Auditoria::registrar()` en la misma transacción en toda operación sensible. Nunca registrar secretos ni PII completa.
8. **Eventos**: efectos derivados (contabilidad asíncrona, notificaciones, snapshots) vía `App\Nucleo\Outbox\Outbox::registrar()` dentro de la transacción; consumidores con `ProcesadorIdempotente::unaVez()`. Nombre de evento: `<dominio>.<hecho_en_pasado>` (p. ej. `pagos.pago_aplicado`).
9. **Inmutabilidad**: movimientos financieros, partidas contabilizadas, recibos, bitácoras: nunca UPDATE/DELETE. Trigger `corelana_prohibir_modificacion()` (ya existe). Correcciones = reversos/compensaciones autorizadas que referencian al original.
10. **Máquinas de estado explícitas** (Enum con transiciones permitidas + historial) para solicitudes, créditos, desembolsos, sesiones de caja, reestructuras, reportes.
11. **Fechas**: `timestamptz` siempre; fechas de negocio (`fecha_valor`, `fecha_corte`) como `date` en la zona horaria de la empresa. Todo movimiento financiero distingue `fecha_valor` (a qué día corresponde) de `registrado_en` (cuándo entró). Ver regla de cortes.
12. **Lecturas**: operaciones financieras leen del primario. La conexión `reportes` (réplica) solo para reportes/analítica.
13. **Autorización en backend siempre** (ver Seguridad). Los botones no autorizan.
14. **Pruebas**: Pest contra PostgreSQL real. Cada agente usa SU base de pruebas: `DB_DATABASE=corelana_tN php artisan test ...` (N asignado en la tarea). Pruebas financieras con resultados esperados calculados de forma independiente (a mano/hoja de cálculo documentada), no con el mismo código.
15. **Sin datos estáticos** que simulen funcionalidades terminadas. Sin llamadas a proveedores reales (pagos, buró, push, correo) en pruebas: adaptadores + simuladores sandbox.
16. Sin Google Maps. Mapas: MapLibre GL 6 + `VITE_MAPA_ESTILO_URL`; geoespacial en PostGIS (`geography(Point,4326)`, índices GiST). Ver docs/geolocalizacion.md.
17. No editar archivos con Set-Content/Out-File de PowerShell 5.1 (agrega BOM y daña acentos). Usar las herramientas Write/Edit.

## Seguridad y permisos (contrato)
- Permisos por acción, nombre `<dominio>.<recurso>.<accion>` (p. ej. `pagos.pago.aplicar`, `caja.sesion.abrir`, `creditos.credito.ver`). **Toda acción tiene permiso**, incluidas consultas y exportaciones.
- Cada dominio declara su catálogo en `app/Dominios/<D>/Permisos.php` implementando `App\Nucleo\Seguridad\CatalogoPermisos`. Seguridad sincroniza los catálogos a spatie (teams = empresa).
- Verificación: `App\Nucleo\Seguridad\Autorizador::verificar($usuario, $permiso, ?AmbitoOperacion $ambito, ?BigDecimal $monto)` — valida permiso + ámbito organizacional (empresa/región/zona/sucursal/nodo/caja) + límite por monto + segregación (nadie aprueba lo propio) + autorización dual cuando la política lo exige.
- Roles base: superadministrador (plataforma), administrador_empresa, director, gerente_regional, gerente_sucursal, supervisor, analista_credito, comite, ejecutivo, cajero, gestor, tesorero, contador, auditor, cliente (app). Roles configurables por empresa.

## Requisitos de negocio transversales (pedidos por el dueño del producto)
- **Personas (modelo party)**: una persona existe una vez por empresa (dedupe por hash de CURP/RFC). Cliente, colaborador, aval, referencia, representante legal son ROLES de la persona. Una persona puede ser colaborador y cliente a la vez sin duplicarse. PII cifrada + hash de búsqueda + enmascarado.
- **Colaboradores**: CRUD propio e independiente + conector a la API de People (proyecto local `C:\wamp64\www\capacitaciones`, solo lectura de su código) para altas/bajas; una baja revoca accesos/cajas/dispositivos.
- **Personas bloqueadas**: bloqueos sobre la persona (impago, castigo, fraude, PLD, comité) con vigencia, autorización y levantamiento auditado; se verifican en originación, renovación y desembolso.
- **Registro de cliente en app solo por QR** emitido por el gestor/sistema para una persona que ya es cliente con crédito (token de un solo uso, con vigencia, ligado a persona y empresa, revocable). No existe auto-registro abierto.
- **API del cliente**: estado de cuenta, calendario, pagos, contrato (PDF), y **cuenta bancaria de depósito vigente** leída en tiempo real desde tesorería (si se cambia en el core, la app ve la nueva al instante; con referencia de pago por crédito).
- **PDF con Browsershot**: estados de cuenta, historial de pagos, contrato, recibos, calendario, convenios de reestructura. Plantillas Blade dedicadas, generación en cola para lotes.
- **Tasas condicionales configurables**: reglas por versión de producto (por rango de monto, plazo, frecuencia, segmento/ciclo del cliente, sucursal, etc.) con prioridad y vigencia; el motor resuelve la tasa y guarda la regla aplicada en las condiciones del crédito.
- **Conceptos configurables**: cargos al inicio, cargos adicionales, comisiones, seguros, IVA, moratorios: todos como conceptos con reglas de cálculo, orden de prelación de pago y cuenta contable; todos aparecen en reportes.
- **Renovaciones y reestructuras** sin sobrescribir el crédito original (nueva versión de condiciones y de calendario, relación entre créditos).
- **Caja**: ciclo estricto por caja apertura → cierre → apertura → cierre (forzado en BD con número de ciclo consecutivo); nunca dos aperturas ni dos cierres seguidos, ni apertura sin cierre previo. Ninguna caja queda con efectivo al cerrar: todo el efectivo se ENTREGA a una coordinadora de caja y valores (rol `coordinador_caja`, distinta del cajero), que lo recibe con su propio conteo y lo resguarda, deposita o transfiere; las diferencias en la recepción se registran contra el cajero. El efectivo recibido se resguarda en **bóvedas** (cajas tipo `boveda` con encargado, arqueos a dos personas, traspasos bóveda↔caja y depósito a banco). Una caja por ruta (`rutas.caja_id` único), fija o móvil, con un encargado vigente (historial de asignaciones); solo el encargado o suplente vigente la abre.
- **Caja por persona y KPIs por persona**: cada usuario que maneja efectivo (gestor fijo, gestor volante, cajero, coordinadora) tiene SU caja (permiso `caja.efectivo.operar`); perfiles administrativos (mesa de control, analistas, comité, contador, auditor, sistemas, dirección) no requieren caja. Cada sucursal tiene de 0 a 3 volantes; el volante pertenece a su sucursal y cubre rutas de ella (otra sucursal solo con autorización regional). El **gestor volante** cubre rutas de gestores ausentes mediante `coberturas_ruta` autorizadas por el gerente: ve la cartera de la sucursal, el gerente le asigna qué cobrar, y todo lo que cobra entra en SU caja (no en la del gestor fijo). Todo pago/colocación registra quién operó, su caja, la ruta y la cobertura, para atribuir KPIs (colocación, cobranza) a la persona que lo hizo y a la ruta por separado.
- **Número de contrato**: `<prefijo sucursal 3 letras><AA><letra frecuencia><consecutivo 4+ dígitos>` (p. ej. ORI26S0001), consecutivo con Folios por sucursal/año/frecuencia, único por empresa, filtro de búsqueda en todas las pantallas y exportaciones.
- **Traspaso de cartera** (Cobranza): mover créditos de un gestor/ruta a otro seleccionando contratos uno a uno, todos o filtrados (nombre, número de contrato, estado, días de atraso); al dar de baja a un colaborador el sistema exige/ofrece traspasar su cartera. **Rotaciones** de rutas entre varios gestores (cadenas y ciclos A→B→C→A) se planean, validan, autorizan y ejecutan en una transacción sin mezclar carteras (dominio Rutas). La asignación de cartera por crédito (`asignaciones_cartera`, `traspasos_cartera`) pertenece a Créditos. Traspasos grandes en cola con progreso visible. Historial de rutas y carteras en el perfil del colaborador; los KPIs históricos se quedan con quien los generó.
- **Cortes**: cortes de cartera/cobranza cerrados e inmutables. Un movimiento registrado después del cierre de un corte (aunque su `fecha_valor` sea anterior) se reporta en el SIGUIENTE corte. Snapshots por corte; un reporte de un corte pasado siempre da el mismo resultado.
- **Reportes masivos** (Excel/PDF por sucursal, general, cobranza, mora, seguros, intereses, cargos): siempre asíncronos en cola `reportes` con concurrencia limitada, streaming por cursor/lotes, progreso visible, archivo en almacenamiento S3-compatible, conexión `reportes` (réplica).
- **Comunicaciones**: push (app gestor y app cliente, según el tipo de usuario), correo al cliente (pago recibido, recibo), recordatorios de pago automáticos programables (mensaje/plantilla, periodicidad, audiencia/segmento, canal).
- **Buró de crédito**: adaptadores por proveedor con API key cifrada por empresa, consentimiento previo obligatorio, resultado almacenado y auditado, simulador para pruebas.
- **Operación offline del gestor**: antes de salir a ruta descarga catálogos, cartera asignada, ruta, cobros del día y actualizaciones (paquete de sincronización versionado e incremental). En campo opera offline; las operaciones capturadas offline son PENDIENTES hasta sincronizar (idempotentes, nunca confirman saldos definitivos localmente).
- **Operación continua y cero pérdida (ADR 0006, obligatorio)**: ningún pago, desembolso u operación se pierde. Acuse de dos fases: el dispositivo no borra nada hasta que el servidor confirma y el servidor no da por entregado un cambio hasta que el dispositivo confirma. El servidor **recibe y persiste siempre primero** y valida después: nunca rechaza ni descarta por reglas de negocio. Lo que no cuadra (caja cerrada, crédito liquidado, excedente, versión cambiada) se aplica con observación o queda en revisión con alerta al supervisor. Solo se rechaza por seguridad, y aun así queda registrado. Las reglas operativas (límites, caja pendiente de entrega, jornada, geocerca, diferencias) generan alertas, **nunca paran** al gestor que cobra o desembolsa. Un cobro con la caja cerrada o pendiente entra a una sesión de continuidad o a "efectivo por aplicar" de su caja. Se mantienen los controles del proceso de crédito: aprobación, autorización y personas bloqueadas para nuevos créditos. Nunca llamar proveedores externos dentro de transacciones que bloqueen filas de crédito o caja.
- **Tickets en campo (ADR 0007)**: la plantilla del ticket (marca, logotipo, fondo, campos, 58/80 mm) se configura en el backend y viaja en el paquete offline junto con saldos por cuenta y un bloque de folios por dispositivo. La app solo dibuja (ESC/POS) e imprime por Bluetooth: saldo antes, monto recibido y saldo después provisional (sin prelación local). El recibo oficial con el desglose definitivo lo emite el backend al sincronizar. Cada impresión y reimpresión se registra; si no hay impresora, el cobro no se detiene. El usuario diseña cada ticket en un **estudio visual** (bloques arrastrables, variables, logo/fondo, estilos ESC/POS, versiones con vista previa y publicación). Un único motor de render en TypeScript, compartido por el estudio web y la app, garantiza que se imprima exactamente lo que se ve.
- **Mensajes para personas, no para técnicos**: todo mensaje que vea un usuario (web, API `mensaje`, app) está en español claro y dice QUÉ pasó y QUÉ hacer: el campo exacto que falta o está mal ("Falta el número de contrato.", "El monto debe ser mayor a cero."), nunca "error", "falló", "error de conexión con el servidor", códigos HTTP, nombres de tablas/clases ni trazas. Sin conexión: "No hay internet. Tu información está guardada y se enviará sola cuando vuelva la señal." Error interno: "Algo no salió bien de nuestro lado. Ya quedó registrado; intenta de nuevo en un momento." + folio de soporte (id de correlación). La API devuelve además `codigo` estable y errores por campo para que la UI marque el campo.
- **Rastreo en jornada**: solo durante jornada laboral activa y con aviso; puntos GPS con precisión y origen; si sale de su geocerca/ruta permitida: aviso al gestor y alerta automática a su gerente. Sin rastreo fuera de jornada.

## Comandos
- Arrancar PostgreSQL local: `C:\Users\Jesus\corelana-runtime\pgsql\bin\pg_ctl.exe -D C:\Users\Jesus\corelana-runtime\data -l C:\Users\Jesus\corelana-runtime\postgres.log start`
- Pruebas: `php artisan test` (usa `corelana_testing`); aisladas: `DB_DATABASE=corelana_tN php artisan test tests/Feature/<Dominio>`
- Estilo: `vendor/bin/pint <rutas propias>`; análisis: `vendor/bin/phpstan analyse` (nivel 7)
- Git: commits descriptivos en español, push directo a `main` (sin ramas en esta etapa).
