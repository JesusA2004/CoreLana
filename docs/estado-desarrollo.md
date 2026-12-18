# Estado de desarrollo de CoreLana

Este inventario sale de leer el código y la documentación de cada dominio. Los resultados de ejecución vienen de correr cada carpeta `tests/Feature/<D>` y `tests/Unit/<D>` por separado contra PostgreSQL (`DB_DATABASE=corelana_t6`, después de `migrate:fresh`) el **2026-12-18**, con otros agentes modificando el árbol de trabajo al mismo tiempo (UI, importación Lendus, revisiones, limpieza de dominios): una falla puede deberse a un cambio en curso sin commit.

**Total (sin `tests/Feature/Integral`)**: 1,411 casos, 1,404 pasan, 5 fallan, 2 omitidos (`Settings`). Más las integrales: 12 casos, 7 pasan, 5 `todo`.

Fallas observadas en esa corrida (ninguna en código tocado por las integrales):
- `tests/Feature/Comunicaciones/RecordatoriosProgramablesTest.php` (3 casos): la corrida del comando encola 0 y omite 4 por consentimiento (se esperaban 2 encoladas, 1 por límite y 1 por consentimiento), y por eso tampoco existe el `EnvioNotificacion` esperado.
- `tests/Feature/DashboardTest.php` (1) y `tests/Feature/ExampleTest.php` (1): `/dashboard` responde 302 en lugar de 200; coincide con los cambios en curso del agente de UI en `routes/web.php`, `bootstrap/app.php` y `HandleInertiaRequests`.

## Cómo se midió

- **Rutas API**: llamadas `Route::get|post|put|patch|delete` declaradas en `routes/api/v1/<dominio>.php`. En dos archivos las rutas se declaran dentro de una función o un ciclo, y para ellos se anota el número de rutas que resulta: `organizacion.php` (closure `$crud` aplicado a 5 recursos) y `tesoreria.php` (`foreach` sobre fondeos y remesas).
- **Casos ejecutados**: lo que reporta Pest al correr `tests/Feature/<D>` y `tests/Unit/<D>` (incluye los casos que generan los datasets).
- **Acciones**: clases en `app/Dominios/<D>/Acciones`. Muchos dominios ponen sus casos de uso en `Servicios/`, así que también se da el número de servicios.
- **Limitaciones**: citadas o resumidas de la sección "Pendientes" / "Limitaciones" del documento del dominio. Si el código ya contradice lo que dice el documento, se anota.

## Alcance global

- **Regulatorio (`2026_01_21_*`)**: el dueño del producto lo **POSPUSO**. No existe `app/Dominios/Regulatorio`, ni migraciones `2026_01_21_*`, ni rutas, ni pruebas.
- **UI**: **en construcción por otro agente** (cambios sin commit a la fecha). Ya hay rutas web Inertia en `routes/dominios/caja.php`, `creditos.php`, `cuenta.php`, `pagos.php` y `seguridad.php` servidas por `app/Http/Controllers/Web/ControladorPagina.php`, pero `resources/js/pages` todavía solo tiene las páginas del kit inicial (`Welcome`, `Dashboard`, `auth/*`, `settings/*`). Lo propio de CoreLana en el frontend es `resources/js/lib/ticket/` (motor de render de tickets en TypeScript con pruebas en `__pruebas__/`). `docs/impresion.md` menciona `resources/js/pages/impresion/Estudio.vue`, que **no existe**. La especificación está en docs/diseno-ui.md y docs/frontend-modulos.md.
- **Apps móviles** (gestor y cliente, Expo): fuera de alcance en esta fase. Solo se construye la API que van a consumir.
- **Rutas web por dominio**: `originacion.php` y `productos.php` solo tienen comentarios; `caja.php`, `creditos.php`, `cuenta.php` y `pagos.php` las está agregando el agente de UI; `seguridad.php` tiene empresa activa y sesiones web.
- **Dominio `Revisiones`** (`app/Dominios/Revisiones`) y `app/Nucleo/Api` (OpenAPI, salud): en construcción por otros agentes, sin commit a la fecha; no se inventarían aquí.

## Resumen

| Dominio | Rutas API | Casos ejecutados Feature / Unit (pasan/total) | Documento |
|---|---|---|---|
| Auditoria | 6 | 12/12 / 0 | docs/auditoria.md |
| Caja | 49 | 75/75 / 10/10 | docs/caja.md |
| Cobranza | 30 | 17/17 / 5/5 | docs/cobranza.md |
| Comunicaciones | 28 | 84/87 / 18/18 | docs/comunicaciones.md |
| Contabilidad | 24 | 72/72 / 18/18 | docs/reglas-contables.md |
| Creditos | 21 | 47/47 / 5/5 | docs/creditos.md |
| Desembolsos | 27 | 41/41 / 5/5 | docs/desembolsos.md |
| Fondeo | 22 | 23/23 / 5/5 | docs/fondeo.md |
| Gastos | 36 | 50/50 / 6/6 | docs/gastos.md |
| Grupos | 15 | 18/18 / 4/4 | docs/grupos.md |
| Impresion | 17 | 29/29 / 10/10 | docs/impresion.md |
| MotorFinanciero | — | 0 / 115/115 | docs/motor-financiero.md |
| Organizacion | 41 (22 declaraciones) | 29/29 / 0 | (sin documento propio) |
| Originacion | 63 | 43/43 / 11/11 | docs/originacion.md |
| Pagos | 32 | 28/28 / 21/21 | docs/pagos.md |
| Personas | 46 | 61/61 / 3/3 | docs/clientes.md |
| Productos | 38 | 81/81 / 10/10 | docs/productos-crediticios.md |
| Reestructuras | 18 | 22/22 / 3/3 | docs/reestructuras.md |
| Reportes (cortes y reportes) | 34 | 27/27 / 5/5 | docs/reportes.md, docs/cortes.md |
| Riesgos | 27 | 44/44 / 5/5 | docs/riesgos.md |
| Rutas | 41 | 52/52 / 4/4 | docs/rutas.md |
| Seguridad | 32 + 6 (`autenticacion.php`) + 9 web | 81/81 / 17/17 | docs/seguridad.md, docs/permisos.md |
| Sincronizacion | 15 | 35/35 / 5/5 | docs/sincronizacion.md |
| Tesoreria | 51 (43 declaraciones) | 51/51 / 23/23 | docs/tesoreria.md |
| Regulatorio | — (pospuesto) | — | — |
| Núcleo (`tests/*/Nucleo`) | — | 43/43 / 10/10 | docs/arquitectura.md |
| Otros (`tests/Feature/Auth`, `Settings`, `DashboardTest`, `ExampleTest`; `tests/Unit/ExampleTest`) | — | Auth 10/10, Settings 9/11 (2 omitidos), Dashboard 1/2, Example 0/1 / 1/1 | — |
| Integral (`tests/Feature/Integral`) | — | 7/12 (5 `todo`) / — | esta página, sección final |

## Detalle por dominio

### Auditoria
- **Hecho**: consulta de la bitácora y de la retención (`BitacoraControlador`, `RetencionControlador`) y los comandos `corelana:auditoria:archivar` y `corelana:retencion:ejecutar`, ambos programados. No tiene tablas propias: usa `bitacoras_auditoria` y `registros_retencion` del Núcleo.
- **Rutas API**: 6.
- **Resultado de ejecución (2026-12-18)**: Feature 12/12 pasan.
- **Limitaciones (doc)**: docs/auditoria.md no tiene sección de pendientes.

### Caja
- **Hecho**: 11 servicios (ciclo de sesiones, continuidad, entregas de efectivo a coordinadora/bóveda, transferencias, diferencias, asignaciones), las acciones `InstalarDenominacionesBase` e `InstalarReglasContablesCaja`, y el comando `corelana:caja:alertar-entregas` (**no programado**).
- **Rutas API**: 49.
- **Resultado de ejecución (2026-12-18)**: Feature 75/75 pasan; Unit 10/10 pasan.
- **Limitaciones (docs/caja.md, "Pendientes conocidos")**:
  - `sesiones_caja.corte_id` todavía no tiene FK.
  - La plantilla `caja.diferencia` usa la cuenta fija 1.1.01.
  - El tercero de un faltante es el usuario, no el colaborador.
  - Las 5 reglas contables propias deben validarse con contabilidad.
  - Remesa/depósito se integran por outbox (`caja.efectivo_resguardado`, `caja.efectivo_depositado`), pero **ningún escucha consume esos eventos**.
  - El documento dice que `rutas.caja_id` lo agregará Rutas. El código ya lo tiene en `2026_01_13_000100` (FK + índice único), así que esa nota está desactualizada.

### Cobranza
- **Hecho**: 13 servicios (gestiones, promesas, convenios, metas/efectividad, tareas de volante, alertas), manejadores offline `gestion` y `promesa_pago`, la sección `cobranza_hoy` del paquete offline, el reporte de efectividad y 5 comandos programados.
- **Rutas API**: 30.
- **Resultado de ejecución (2026-12-18)**: Feature 17/17 pasan; Unit 5/5 pasan.
- **Limitaciones (doc)**: docs/cobranza.md no tiene sección de pendientes. En el código, el traspaso de cartera vive en Créditos (`ServicioCartera`, job `EjecutarTraspasoCartera`).

### Comunicaciones
- **Hecho**: 21 servicios, canales `CanalCorreo`, `CanalInApp`, `CanalPush` y `CanalSms`, recordatorios programables, y escuchas de pago aplicado, bienvenida y alertas de ruta. Comandos `corelana:recordatorios:ejecutar` y `corelana:notificaciones:despachar-pendientes`, ambos programados.
- **Rutas API**: 28.
- **Resultado de ejecución (2026-12-18)**: Feature 84/87 pasan, 3 fallan; Unit 18/18 pasan.
- **Limitaciones**: el documento no tiene sección de pendientes. En el código, `ProveedorSms` usa por defecto `ProveedorSmsBitacora` (`#[Bind]`) y no hay adaptador real enlazado.

### Contabilidad
- **Hecho**: catálogo, periodos, pólizas, `MotorContabilizacion`, reportes y conciliación contable (6 servicios) y la acción `InstalarCatalogoBase`. Los demás dominios contabilizan de forma síncrona a través de sus `Contabilizador*`.
- **Rutas API**: 24.
- **Resultado de ejecución (2026-12-18)**: Feature 72/72 pasan; Unit 18/18 pasan.
- **Limitaciones (docs/reglas-contables.md §12, "Decisiones que requieren validación de un contador")**:
  - Hay 15 decisiones por validar: catálogo base, IVA, moratorios, cartera vencida, comisión por apertura, seguros, castigos, condonaciones, faltantes, apertura automática de periodos, multimoneda, redondeo, cierre anual y reverso entre periodos.
  - Explícitamente: "**Cierre anual** y traspaso de resultados (pendiente de implementar)" y "revaluación cambiaria no implementada".

### Creditos
- **Hecho**: 13 servicios (`ServicioCredito`, `ServicioDevengo`, `ReestructuradorCredito`, `ServicioCartera`, …), jobs `DevengarCreditos` (cola `devengos`) y `EjecutarTraspasoCartera` (cola `operaciones`), escuchas que crean el crédito desde originación, aplican la rotación de rutas y marcan la cartera por baja, y las implementaciones de 4 contratos de otros dominios (`ProveedorCreditos`).
- **Rutas API**: 21.
- **Resultado de ejecución (2026-12-18)**: Feature 47/47 pasan; Unit 5/5 pasan.
- **Limitaciones (docs/creditos.md §10)**:
  - Consumo automático del saldo a favor.
  - Penalización por liquidación.
  - Asignación de fuente de fondeo al activar.
  - Devengo del periodo partido tras un abono a capital.
- **Programación**: `corelana:creditos:devengar` (00:05), `corelana:creditos:aplicar-saldo-a-favor` (00:45) y `corelana:creditos:verificar-integridad` (04:30) ya están en `routes/console.php`. **Pendiente**: la cola `devengos` no tiene worker en `infra/`.

### Desembolsos
- **Hecho**: 13 servicios (solicitudes, ejecución, dispersión, entrega en campo, documentos), la acción `InstalarReglasContablesDesembolsos`, el manejador offline `desembolso_efectivo`, la fuente conciliable, la fuente de corte y la exportación Lendus de Colocación.
- **Rutas API**: 27.
- **Resultado de ejecución (2026-12-18)**: Feature 41/41 pasan; Unit 5/5 pasan.
- **Limitaciones**: docs/desembolsos.md no tiene sección de pendientes. En el código, `ProveedorDispersion` usa `SimuladorDispersion` (`#[Bind]`) y no hay adaptador bancario real.

### Fondeo
- **Hecho**: 4 servicios (fuentes, líneas, disposiciones, asignación de cartera) y la acción `InstalarReglasFondeo`.
- **Rutas API**: 22.
- **Resultado de ejecución (2026-12-18)**: Feature 23/23 pasan; Unit 5/5 pasan.
- **Limitaciones (docs/fondeo.md §6)**:
  - Falta la FK `asignaciones_cartera_fondeo.credito_id → creditos`.
  - La exposición se toma en el momento de asignar, no con el saldo vivo.
  - No hay multimoneda en el pasivo, reverso de pagos de pasivo, comisión por no disposición ni tasa variable.

### Gastos
- **Hecho**: 11 servicios, las acciones `InstalarCatalogoGastosBase` e `InstalarReglasContablesGastos`, y el comando `corelana:gastos:generar-recurrentes` (programado).
- **Rutas API**: 36.
- **Resultado de ejecución (2026-12-18)**: Feature 50/50 pasan; Unit 6/6 pasan.
- **Limitaciones (docs/gastos.md, "Integración pendiente")**: la sección pide el tag en `AppServiceProvider`, la programación en `routes/console.php` y los permisos `gastos.*` en `CatalogoRolesBase`. Las tres cosas **ya están en el código**, así que la sección está desactualizada.

### Grupos
- **Hecho**: `ServicioGrupos` y un servicio más (grupos solidarios, integrantes, ciclos).
- **Rutas API**: 15.
- **Resultado de ejecución (2026-12-18)**: Feature 18/18 pasan; Unit 4/4 pasan.
- **Limitaciones (docs/grupos.md §4)**:
  - Los créditos de ciclo (`ciclos_grupo.credito_grupal_id`, `participaciones_ciclo.credito_id`) todavía no tienen FK a `creditos`.
  - El coordinador es un usuario o colaborador, no un rol comercial de Personas.

### Impresion
- **Hecho**: 7 acciones (crear, editar, publicar, archivar y restaurar plantillas; subir y eliminar recursos), 9 servicios y el proveedor de plantillas para el paquete offline. El motor de render TS está en `resources/js/lib/ticket`.
- **Rutas API**: 17.
- **Resultado de ejecución (2026-12-18)**: Feature 29/29 pasan; Unit 10/10 pasan.
- **Limitaciones**: el documento no tiene sección de pendientes. El estudio visual (`Estudio.vue`) que describe no existe en `resources/js/pages`.

### MotorFinanciero
- **Hecho**: biblioteca de cálculo con 14 servicios (amortización, moratorios, liquidación, calendario hábil). No tiene rutas, tablas ni permisos.
-
- **Resultado de ejecución (2026-12-18)**: Unit 115/115 pasan.
- **Limitaciones (docs/motor-financiero.md §13)**:
  - Una sola tasa de IVA por tabla.
  - El moratorio supone base constante.
  - La liquidación supone que no hay pagos parciales de interés en la cuota en curso.
  - La frecuencia diaria con ajuste a día hábil puede colisionar fechas, y no hay frecuencia "días hábiles".
  - Riesgo de conversión de `float` sin `strict_types`.

### Organizacion
- **Hecho**: 16 acciones (regiones, zonas, sucursales, nodos, tipos de nodo, geocercas, horarios, dispositivos) y 5 servicios.
- **Rutas API**: 41 rutas efectivas (22 declaraciones).
- **Resultado de ejecución (2026-12-18)**: Feature 29/29 pasan.
- **Limitaciones**: no hay documento propio del dominio en `docs/`.

### Originacion
- **Hecho**: 29 acciones que cubren el flujo completo de la solicitud (captura → mesa de control → investigación → evaluación → dictamen → comité → aprobación/contrapropuesta → contrato → firma → lista para desembolso), 15 servicios y el comando `corelana:originacion:expirar` (**no programado**).
- **Rutas API**: 63.
- **Resultado de ejecución (2026-12-18)**: Feature 43/43 pasan; Unit 11/11 pasan.
- **Limitaciones (docs/originacion.md, "Pendientes")**:
  - "`evaluar` no usa Idempotency-Key".
  - El documento dice que la exposición del cliente usa `ConsultaExposicionClienteNula`. El código ya la enlaza a `ExposicionClienteCreditos` en `ProveedorCreditos`, así que esa nota está desactualizada.

### Pagos
- **Hecho**: 14 servicios (pagos, reversos, recibos, importaciones, conciliación, documentos), la acción `InstalarMediosPagoBase`, el manejador offline `pago`, las fuentes de corte, la exportación Lendus de Ingresos Cobranza y los jobs de PDF e importación (cola `pagos`, sin worker en `infra/`).
- **Rutas API**: 32.
- **Resultado de ejecución (2026-12-18)**: Feature 28/28 pasan; Unit 21/21 pasan.
- **Limitaciones (doc)**: docs/pagos.md no tiene sección de pendientes.

### Personas
- **Hecho**: 5 acciones (registrar, fusionar, bloqueos, invitaciones QR, roles), 7 servicios, webhook y sincronización con People (`corelana:people:sincronizar`, programado).
- **Rutas API**: 46.
- **Resultado de ejecución (2026-12-18)**: Feature 61/61 pasan; Unit 3/3 pasan.
- **Limitaciones**: docs/clientes.md no tiene sección de pendientes. En el código, el contrato `SeccionVistaIntegralCliente` no tiene ninguna implementación etiquetada, así que la vista integral del cliente no muestra secciones de otros dominios.

### Productos
- **Hecho**: 15 acciones (productos, versiones, reglas de tasa, conceptos, calendarios, simulación, publicación) y 8 servicios.
- **Rutas API**: 38.
- **Resultado de ejecución (2026-12-18)**: Feature 81/81 pasan; Unit 10/10 pasan.
- **Limitaciones (docs/productos-crediticios.md §9)**:
  - El motor no soporta el cargo inicial prorrateado en cuotas ni conceptos con periodicidad distinta (la publicación los rechaza).
  - `punto_redondeo = por_cuota` no tiene correspondencia en el motor.
  - El revolvente no está habilitado.

### Reestructuras
- **Hecho**: 8 acciones (configurar política, crear, simular, enviar a autorización, autorizar, aplicar, cancelar, instalar reglas) y 8 servicios.
- **Rutas API**: 18.
- **Resultado de ejecución (2026-12-18)**: Feature 22/22 pasan; Unit 3/3 pasan.
- **Limitaciones (docs/reestructuras.md §11)**:
  - Devengo del periodo partido (el mismo pendiente que Créditos).
  - El interés del castigo es una aproximación.
  - No se reestructura si hay pagos adelantados a intereses futuros.

### Reportes (cortes y reportes)
- **Hecho**: 17 servicios, cortes con fuentes y snapshots por etiqueta, reportes asíncronos (job `GenerarReporte`, cola `reportes`), exportación compatible Lendus y 4 comandos programados.
- **Rutas API**: 34.
- **Resultado de ejecución (2026-12-18)**: Feature 27/27 pasan; Unit 5/5 pasan.
- **Limitaciones**: docs/reportes.md y docs/cortes.md no tienen sección de pendientes. En el código, `FuenteEmpleadosLendus` sigue en su implementación nula (`FuenteEmpleadosLendusNula`), así que la exportación Lendus de Empleados no tiene fuente real.

### Riesgos
- **Hecho**: 13 servicios (consultas a buró con adaptadores HTTP y simulador, políticas, alertas, listas de control y coincidencias) y el comando `corelana:riesgos:alertas` (programado).
- **Rutas API**: 27.
- **Resultado de ejecución (2026-12-18)**: Feature 44/44 pasan; Unit 5/5 pasan.
- **Limitaciones (docs/riesgos.md)**:
  - "En los dos adaptadores HTTP, el mapeo de campos está marcado **TODO-verificar** contra la documentación del contrato con cada proveedor."
  - En el código, `FuenteCarteraRiesgo` sigue en `FuenteCarteraRiesgoNula`.

### Rutas
- **Hecho**: 16 servicios (rutas, coberturas de volante, rotaciones, jornadas, rastreo particionado, alertas de geocerca, visitas, evidencias), jobs `EvaluarPuntosJornada` y `EjecutarPlanRotacion`, y el comando `corelana:rutas:particiones` (programado).
- **Rutas API**: 41.
- **Resultado de ejecución (2026-12-18)**: Feature 52/52 pasan; Unit 4/4 pasan.
- **Limitaciones (docs/rutas.md)**: "Los roles base de Seguridad todavía no incluyen estos permisos". El código contradice esto en parte: `CatalogoRolesBase` ya incluye algunos permisos `rutas.*` (jornada, rastreo, visita).

### Seguridad
- **Hecho**: 13 acciones (roles, asignaciones organizacionales, límites, delegaciones, bloqueo, baja y reactivación de usuarios), 9 servicios (`AutorizadorCoreLana`, autorización dual, …) y los comandos `corelana:permisos:sincronizar` y `corelana:sesiones:conciliar` (ninguno de los dos programado).
- **Rutas API**: 32 en `seguridad.php` + 6 en `autenticacion.php`; 9 rutas web.
- **Resultado de ejecución (2026-12-18)**: Feature 81/81 pasan; Unit 17/17 pasan.
- **Limitaciones (docs/seguridad.md, "Pendientes conocidos"; docs/permisos.md, "Pendientes (TODO) de catálogo")**:
  - Restricción por horario en el Autorizador.
  - API de solicitudes de autorización dual.
  - Permiso de lectura de cartera por sucursal para el gestor volante (p. ej. `cobranza.cartera_sucursal.ver`), que no existe en el código.

### Sincronizacion
- **Hecho**: 15 servicios (paquetes versionados e incrementales, recepción y aplicación de operaciones offline, revisiones, folios por dispositivo, bitácora de impresiones), manejadores propios `visita` e `impresion_ticket`, y el comando `corelana:sincronizacion:reprocesar` (programado).
- **Rutas API**: 15.
- **Resultado de ejecución (2026-12-18)**: Feature 35/35 pasan; Unit 5/5 pasan.
- **Limitaciones (docs/sincronizacion.md)**:
  - "`evidencia`… aún no: mientras no exista el manejador, la operación queda `en_revision` con `tipo_desconocido`".
  - La cola `sincronizacion` no tiene worker en `infra/`.

### Tesoreria
- **Hecho**: 22 servicios (bancos, cuentas, cuentas de depósito de clientes, estados de cuenta, conciliación, traslados de fondeo y remesa, proyección de flujo) y la acción `InstalarCatalogoBancos`.
- **Rutas API**: 51 rutas efectivas (43 declaraciones).
- **Resultado de ejecución (2026-12-18)**: Feature 51/51 pasan; Unit 23/23 pasan.
- **Limitaciones**: docs/tesoreria.md no tiene sección de pendientes. En el código, la etiqueta `FuenteFlujoProyectado` no tiene implementaciones de otros dominios: la proyección solo considera los traslados.

### Regulatorio
- **POSPUESTO por el dueño del producto.** No hay código, migraciones (`2026_01_21_*`), rutas ni pruebas.

## Pendientes transversales detectados en el código

1. **Colas sin worker en `infra/`**: `operaciones`, `devengos`, `pagos` y `sincronizacion`. Ver docs/arquitectura.md §6.
2. **Comandos sin programar**: `corelana:caja:alertar-entregas`, `corelana:originacion:expirar`, `corelana:sesiones:conciliar` y `corelana:permisos:sincronizar` (de despliegue).
3. **Eventos sin consumidor**: la mayoría de los eventos outbox no tienen escucha, entre ellos `*.contabilizacion_pendiente`, `reportes.corte_cerrado`, `caja.efectivo_resguardado` y `caja.efectivo_depositado`. Ver docs/arquitectura.md §5.2.
4. **Contratos que siguen en su implementación nula o simulada**: `FuenteEmpleadosLendus`, `FuenteCarteraRiesgo`, `ProveedorSms` (bitácora) y `ProveedorDispersion` (simulador). Además, `SeccionVistaIntegralCliente` y `FuenteFlujoProyectado` no tienen nada etiquetado.
5. **Documentación desactualizada respecto al código**: docs/gastos.md (integración pendiente), docs/caja.md (`rutas.caja_id`), docs/originacion.md (exposición nula), docs/rutas.md (permisos en roles base) y docs/impresion.md (`Estudio.vue`).

## Pruebas integrales (tests/Feature/Integral)

Pruebas de extremo a extremo que usan **solo la API pública** (`/api/v1`, token Sanctum, `Idempotency-Key`), con los resultados esperados calculados a mano en comentarios. Fuera de la API solo se aprovisiona lo que corresponde a la plataforma: la empresa, el catálogo de permisos y roles base, el primer administrador y sus límites (rol protegido). Todo el personal usa los roles BASE sin roles personalizados (ejecutivo, cajero, gestor y volante asignados a su sucursal). Soporte: `Soporte/ClienteApi.php` y `Soporte/escenario.php`.

Ejecución (`DB_DATABASE=corelana_t6 php artisan test tests/Feature/Integral`, después de `migrate:fresh`, 2026-12-18): **10 casos: 10 pasan, 0 `todo`, 0 fallan** (301 aserciones).

| Archivo | Flujo | Estado |
|---|---|---|
| `CicloCreditoIndividualTest` | (a) Originación completa con el ejecutivo de sucursal → contrato ORI26S0001 → fondeo recibido por el cajero (entra a su caja) → desembolso en efectivo (neto 9,650.00) → calendario de 4 cuotas (2,514.44) → cobros en caja, en campo offline y por depósito referenciado (lo registra el tesorero) → saldos por concepto → 6 pólizas cuadradas → corte cerrado con snapshot exacto y agregados por sucursal con uuid y nombre → un pago extemporáneo cae en el corte siguiente → reporte asíncrono `saldos_lendus` | Pasa |
| `CicloCajaTest` | (b) Doble apertura rechazada (409) → desembolso, cobro y gasto (efectivo esperado 12,364.00) → cierre con entrega total a la coordinadora → doble cierre (409) → recepción con faltante de 64.00 → bóveda con 12,300.00 → depósito a banco → **conciliación automática del depósito (1 conciliada, 0 pendientes)** → reapertura con ciclo 2 | Pasa |
| `GestorVolanteTest` | (c) Cobertura autorizada → el volante cobra offline en SU caja → efectividad por persona y por ruta | Pasa |
| `RenovacionTest` | (d) Renovación: la solicitud de desembolso incorpora **sola** la liquidación del anterior (7,508.64) por la política `renovacion_liquidar_con_nuevo`, neto 2,141.36, el anterior queda liquidado, y la relación `renovacion` aparece en el árbol de créditos desde ambos créditos | Pasa |
| `BajaColaboradorTest` | (e) Traspaso de cartera → baja → token 401 y login rechazado → la sesión de caja vacía se cancela; baja con cartera asignada rechazada (409 con mensaje claro) y, confirmada, cartera pendiente de traspaso (con crédito asignado al titular de la ruta); colaborador ligado a usuario y sucursal por API cuya baja propaga a Seguridad y Créditos; sesión con efectivo de un cajero dado de baja retenida en corte hasta que el gerente la cuenta, la entrega y se cierra | Pasa (4 casos) |
| `MultiempresaTest` | (f) Aislamiento entre empresas en 18 lecturas y 7 escrituras, listados, tokens y archivos | Pasa |
| `CeroPerdidaTest` | (g) Lote offline reenviado 3 veces → un solo pago; cobro con caja cerrada sobre crédito liquidado → aplicado con observación, nunca rechazado | Pasa |

### Huecos detectados por las pruebas integrales (todos cerrados el 2026-12-18)

- **G0 (cerrado)**: el rol base `director` publica versiones de producto (`productos.version.publicar`); la segregación (quien solicita no publica) sigue vigente.
- **G1 (cerrado)**: Originación autoriza prospectos, comités y sus sesiones con el ámbito de la sucursal de la unidad (`autorizarEnSucursal`), y los listados (prospectos, solicitudes, contratos, comités) y consultas de catálogo con "en alguna unidad" + filtro por alcance (`autorizarConsulta` / `filtrarPorAlcance`). Un ejecutivo de sucursal ya no recibe 403 y solo ve lo de su sucursal.
- **G2 (cerrado)**: `POST /originacion/solicitudes` responde con el sobre `{data}`.
- **G3 (cerrado)**: el rol base `ejecutivo` tiene `originacion.solicitud.enviar_a_revision`.
- **G4 (cerrado)**: `cajero` y `coordinador_caja` tienen `tesoreria.fondeo.confirmar_recepcion` (y `tesoreria.fondeo.ver`).
- **G5 (cerrado)**: `gerente_sucursal` tiene `desembolsos.solicitud.autorizar` (límite por monto).
- **G6, G9 (cerrados por el líder)**: permisos reales `ejecutar_efectivo`, `registrar_campo`, `simular`, `ejecutar_campo` en los roles base.
- **G7 (cerrado)**: al confirmar un fondeo con destino caja, Tesorería registra en la misma transacción el movimiento `fondeo_entrada` en la sesión abierta de la caja (idempotente por uuid del fondeo; sin póliza de Caja porque la genera `tesoreria.fondeo_recibido`). Sin sesión abierta la recepción responde 409 con un mensaje claro y el fondeo sigue en tránsito.
- **G8 (cerrado)**: `POST /api/v1/caja/reglas-contables/instalar` (permiso `caja.reglas_contables.instalar`, solo administración), comando `corelana:caja:instalar-reglas-contables [--empresa=uuid]` y autoinstalación idempotente en `ContabilizadorCaja` si faltan al contabilizar (ADR 0006: una entrega de cierre nunca se detiene por esto).
- **G10 (cerrado)**: el rol base `tesorero` tiene `pagos.pago.registrar_bancario`.
- **G11 (cerrado)**: `GET /reportes/cortes/{uuid}/agregados?por=sucursal|gestor|producto|bucket` devuelve en `grupo` el uuid público y en `nombre` el nombre para mostrar (los valores `*_id` anteriores se aceptan como alias).
- **G12 (cerrado)**: la bóveda nace sin ciclo diario (`requiere_ciclo_diario=false` salvo que se indique), así que deposita o traslada entregas recibidas en días anteriores.
- **G13 (cerrado)**: `FuenteDepositosCajaConciliables` (tipo `deposito_caja`) expone los depósitos bancarios de cajas y bóvedas (no revertidos) a la conciliación de Tesorería, con índice parcial en `movimientos_caja`.
- **G14 (cerrado)**: sin `gestor`, el titular de la cartera es el titular de la ruta de la solicitud; solo sin ruta se usa el promotor.
- **G15 (cerrado)**: la advertencia `gestor_distinto_encargado_caja` compara con el encargado vigente de `asignaciones_caja` (respaldo: `responsable_usuario_id`).
- **G16 (cerrado)**: al liquidar el crédito anterior desde el desembolso de una renovación de Originación, Reestructuras registra la relación ya liquidada (`registrarRelacionLiquidada`; `relaciones_creditos.solicitud_reestructura_id` ahora admite NULL con único parcial por origen/destino).
- **G17 (cerrado)**: `POST/PATCH personas/colaboradores` aceptan `usuario_uuid` (cuenta interna con acceso a la empresa, una por colaborador) y `sucursal_uuid`; el recurso los devuelve.
- **G18 (cerrado)**: Caja consume `seguridad.usuario_dado_de_baja` (`AtenderSesionesPorBaja`): una sesión sin movimientos ni efectivo se cancela; con efectivo pasa a `en_corte` y entra a la bandeja de revisiones `caja.sesion_por_baja` hasta que el gerente la cuenta, la entrega a la coordinadora y la cierra. Nunca se descarta efectivo.
- **G19 (cerrado)**: la baja de usuario (Seguridad) y la de colaborador (Personas) responden 409 `cartera_pendiente_de_traspaso` con el número de créditos mientras haya cartera asignada; con `dejar_cartera_pendiente=true` proceden y Créditos marca la cartera pendiente de traspaso también ante `seguridad.usuario_dado_de_baja`.
- **G20 (cerrado)**: todas las rutas de Personas con parámetros de entidad usan `whereUuid` (404 en vez de 500).
- **G21 (cerrado)**: con `renovacion_liquidar_con_nuevo=true`, la solicitud de desembolso de una renovación/refinanciamiento incorpora sola el descuento `liquidacion_credito` de los créditos activos de la misma persona y producto; si no cabe o ya se liquida en otra solicitud, queda observación en su historial.
- **G22 (cerrado)**: `POST caja/sesiones/{s}/ingresos` acepta `cuenta_bancaria_uuid` y `referencia`; la cuenta bancaria es el auxiliar de la contrapartida (Bancos 1.1.02).
