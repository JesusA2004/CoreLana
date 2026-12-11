// Catálogo ÚNICO de rutas usadas por las pruebas de carga.
// Ningún escenario escribe rutas a mano: si el backend cambia una ruta, se corrige aquí.
//
// Convenciones del contrato API (routes/api.php, docs/api.md):
//   - Prefijo /api/v1, nombres de ruta api.v1.*; autenticación Sanctum (Bearer).
//   - Identificadores públicos UUID; montos como cadena decimal ("250.00").
//   - Idempotency-Key obligatoria en operaciones financieras.
//   - Paginación por cursor (?cursor=...&por_pagina=...).
//
// Las rutas marcadas con TODO(backend) aún NO existen o no están confirmadas.
// Mientras tengan TODO, un 404 en ese endpoint es un hueco de implementación, no
// un hallazgo de rendimiento (ver docs/pruebas-carga.md, "Endpoints pendientes").

const V1 = '/api/v1';

export const RUTAS = {
    // ---- Autenticación (Sanctum, token por dispositivo) ----
    authToken: `${V1}/auth/token`, // TODO(backend): confirmar (POST usuario/password/nombre_dispositivo -> data.token)
    authYo: `${V1}/auth/yo`, // TODO(backend): confirmar (GET usuario actual + empresa + permisos)
    authCerrar: `${V1}/auth/token`, // TODO(backend): confirmar (DELETE revoca el token actual)

    // ---- Personas / clientes ----
    clientes: `${V1}/clientes`, // TODO(backend): confirmar (GET ?q=&cursor=&por_pagina=)
    cliente: (uuid) => `${V1}/clientes/${uuid}`, // TODO(backend): confirmar

    // ---- Créditos ----
    creditos: `${V1}/creditos`, // TODO(backend): confirmar (GET ?cliente=&estado=&cursor=)
    credito: (uuid) => `${V1}/creditos/${uuid}`, // TODO(backend): confirmar
    creditoSaldos: (uuid) => `${V1}/creditos/${uuid}/saldos`, // TODO(backend): confirmar (saldo exigible/total como cadena)
    creditoCalendario: (uuid) => `${V1}/creditos/${uuid}/calendario`, // TODO(backend): confirmar
    creditoMovimientos: (uuid) => `${V1}/creditos/${uuid}/movimientos`, // TODO(backend): confirmar (cursor)
    creditoPagos: (uuid) => `${V1}/creditos/${uuid}/pagos`, // TODO(backend): confirmar (cursor, ?referencia_prefijo=)

    // ---- Cartera (gestor / sucursal) ----
    cartera: `${V1}/cobranza/cartera`, // TODO(backend): confirmar (cartera asignada al usuario, cursor)
    carteraResumen: `${V1}/cobranza/cartera/resumen`, // TODO(backend): confirmar (totales por bucket de mora)

    // ---- Pagos (financiero, idempotente) ----
    pagos: `${V1}/pagos`, // TODO(backend): confirmar (POST, Idempotency-Key)
    pago: (uuid) => `${V1}/pagos/${uuid}`, // TODO(backend): confirmar

    // ---- Caja (financiero, idempotente) ----
    cajaSesiones: `${V1}/caja/sesiones`, // TODO(backend): confirmar (POST abrir sesión)
    cajaSesionMovimientos: (uuid) => `${V1}/caja/sesiones/${uuid}/movimientos`, // TODO(backend): confirmar
    cajaSesionArqueos: (uuid) => `${V1}/caja/sesiones/${uuid}/arqueos`, // TODO(backend): confirmar
    cajaSesionCerrar: (uuid) => `${V1}/caja/sesiones/${uuid}/cierre`, // TODO(backend): confirmar

    // ---- Desembolsos (proveedor SIMULADO / sandbox únicamente) ----
    desembolsos: `${V1}/desembolsos`, // TODO(backend): confirmar (POST, Idempotency-Key)
    desembolso: (uuid) => `${V1}/desembolsos/${uuid}`, // TODO(backend): confirmar

    // ---- Sincronización móvil (gestor offline) ----
    sincronizacionPaquete: `${V1}/sincronizacion/paquete`, // TODO(backend): confirmar (GET ?desde_version=)
    sincronizacionOperaciones: `${V1}/sincronizacion/operaciones`, // TODO(backend): confirmar (POST lote, Idempotency-Key)

    // ---- Cobranza en campo ----
    visitas: `${V1}/cobranza/visitas`, // TODO(backend): confirmar (POST visita/gestión con evidencia ligera)
    jornadaPuntos: (uuid) => `${V1}/cobranza/jornadas/${uuid}/puntos`, // TODO(backend): confirmar (POST lote GPS)

    // ---- Tableros ----
    tableroCartera: `${V1}/tableros/cartera`, // TODO(backend): confirmar
    tableroCobranza: `${V1}/tableros/cobranza`, // TODO(backend): confirmar
    tableroCaja: `${V1}/tableros/caja`, // TODO(backend): confirmar

    // ---- Reportes / exportaciones (siempre asíncronos, cola "reportes") ----
    reportesSolicitudes: `${V1}/reportes/solicitudes`, // TODO(backend): confirmar (POST -> 202 + uuid)
    reporteSolicitud: (uuid) => `${V1}/reportes/solicitudes/${uuid}`, // TODO(backend): confirmar (estado, progreso, url firmada)
};

// Nombres estables para la etiqueta `name` (agrupa URLs con UUID y evita
// cardinalidad alta en métricas).
export const NOMBRES = {
    credito: 'GET /creditos/{uuid}',
    creditoSaldos: 'GET /creditos/{uuid}/saldos',
    creditoCalendario: 'GET /creditos/{uuid}/calendario',
    creditoMovimientos: 'GET /creditos/{uuid}/movimientos',
    creditoPagos: 'GET /creditos/{uuid}/pagos',
    cliente: 'GET /clientes/{uuid}',
    cajaSesionMovimientos: 'POST /caja/sesiones/{uuid}/movimientos',
    cajaSesionArqueos: 'POST /caja/sesiones/{uuid}/arqueos',
    cajaSesionCerrar: 'POST /caja/sesiones/{uuid}/cierre',
    desembolso: 'GET /desembolsos/{uuid}',
    jornadaPuntos: 'POST /cobranza/jornadas/{uuid}/puntos',
    reporteSolicitud: 'GET /reportes/solicitudes/{uuid}',
    pago: 'GET /pagos/{uuid}',
};
