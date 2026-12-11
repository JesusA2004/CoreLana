# CoreLana — Plan de módulos frontend

> Complementa `docs/diseno-ui.md`. Lista de módulos/páginas por dominio, dependencias de backend
> (descritas genéricamente; los nombres finales los define el equipo backend y se consumen vía Wayfinder),
> prioridad y orden de construcción.
>
> Prioridades: **P0** = primer flujo de punta a punta
> (empresa → sucursal → nodo → caja → cliente → producto → simulación → solicitud → aprobación →
> desembolso → calendario → pago → contabilización → arqueo → cierre → cartera).
> **P1** = operación completa de una financiera. **P2** = madurez / escala. **P3** = deseable.

---

## 1. Convenciones

- **Nombres de dominio en español** (páginas, componentes, composables, tipos): `pages/clientes/Mostrar.vue`,
  `components/credito/TablaAmortizacion.vue`, `useCaja()`, `type Credito`. Términos técnicos genéricos en
  inglés solo si son del framework (`props`, `emit`).
- Páginas Inertia: carpeta por dominio en minúsculas/kebab, archivos en PascalCase con verbos fijos:
  `Indice.vue` (listado), `Mostrar.vue` (detalle), `Crear.vue`, `Editar.vue`; flujos con nombre propio
  (`Simulador.vue`, `Arqueo.vue`).
- **Props tipadas desde backend**: tipos generados (Wayfinder para rutas/acciones; tipos de recursos
  generados desde los Data/Resource de Laravel en `types/generados/`). Prohibido declarar a mano la forma de
  un recurso que viene del servidor.
- Rutas solo vía Wayfinder (`import { mostrar } from '@/actions/...'`), nunca URLs literales.
- **Sin datos falsos estáticos en pantallas terminadas.** Mientras el endpoint no exista, la pantalla
  muestra `EstadoVacio` con la leyenda "Pendiente de backend: <recurso>" y se marca en el tablero de avance.
  Fixtures solo en pruebas.
- Dinero: siempre `string` decimal + `moneda` (ISO 4217) en props; render con `<Monto>`. Fechas ISO 8601;
  fechas de negocio (`fecha_valor`) sin hora.
- Operaciones con efecto financiero: `useAccionUnica()` + header `Idempotency-Key`; formularios con
  `useForm` de Inertia (o vee-validate+zod si hay validación cliente).
- Permisos: el backend comparte `auth.permisos` y `modulos_habilitados`; el frontend oculta, pero el backend
  autoriza. Composable `usePuede('creditos.desembolsar')`.
- Carga diferida: Inertia deferred props para KPIs/tablas pesadas; `WhenVisible` para pestañas.
- Pruebas: Vitest para composables/lib; Playwright para los flujos P0.

## 2. Estructura de carpetas propuesta (`resources/js`)

```
resources/js/
├─ app.ts / ssr.ts
├─ pages/                      # una carpeta por dominio (ver §3)
│  ├─ organizacion/  admin/  clientes/  productos/  simulador/  originacion/  comite/
│  ├─ desembolsos/  caja/  cartera/  cobranza/  geocercas/  reestructuras/  tesoreria/
│  ├─ contabilidad/  riesgos/  reportes/  seguridad/  configuracion/  salud/
│  ├─ inicio/ (dashboards por rol)   auth/   landing/
├─ layouts/
│  ├─ LayoutApp.vue  LayoutCaja.vue  LayoutCobrador.vue  LayoutAuth.vue  LayoutLanding.vue
├─ components/
│  ├─ ui/                      # shadcn-vue generado (no editar salvo tokens)
│  ├─ nucleo/                  # TablaDatos, Monto, CampoMonto, InsigniaEstado, BarraFiltros,
│  │                           # VistasGuardadas, PanelLateral, PaletaComandos, SelectorContexto,
│  │                           # AccionSensible, BotonAccion, EstadoVacio, EstadoError, LineaTiempo,
│  │                           # TarjetaKpi, FlujoAprobacion, Grafica, CampoFecha, TecladoNumerico
│  ├─ mapa/                    # MapaBase, CapaGeocercas, MarcadoresCobradores, SelectorUbicacion
│  ├─ cliente/  credito/  caja/  cobranza/  contabilidad/  tesoreria/  ...  # compuestos de dominio
├─ composables/                # useContexto, usePuede, useAccionUnica, useAtajos, useTabla,
│                              # useVistasGuardadas, useMovimientoReducido, useDensidad, useColaOffline
├─ lib/                        # formato.ts (moneda, fecha, folio), decimal.ts (big.js wrappers),
│                              # iconos.ts, estados.ts (catálogo estado→color/ícono/etiqueta), zod/
├─ types/                      # globales + generados/ (desde backend)
├─ actions/ routes/ wayfinder/ # generados por Wayfinder (no editar)
└─ css/ → resources/css/app.css (tokens @theme)
```

---

## 3. Módulos por dominio

Formato: **Propósito · Usuarios · Pantallas · Componentes · Dependencias backend · Prioridad**.

### 3.1 Núcleo transversal (shell)
- **Propósito**: shell, contexto, búsqueda, notificaciones, preferencias.
- **Usuarios**: todos.
- **Pantallas**: LayoutApp, paleta de comandos, centro de notificaciones (sheet), preferencias de usuario
  (tema, densidad, movimiento reducido, atajos), dashboards por rol (`inicio/`).
- **Componentes**: SelectorContexto, PaletaComandos, BusquedaGlobal, NavModular, TarjetaKpi, Grafica.
- **Backend**: usuario + permisos + módulos habilitados (shared props); árbol de contextos permitidos y
  cambio de contexto; búsqueda global tipada; notificaciones (lista, marcar leídas, tiempo real opcional vía
  Reverb/Echo); KPIs por rol; preferencias de usuario.
- **Prioridad**: **P0** (shell, contexto, preferencias básicas); búsqueda global y dashboards P1.

### 3.2 Organización
- **Propósito**: estructura operativa: empresas, sucursales, nodos (puntos de servicio), cajas, usuarios y asignaciones.
- **Usuarios**: administrador de empresa, gerente de sucursal.
- **Pantallas**: Empresas (índice/mostrar/editar: datos fiscales, moneda base, logo), Sucursales, Nodos
  (con ubicación en mapa), Cajas (alta, asignación de cajero, fondo fijo, estado), Usuarios y roles por contexto, Organigrama (árbol).
- **Componentes**: TablaDatos, formularios, árbol jerárquico, SelectorUbicacion.
- **Backend**: CRUD de empresa/sucursal/nodo/caja; catálogos (estados, municipios, CP SEPOMEX); usuarios,
  roles, permisos y asignación a contextos.
- **Prioridad**: **P0** (empresa, sucursal, nodo, caja, usuario-cajero); organigrama P2.

### 3.3 SaaS / Administración de plataforma
- **Propósito**: operar CoreLana como SaaS multiempresa (tenants).
- **Usuarios**: superadministrador de la plataforma, soporte.
- **Pantallas**: Tenants (alta, plan, módulos habilitados, límites), Planes y facturación, Suplantación
  auditada ("ver como"), Anuncios del sistema, Uso por tenant.
- **Componentes**: TablaDatos, AccionSensible (suspender tenant), TarjetaKpi.
- **Backend**: gestión de tenants, planes/módulos, métricas de uso, impersonation con bitácora.
- **Prioridad**: P1 (alta de tenant y módulos habilitados puede ser seeder en P0).

### 3.4 Clientes
- **Propósito**: expediente único del cliente (persona física/moral) — "cliente integral".
- **Usuarios**: promotor, analista, cajero (consulta), cobrador (consulta), gerente.
- **Pantallas**: Índice (búsqueda por nombre/CURP/RFC/teléfono, vistas guardadas), Alta rápida (mínimos para
  operar) y Alta completa por pasos (identificación, domicilios con mapa, ocupación/ingresos, referencias,
  beneficiarios, PLD/KYC), Mostrar (cliente integral con pestañas), Documentos (carga, vencimiento de INE,
  vista previa), Grupos solidarios (si aplica).
- **Componentes**: FichaCliente, LineaTiempo, SelectorUbicacion, cargador de documentos con progreso,
  validadores CURP/RFC (zod), detector de duplicados en vivo.
- **Backend**: CRUD cliente; validación/duplicados (CURP, RFC, teléfono); domicilios geocodificados;
  documentos (subida firmada, tipos, vigencias); listas PLD/bloqueadas; resumen 360 (créditos, saldos, pagos, gestiones).
- **Prioridad**: **P0** (índice, alta rápida, mostrar básico); alta completa, documentos y PLD P1.

### 3.5 Productos
- **Propósito**: definir productos de crédito.
- **Usuarios**: gerente de producto, administrador.
- **Pantallas**: Índice, Editor de producto por secciones (montos min/máx, plazos, frecuencias, tasa e
  interés ordinario/moratorio, método de cálculo, comisiones, IVA, seguros, garantías requeridas, requisitos
  documentales, reglas de elegibilidad, cuentas contables asociadas), Versionado (historial y vigencia), Vista previa (simulación de prueba).
- **Componentes**: formularios por secciones con navegación lateral, CampoMonto, campo porcentaje, comparador de versiones (diff).
- **Backend**: CRUD de productos versionados; catálogos de métodos de cálculo, frecuencias, comisiones, cuentas contables.
- **Prioridad**: **P0** (un producto simple: monto, plazo, frecuencia, tasa, comisión apertura); avanzado P1.

### 3.6 Simulador
- **Propósito**: cotizar un crédito y generar tabla de amortización.
- **Usuarios**: promotor, analista, cajero, cliente (versión pública en landing, P2).
- **Pantallas**: Simulador (formulario izquierda, resultado derecha: pago periódico, CAT, total a pagar,
  tabla de amortización), Comparar escenarios (hasta 3), Exportar/compartir cotización (PDF).
- **Componentes**: CampoMonto, slider + input sincronizados, TablaAmortizacion, TarjetaKpi, VistaRecibo (cotización).
- **Backend**: endpoint de simulación (el backend calcula todo, incluido CAT); PDF de cotización. El
  frontend solo hace debounce (300 ms) y muestra "Calculando…" sin animar cifras.
- **Prioridad**: **P0**.

### 3.7 Originación (solicitudes)
- **Propósito**: capturar y dar seguimiento a solicitudes de crédito.
- **Usuarios**: promotor, analista de crédito.
- **Pantallas**: Bandeja de solicitudes (kanban por etapa y vista tabla), Nueva solicitud (desde simulación:
  cliente, producto, condiciones, garantías, avales, documentos, capacidad de pago), Mostrar solicitud
  (FlujoAprobacion, checklist documental, análisis, comentarios), Consulta de buró (resultado resumido), Visita de verificación.
- **Componentes**: FlujoAprobacion, checklist, LineaTiempo, kanban (motion-v drag con alternativa de menú), AccionSensible (enviar a comité).
- **Backend**: CRUD solicitud con máquina de estados; checklist documental por producto; análisis/capacidad
  de pago; integración buró (asíncrona, estado pollable); comentarios; asignación de analista.
- **Prioridad**: **P0** (crear desde simulación, enviar a aprobación); buró, visitas, kanban P1.

### 3.8 Comité
- **Propósito**: aprobar/rechazar/condicionar solicitudes según facultades.
- **Usuarios**: comité de crédito, gerente, director.
- **Pantallas**: Bandeja de pendientes por facultad, Expediente de decisión (resumen de riesgo, cliente,
  condiciones, votos), Sesión de comité (orden del día, votación, acta PDF), Historial de resoluciones.
- **Componentes**: FlujoAprobacion, AccionSensible (aprobar con reautenticación), panel de votos, Calendario (sesiones).
- **Backend**: niveles de facultad por monto/producto; votación; resolución con condiciones; generación de acta.
- **Prioridad**: **P0** (aprobación individual por facultad); sesión colegiada y acta P1.

### 3.9 Desembolsos
- **Propósito**: entregar el crédito aprobado (efectivo en caja, transferencia SPEI, cheque).
- **Usuarios**: cajero, tesorero, mesa de control.
- **Pantallas**: Pendientes de desembolso, Desembolsar (validación final, forma de entrega, CLABE validada,
  descuentos de comisiones, firma de contrato), Comprobante/contrato (PDF), Calendario de pagos generado.
- **Componentes**: AccionSensible con idempotencia, CampoMonto (lectura), VistaRecibo, TablaAmortizacion.
- **Backend**: desembolso (idempotente) que genera calendario y póliza; documentos (contrato, pagaré,
  calendario); validación CLABE; dispersión SPEI (estado asíncrono).
- **Prioridad**: **P0** (efectivo en caja + calendario); SPEI P1.

### 3.10 Caja / POS
- **Propósito**: operación de ventanilla.
- **Usuarios**: cajero, supervisor de caja.
- **Pantallas**: Apertura de caja (fondo inicial por denominación), POS de cobro (LayoutCaja), Otros
  movimientos (entradas/salidas autorizadas, dotaciones/traspasos a bóveda), Recibo e impresión/reimpresión,
  Cancelación de pago (con autorización de supervisor), Arqueo (parcial y de cierre), Cierre/corte (diferencias,
  firma), Historial de cortes.
- **Componentes**: TecladoNumerico, CampoMonto, VistaRecibo, tabla de denominaciones, AccionSensible
  (cobrar, cancelar, cerrar), autorización de supervisor en sitio (PIN), atajos F.
- **Backend**: estado de sesión de caja; búsqueda de crédito/cliente con exigible a la fecha; aplicación de
  pago (idempotente, prelación calculada por backend) que devuelve recibo y póliza; movimientos de efectivo;
  arqueo (totales esperados por forma de pago); cierre; impresión (ESC/POS vía agente local o PDF).
- **Prioridad**: **P0** (apertura, cobro, recibo, arqueo, cierre); otros movimientos y cancelación P1.

### 3.11 Cartera
- **Propósito**: visión y gestión del portafolio de créditos.
- **Usuarios**: gerente, analista, dirección, cobranza.
- **Pantallas**: Índice de créditos (vistas: vigentes, vencidos por bucket 1-30/31-60/61-90/>90, liquidados,
  castigados), Mostrar crédito (pestañas descritas en diseño §5.5), Estado de cuenta (PDF), Dashboard de
  cartera (saldo, IMOR, cosechas/vintages, concentración), Liquidación anticipada (cotización), Condonaciones (con flujo de aprobación).
- **Componentes**: TablaDatos con totales, InsigniaEstado de bucket, Grafica (cosechas, heatmap), TarjetaKpi, LineaTiempo.
- **Backend**: listado paginado con filtros y totales del servidor; detalle de crédito (saldos por concepto,
  movimientos, pólizas); estado de cuenta; KPIs de cartera; cotización de liquidación.
- **Prioridad**: **P0** (índice y detalle de crédito con saldo y calendario); dashboards y condonaciones P1.

### 3.12 Cobranza (web + móvil)
- **Propósito**: recuperación: asignación, rutas, gestiones, promesas, cobro en campo.
- **Usuarios**: cobrador de campo (móvil), supervisor de cobranza, gestor telefónico.
- **Pantallas (web)**: Bandeja de cobranza por etapa (preventiva, temprana, tardía, extrajudicial),
  Asignación de cartera a cobradores (manual/por reglas/por geocerca), Agenda (Calendario), Promesas de pago y
  su cumplimiento, Monitoreo de cobradores (mapa en vivo), Productividad.
- **Pantallas (móvil, LayoutCobrador)**: Ruta de hoy, Detalle de visita, Registrar gestión (resultado,
  promesa, foto, ubicación), Cobrar en campo (recibo digital/impresora BT), Sincronización, Corte del cobrador.
- **Componentes**: tarjetas de visita, bottom sheet, TecladoNumerico, MapaBase + RutaVisita, cola offline,
  indicador de geocerca, Calendario (Schedule-X).
- **Backend**: cartera asignada por cobrador con exigibles; registro de gestiones/promesas; cobro en campo
  idempotente con ubicación y evidencia; sincronización por lotes con resolución de conflictos; posiciones GPS;
  reglas de asignación; corte de cobrador (entrega de efectivo a caja).
- **Prioridad**: P1 (es el primer gran bloque post-P0); monitoreo en vivo y productividad P2.

### 3.13 Geocercas / Mapa
- **Propósito**: zonas operativas, validación de ubicación de gestiones, visualización territorial.
- **Usuarios**: supervisor de cobranza, gerente de sucursal, administrador.
- **Pantallas**: Editor de geocercas (dibujar, importar GeoJSON/KML, asignar a sucursal/cobrador), Mapa
  operativo (clientes, créditos por bucket, nodos, cobradores; capas conmutables), Alertas de geocerca (gestiones fuera de zona).
- **Componentes**: MapaBase, CapaGeocercas (terra-draw), MarcadoresCobradores (cluster), lista sincronizada accesible.
- **Backend**: CRUD de geocercas (GeoJSON); capas de puntos (clientes/créditos agregados por zona, paginados
  o en tiles vectoriales); validación punto-en-polígono autoritativa; eventos de entrada/salida.
- **Prioridad**: P1 (editor y validación); mapa operativo P2.

### 3.14 Reestructuras
- **Propósito**: renegociar créditos (reestructura, renovación, refinanciamiento, prórroga).
- **Usuarios**: analista, gerente, comité.
- **Pantallas**: Solicitud de reestructura (crédito origen, nuevas condiciones, simulación comparativa antes/después), Aprobación (reusa Comité), Formalización (nuevo calendario, póliza), Historial por crédito.
- **Componentes**: comparador antes/después (dos TablaAmortizacion lado a lado), FlujoAprobacion, AccionSensible.
- **Backend**: simulación de reestructura; flujo de aprobación; aplicación con trazabilidad al crédito original.
- **Prioridad**: P2.

### 3.15 Tesorería
- **Propósito**: liquidez, bancos, bóvedas y fondeo.
- **Usuarios**: tesorero, contador, dirección.
- **Pantallas**: Posición de efectivo (bóvedas, cajas, bancos), Cuentas bancarias, Movimientos bancarios y
  conciliación (importar estado de cuenta, match automático/manual), Traspasos entre bóvedas/sucursales/bancos,
  Dispersión SPEI (lotes de desembolsos), Fondeadores y pasivos (calendario de pagos a fondeadores), Flujo de efectivo proyectado.
- **Componentes**: TablaDatos, conciliador de dos columnas (drag o selección con teclado), AccionSensible, Grafica, Calendario.
- **Backend**: saldos por ubicación; cuentas bancarias; importación y conciliación; traspasos con autorización;
  lotes SPEI con estados; fondeo; proyección.
- **Prioridad**: P1 (posición de efectivo y traspasos caja↔bóveda); conciliación y SPEI P1-tardío; fondeo P2.

### 3.16 Contabilidad
- **Propósito**: partida doble, pólizas automáticas y manuales, estados financieros.
- **Usuarios**: contador, auditor.
- **Pantallas**: Catálogo de cuentas (árbol, agrupador SAT), Pólizas (índice, detalle con cargo/abono y
  documento origen enlazado), Póliza manual (captura con validación de cuadre en vivo informativa), Reglas de
  contabilización por evento (vista/edición), Periodos (apertura/cierre), Balanza de comprobación, Libro mayor y
  auxiliares, Estados financieros (balance, resultados), Contabilidad electrónica SAT (XML catálogo, balanza, pólizas).
- **Componentes**: TablaDatos con columnas Cargo/Abono y totales del servidor, árbol de cuentas, códigos en
  Plex Mono, InsigniaEstado (póliza cuadrada/descuadrada, revertida), LineaTiempo.
- **Backend**: catálogo; pólizas (consulta, captura manual, reversa); reglas contables; periodos; reportes
  (balanza, mayor, estados) y exportación XML SAT.
- **Prioridad**: **P0** (consulta de pólizas generadas por desembolso/pago/arqueo + catálogo en lectura);
  captura manual, balanza y estados P1; XML SAT P2.

### 3.17 Riesgos
- **Propósito**: medir y controlar riesgo de crédito y PLD.
- **Usuarios**: oficial de riesgos, oficial de cumplimiento, dirección.
- **Pantallas**: Dashboard de riesgo (IMOR, ICOR, cosechas, matrices de transición), Estimación preventiva
  (reservas por metodología), Concentración (por cliente, sector, zona), Límites y alertas, PLD (operaciones
  inusuales/relevantes, listas, reportes).
- **Componentes**: Grafica (heatmap, matrices, cosechas), TarjetaKpi, TablaDatos.
- **Backend**: cálculos de reservas y métricas (batch), alertas PLD, reportes regulatorios.
- **Prioridad**: P2 (PLD básico de listas en alta de cliente es P1).

### 3.18 Reportes
- **Propósito**: reportes operativos, regulatorios y exportables.
- **Usuarios**: todos los roles con permiso.
- **Pantallas**: Catálogo de reportes (por dominio, favoritos), Ejecutor (parámetros + vista previa +
  exportación asíncrona), Mis exportaciones (estado, descarga), Programados (envío periódico).
- **Componentes**: formulario de parámetros genérico (desde metadatos), TablaDatos, notificación de exportación lista.
- **Backend**: registro de reportes con metadatos de parámetros; ejecución asíncrona (cola) y archivos; programación.
- **Prioridad**: P1 (cartera, pagos del día, cortes); programados P2.

### 3.19 Seguridad / Bitácora
- **Propósito**: control de acceso y auditoría.
- **Usuarios**: administrador, auditor, oficial de cumplimiento.
- **Pantallas**: Roles y permisos (matriz), Usuarios (estado, 2FA, sesiones activas, revocar), Políticas
  (contraseñas, horarios, IP, reautenticación para acciones sensibles), Bitácora (búsqueda por actor, entidad,
  acción, rango; diff de cambios), Accesos (inicios de sesión, fallidos).
- **Componentes**: matriz de permisos con teclado, LineaTiempo, TablaDatos, visor de diff.
- **Backend**: RBAC por contexto; sesiones; 2FA; bitácora inmutable consultable; políticas.
- **Prioridad**: **P0** (login, 2FA ya en starter, roles básicos); bitácora y políticas P1.

### 3.20 Configuración
- **Propósito**: parámetros de la empresa.
- **Usuarios**: administrador de empresa.
- **Pantallas**: Generales (moneda base, zona horaria, días inhábiles/calendario de feriados), Monedas y tipos de
  cambio, Folios y series, Plantillas de documentos (contrato, recibo, estado de cuenta), Impresoras/recibos,
  Notificaciones al cliente (SMS/WhatsApp/correo), Integraciones (buró, SPEI, PAC), Catálogos.
- **Componentes**: formularios por sección, editor de plantilla con vista previa (VistaRecibo).
- **Backend**: parámetros por empresa; catálogos; plantillas; credenciales de integraciones (nunca devueltas al cliente en claro).
- **Prioridad**: P1 (días inhábiles y folios mínimos como seeders en P0).

### 3.21 Salud del sistema
- **Propósito**: visibilidad operativa técnica.
- **Usuarios**: soporte, superadministrador.
- **Pantallas**: Estado (colas, jobs fallidos, programador, almacenamiento, integraciones), Procesos de fin de
  día (devengo de intereses, actualización de buckets) con su estado y reintento, Versiones y migraciones.
- **Componentes**: TarjetaKpi, InsigniaEstado, TablaDatos, AccionSensible (reintentar job).
- **Backend**: endpoints de health y métricas; listado de jobs; procesos batch con estado.
- **Prioridad**: P1 (monitor de procesos de fin de día es necesario para cartera confiable); resto P2.

### 3.22 Landing comercial
- **Propósito**: presentar CoreLana y captar prospectos (demo).
- **Usuarios**: visitantes, prospectos.
- **Pantallas**: Inicio (propuesta de valor, módulos, seguridad, para quién), Módulos, Precios/planes, Solicitar demo,
  Simulador público (opcional, P2), Aviso de privacidad/términos.
- **Componentes**: LayoutLanding (tipografía Instrument Serif en titulares), motion-v para reveals (respetando
  movimiento reducido), formularios con zod.
- **Backend**: formulario de contacto/demo; planes públicos.
- **Prioridad**: P2 (no bloquea operación); página simple de inicio/login P0.

---

## 4. Resumen de prioridades

| Prioridad | Módulos / pantallas |
|---|---|
| **P0** | Shell + contexto + preferencias · Organización (empresa, sucursal, nodo, caja, usuarios) · Seguridad básica · Clientes (índice, alta rápida, detalle) · Productos (simple) · Simulador · Originación (crear y enviar) · Comité (aprobación individual) · Desembolso en efectivo + calendario · Caja/POS (apertura, cobro, recibo, arqueo, cierre) · Contabilidad (pólizas en lectura, catálogo) · Cartera (índice y detalle de crédito) |
| **P1** | Búsqueda global, dashboards por rol, SaaS admin, cliente completo + documentos + PLD listas, producto avanzado, buró, comité colegiado, SPEI, otros movimientos/cancelaciones de caja, dashboards de cartera, **Cobranza web+móvil**, geocercas, tesorería básica y conciliación, contabilidad manual y estados, reportes, bitácora, configuración, salud (fin de día) |
| **P2** | Reestructuras, riesgos, fondeo, monitoreo en vivo, XML SAT, programación de reportes, landing completa, simulador público |
| **P3** | Personalización avanzada de dashboards, temas por tenant (solo acento), modo kiosco |

## 5. Orden de construcción recomendado

0. **Fundaciones (sin pantallas de negocio)**: tokens en `app.css` (paleta, tipografía autoalojada, densidad,
   movimiento), LayoutApp con sidebar petróleo + topbar, `lib/formato.ts`, `lib/estados.ts`, `Monto`,
   `CampoMonto`, `InsigniaEstado`, `BotonAccion`/`useAccionUnica`, `AccionSensible`, `EstadoVacio/Error`,
   esqueletos, `TablaDatos` (server-side) + `BarraFiltros`, `PanelLateral`, `useAtajos`, `SelectorContexto`.
   Página interna "catálogo de componentes" (solo entorno local) para revisar ambos temas y densidades.
1. **Organización**: empresas → sucursales → nodos → cajas → usuarios/roles (valida TablaDatos y formularios).
2. **Clientes**: índice, alta rápida, detalle básico.
3. **Productos** (simple) → **Simulador** (TablaAmortizacion).
4. **Originación** (desde simulación) → **Comité** (aprobación) → **Desembolso** en efectivo + calendario.
5. **Caja/POS**: LayoutCaja, apertura, cobro, recibo, arqueo, cierre (prueba de teclado completa).
6. **Contabilidad** (pólizas en lectura enlazadas desde desembolso/pago/arqueo).
7. **Cartera**: índice por buckets y detalle de crédito → **cierre del flujo P0 con prueba Playwright de punta a punta**.
8. P1 en este orden: búsqueda global + dashboards → cobranza web → PWA cobrador + geocercas → tesorería →
   contabilidad manual/estados → reportes → bitácora/políticas → configuración → salud → SaaS admin.
9. P2/P3 según demanda comercial.

Criterio de "pantalla terminada": datos reales del backend, tipos generados, estados vacío/carga/error,
modo oscuro y compacto revisados, navegable solo con teclado, sin violaciones axe, y sin datos estáticos.
