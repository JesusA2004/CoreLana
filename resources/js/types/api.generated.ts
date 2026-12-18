/* eslint-disable */
// ARCHIVO GENERADO — no editar. Fuente: docs/api/openapi.json
// Regenerar: php artisan corelana:api:openapi && php artisan corelana:api:tipos

/** Monto o tasa como cadena decimal ("1500.50", "0.600000000000"). Nunca number. */
export type Decimal = string;
/** Identificador público (UUIDv7). Nunca se exponen ids internos. */
export type Uuid = string;

/** Recurso único: `{ data: T }`. */
export interface Sobre<T> {
    data: T;
}

/** Metadatos estándar de paginación por cursor (`?cursor=<meta.siguiente>`). */
export interface MetaCursor {
    siguiente: string | null;
    anterior: string | null;
    por_pagina: number;
    hay_mas: boolean;
    /** Alias heredado en algunos listados. */
    siguiente_cursor?: string | null;
    [extra: string]: unknown;
}

/** Listado paginado por cursor: `{ data: T[], meta: MetaCursor }` (+ `siguiente` heredado en la raíz). */
export interface PaginaCursor<T> {
    data: T[];
    meta: MetaCursor;
    siguiente?: string | null;
}

export type ErrorApi = {
    error: {
        codigo: string;
        detalles?: Record<string, unknown> | null;
        id_correlacion?: string;
        mensaje: string;
    };
};

/** Listar — auditoria bitacora — GET /api/v1/auditoria/bitacora (permiso auditoria.bitacora.ver) */
export interface AuditoriaBitacoraIndexConsulta {
    accion?: string | null;
    correlacion?: string | null;
    cursor?: string | null;
    desde: string;
    entidad_tipo?: string | null;
    entidad_uuid?: Uuid | null;
    hasta: string;
    ip?: string | null;
    por_pagina?: number | null;
    usuario?: Uuid | null;
}

/** Ver — auditoria bitacora — GET /api/v1/auditoria/bitacora/{referencia} (permiso auditoria.bitacora.ver_detalle) */
export interface AuditoriaBitacoraShowRuta {
    referencia: string;
}

/** Historial — auditoria entidades — GET /api/v1/auditoria/entidades/{tipo}/{uuid} (permiso auditoria.bitacora.ver) */
export interface AuditoriaEntidadesHistorialRuta {
    tipo: string;
    uuid: string;
}
/** Historial — auditoria entidades — GET /api/v1/auditoria/entidades/{tipo}/{uuid} (permiso auditoria.bitacora.ver) */
export interface AuditoriaEntidadesHistorialConsulta {
    accion?: string | null;
    cursor?: string | null;
    desde?: string | null;
    hasta?: string | null;
    por_pagina?: number | null;
}

/** Registros — auditoria retencion — GET /api/v1/auditoria/retencion/registros (permiso plataforma.retencion.ver) */
export interface AuditoriaRetencionRegistrosConsulta {
    por_pagina?: number | null;
    tabla?: string | null;
}

/** Simular — auditoria retencion — POST /api/v1/auditoria/retencion/simular (permiso plataforma.retencion.simular) */
export interface AuditoriaRetencionSimularCuerpo {
    tabla?: string | null;
}

/** Listar — autenticacion sesiones — GET /api/v1/autenticacion/sesiones (permiso seguridad.sesion.ver_propias) */
export interface AutenticacionSesionesListarConsulta {
    /** Condicional: sometimes */
    cursor?: string | null;
    /** Condicional: sometimes */
    estado?: 'activas' | 'cerradas' | 'activa' | 'cerrada' | 'revocada' | 'expirada' | null;
    /** Condicional: sometimes */
    por_pagina?: number;
}

/** Revocar — autenticacion sesiones — DELETE /api/v1/autenticacion/sesiones/{sesion} (permiso seguridad.sesion.cerrar_propias) */
export interface AutenticacionSesionesRevocarRuta {
    sesion: Uuid;
}

/** Cambiar empresa — autenticacion token — POST /api/v1/autenticacion/token/empresa */
export interface AutenticacionTokenCambiarEmpresaCuerpo {
    empresa: Uuid;
}

/** Emitir — autenticacion token — POST /api/v1/autenticacion/token */
export interface AutenticacionTokenEmitirCuerpo {
    contrasena: string;
    correo: string;
    dispositivo: {
        identificador: string;
        modelo?: string | null;
        nombre?: string | null;
        plataforma: 'android' | 'ios' | 'web' | 'otro';
        version_app?: string | null;
    };
    empresa?: Uuid | null;
}

/** Busqueda — GET /api/v1/busqueda */
export interface BusquedaConsulta {
    q: string;
}

/** Finalizar — caja asignaciones — POST /api/v1/caja/asignaciones/{asignacion}/finalizar (permiso caja.asignacion.gestionar) */
export interface CajaAsignacionesFinalizarRuta {
    asignacion: Uuid;
}
/** Finalizar — caja asignaciones — POST /api/v1/caja/asignaciones/{asignacion}/finalizar (permiso caja.asignacion.gestionar) */
export interface CajaAsignacionesFinalizarCuerpo {
    motivo: string;
}

/** Listar — caja asignaciones — GET /api/v1/caja/cajas/{caja}/asignaciones (permiso caja.asignacion.ver) */
export interface CajaAsignacionesIndexRuta {
    caja: Uuid;
}

/** Crear — caja asignaciones — POST /api/v1/caja/cajas/{caja}/asignaciones (permiso caja.asignacion.gestionar) */
export interface CajaAsignacionesStoreRuta {
    caja: Uuid;
}
/** Crear — caja asignaciones — POST /api/v1/caja/cajas/{caja}/asignaciones (permiso caja.asignacion.gestionar) */
export interface CajaAsignacionesStoreCuerpo {
    motivo: string;
    rol: 'encargado' | 'suplente';
    usuario_uuid: Uuid;
}

/** Coordinadoras — caja cajas — GET /api/v1/caja/cajas/{caja}/coordinadoras (permiso caja.sesion.cerrar) */
export interface CajaCajasCoordinadorasRuta {
    caja: Uuid;
}

/** Dispositivos — caja cajas — PUT /api/v1/caja/cajas/{caja}/dispositivos (permiso caja.caja.gestionar_dispositivos) */
export interface CajaCajasDispositivosRuta {
    caja: Uuid;
}
/** Dispositivos — caja cajas — PUT /api/v1/caja/cajas/{caja}/dispositivos (permiso caja.caja.gestionar_dispositivos) */
export interface CajaCajasDispositivosCuerpo {
    /** Condicional: present */
    dispositivos: Uuid[];
}

/** Estado — caja cajas — POST /api/v1/caja/cajas/{caja}/estado (permiso caja.caja.cambiar_estado) */
export interface CajaCajasEstadoRuta {
    caja: Uuid;
}
/** Estado — caja cajas — POST /api/v1/caja/cajas/{caja}/estado (permiso caja.caja.cambiar_estado) */
export interface CajaCajasEstadoCuerpo {
    estado: 'activa' | 'suspendida' | 'inactiva';
    motivo: string;
}

/** Listar — caja cajas — GET /api/v1/caja/cajas (permiso caja.caja.ver) */
export interface CajaCajasIndexConsulta {
    estado?: 'activa' | 'suspendida' | 'inactiva' | null;
    sucursal_uuid?: Uuid | null;
    tipo?: 'sucursal' | 'nodo_fijo' | 'movil' | 'gestor' | 'tesoreria' | 'principal' | 'auxiliar' | 'boveda' | null;
}

/** Ver — caja cajas — GET /api/v1/caja/cajas/{caja} (permiso caja.caja.ver) */
export interface CajaCajasShowRuta {
    caja: Uuid;
}

/** Actualizar — caja cajas — PATCH /api/v1/caja/cajas/{caja} (permiso caja.boveda.editar) */
export interface CajaCajasUpdateRuta {
    caja: Uuid;
}

/** Pdf — caja comprobantes — GET /api/v1/caja/comprobantes/{comprobante}/pdf (permiso caja.comprobante.ver) */
export interface CajaComprobantesPdfRuta {
    comprobante: Uuid;
}

/** Reimprimir — caja comprobantes — POST /api/v1/caja/comprobantes/{comprobante}/reimprimir (permiso caja.comprobante.reimprimir) */
export interface CajaComprobantesReimprimirRuta {
    comprobante: Uuid;
}
/** Reimprimir — caja comprobantes — POST /api/v1/caja/comprobantes/{comprobante}/reimprimir (permiso caja.comprobante.reimprimir) */
export interface CajaComprobantesReimprimirCuerpo {
    formato?: 'json' | 'pdf' | null;
    motivo: string;
}

/** Ver — caja comprobantes — GET /api/v1/caja/comprobantes/{comprobante} (permiso caja.comprobante.ver) */
export interface CajaComprobantesShowRuta {
    comprobante: Uuid;
}

/** Listar — caja denominaciones — GET /api/v1/caja/denominaciones (permiso caja.denominacion.ver) */
export interface CajaDenominacionesIndexConsulta {
    caja_uuid?: Uuid | null;
    moneda?: string | null;
}

/** Instalar — caja denominaciones — POST /api/v1/caja/denominaciones/instalar-base (permiso caja.denominacion.gestionar) */
export interface CajaDenominacionesInstalarCuerpo {
    moneda?: 'MXN' | null;
}

/** Autorizar — caja diferencias — POST /api/v1/caja/diferencias/{diferencia}/autorizar (permiso caja.diferencia.autorizar) */
export interface CajaDiferenciasAutorizarRuta {
    diferencia: Uuid;
}
/** Autorizar — caja diferencias — POST /api/v1/caja/diferencias/{diferencia}/autorizar (permiso caja.diferencia.autorizar) */
export interface CajaDiferenciasAutorizarCuerpo {
    comentario?: string | null;
}

/** Listar — caja diferencias — GET /api/v1/caja/diferencias (permiso caja.diferencia.ver) */
export interface CajaDiferenciasIndexConsulta {
    caja_uuid?: Uuid | null;
    estado?: 'registrada' | 'justificada' | 'autorizada' | 'contabilizada' | null;
}

/** Justificar — caja diferencias — POST /api/v1/caja/diferencias/{diferencia}/justificar (permiso caja.diferencia.justificar) */
export interface CajaDiferenciasJustificarRuta {
    diferencia: Uuid;
}
/** Justificar — caja diferencias — POST /api/v1/caja/diferencias/{diferencia}/justificar (permiso caja.diferencia.justificar) */
export interface CajaDiferenciasJustificarCuerpo {
    justificacion: string;
}

/** Depositar — caja entregas — POST /api/v1/caja/entregas/{entrega}/depositar (permiso caja.resguardo.destinar) */
export interface CajaEntregasDepositarRuta {
    entrega: Uuid;
}
/** Depositar — caja entregas — POST /api/v1/caja/entregas/{entrega}/depositar (permiso caja.resguardo.destinar) */
export interface CajaEntregasDepositarCuerpo {
    cuenta_bancaria_uuid: Uuid;
    cuenta_contrapartida: string;
    referencia?: string | null;
}

/** Exportar — caja entregas — GET /api/v1/caja/entregas/exportar (permiso caja.entrega.exportar) */
export interface CajaEntregasExportarConsulta {
    desde: string;
    hasta: string;
}

/** Listar — caja entregas — GET /api/v1/caja/entregas (permiso caja.entrega.ver) */
export interface CajaEntregasIndexConsulta {
    cursor?: string | null;
    estado?: 'pendiente_recepcion' | 'recibida' | 'rechazada' | null;
    por_pagina?: number | null;
    todas?: boolean | null;
}

/** Pdf — caja entregas — GET /api/v1/caja/entregas/{entrega}/pdf (permiso caja.entrega.ver) */
export interface CajaEntregasPdfRuta {
    entrega: Uuid;
}

/** Rechazar — caja entregas — POST /api/v1/caja/entregas/{entrega}/rechazar (permiso caja.entrega.rechazar) */
export interface CajaEntregasRechazarRuta {
    entrega: Uuid;
}
/** Rechazar — caja entregas — POST /api/v1/caja/entregas/{entrega}/rechazar (permiso caja.entrega.rechazar) */
export interface CajaEntregasRechazarCuerpo {
    motivo: string;
}

/** Recibir — caja entregas — POST /api/v1/caja/entregas/{entrega}/recibir (permiso caja.entrega.recibir) */
export interface CajaEntregasRecibirRuta {
    entrega: Uuid;
}

/** Ver — caja entregas — GET /api/v1/caja/entregas/{entrega} (permiso caja.entrega.ver) */
export interface CajaEntregasShowRuta {
    entrega: Uuid;
}

/** Trasladar — caja entregas — POST /api/v1/caja/entregas/{entrega}/trasladar (permiso caja.resguardo.destinar) */
export interface CajaEntregasTrasladarRuta {
    entrega: Uuid;
}
/** Trasladar — caja entregas — POST /api/v1/caja/entregas/{entrega}/trasladar (permiso caja.resguardo.destinar) */
export interface CajaEntregasTrasladarCuerpo {
    caja_destino_uuid: Uuid;
}

/** Reversar — caja movimientos — POST /api/v1/caja/movimientos/{movimiento}/reversar (permiso caja.movimiento.reversar) */
export interface CajaMovimientosReversarRuta {
    movimiento: Uuid;
}
/** Reversar — caja movimientos — POST /api/v1/caja/movimientos/{movimiento}/reversar (permiso caja.movimiento.reversar) */
export interface CajaMovimientosReversarCuerpo {
    motivo: string;
}

/** Abrir — caja sesiones — POST /api/v1/caja/cajas/{caja}/sesiones (permiso caja.sesion.abrir) */
export interface CajaSesionesAbrirRuta {
    caja: Uuid;
}

/** Arqueos — caja sesiones — POST /api/v1/caja/sesiones/{sesion}/arqueos (permiso caja.arqueo.registrar) */
export interface CajaSesionesArqueosRuta {
    sesion: Uuid;
}

/** Cancelar — caja sesiones — POST /api/v1/caja/sesiones/{sesion}/cancelar (permiso caja.sesion.cancelar) */
export interface CajaSesionesCancelarRuta {
    sesion: Uuid;
}
/** Cancelar — caja sesiones — POST /api/v1/caja/sesiones/{sesion}/cancelar (permiso caja.sesion.cancelar) */
export interface CajaSesionesCancelarCuerpo {
    motivo: string;
}

/** Cerrar — caja sesiones — POST /api/v1/caja/sesiones/{sesion}/cerrar (permiso caja.sesion.cerrar) */
export interface CajaSesionesCerrarRuta {
    sesion: Uuid;
}

/** Comprobantes — caja sesiones — GET /api/v1/caja/sesiones/{sesion}/comprobantes (permiso caja.comprobante.ver) */
export interface CajaSesionesComprobantesRuta {
    sesion: Uuid;
}

/** Cortes parciales — caja sesiones — POST /api/v1/caja/sesiones/{sesion}/cortes-parciales (permiso caja.corte.registrar) */
export interface CajaSesionesCortesParcialesRuta {
    sesion: Uuid;
}

/** Diferencias — caja sesiones — POST /api/v1/caja/sesiones/{sesion}/diferencias (permiso caja.diferencia.registrar) */
export interface CajaSesionesDiferenciasRuta {
    sesion: Uuid;
}
/** Diferencias — caja sesiones — POST /api/v1/caja/sesiones/{sesion}/diferencias (permiso caja.diferencia.registrar) */
export interface CajaSesionesDiferenciasCuerpo {
    arqueo_uuid: Uuid;
}

/** Egresos — caja sesiones — POST /api/v1/caja/sesiones/{sesion}/egresos (permiso caja.deposito.registrar) */
export interface CajaSesionesEgresosRuta {
    sesion: Uuid;
}
/** Egresos — caja sesiones — POST /api/v1/caja/sesiones/{sesion}/egresos (permiso caja.deposito.registrar) */
export interface CajaSesionesEgresosCuerpo {
    concepto: string;
    /** Condicional: required_if:tipo,deposito_bancario */
    cuenta_bancaria_uuid?: Uuid | null;
    cuenta_contrapartida: string;
    monto: Decimal;
    referencia?: string | null;
    tipo: 'egreso_autorizado' | 'retiro_autorizado' | 'deposito_bancario';
}

/** Entregas — caja sesiones — POST /api/v1/caja/sesiones/{sesion}/entregas (permiso caja.entrega.registrar) */
export interface CajaSesionesEntregasRuta {
    sesion: Uuid;
}

/** Listar — caja sesiones — GET /api/v1/caja/sesiones (permiso caja.historial.ver) */
export interface CajaSesionesIndexConsulta {
    caja_uuid?: Uuid | null;
    desde?: string | null;
    estado?: 'abierta' | 'en_corte' | 'pendiente_entrega' | 'cerrada' | 'cancelada' | null;
    hasta?: string | null;
    por_pagina?: number | null;
}

/** Ingresos — caja sesiones — POST /api/v1/caja/sesiones/{sesion}/ingresos (permiso caja.ingreso.registrar) */
export interface CajaSesionesIngresosRuta {
    sesion: Uuid;
}
/** Ingresos — caja sesiones — POST /api/v1/caja/sesiones/{sesion}/ingresos (permiso caja.ingreso.registrar) */
export interface CajaSesionesIngresosCuerpo {
    concepto: string;
    cuenta_bancaria_uuid?: Uuid | null;
    cuenta_contrapartida: string;
    fecha_valor?: string | null;
    /** Condicional: sometimes */
    medio?: 'efectivo' | 'tarjeta' | 'transferencia' | 'cheque' | 'deposito' | 'vale' | 'otro';
    monto: Decimal;
    referencia?: string | null;
}

/** Iniciar corte — caja sesiones — POST /api/v1/caja/sesiones/{sesion}/iniciar-corte (permiso caja.sesion.iniciar_corte) */
export interface CajaSesionesIniciarCorteRuta {
    sesion: Uuid;
}

/** Movimientos — caja sesiones — GET /api/v1/caja/sesiones/{sesion}/movimientos (permiso caja.movimiento.ver) */
export interface CajaSesionesMovimientosRuta {
    sesion: Uuid;
}

/** Reanudar — caja sesiones — POST /api/v1/caja/sesiones/{sesion}/reanudar (permiso caja.sesion.iniciar_corte) */
export interface CajaSesionesReanudarRuta {
    sesion: Uuid;
}

/** Ver — caja sesiones — GET /api/v1/caja/sesiones/{sesion} (permiso caja.sesion.ver) */
export interface CajaSesionesShowRuta {
    sesion: Uuid;
}

/** Transferencias — caja sesiones — POST /api/v1/caja/sesiones/{sesion}/transferencias (permiso caja.transferencia.enviar) */
export interface CajaSesionesTransferenciasRuta {
    sesion: Uuid;
}
/** Transferencias — caja sesiones — POST /api/v1/caja/sesiones/{sesion}/transferencias (permiso caja.transferencia.enviar) */
export interface CajaSesionesTransferenciasCuerpo {
    caja_destino_uuid: Uuid;
    concepto?: string | null;
    monto: Decimal;
}

/** Listar — caja transferencias — GET /api/v1/caja/transferencias (permiso caja.transferencia.ver) */
export interface CajaTransferenciasIndexConsulta {
    caja_uuid?: Uuid | null;
    estado?: 'enviada' | 'recibida' | 'rechazada' | null;
}

/** Rechazar — caja transferencias — POST /api/v1/caja/transferencias/{transferencia}/rechazar (permiso caja.transferencia.rechazar) */
export interface CajaTransferenciasRechazarRuta {
    transferencia: Uuid;
}
/** Rechazar — caja transferencias — POST /api/v1/caja/transferencias/{transferencia}/rechazar (permiso caja.transferencia.rechazar) */
export interface CajaTransferenciasRechazarCuerpo {
    motivo: string;
}

/** Recibir — caja transferencias — POST /api/v1/caja/transferencias/{transferencia}/recibir (permiso caja.transferencia.recibir) */
export interface CajaTransferenciasRecibirRuta {
    transferencia: Uuid;
}

/** Ver — caja transferencias — GET /api/v1/caja/transferencias/{transferencia} (permiso caja.transferencia.ver) */
export interface CajaTransferenciasShowRuta {
    transferencia: Uuid;
}

/** Listar — cobranza alertas — GET /api/v1/cobranza/alertas (permiso cobranza.alerta.ver) */
export interface CobranzaAlertasIndexConsulta {
    desde?: string | null;
    hasta?: string | null;
    tipo?: 'promesa_incumplida' | 'convenio_roto' | 'tramo_mora' | 'sin_gestiones' | null;
}

/** Equipo — cobranza cola — GET /api/v1/cobranza/cola/gestores/{gestor} (permiso cobranza.cola.ver_equipo) */
export interface CobranzaColaEquipoRuta {
    gestor: Uuid;
}

/** Actualizar — cobranza configuracion — PUT /api/v1/cobranza/configuracion (permiso cobranza.configuracion.editar) */
export interface CobranzaConfiguracionUpdateCuerpo {
    valores: unknown[];
}

/** Autorizar — cobranza convenios — POST /api/v1/cobranza/convenios/{convenio}/autorizar */
export interface CobranzaConveniosAutorizarRuta {
    convenio: Uuid;
}

/** Cancelar — cobranza convenios — POST /api/v1/cobranza/convenios/{convenio}/cancelar (permiso cobranza.convenio.cancelar) */
export interface CobranzaConveniosCancelarRuta {
    convenio: Uuid;
}
/** Cancelar — cobranza convenios — POST /api/v1/cobranza/convenios/{convenio}/cancelar (permiso cobranza.convenio.cancelar) */
export interface CobranzaConveniosCancelarCuerpo {
    motivo: string;
}

/** Escalar — cobranza convenios — POST /api/v1/cobranza/convenios/{convenio}/escalar (permiso cobranza.convenio.escalar) */
export interface CobranzaConveniosEscalarRuta {
    convenio: Uuid;
}
/** Escalar — cobranza convenios — POST /api/v1/cobranza/convenios/{convenio}/escalar (permiso cobranza.convenio.escalar) */
export interface CobranzaConveniosEscalarCuerpo {
    motivo: string;
    solicitud_reestructura_uuid: Uuid;
}

/** Listar — cobranza convenios — GET /api/v1/cobranza/convenios (permiso cobranza.convenio.ver) */
export interface CobranzaConveniosIndexConsulta {
    credito_uuid?: Uuid | null;
    estado?: 'pendiente_autorizacion' | 'vigente' | 'cumplido' | 'roto' | 'cancelado' | 'escalado' | null;
}

/** Pdf — cobranza convenios — GET /api/v1/cobranza/convenios/{convenio}/pdf (permiso cobranza.convenio.pdf) */
export interface CobranzaConveniosPdfRuta {
    convenio: Uuid;
}

/** Ver — cobranza convenios — GET /api/v1/cobranza/convenios/{convenio} (permiso cobranza.convenio.ver) */
export interface CobranzaConveniosShowRuta {
    convenio: Uuid;
}

/** Crear — cobranza convenios — POST /api/v1/cobranza/convenios (permiso cobranza.convenio.crear) */
export interface CobranzaConveniosStoreCuerpo {
    credito_uuid: Uuid;
    motivo: string;
    pagos: Array<{
        fecha: string;
        monto: Decimal;
    }>;
}

/** Listar — cobranza gestiones — GET /api/v1/cobranza/gestiones (permiso cobranza.gestion.ver) */
export interface CobranzaGestionesIndexConsulta {
    credito_uuid?: Uuid | null;
    desde?: string | null;
    gestor_uuid?: Uuid | null;
    hasta?: string | null;
}

/** Ver — cobranza gestiones — GET /api/v1/cobranza/gestiones/{gestion} (permiso cobranza.gestion.ver) */
export interface CobranzaGestionesShowRuta {
    gestion: Uuid;
}

/** Crear — cobranza gestiones — POST /api/v1/cobranza/gestiones (permiso cobranza.gestion.registrar) */
export interface CobranzaGestionesStoreCuerpo {
    canal: 'visita' | 'llamada' | 'whatsapp_manual' | 'sms' | 'correo' | 'oficina';
    comentario?: string | null;
    credito_uuid: Uuid;
    fecha_gestion?: string | null;
    /** Condicional: required_with:longitud */
    latitud?: number | null;
    /** Condicional: required_with:latitud */
    longitud?: number | null;
    precision_metros?: number | null;
    promesa?: {
        comentario?: string | null;
        /** Condicional: required_with:promesa */
        fecha_compromiso?: string;
        monto?: string;
    } | null;
    resultado: string;
    siguiente_accion?: string | null;
    siguiente_accion_fecha?: string | null;
    uuid_cliente?: Uuid | null;
    visita_uuid?: Uuid | null;
}

/** Cerrar — cobranza periodos — POST /api/v1/cobranza/periodos/{periodo}/cerrar (permiso cobranza.periodo.cerrar) */
export interface CobranzaPeriodosCerrarRuta {
    periodo: Uuid;
}

/** Efectividad — cobranza periodos — GET /api/v1/cobranza/periodos/{periodo}/efectividad (permiso cobranza.efectividad.ver_equipo) */
export interface CobranzaPeriodosEfectividadRuta {
    periodo: Uuid;
}
/** Efectividad — cobranza periodos — GET /api/v1/cobranza/periodos/{periodo}/efectividad (permiso cobranza.efectividad.ver_equipo) */
export interface CobranzaPeriodosEfectividadConsulta {
    alcance?: 'gestor' | 'ruta' | 'sucursal' | null;
}

/** Mi efectividad — cobranza periodos — GET /api/v1/cobranza/periodos/{periodo}/mi-efectividad (permiso cobranza.efectividad.ver_propia) */
export interface CobranzaPeriodosMiEfectividadRuta {
    periodo: Uuid;
}

/** Ver — cobranza periodos — GET /api/v1/cobranza/periodos/{periodo} (permiso cobranza.meta.ver) */
export interface CobranzaPeriodosShowRuta {
    periodo: Uuid;
}

/** Crear — cobranza periodos — POST /api/v1/cobranza/periodos (permiso cobranza.meta.configurar) */
export interface CobranzaPeriodosStoreCuerpo {
    clave: string;
    desde: string;
    hasta: string;
    nombre: string;
    periodo_reporte_uuid?: Uuid | null;
}

/** Cancelar — cobranza promesas — POST /api/v1/cobranza/promesas/{promesa}/cancelar (permiso cobranza.promesa.cancelar) */
export interface CobranzaPromesasCancelarRuta {
    promesa: Uuid;
}
/** Cancelar — cobranza promesas — POST /api/v1/cobranza/promesas/{promesa}/cancelar (permiso cobranza.promesa.cancelar) */
export interface CobranzaPromesasCancelarCuerpo {
    motivo: string;
}

/** Listar — cobranza promesas — GET /api/v1/cobranza/promesas (permiso cobranza.promesa.ver) */
export interface CobranzaPromesasIndexConsulta {
    credito_uuid?: Uuid | null;
    estado?: 'pendiente' | 'cumplida' | 'parcial' | 'incumplida' | 'cancelada' | null;
}

/** Crear — cobranza promesas — POST /api/v1/cobranza/promesas (permiso cobranza.promesa.registrar) */
export interface CobranzaPromesasStoreCuerpo {
    canal?: 'visita' | 'llamada' | 'whatsapp_manual' | 'sms' | 'correo' | 'oficina' | 'app' | null;
    comentario?: string | null;
    credito_uuid: Uuid;
    fecha_compromiso: string;
    monto: Decimal;
    uuid_cliente?: Uuid | null;
}

/** Crear — cobranza resultados — POST /api/v1/cobranza/resultados-gestion (permiso cobranza.resultado.configurar) */
export interface CobranzaResultadosStoreCuerpo {
    /** Condicional: sometimes */
    activo?: boolean;
    clave?: string;
    /** Condicional: sometimes */
    es_contacto?: boolean;
    nombre?: string;
    /** Condicional: sometimes */
    orden?: number;
    /** Condicional: sometimes */
    requiere_promesa?: boolean;
    /** Condicional: sometimes */
    requiere_siguiente_accion?: boolean;
}

/** Actualizar — cobranza resultados — PATCH /api/v1/cobranza/resultados-gestion/{resultado} (permiso cobranza.resultado.configurar) */
export interface CobranzaResultadosUpdateRuta {
    resultado: Uuid;
}
/** Actualizar — cobranza resultados — PATCH /api/v1/cobranza/resultados-gestion/{resultado} (permiso cobranza.resultado.configurar) */
export interface CobranzaResultadosUpdateCuerpo {
    /** Condicional: sometimes */
    activo?: boolean;
    clave?: string;
    /** Condicional: sometimes */
    es_contacto?: boolean;
    nombre?: string;
    /** Condicional: sometimes */
    orden?: number;
    /** Condicional: sometimes */
    requiere_promesa?: boolean;
    /** Condicional: sometimes */
    requiere_siguiente_accion?: boolean;
}

/** Listar — cobranza tareas — GET /api/v1/cobranza/tareas-volante (permiso cobranza.tarea.ver) */
export interface CobranzaTareasIndexConsulta {
    estado?: 'vigente' | 'revocada' | 'vencida' | null;
    volante_uuid?: Uuid | null;
}

/** Revocar — cobranza tareas — POST /api/v1/cobranza/tareas-volante/{tarea}/revocar (permiso cobranza.tarea.asignar) */
export interface CobranzaTareasRevocarRuta {
    tarea: Uuid;
}
/** Revocar — cobranza tareas — POST /api/v1/cobranza/tareas-volante/{tarea}/revocar (permiso cobranza.tarea.asignar) */
export interface CobranzaTareasRevocarCuerpo {
    motivo: string;
}

/** Crear — cobranza tareas — POST /api/v1/cobranza/tareas-volante */
export interface CobranzaTareasStoreCuerpo {
    cobertura_uuid?: Uuid | null;
    creditos: Uuid[];
    desde?: string | null;
    hasta: string;
    motivo: string;
    volante_uuid: Uuid;
}

/** Actualizar — comunicaciones configuracion — PUT /api/v1/comunicaciones/configuracion (permiso comunicaciones.configuracion.editar) */
export interface ComunicacionesConfiguracionActualizarCuerpo {
    limite_email_por_minuto?: number | null;
    limite_push_por_minuto?: number | null;
    limite_sms_por_minuto?: number | null;
    nombre_remitente?: string | null;
    remitente?: string | null;
    responder_a?: string | null;
    /** Condicional: required_with:silencio_inicio */
    silencio_fin?: string | null;
    /** Condicional: required_with:silencio_fin */
    silencio_inicio?: string | null;
}

/** Fcm — comunicaciones configuracion — PUT /api/v1/comunicaciones/configuracion/fcm (permiso comunicaciones.integracion.configurar) */
export interface ComunicacionesConfiguracionFcmCuerpo {
    cuenta_servicio: unknown[];
}

/** Eliminar — comunicaciones dispositivos push — DELETE /api/v1/comunicaciones/dispositivos-push/{dispositivoPush} (permiso comunicaciones.dispositivo_push.eliminar_propio) */
export interface ComunicacionesDispositivosPushEliminarRuta {
    dispositivoPush: Uuid;
}

/** Registrar — comunicaciones dispositivos push — POST /api/v1/comunicaciones/dispositivos-push (permiso comunicaciones.dispositivo_push.registrar_propio) */
export interface ComunicacionesDispositivosPushRegistrarCuerpo {
    app: 'gestor' | 'cliente' | 'ejecutivo' | 'supervisor';
    plataforma: 'android' | 'ios' | 'web';
    token: string;
    token_anterior?: string | null;
}

/** Listar — comunicaciones envios — GET /api/v1/comunicaciones/envios (permiso comunicaciones.envio.ver) */
export interface ComunicacionesEnviosIndexConsulta {
    canal?: 'push' | 'email' | 'sms' | 'in_app' | null;
    desde?: string | null;
    estado?: 'pendiente' | 'enviado' | 'fallido' | 'descartado' | null;
    hasta?: string | null;
    por_pagina?: number | null;
    programacion?: Uuid | null;
    usuario?: Uuid | null;
}

/** Ver — comunicaciones envios — GET /api/v1/comunicaciones/envios/{envio} (permiso comunicaciones.envio.ver) */
export interface ComunicacionesEnviosShowRuta {
    envio: Uuid;
}

/** Listar — comunicaciones notificaciones — GET /api/v1/comunicaciones/notificaciones (permiso comunicaciones.notificacion.ver_propio) */
export interface ComunicacionesNotificacionesIndexConsulta {
    categoria?: 'seguridad' | 'transaccional' | 'recordatorio_pago' | 'alerta_operativa' | 'cuenta' | 'comercial' | null;
    por_pagina?: number | null;
    solo_no_leidas?: boolean | null;
}

/** Marcar leida — comunicaciones notificaciones — POST /api/v1/comunicaciones/notificaciones/{notificacion}/leida (permiso comunicaciones.notificacion.marcar_leida_propio) */
export interface ComunicacionesNotificacionesMarcarLeidaRuta {
    notificacion: Uuid;
}

/** Desactivar — comunicaciones plantillas — POST /api/v1/comunicaciones/plantillas/{plantilla}/desactivar (permiso comunicaciones.plantilla.desactivar) */
export interface ComunicacionesPlantillasDesactivarRuta {
    plantilla: Uuid;
}

/** Listar — comunicaciones plantillas — GET /api/v1/comunicaciones/plantillas (permiso comunicaciones.plantilla.ver) */
export interface ComunicacionesPlantillasIndexConsulta {
    canal?: 'push' | 'email' | 'sms' | 'in_app' | null;
    clave?: string | null;
    incluir_inactivas?: boolean | null;
}

/** Previsualizar — comunicaciones plantillas — POST /api/v1/comunicaciones/plantillas/previsualizacion (permiso comunicaciones.plantilla.previsualizar) */
export interface ComunicacionesPlantillasPrevisualizarCuerpo {
    asunto?: string | null;
    canal: 'push' | 'email' | 'sms' | 'in_app';
    cuerpo: string;
    datos?: unknown[] | null;
}

/** Ver — comunicaciones plantillas — GET /api/v1/comunicaciones/plantillas/{plantilla} (permiso comunicaciones.plantilla.ver) */
export interface ComunicacionesPlantillasShowRuta {
    plantilla: Uuid;
}

/** Crear — comunicaciones plantillas — POST /api/v1/comunicaciones/plantillas (permiso comunicaciones.plantilla.crear) */
export interface ComunicacionesPlantillasStoreCuerpo {
    asunto?: string | null;
    canal: 'push' | 'email' | 'sms' | 'in_app';
    categoria: 'seguridad' | 'transaccional' | 'recordatorio_pago' | 'alerta_operativa' | 'cuenta' | 'comercial';
    clave: string;
    cuerpo: string;
    idioma?: 'es' | 'en' | null;
}

/** Actualizar — comunicaciones plantillas — PUT /api/v1/comunicaciones/plantillas/{plantilla} (permiso comunicaciones.plantilla.editar) */
export interface ComunicacionesPlantillasUpdateRuta {
    plantilla: Uuid;
}
/** Actualizar — comunicaciones plantillas — PUT /api/v1/comunicaciones/plantillas/{plantilla} (permiso comunicaciones.plantilla.editar) */
export interface ComunicacionesPlantillasUpdateCuerpo {
    asunto?: string | null;
    categoria?: 'seguridad' | 'transaccional' | 'recordatorio_pago' | 'alerta_operativa' | 'cuenta' | 'comercial' | null;
    cuerpo: string;
}

/** Actualizar — comunicaciones preferencias — PUT /api/v1/comunicaciones/preferencias (permiso comunicaciones.preferencia.editar_propio) */
export interface ComunicacionesPreferenciasActualizarCuerpo {
    /** Condicional: present */
    preferencias: Array<{
        canal: 'push' | 'email' | 'sms' | 'in_app';
        categoria: 'seguridad' | 'transaccional' | 'recordatorio_pago' | 'alerta_operativa' | 'cuenta' | 'comercial';
        habilitado: boolean;
    }>;
    silencio?: {
        /** Condicional: required_with:silencio */
        fin?: string;
        /** Condicional: required_with:silencio */
        inicio?: string;
    } | null;
}

/** Ejecuciones — comunicaciones programaciones — GET /api/v1/comunicaciones/programaciones/{programacion}/ejecuciones (permiso comunicaciones.ejecucion.ver) */
export interface ComunicacionesProgramacionesEjecucionesRuta {
    programacion: Uuid;
}

/** Listar — comunicaciones programaciones — GET /api/v1/comunicaciones/programaciones (permiso comunicaciones.programacion.ver) */
export interface ComunicacionesProgramacionesIndexConsulta {
    activa?: boolean | null;
}

/** Pausar — comunicaciones programaciones — POST /api/v1/comunicaciones/programaciones/{programacion}/pausar (permiso comunicaciones.programacion.pausar) */
export interface ComunicacionesProgramacionesPausarRuta {
    programacion: Uuid;
}

/** Probar — comunicaciones programaciones — POST /api/v1/comunicaciones/programaciones/{programacion}/prueba (permiso comunicaciones.programacion.probar) */
export interface ComunicacionesProgramacionesProbarRuta {
    programacion: Uuid;
}

/** Reanudar — comunicaciones programaciones — POST /api/v1/comunicaciones/programaciones/{programacion}/reanudar (permiso comunicaciones.programacion.reanudar) */
export interface ComunicacionesProgramacionesReanudarRuta {
    programacion: Uuid;
}

/** Ver — comunicaciones programaciones — GET /api/v1/comunicaciones/programaciones/{programacion} (permiso comunicaciones.programacion.ver) */
export interface ComunicacionesProgramacionesShowRuta {
    programacion: Uuid;
}

/** Actualizar — comunicaciones programaciones — PUT /api/v1/comunicaciones/programaciones/{programacion} (permiso comunicaciones.programacion.editar) */
export interface ComunicacionesProgramacionesUpdateRuta {
    programacion: Uuid;
}

/** Saldo auxiliar — contabilidad conciliacion — GET /api/v1/contabilidad/conciliacion/saldo-auxiliar (permiso contabilidad.conciliacion.ver) */
export interface ContabilidadConciliacionSaldoAuxiliarConsulta {
    cuenta: string;
    hasta?: string | null;
    tercero_tipo: string;
    tercero_uuid: Uuid;
}

/** Crear — contabilidad cuentas — POST /api/v1/contabilidad/cuentas (permiso contabilidad.cuenta.crear) */
export interface ContabilidadCuentasStoreCuerpo {
    /** Condicional: sometimes */
    acepta_movimientos?: boolean;
    codigo: string;
    codigo_agrupador?: string | null;
    moneda?: string | null;
    naturaleza?: 'deudora' | 'acreedora' | null;
    nombre: string;
    padre?: string | null;
    /** Condicional: sometimes */
    requiere_auxiliar?: boolean;
    tipo?: 'activo' | 'pasivo' | 'capital' | 'ingreso' | 'gasto' | 'orden' | null;
}

/** Actualizar — contabilidad cuentas — PATCH /api/v1/contabilidad/cuentas/{cuenta} (permiso contabilidad.cuenta.editar) */
export interface ContabilidadCuentasUpdateRuta {
    cuenta: string;
}
/** Actualizar — contabilidad cuentas — PATCH /api/v1/contabilidad/cuentas/{cuenta} (permiso contabilidad.cuenta.editar) */
export interface ContabilidadCuentasUpdateCuerpo {
    /** Condicional: sometimes */
    activa?: boolean;
    /** Condicional: sometimes */
    codigo_agrupador?: string | null;
    /** Condicional: sometimes */
    nombre?: string;
    /** Condicional: sometimes */
    requiere_auxiliar?: boolean;
}

/** Abrir — contabilidad periodos — POST /api/v1/contabilidad/periodos (permiso contabilidad.periodo.abrir) */
export interface ContabilidadPeriodosAbrirCuerpo {
    anio: number;
    mes: number;
}

/** Cancelar cierre — contabilidad periodos — POST /api/v1/contabilidad/periodos/{periodo}/cancelar-cierre (permiso contabilidad.periodo.iniciar_cierre) */
export interface ContabilidadPeriodosCancelarCierreRuta {
    periodo: string;
}

/** Cerrar — contabilidad periodos — POST /api/v1/contabilidad/periodos/{periodo}/cerrar (permiso contabilidad.periodo.cerrar) */
export interface ContabilidadPeriodosCerrarRuta {
    periodo: string;
}

/** Iniciar cierre — contabilidad periodos — POST /api/v1/contabilidad/periodos/{periodo}/iniciar-cierre (permiso contabilidad.periodo.iniciar_cierre) */
export interface ContabilidadPeriodosIniciarCierreRuta {
    periodo: string;
}

/** Reabrir — contabilidad periodos — POST /api/v1/contabilidad/periodos/{periodo}/reabrir (permiso contabilidad.periodo.reabrir) */
export interface ContabilidadPeriodosReabrirRuta {
    periodo: string;
}
/** Reabrir — contabilidad periodos — POST /api/v1/contabilidad/periodos/{periodo}/reabrir (permiso contabilidad.periodo.reabrir) */
export interface ContabilidadPeriodosReabrirCuerpo {
    motivo: string;
}

/** Contabilizar — contabilidad polizas — POST /api/v1/contabilidad/polizas/{poliza}/contabilizar (permiso contabilidad.poliza.contabilizar) */
export interface ContabilidadPolizasContabilizarRuta {
    poliza: string;
}

/** Eliminar — contabilidad polizas — DELETE /api/v1/contabilidad/polizas/{poliza} (permiso contabilidad.poliza.eliminar_borrador) */
export interface ContabilidadPolizasDestroyRuta {
    poliza: string;
}

/** Listar — contabilidad polizas — GET /api/v1/contabilidad/polizas (permiso contabilidad.poliza.ver) */
export interface ContabilidadPolizasIndexConsulta {
    desde?: string | null;
    estado?: 'borrador' | 'contabilizada' | null;
    evento_tipo?: string | null;
    hasta?: string | null;
    por_pagina?: number | null;
    tipo?: 'diario' | 'ingreso' | 'egreso' | 'ajuste' | 'cierre' | 'reverso' | null;
}

/** Reversar — contabilidad polizas — POST /api/v1/contabilidad/polizas/{poliza}/reversar (permiso contabilidad.poliza.reversar) */
export interface ContabilidadPolizasReversarRuta {
    poliza: string;
}
/** Reversar — contabilidad polizas — POST /api/v1/contabilidad/polizas/{poliza}/reversar (permiso contabilidad.poliza.reversar) */
export interface ContabilidadPolizasReversarCuerpo {
    fecha_contable?: string | null;
    motivo: string;
}

/** Ver — contabilidad polizas — GET /api/v1/contabilidad/polizas/{poliza} (permiso contabilidad.poliza.ver) */
export interface ContabilidadPolizasShowRuta {
    poliza: string;
}

/** Crear — contabilidad polizas — POST /api/v1/contabilidad/polizas (permiso contabilidad.poliza.crear) */
export interface ContabilidadPolizasStoreCuerpo {
    concepto: string;
    /** Condicional: sometimes */
    contabilizar?: boolean;
    fecha_contable: string;
    moneda?: string | null;
    partidas: Array<{
        abono?: Decimal | null;
        cargo?: Decimal | null;
        centro_costo?: string | null;
        cuenta: string;
        descripcion?: string | null;
        moneda?: string | null;
        /** Condicional: required_with:partidas.*.tercero_uuid */
        tercero_tipo?: string | null;
        /** Condicional: required_with:partidas.*.tercero_tipo */
        tercero_uuid?: Uuid | null;
        tipo_cambio?: Decimal | null;
    }>;
    tipo: 'diario' | 'ingreso' | 'egreso' | 'ajuste' | 'cierre';
    tipo_cambio?: Decimal | null;
}

/** Balance general — contabilidad reportes — GET /api/v1/contabilidad/reportes/balance-general (permiso contabilidad.estados_financieros.ver) */
export interface ContabilidadReportesBalanceGeneralConsulta {
    fecha: string;
}

/** Balanza — contabilidad reportes — GET /api/v1/contabilidad/reportes/balanza (permiso contabilidad.balanza.ver) */
export interface ContabilidadReportesBalanzaConsulta {
    /** Condicional: required_without:periodo */
    desde?: string | null;
    /** Condicional: required_without:periodo */
    hasta?: string | null;
    moneda?: string | null;
    /** Condicional: required_without_all:desde,hasta */
    periodo?: Uuid | null;
}

/** Exportar — contabilidad reportes balanza — GET /api/v1/contabilidad/reportes/balanza/exportar (permiso contabilidad.balanza.exportar) */
export interface ContabilidadReportesBalanzaExportarConsulta {
    /** Condicional: required_without:periodo */
    desde?: string | null;
    /** Condicional: required_without:periodo */
    hasta?: string | null;
    moneda?: string | null;
    /** Condicional: required_without_all:desde,hasta */
    periodo?: Uuid | null;
}

/** Diario — contabilidad reportes — GET /api/v1/contabilidad/reportes/diario (permiso contabilidad.diario.ver) */
export interface ContabilidadReportesDiarioConsulta {
    /** Condicional: required_without:periodo */
    desde?: string | null;
    /** Condicional: required_without:periodo */
    hasta?: string | null;
    moneda?: string | null;
    /** Condicional: required_without_all:desde,hasta */
    periodo?: Uuid | null;
}

/** Estado resultados — contabilidad reportes — GET /api/v1/contabilidad/reportes/estado-resultados (permiso contabilidad.estados_financieros.ver) */
export interface ContabilidadReportesEstadoResultadosConsulta {
    /** Condicional: required_without:periodo */
    desde?: string | null;
    /** Condicional: required_without:periodo */
    hasta?: string | null;
    moneda?: string | null;
    /** Condicional: required_without_all:desde,hasta */
    periodo?: Uuid | null;
}

/** Mayor — contabilidad reportes — GET /api/v1/contabilidad/reportes/mayor (permiso contabilidad.mayor.ver) */
export interface ContabilidadReportesMayorConsulta {
    cuenta: string;
}

/** Calendario — creditos — GET /api/v1/creditos/{credito}/calendario (permiso creditos.calendario.ver) */
export interface CreditosCalendarioRuta {
    credito: Uuid;
}

/** Crear — creditos cargos — POST /api/v1/creditos/{credito}/cargos (permiso creditos.cargo.registrar) */
export interface CreditosCargosStoreRuta {
    credito: Uuid;
}
/** Crear — creditos cargos — POST /api/v1/creditos/{credito}/cargos (permiso creditos.cargo.registrar) */
export interface CreditosCargosStoreCuerpo {
    /** Condicional: sometimes */
    aplica_iva?: boolean;
    /** Condicional: sometimes */
    categoria?: 'cargo_evento' | 'cargo_vencimiento';
    codigo: string;
    /** Condicional: sometimes */
    fecha_valor?: string;
    monto: Decimal;
}

/** Calendario — creditos cliente — GET /api/v1/creditos/mis-creditos/{credito}/calendario */
export interface CreditosClienteCalendarioRuta {
    credito: Uuid;
}

/** Cuenta deposito — creditos cliente — GET /api/v1/creditos/mis-creditos/{credito}/cuenta-deposito */
export interface CreditosClienteCuentaDepositoRuta {
    credito: Uuid;
}

/** Saldo — creditos cliente — GET /api/v1/creditos/mis-creditos/{credito}/saldo */
export interface CreditosClienteSaldoRuta {
    credito: Uuid;
}

/** Ver — creditos cliente — GET /api/v1/creditos/mis-creditos/{credito} */
export interface CreditosClienteShowRuta {
    credito: Uuid;
}

/** Crear — creditos condonaciones — POST /api/v1/creditos/{credito}/condonaciones (permiso creditos.condonacion.solicitar) */
export interface CreditosCondonacionesStoreRuta {
    credito: Uuid;
}
/** Crear — creditos condonaciones — POST /api/v1/creditos/{credito}/condonaciones (permiso creditos.condonacion.solicitar) */
export interface CreditosCondonacionesStoreCuerpo {
    /** Condicional: sometimes */
    categorias?: Array<'capital' | 'interes_ordinario' | 'iva_interes_ordinario' | 'interes_moratorio' | 'iva_interes_moratorio' | 'cargo_inicial' | 'iva_cargo_inicial' | 'cargo_calendario' | 'iva_cargo_calendario' | 'cargo_vencimiento' | 'iva_cargo_vencimiento' | 'cargo_evento' | 'iva_cargo_evento' | 'seguro' | 'iva_seguro'>;
    /** Condicional: sometimes */
    fecha_valor?: string;
    monto: Decimal;
    motivo: string;
    /** Condicional: sometimes */
    solo_vencidas?: boolean;
}

/** Cotizacion — creditos — GET /api/v1/creditos/{credito}/cotizacion-liquidacion (permiso creditos.liquidacion.cotizar) */
export interface CreditosCotizacionRuta {
    credito: Uuid;
}
/** Cotizacion — creditos — GET /api/v1/creditos/{credito}/cotizacion-liquidacion (permiso creditos.liquidacion.cotizar) */
export interface CreditosCotizacionConsulta {
    /** Condicional: sometimes */
    fecha?: string;
}

/** Estado cuenta — creditos — GET /api/v1/creditos/{credito}/estado-cuenta (permiso creditos.estado_cuenta.ver) */
export interface CreditosEstadoCuentaRuta {
    credito: Uuid;
}

/** Listar — creditos — GET /api/v1/creditos (permiso creditos.credito.ver) */
export interface CreditosIndexConsulta {
    /** Condicional: sometimes */
    cliente?: Uuid;
    /** Condicional: sometimes */
    dias_atraso_max?: number;
    /** Condicional: sometimes */
    dias_atraso_min?: number;
    /** Condicional: sometimes */
    estado?: Array<'pendiente_desembolso' | 'vigente' | 'vencido' | 'liquidado' | 'castigado' | 'reestructurado' | 'cancelado'>;
    /** Condicional: sometimes */
    gestor?: Uuid;
    /** Condicional: sometimes */
    nombre?: string;
    /** Condicional: sometimes */
    numero_contrato?: string;
    /** Condicional: sometimes */
    por_pagina?: number;
    /** Condicional: sometimes */
    ruta?: Uuid;
    /** Condicional: sometimes */
    sucursal?: Uuid;
    /** Condicional: sometimes */
    tramo?: '0' | '1-30' | '31-60' | '61-90' | '91-120' | '>120';
}

/** Movimientos — creditos — GET /api/v1/creditos/{credito}/movimientos (permiso creditos.movimiento.ver) */
export interface CreditosMovimientosRuta {
    credito: Uuid;
}

/** Ver — creditos politica cartera — GET /api/v1/creditos/politica-cartera (permiso creditos.politica_cartera.ver) */
export interface CreditosPoliticaCarteraShowConsulta {
    /** Condicional: sometimes */
    producto?: Uuid;
}

/** Actualizar — creditos politica cartera — PUT /api/v1/creditos/politica-cartera (permiso creditos.politica_cartera.configurar) */
export interface CreditosPoliticaCarteraUpdateCuerpo {
    /** Condicional: sometimes */
    dias_traspaso_vencida?: number;
    /** Condicional: sometimes */
    pago_sostenido_modo?: 'todos' | 'cualquiera';
    /** Condicional: sometimes */
    pago_sostenido_periodos?: number;
    /** Condicional: sometimes */
    pago_sostenido_porcentaje_capital?: Decimal;
    /** Condicional: sometimes */
    producto?: Uuid | null;
    /** Condicional: sometimes */
    regreso_vigente_requiere_pago_sostenido?: boolean;
    /** Condicional: sometimes */
    uso_saldo_a_favor?: 'aplicar_siguiente_vencimiento' | 'conservar';
}

/** Relaciones — creditos — GET /api/v1/creditos/{credito}/relaciones (permiso reestructuras.relacion.ver) */
export interface CreditosRelacionesRuta {
    credito: Uuid;
}

/** Aplicar — creditos saldo favor — POST /api/v1/creditos/{credito}/saldo-a-favor/aplicar (permiso creditos.saldo_favor.aplicar) */
export interface CreditosSaldoFavorAplicarRuta {
    credito: Uuid;
}
/** Aplicar — creditos saldo favor — POST /api/v1/creditos/{credito}/saldo-a-favor/aplicar (permiso creditos.saldo_favor.aplicar) */
export interface CreditosSaldoFavorAplicarCuerpo {
    /** Condicional: sometimes */
    incluir_futuras?: boolean;
}

/** Ver — creditos — GET /api/v1/creditos/{credito} (permiso creditos.credito.ver) */
export interface CreditosShowRuta {
    credito: Uuid;
}

/** Autorizar — creditos traspasos — POST /api/v1/creditos/traspasos/{traspaso}/autorizar */
export interface CreditosTraspasosAutorizarRuta {
    traspaso: Uuid;
}

/** Cancelar — creditos traspasos — POST /api/v1/creditos/traspasos/{traspaso}/cancelar */
export interface CreditosTraspasosCancelarRuta {
    traspaso: Uuid;
}

/** Ejecutar — creditos traspasos — POST /api/v1/creditos/traspasos/{traspaso}/ejecutar (permiso creditos.traspaso.ejecutar) */
export interface CreditosTraspasosEjecutarRuta {
    traspaso: Uuid;
}

/** Ver — creditos traspasos — GET /api/v1/creditos/traspasos/{traspaso} (permiso creditos.traspaso.ver) */
export interface CreditosTraspasosShowRuta {
    traspaso: Uuid;
}

/** Crear — creditos traspasos — POST /api/v1/creditos/traspasos */
export interface CreditosTraspasosStoreCuerpo {
    /** Condicional: required_if:criterio,seleccion */
    creditos?: Uuid[];
    criterio: 'seleccion' | 'todos' | 'filtro';
    destino_ruta?: Uuid | null;
    destino_usuario: Uuid;
    /** Condicional: required_if:criterio,filtro */
    filtro?: {
        /** Condicional: sometimes */
        dias_atraso_max?: number;
        /** Condicional: sometimes */
        dias_atraso_min?: number;
        /** Condicional: sometimes */
        estado?: unknown[];
        /** Condicional: sometimes */
        nombre?: string;
        /** Condicional: sometimes */
        numero_contrato?: string;
        /** Condicional: sometimes */
        sucursal?: Uuid;
    };
    motivo: string;
    origen_ruta?: Uuid | null;
    origen_usuario?: Uuid | null;
    sucursal?: Uuid | null;
    /** Condicional: sometimes */
    tipo_motivo?: 'operativo' | 'baja_colaborador' | 'rotacion' | 'ausencia' | 'otro';
}

/** Validar — creditos traspasos — POST /api/v1/creditos/traspasos/{traspaso}/validar */
export interface CreditosTraspasosValidarRuta {
    traspaso: Uuid;
}

/** Listar — desembolsos campo — GET /api/v1/desembolsos/campo (permiso desembolsos.campo.ver) */
export interface DesembolsosCampoIndexConsulta {
    estado?: 'recibida' | 'aplicada' | 'aplicada_con_observacion' | 'en_revision' | null;
    por_pagina?: number | null;
}

/** Crear — desembolsos campo — POST /api/v1/desembolsos/campo (permiso desembolsos.desembolso.ejecutar_campo) */
export interface DesembolsosCampoStoreCuerpo {
    caja?: Uuid | null;
    fecha_entrega: string;
    metadatos?: unknown[] | null;
    monto: Decimal;
    solicitud: Uuid;
    uuid_operacion: Uuid;
}

/** Exportar — desembolsos colocacion — POST /api/v1/desembolsos/colocacion/exportar (permiso desembolsos.colocacion.exportar) */
export interface DesembolsosColocacionExportarCuerpo {
    corte?: Uuid | null;
    /** Condicional: required_without:corte */
    desde?: string;
    formato?: 'xlsx' | 'csv' | 'pdf' | null;
    /** Condicional: required_without:corte */
    hasta?: string;
}

/** Comprobante — desembolsos — GET /api/v1/desembolsos/{desembolso}/comprobante (permiso desembolsos.comprobante.ver) */
export interface DesembolsosComprobanteRuta {
    desembolso: Uuid;
}

/** Pdf — desembolsos comprobante — GET /api/v1/desembolsos/{desembolso}/comprobante.pdf */
export interface DesembolsosComprobantePdfRuta {
    desembolso: Uuid;
}

/** Crear — desembolsos confirmaciones — POST /api/v1/desembolsos/confirmaciones */
export interface DesembolsosConfirmacionesStoreCuerpo {
    /** Condicional: required_without:contenido */
    archivo?: Blob;
    /** Condicional: required_without:archivo */
    contenido?: string;
}

/** Confirmar — desembolsos intentos — POST /api/v1/desembolsos/intentos/{intento}/confirmar */
export interface DesembolsosIntentosConfirmarRuta {
    intento: Uuid;
}
/** Confirmar — desembolsos intentos — POST /api/v1/desembolsos/intentos/{intento}/confirmar */
export interface DesembolsosIntentosConfirmarCuerpo {
    /** Condicional: required_if:resultado,exitoso */
    clave_rastreo?: string | null;
    fecha?: string | null;
    motivo?: string | null;
    resultado: 'exitoso' | 'rechazado';
}

/** Consultar — desembolsos intentos — POST /api/v1/desembolsos/intentos/{intento}/consultar */
export interface DesembolsosIntentosConsultarRuta {
    intento: Uuid;
}

/** Descargar — desembolsos layouts — GET /api/v1/desembolsos/layouts/{lote}/descargar (permiso desembolsos.layout.exportar) */
export interface DesembolsosLayoutsDescargarRuta {
    lote: Uuid;
}

/** Crear — desembolsos layouts — POST /api/v1/desembolsos/layouts */
export interface DesembolsosLayoutsStoreCuerpo {
    cuenta_bancaria: Uuid;
    formato?: 'csv' | 'txt' | null;
    solicitudes: Uuid[];
}

/** Ver — desembolsos — GET /api/v1/desembolsos/{desembolso} (permiso desembolsos.desembolso.ver) */
export interface DesembolsosShowRuta {
    desembolso: Uuid;
}

/** Autorizar — desembolsos solicitudes — POST /api/v1/desembolsos/solicitudes/{solicitud}/autorizar */
export interface DesembolsosSolicitudesAutorizarRuta {
    solicitud: Uuid;
}
/** Autorizar — desembolsos solicitudes — POST /api/v1/desembolsos/solicitudes/{solicitud}/autorizar */
export interface DesembolsosSolicitudesAutorizarCuerpo {
    comentario?: string | null;
}

/** Cancelar — desembolsos solicitudes — POST /api/v1/desembolsos/solicitudes/{solicitud}/cancelar */
export interface DesembolsosSolicitudesCancelarRuta {
    solicitud: Uuid;
}
/** Cancelar — desembolsos solicitudes — POST /api/v1/desembolsos/solicitudes/{solicitud}/cancelar */
export interface DesembolsosSolicitudesCancelarCuerpo {
    /** Condicional: sometimes */
    cancelar_credito?: boolean;
    motivo: string;
}

/** Eliminar — desembolsos solicitudes descuentos — DELETE /api/v1/desembolsos/solicitudes/{solicitud}/descuentos/{descuento} */
export interface DesembolsosSolicitudesDescuentosDestroyRuta {
    descuento: Uuid;
    solicitud: Uuid;
}

/** Crear — desembolsos solicitudes descuentos — POST /api/v1/desembolsos/solicitudes/{solicitud}/descuentos */
export interface DesembolsosSolicitudesDescuentosStoreRuta {
    solicitud: Uuid;
}
/** Crear — desembolsos solicitudes descuentos — POST /api/v1/desembolsos/solicitudes/{solicitud}/descuentos */
export interface DesembolsosSolicitudesDescuentosStoreCuerpo {
    codigo?: string | null;
    /** Condicional: required_if:tipo,liquidacion_credito */
    credito?: Uuid;
    descripcion?: string | null;
    /** Condicional: required_unless:tipo,liquidacion_credito */
    monto?: Decimal;
    tipo: unknown;
}

/** Ejecutar documento — desembolsos solicitudes — POST /api/v1/desembolsos/solicitudes/{solicitud}/ejecutar-documento */
export interface DesembolsosSolicitudesEjecutarDocumentoRuta {
    solicitud: Uuid;
}
/** Ejecutar documento — desembolsos solicitudes — POST /api/v1/desembolsos/solicitudes/{solicitud}/ejecutar-documento */
export interface DesembolsosSolicitudesEjecutarDocumentoCuerpo {
    fecha_valor?: string | null;
    referencia: string;
}

/** Ejecutar efectivo — desembolsos solicitudes — POST /api/v1/desembolsos/solicitudes/{solicitud}/ejecutar-efectivo */
export interface DesembolsosSolicitudesEjecutarEfectivoRuta {
    solicitud: Uuid;
}
/** Ejecutar efectivo — desembolsos solicitudes — POST /api/v1/desembolsos/solicitudes/{solicitud}/ejecutar-efectivo */
export interface DesembolsosSolicitudesEjecutarEfectivoCuerpo {
    caja?: Uuid | null;
    fecha_valor?: string | null;
}

/** Ejecutar spei — desembolsos solicitudes — POST /api/v1/desembolsos/solicitudes/{solicitud}/ejecutar-spei */
export interface DesembolsosSolicitudesEjecutarSpeiRuta {
    solicitud: Uuid;
}

/** Entrega — desembolsos solicitudes — PATCH /api/v1/desembolsos/solicitudes/{solicitud}/entrega */
export interface DesembolsosSolicitudesEntregaRuta {
    solicitud: Uuid;
}
/** Entrega — desembolsos solicitudes — PATCH /api/v1/desembolsos/solicitudes/{solicitud}/entrega */
export interface DesembolsosSolicitudesEntregaCuerpo {
    /** Condicional: sometimes */
    beneficiario_nombre?: string | null;
    /** Condicional: sometimes */
    clabe?: string | null;
    /** Condicional: sometimes */
    cuenta_bancaria?: Uuid;
    /** Condicional: sometimes */
    fecha_programada?: string;
    /** Condicional: sometimes */
    metodo?: 'efectivo_caja' | 'transferencia_spei' | 'cheque' | 'orden_pago_corresponsal';
    /** Condicional: sometimes */
    referencia?: string | null;
}

/** Listar — desembolsos solicitudes — GET /api/v1/desembolsos/solicitudes (permiso desembolsos.solicitud.ver) */
export interface DesembolsosSolicitudesIndexConsulta {
    desde?: string | null;
    estado?: 'pendiente' | 'autorizada' | 'en_proceso' | 'ejecutada' | 'fallida' | 'reintentada' | 'cancelada' | null;
    hasta?: string | null;
    metodo?: 'efectivo_caja' | 'transferencia_spei' | 'cheque' | 'orden_pago_corresponsal' | null;
    por_pagina?: number | null;
    sucursal?: Uuid | null;
}

/** Reaplicar — desembolsos solicitudes — POST /api/v1/desembolsos/solicitudes/{solicitud}/reaplicar */
export interface DesembolsosSolicitudesReaplicarRuta {
    solicitud: Uuid;
}

/** Recotizar — desembolsos solicitudes — POST /api/v1/desembolsos/solicitudes/{solicitud}/recotizar */
export interface DesembolsosSolicitudesRecotizarRuta {
    solicitud: Uuid;
}
/** Recotizar — desembolsos solicitudes — POST /api/v1/desembolsos/solicitudes/{solicitud}/recotizar */
export interface DesembolsosSolicitudesRecotizarCuerpo {
    fecha: string;
}

/** Reintentar — desembolsos solicitudes — POST /api/v1/desembolsos/solicitudes/{solicitud}/reintentar */
export interface DesembolsosSolicitudesReintentarRuta {
    solicitud: Uuid;
}
/** Reintentar — desembolsos solicitudes — POST /api/v1/desembolsos/solicitudes/{solicitud}/reintentar */
export interface DesembolsosSolicitudesReintentarCuerpo {
    motivo?: string | null;
}

/** Ver — desembolsos solicitudes — GET /api/v1/desembolsos/solicitudes/{solicitud} (permiso desembolsos.solicitud.ver) */
export interface DesembolsosSolicitudesShowRuta {
    solicitud: Uuid;
}

/** Crear — desembolsos solicitudes — POST /api/v1/desembolsos/solicitudes */
export interface DesembolsosSolicitudesStoreCuerpo {
    solicitud_credito: Uuid;
}

/** Pdf — desembolsos tabla amortizacion — GET /api/v1/desembolsos/{desembolso}/tabla-amortizacion.pdf */
export interface DesembolsosTablaAmortizacionPdfRuta {
    desembolso: Uuid;
}

/** Eliminar — dispositivos push — DELETE /api/v1/dispositivos/push (permiso comunicaciones.dispositivo_push.eliminar_propio) */
export interface DispositivosPushEliminarConsulta {
    /** Condicional: required_without:identificador_dispositivo */
    fcm_token?: {
        required_without?: string;
    } | null;
    identificador_dispositivo?: string | null;
}

/** Registrar — dispositivos push — POST /api/v1/dispositivos/push (permiso comunicaciones.dispositivo_push.registrar_propio) */
export interface DispositivosPushRegistrarCuerpo {
    app?: 'gestor' | 'cliente' | 'ejecutivo' | 'supervisor' | null;
    fcm_token: {
        required?: string;
    };
    identificador_dispositivo?: {
        regex?: string;
    } | null;
    plataforma: 'android' | 'ios' | 'web';
    token_anterior?: string | null;
    version_app?: string | null;
}

/** Listar — fondeo asignaciones — GET /api/v1/fondeo/asignaciones (permiso fondeo.asignacion.ver) */
export interface FondeoAsignacionesIndexConsulta {
    estado?: 'activa' | 'liberada' | null;
    fuente_uuid?: Uuid | null;
    por_pagina?: number | null;
    tipo?: 'asignado' | 'garantia' | null;
}

/** Liberar — fondeo asignaciones — POST /api/v1/fondeo/asignaciones/{asignacion}/liberar (permiso fondeo.asignacion.liberar) */
export interface FondeoAsignacionesLiberarRuta {
    asignacion: string;
}
/** Liberar — fondeo asignaciones — POST /api/v1/fondeo/asignaciones/{asignacion}/liberar (permiso fondeo.asignacion.liberar) */
export interface FondeoAsignacionesLiberarCuerpo {
    /** Condicional: sometimes */
    fecha?: string | null;
    motivo: string;
}

/** Crear — fondeo devengos — POST /api/v1/fondeo/devengos (permiso fondeo.devengo.ejecutar) */
export interface FondeoDevengosStoreCuerpo {
    /** Condicional: sometimes */
    disposicion_uuid?: Uuid | null;
    fecha: string;
}

/** Listar — fondeo disposiciones — GET /api/v1/fondeo/disposiciones (permiso fondeo.disposicion.ver) */
export interface FondeoDisposicionesIndexConsulta {
    estado?: 'vigente' | 'liquidada' | null;
    fuente_uuid?: Uuid | null;
    linea_uuid?: Uuid | null;
    por_pagina?: number | null;
}

/** Ver — fondeo disposiciones — GET /api/v1/fondeo/disposiciones/{disposicion} (permiso fondeo.disposicion.ver) */
export interface FondeoDisposicionesShowRuta {
    disposicion: string;
}

/** Crear — fondeo disposiciones — POST /api/v1/fondeo/lineas/{linea}/disposiciones (permiso fondeo.disposicion.registrar) */
export interface FondeoDisposicionesStoreRuta {
    linea: string;
}

/** Elegibilidad — fondeo — POST /api/v1/fondeo/elegibilidad (permiso fondeo.fuente.evaluar_elegibilidad) */
export interface FondeoElegibilidadCuerpo {
    fecha?: string | null;
    moneda?: string | null;
    monto: Decimal;
    plazo_dias?: number | null;
    producto_uuid?: Uuid | null;
    solo_elegibles?: boolean | null;
    sucursal_uuid?: Uuid | null;
}

/** Estado — fondeo fuentes — POST /api/v1/fondeo/fuentes/{fuente}/estado (permiso fondeo.fuente.cambiar_estado) */
export interface FondeoFuentesEstadoRuta {
    fuente: string;
}
/** Estado — fondeo fuentes — POST /api/v1/fondeo/fuentes/{fuente}/estado (permiso fondeo.fuente.cambiar_estado) */
export interface FondeoFuentesEstadoCuerpo {
    estado: 'activa' | 'suspendida' | 'cerrada';
    motivo: string;
}

/** Exposicion — fondeo fuentes — GET /api/v1/fondeo/fuentes/{fuente}/exposicion (permiso fondeo.exposicion.ver) */
export interface FondeoFuentesExposicionRuta {
    fuente: string;
}

/** Listar — fondeo fuentes — GET /api/v1/fondeo/fuentes (permiso fondeo.fuente.ver) */
export interface FondeoFuentesIndexConsulta {
    estado?: 'activa' | 'suspendida' | 'cerrada' | null;
    por_pagina?: number | null;
    tipo?: 'capital_propio' | 'linea_bancaria' | 'inversionista' | 'programa_gubernamental' | 'fideicomiso' | 'otro' | null;
}

/** Ver — fondeo fuentes — GET /api/v1/fondeo/fuentes/{fuente} (permiso fondeo.fuente.ver) */
export interface FondeoFuentesShowRuta {
    fuente: string;
}

/** Actualizar — fondeo fuentes — PATCH /api/v1/fondeo/fuentes/{fuente} (permiso fondeo.fuente.editar) */
export interface FondeoFuentesUpdateRuta {
    fuente: string;
}

/** Estado — fondeo lineas — POST /api/v1/fondeo/lineas/{linea}/estado (permiso fondeo.linea.cambiar_estado) */
export interface FondeoLineasEstadoRuta {
    linea: string;
}
/** Estado — fondeo lineas — POST /api/v1/fondeo/lineas/{linea}/estado (permiso fondeo.linea.cambiar_estado) */
export interface FondeoLineasEstadoCuerpo {
    estado: 'activa' | 'suspendida' | 'cancelada';
    motivo: string;
}

/** Listar — fondeo lineas — GET /api/v1/fondeo/lineas (permiso fondeo.linea.ver) */
export interface FondeoLineasIndexConsulta {
    estado?: 'activa' | 'suspendida' | 'cancelada' | null;
    fuente_uuid?: Uuid | null;
    por_pagina?: number | null;
}

/** Ver — fondeo lineas — GET /api/v1/fondeo/lineas/{linea} (permiso fondeo.linea.ver) */
export interface FondeoLineasShowRuta {
    linea: string;
}

/** Crear — fondeo lineas — POST /api/v1/fondeo/fuentes/{fuente}/lineas (permiso fondeo.linea.crear) */
export interface FondeoLineasStoreRuta {
    fuente: string;
}
/** Crear — fondeo lineas — POST /api/v1/fondeo/fuentes/{fuente}/lineas (permiso fondeo.linea.crear) */
export interface FondeoLineasStoreCuerpo {
    /** Condicional: sometimes */
    contrato?: string | null;
    monto_autorizado: Decimal;
    /** Condicional: sometimes */
    revolvente?: boolean;
    /** Condicional: sometimes */
    tasa_anual?: Decimal | null;
    vigente_desde: string;
    vigente_hasta: string;
}

/** Listar — fondeo pagos — GET /api/v1/fondeo/disposiciones/{disposicion}/pagos (permiso fondeo.pago_pasivo.ver) */
export interface FondeoPagosIndexRuta {
    disposicion: string;
}

/** Crear — fondeo pagos — POST /api/v1/fondeo/disposiciones/{disposicion}/pagos (permiso fondeo.pago_pasivo.registrar) */
export interface FondeoPagosStoreRuta {
    disposicion: string;
}
/** Crear — fondeo pagos — POST /api/v1/fondeo/disposiciones/{disposicion}/pagos (permiso fondeo.pago_pasivo.registrar) */
export interface FondeoPagosStoreCuerpo {
    capital: Decimal;
    /** Condicional: sometimes */
    comision?: Decimal | null;
    /** Condicional: sometimes */
    cuenta_bancaria_uuid?: Uuid | null;
    /** Condicional: sometimes */
    cuenta_contable_banco?: string | null;
    fecha_pago: string;
    interes: Decimal;
    /** Condicional: sometimes */
    referencia?: string | null;
}

/** Autorizar — gastos — POST /api/v1/gastos/{gasto}/autorizar */
export interface GastosAutorizarRuta {
    gasto: Uuid;
}
/** Autorizar — gastos — POST /api/v1/gastos/{gasto}/autorizar */
export interface GastosAutorizarCuerpo {
    comentario?: string | null;
}

/** Cancelar — gastos — POST /api/v1/gastos/{gasto}/cancelar */
export interface GastosCancelarRuta {
    gasto: Uuid;
}
/** Cancelar — gastos — POST /api/v1/gastos/{gasto}/cancelar */
export interface GastosCancelarCuerpo {
    motivo: string;
}

/** Desactivar — gastos categorias — POST /api/v1/gastos/categorias/{categoria}/desactivar (permiso gastos.categoria.desactivar) */
export interface GastosCategoriasDesactivarRuta {
    categoria: string;
}

/** Actualizar — gastos categorias — PATCH /api/v1/gastos/categorias/{categoria} (permiso gastos.categoria.editar) */
export interface GastosCategoriasUpdateRuta {
    categoria: string;
}

/** Crear — gastos clasificaciones — POST /api/v1/gastos/clasificaciones (permiso gastos.clasificacion.gestionar) */
export interface GastosClasificacionesStoreCuerpo {
    clave: string;
    cuenta_para_ebitda?: boolean | null;
    cuenta_para_opex?: boolean | null;
    nombre: string;
    orden?: number | null;
    tipo_kpi: 'opex' | 'nomina_empleado' | 'nomina_cubierta_noi' | 'fondeo_intersucursal' | 'excedente_corporativo' | 'polizas' | 'otro_excluido';
}

/** Actualizar — gastos clasificaciones — PATCH /api/v1/gastos/clasificaciones/{clasificacion} (permiso gastos.clasificacion.gestionar) */
export interface GastosClasificacionesUpdateRuta {
    clasificacion: string;
}
/** Actualizar — gastos clasificaciones — PATCH /api/v1/gastos/clasificaciones/{clasificacion} (permiso gastos.clasificacion.gestionar) */
export interface GastosClasificacionesUpdateCuerpo {
    /** Condicional: sometimes */
    activa?: boolean;
    /** Condicional: sometimes */
    cuenta_para_ebitda?: boolean;
    /** Condicional: sometimes */
    cuenta_para_opex?: boolean;
    /** Condicional: sometimes */
    nombre?: string;
    /** Condicional: sometimes */
    orden?: number;
    /** Condicional: sometimes */
    tipo_kpi?: 'opex' | 'nomina_empleado' | 'nomina_cubierta_noi' | 'fondeo_intersucursal' | 'excedente_corporativo' | 'polizas' | 'otro_excluido';
}

/** Listar — gastos comprobantes — GET /api/v1/gastos/{gasto}/comprobantes (permiso gastos.comprobante.ver) */
export interface GastosComprobantesIndexRuta {
    gasto: Uuid;
}

/** Ver — gastos comprobantes — GET /api/v1/gastos/{gasto}/comprobantes/{comprobante} (permiso gastos.comprobante.ver) */
export interface GastosComprobantesShowRuta {
    comprobante: Uuid;
    gasto: Uuid;
}

/** Crear — gastos comprobantes — POST /api/v1/gastos/{gasto}/comprobantes */
export interface GastosComprobantesStoreRuta {
    gasto: Uuid;
}
/** Crear — gastos comprobantes — POST /api/v1/gastos/{gasto}/comprobantes */
export interface GastosComprobantesStoreCuerpo {
    archivo: Blob;
    tipo: 'cfdi_xml' | 'cfdi_pdf' | 'ticket' | 'foto' | 'otro';
}

/** Comprobar — gastos — POST /api/v1/gastos/{gasto}/comprobar */
export interface GastosComprobarRuta {
    gasto: Uuid;
}

/** Historial — gastos — GET /api/v1/gastos/{gasto}/historial (permiso gastos.gasto.ver) */
export interface GastosHistorialRuta {
    gasto: Uuid;
}

/** Listar — gastos — GET /api/v1/gastos (permiso gastos.gasto.ver) */
export interface GastosIndexConsulta {
    categoria?: Uuid | null;
    desde?: string | null;
    estado?: 'borrador' | 'solicitado' | 'autorizado' | 'pagado' | 'comprobado' | 'rechazado' | 'cancelado' | 'reversado' | null;
    hasta?: string | null;
    por_pagina?: number | null;
    propios?: boolean | null;
    sucursal?: Uuid | null;
}

/** Pagar — gastos — POST /api/v1/gastos/{gasto}/pagar (permiso gastos.gasto.pagar) */
export interface GastosPagarRuta {
    gasto: Uuid;
}
/** Pagar — gastos — POST /api/v1/gastos/{gasto}/pagar (permiso gastos.gasto.pagar) */
export interface GastosPagarCuerpo {
    cuenta_bancaria?: Uuid | null;
    fecha_pago?: string | null;
    referencia?: string | null;
}

/** Desactivar — gastos proveedores — POST /api/v1/gastos/proveedores/{proveedor}/desactivar (permiso gastos.proveedor.desactivar) */
export interface GastosProveedoresDesactivarRuta {
    proveedor: string;
}

/** Listar — gastos proveedores — GET /api/v1/gastos/proveedores (permiso gastos.proveedor.ver) */
export interface GastosProveedoresIndexConsulta {
    nombre?: string | null;
    por_pagina?: number | null;
    rfc?: string | null;
}

/** Ver — gastos proveedores — GET /api/v1/gastos/proveedores/{proveedor} (permiso gastos.proveedor.ver) */
export interface GastosProveedoresShowRuta {
    proveedor: string;
}

/** Crear — gastos proveedores — POST /api/v1/gastos/proveedores (permiso gastos.proveedor.crear) */
export interface GastosProveedoresStoreCuerpo {
    nombre: string;
    rfc?: string | null;
}

/** Actualizar — gastos proveedores — PATCH /api/v1/gastos/proveedores/{proveedor} (permiso gastos.proveedor.editar) */
export interface GastosProveedoresUpdateRuta {
    proveedor: string;
}
/** Actualizar — gastos proveedores — PATCH /api/v1/gastos/proveedores/{proveedor} (permiso gastos.proveedor.editar) */
export interface GastosProveedoresUpdateCuerpo {
    /** Condicional: sometimes */
    nombre?: string;
    /** Condicional: sometimes */
    rfc?: string | null;
}

/** Rechazar — gastos — POST /api/v1/gastos/{gasto}/rechazar */
export interface GastosRechazarRuta {
    gasto: Uuid;
}
/** Rechazar — gastos — POST /api/v1/gastos/{gasto}/rechazar */
export interface GastosRechazarCuerpo {
    motivo: string;
}

/** Desactivar — gastos recurrentes — POST /api/v1/gastos/recurrentes/{plantilla}/desactivar (permiso gastos.recurrente.desactivar) */
export interface GastosRecurrentesDesactivarRuta {
    plantilla: string;
}

/** Actualizar — gastos recurrentes — PUT /api/v1/gastos/recurrentes/{plantilla} (permiso gastos.recurrente.editar) */
export interface GastosRecurrentesUpdateRuta {
    plantilla: string;
}

/** Exportacion lendus — gastos reportes — GET /api/v1/gastos/reportes/exportacion-lendus (permiso gastos.gasto.exportar) */
export interface GastosReportesExportacionLendusConsulta {
    desde: string;
    hasta: string;
    sucursales?: Uuid[] | null;
}

/** Relacion pdf — gastos reportes — POST /api/v1/gastos/reportes/relacion-pdf (permiso gastos.reporte.exportar) */
export interface GastosReportesRelacionPdfCuerpo {
    desde: string;
    hasta: string;
    sucursales?: Uuid[] | null;
}

/** Resumen — gastos reportes — GET /api/v1/gastos/reportes/resumen (permiso gastos.reporte.ver) */
export interface GastosReportesResumenConsulta {
    desde: string;
    hasta: string;
    sucursales?: Uuid[] | null;
}

/** Reversar — gastos — POST /api/v1/gastos/{gasto}/reversar (permiso gastos.gasto.reversar) */
export interface GastosReversarRuta {
    gasto: Uuid;
}
/** Reversar — gastos — POST /api/v1/gastos/{gasto}/reversar (permiso gastos.gasto.reversar) */
export interface GastosReversarCuerpo {
    motivo: string;
}

/** Ver — gastos — GET /api/v1/gastos/{gasto} (permiso gastos.gasto.ver) */
export interface GastosShowRuta {
    gasto: Uuid;
}

/** Solicitar — gastos — POST /api/v1/gastos/{gasto}/solicitar */
export interface GastosSolicitarRuta {
    gasto: Uuid;
}

/** Crear — gastos — POST /api/v1/gastos */
export interface GastosStoreCuerpo {
    alcance_atribucion?: 'individual' | 'ruta' | 'sucursal' | 'zona' | 'region' | 'empresa' | null;
    atribuido_ruta?: Uuid | null;
    atribuido_usuario?: Uuid | null;
    categoria?: Uuid;
    centro_costo?: Uuid | null;
    concepto?: string;
    cuenta_bancaria?: Uuid | null;
    fecha_gasto?: string;
    iva?: Decimal | null;
    justificacion?: string | null;
    medio_pago?: 'efectivo_caja' | 'transferencia' | 'cheque' | 'tarjeta_empresa';
    moneda?: string | null;
    monto_empleado?: Decimal | null;
    nodo?: Uuid | null;
    observacion?: string | null;
    /** Condicional: sometimes */
    prorrateo?: Array<{
        destino: Uuid;
        destino_tipo: 'usuario' | 'ruta' | 'sucursal';
        monto?: Decimal | null;
        porcentaje?: Decimal | null;
    }>;
    proveedor?: Uuid | null;
    subtotal?: Decimal;
    sucursal?: Uuid;
    sucursal_destino?: Uuid | null;
}

/** Actualizar — gastos — PATCH /api/v1/gastos/{gasto} */
export interface GastosUpdateRuta {
    gasto: Uuid;
}
/** Actualizar — gastos — PATCH /api/v1/gastos/{gasto} */
export interface GastosUpdateCuerpo {
    alcance_atribucion?: 'individual' | 'ruta' | 'sucursal' | 'zona' | 'region' | 'empresa' | null;
    atribuido_ruta?: Uuid | null;
    atribuido_usuario?: Uuid | null;
    categoria?: Uuid;
    centro_costo?: Uuid | null;
    concepto?: string;
    cuenta_bancaria?: Uuid | null;
    fecha_gasto?: string;
    iva?: Decimal | null;
    justificacion?: string | null;
    medio_pago?: 'efectivo_caja' | 'transferencia' | 'cheque' | 'tarjeta_empresa';
    moneda?: string | null;
    monto_empleado?: Decimal | null;
    nodo?: Uuid | null;
    observacion?: string | null;
    /** Condicional: sometimes */
    prorrateo?: Array<{
        destino: Uuid;
        destino_tipo: 'usuario' | 'ruta' | 'sucursal';
        monto?: Decimal | null;
        porcentaje?: Decimal | null;
    }>;
    proveedor?: Uuid | null;
    subtotal?: Decimal;
    sucursal?: Uuid;
    sucursal_destino?: Uuid | null;
}

/** Cerrar — grupos ciclos — POST /api/v1/grupos/{grupo}/ciclos/{ciclo}/cerrar (permiso grupos.ciclo.cerrar) */
export interface GruposCiclosCerrarRuta {
    ciclo: string;
    grupo: string;
}
/** Cerrar — grupos ciclos — POST /api/v1/grupos/{grupo}/ciclos/{ciclo}/cerrar (permiso grupos.ciclo.cerrar) */
export interface GruposCiclosCerrarCuerpo {
    /** Condicional: sometimes */
    cancelar?: boolean;
    /** Condicional: sometimes */
    fecha_fin?: string | null;
    /** Condicional: sometimes */
    motivo?: string | null;
}

/** Listar — grupos ciclos — GET /api/v1/grupos/{grupo}/ciclos (permiso grupos.ciclo.ver) */
export interface GruposCiclosIndexRuta {
    grupo: string;
}

/** Crear — grupos ciclos — POST /api/v1/grupos/{grupo}/ciclos (permiso grupos.ciclo.iniciar) */
export interface GruposCiclosStoreRuta {
    grupo: string;
}
/** Crear — grupos ciclos — POST /api/v1/grupos/{grupo}/ciclos (permiso grupos.ciclo.iniciar) */
export interface GruposCiclosStoreCuerpo {
    /** Condicional: sometimes */
    fecha_inicio?: string | null;
    /** Condicional: sometimes */
    montos?: Array<{
        integrante_uuid: Uuid;
        monto: Decimal;
    }>;
    /** Condicional: sometimes */
    producto_uuid?: Uuid | null;
}

/** Elegibilidad — grupos — GET /api/v1/grupos/{grupo}/elegibilidad (permiso grupos.grupo.validar_elegibilidad) */
export interface GruposElegibilidadRuta {
    grupo: string;
}
/** Elegibilidad — grupos — GET /api/v1/grupos/{grupo}/elegibilidad (permiso grupos.grupo.validar_elegibilidad) */
export interface GruposElegibilidadConsulta {
    operacion?: 'originacion' | 'renovacion' | 'desembolso' | 'reestructura' | null;
}

/** Estado — grupos — POST /api/v1/grupos/{grupo}/estado (permiso grupos.grupo.cambiar_estado) */
export interface GruposEstadoRuta {
    grupo: string;
}
/** Estado — grupos — POST /api/v1/grupos/{grupo}/estado (permiso grupos.grupo.cambiar_estado) */
export interface GruposEstadoCuerpo {
    estado: 'formacion' | 'activo' | 'suspendido' | 'disuelto';
    /** Condicional: sometimes */
    fecha?: string | null;
    motivo: string;
}

/** Listar — grupos — GET /api/v1/grupos (permiso grupos.grupo.ver) */
export interface GruposIndexConsulta {
    buscar?: string | null;
    dia_reunion?: number | null;
    estado?: 'formacion' | 'activo' | 'suspendido' | 'disuelto' | null;
    por_pagina?: number | null;
    sucursal_uuid?: Uuid | null;
}

/** Baja — grupos integrantes — POST /api/v1/grupos/{grupo}/integrantes/{integrante}/baja (permiso grupos.integrante.quitar) */
export interface GruposIntegrantesBajaRuta {
    grupo: string;
    integrante: string;
}
/** Baja — grupos integrantes — POST /api/v1/grupos/{grupo}/integrantes/{integrante}/baja (permiso grupos.integrante.quitar) */
export interface GruposIntegrantesBajaCuerpo {
    /** Condicional: sometimes */
    fecha_baja?: string | null;
    motivo: string;
}

/** Cargo — grupos integrantes — POST /api/v1/grupos/{grupo}/integrantes/{integrante}/cargo (permiso grupos.integrante.cambiar_cargo) */
export interface GruposIntegrantesCargoRuta {
    grupo: string;
    integrante: string;
}
/** Cargo — grupos integrantes — POST /api/v1/grupos/{grupo}/integrantes/{integrante}/cargo (permiso grupos.integrante.cambiar_cargo) */
export interface GruposIntegrantesCargoCuerpo {
    cargo: 'presidenta' | 'tesorera' | 'secretaria' | 'integrante';
}

/** Listar — grupos integrantes — GET /api/v1/grupos/{grupo}/integrantes (permiso grupos.integrante.ver) */
export interface GruposIntegrantesIndexRuta {
    grupo: string;
}
/** Listar — grupos integrantes — GET /api/v1/grupos/{grupo}/integrantes (permiso grupos.integrante.ver) */
export interface GruposIntegrantesIndexConsulta {
    incluir_bajas?: boolean | null;
    por_pagina?: number | null;
}

/** Crear — grupos integrantes — POST /api/v1/grupos/{grupo}/integrantes (permiso grupos.integrante.agregar) */
export interface GruposIntegrantesStoreRuta {
    grupo: string;
}
/** Crear — grupos integrantes — POST /api/v1/grupos/{grupo}/integrantes (permiso grupos.integrante.agregar) */
export interface GruposIntegrantesStoreCuerpo {
    /** Condicional: sometimes */
    cargo?: 'presidenta' | 'tesorera' | 'secretaria' | 'integrante';
    /** Condicional: sometimes */
    fecha_alta?: string | null;
    /** Condicional: sometimes */
    garante_solidario?: boolean;
    persona_uuid: Uuid;
}

/** Guardar — grupos politicas — PUT /api/v1/grupos/politicas (permiso grupos.politica.gestionar) */
export interface GruposPoliticasGuardarCuerpo {
    maximo_integrantes: number;
    minimo_integrantes: number;
    /** Condicional: sometimes */
    permite_multiples_grupos?: boolean;
    /** Condicional: sometimes */
    producto_uuid?: Uuid | null;
    tipo_producto: 'individual' | 'grupal' | 'microcredito' | 'comercial' | 'personal' | 'empresarial' | 'revolvente';
}

/** Ver — grupos — GET /api/v1/grupos/{grupo} (permiso grupos.grupo.ver) */
export interface GruposShowRuta {
    grupo: string;
}

/** Actualizar — grupos — PATCH /api/v1/grupos/{grupo} (permiso grupos.grupo.editar) */
export interface GruposUpdateRuta {
    grupo: string;
}

/** Archivar — impresion plantillas — POST /api/v1/impresion/plantillas/{plantilla}/archivar (permiso impresion.plantilla.archivar) */
export interface ImpresionPlantillasArchivarRuta {
    plantilla: Uuid;
}

/** Bitacora — impresion plantillas — GET /api/v1/impresion/plantillas/{plantilla}/bitacora (permiso impresion.bitacora.ver) */
export interface ImpresionPlantillasBitacoraRuta {
    plantilla: Uuid;
}

/** Listar — impresion plantillas — GET /api/v1/impresion/plantillas (permiso impresion.plantilla.ver) */
export interface ImpresionPlantillasIndexConsulta {
    estado?: 'borrador' | 'publicada' | 'archivada' | null;
    sucursal?: Uuid | null;
    tipo_comprobante?: 'pago' | 'desembolso' | 'entrega_efectivo' | 'promesa_pago' | 'convenio' | 'visita' | 'reimpresion' | null;
}

/** Publicar — impresion plantillas — POST /api/v1/impresion/plantillas/{plantilla}/publicar (permiso impresion.plantilla.publicar) */
export interface ImpresionPlantillasPublicarRuta {
    plantilla: Uuid;
}
/** Publicar — impresion plantillas — POST /api/v1/impresion/plantillas/{plantilla}/publicar (permiso impresion.plantilla.publicar) */
export interface ImpresionPlantillasPublicarCuerpo {
    vigente_desde?: string | null;
}

/** Restaurar — impresion plantillas — POST /api/v1/impresion/plantillas/{plantilla}/restaurar (permiso impresion.plantilla.restaurar) */
export interface ImpresionPlantillasRestaurarRuta {
    plantilla: Uuid;
}
/** Restaurar — impresion plantillas — POST /api/v1/impresion/plantillas/{plantilla}/restaurar (permiso impresion.plantilla.restaurar) */
export interface ImpresionPlantillasRestaurarCuerpo {
    version: number;
}

/** Ver — impresion plantillas — GET /api/v1/impresion/plantillas/{plantilla} (permiso impresion.plantilla.ver) */
export interface ImpresionPlantillasShowRuta {
    plantilla: Uuid;
}

/** Crear — impresion plantillas — POST /api/v1/impresion/plantillas (permiso impresion.plantilla.crear) */
export interface ImpresionPlantillasStoreCuerpo {
    ancho_papel: '58' | '80';
    diseno: unknown[];
    nombre: string;
    sucursal?: Uuid | null;
    tipo_comprobante: 'pago' | 'desembolso' | 'entrega_efectivo' | 'promesa_pago' | 'convenio' | 'visita' | 'reimpresion';
}

/** Actualizar — impresion plantillas — PUT /api/v1/impresion/plantillas/{plantilla} (permiso impresion.plantilla.editar) */
export interface ImpresionPlantillasUpdateRuta {
    plantilla: Uuid;
}
/** Actualizar — impresion plantillas — PUT /api/v1/impresion/plantillas/{plantilla} (permiso impresion.plantilla.editar) */
export interface ImpresionPlantillasUpdateCuerpo {
    diseno?: unknown[] | null;
    nombre?: string | null;
}

/** Versiones — impresion plantillas — GET /api/v1/impresion/plantillas/{plantilla}/versiones (permiso impresion.plantilla.ver) */
export interface ImpresionPlantillasVersionesRuta {
    plantilla: Uuid;
}

/** Vista previa — impresion plantillas — POST /api/v1/impresion/plantillas/{plantilla}/vista-previa (permiso impresion.vista_previa.ver) */
export interface ImpresionPlantillasVistaPreviaRuta {
    plantilla: Uuid;
}
/** Vista previa — impresion plantillas — POST /api/v1/impresion/plantillas/{plantilla}/vista-previa (permiso impresion.vista_previa.ver) */
export interface ImpresionPlantillasVistaPreviaCuerpo {
    diseno?: unknown[] | null;
    escenario?: string | null;
    reimpresion?: boolean | null;
    sucursal?: Uuid | null;
}

/** Eliminar — impresion recursos — DELETE /api/v1/impresion/recursos/{recurso} (permiso impresion.recurso.eliminar) */
export interface ImpresionRecursosDestroyRuta {
    recurso: Uuid;
}

/** Listar — impresion recursos — GET /api/v1/impresion/recursos (permiso impresion.plantilla.ver) */
export interface ImpresionRecursosIndexConsulta {
    incluir_eliminados?: boolean | null;
    tipo?: 'logo' | 'fondo' | null;
}

/** Ver — impresion recursos — GET /api/v1/impresion/recursos/{recurso} (permiso impresion.vista_previa.ver) */
export interface ImpresionRecursosShowRuta {
    recurso: Uuid;
}

/** Crear — impresion recursos — POST /api/v1/impresion/recursos (permiso impresion.recurso.subir) */
export interface ImpresionRecursosStoreCuerpo {
    ancho_papel: '58' | '80';
    ancho_px?: number | null;
    archivo: Blob;
    intensidad?: number | null;
    nombre: string;
    tipo: 'logo' | 'fondo';
}

/** Resolver — impresion — GET /api/v1/impresion/resolver (permiso impresion.plantilla.ver) */
export interface ImpresionResolverConsulta {
    sucursal?: Uuid | null;
    tipo_comprobante: 'pago' | 'desembolso' | 'entrega_efectivo' | 'promesa_pago' | 'convenio' | 'visita' | 'reimpresion';
}

/** Vista previa — impresion — POST /api/v1/impresion/vista-previa (permiso impresion.vista_previa.ver) */
export interface ImpresionVistaPreviaCuerpo {
    diseno: unknown[];
}

/** Aplicar — migracion lotes — POST /api/v1/migracion/lotes/{lote}/aplicar (permiso migracion.lote.aplicar) */
export interface MigracionLotesAplicarRuta {
    lote: Uuid;
}

/** Autorizar — migracion lotes — POST /api/v1/migracion/lotes/{lote}/autorizar */
export interface MigracionLotesAutorizarRuta {
    lote: Uuid;
}

/** Conciliacion — migracion lotes — GET /api/v1/migracion/lotes/{lote}/conciliacion (permiso migracion.conciliacion.ver) */
export interface MigracionLotesConciliacionRuta {
    lote: Uuid;
}

/** Exportar — migracion lotes conciliacion — GET /api/v1/migracion/lotes/{lote}/conciliacion/exportar (permiso migracion.conciliacion.exportar) */
export interface MigracionLotesConciliacionExportarRuta {
    lote: Uuid;
}

/** Conciliar — migracion lotes — POST /api/v1/migracion/lotes/{lote}/conciliar (permiso migracion.conciliacion.ver) */
export interface MigracionLotesConciliarRuta {
    lote: Uuid;
}

/** Filas — migracion lotes — GET /api/v1/migracion/lotes/{lote}/filas (permiso migracion.lote.ver) */
export interface MigracionLotesFilasRuta {
    lote: Uuid;
}

/** Revertir — migracion lotes — POST /api/v1/migracion/lotes/{lote}/revertir (permiso migracion.lote.revertir) */
export interface MigracionLotesRevertirRuta {
    lote: Uuid;
}
/** Revertir — migracion lotes — POST /api/v1/migracion/lotes/{lote}/revertir (permiso migracion.lote.revertir) */
export interface MigracionLotesRevertirCuerpo {
    motivo: string;
}

/** Ver — migracion lotes — GET /api/v1/migracion/lotes/{lote} (permiso migracion.lote.ver) */
export interface MigracionLotesShowRuta {
    lote: Uuid;
}

/** Simular — migracion lotes — POST /api/v1/migracion/lotes/{lote}/simular (permiso migracion.lote.simular) */
export interface MigracionLotesSimularRuta {
    lote: Uuid;
}
/** Simular — migracion lotes — POST /api/v1/migracion/lotes/{lote}/simular (permiso migracion.lote.simular) */
export interface MigracionLotesSimularCuerpo {
    /** Condicional: sometimes */
    omitir_errores?: boolean;
}

/** Crear — migracion lotes — POST /api/v1/migracion/lotes (permiso migracion.lote.cargar) */
export interface MigracionLotesStoreCuerpo {
    archivos: Blob[];
    /** Condicional: sometimes */
    crear_usuarios?: boolean;
    fecha_corte?: string | null;
    tipo_fuente: 'empleados' | 'cartera' | 'colocacion' | 'cobranza';
}

/** Validar — migracion lotes — POST /api/v1/migracion/lotes/{lote}/validar (permiso migracion.lote.validar) */
export interface MigracionLotesValidarRuta {
    lote: Uuid;
}

/** Guardar — migracion mapeos — PUT /api/v1/migracion/mapeos (permiso migracion.mapeo.configurar) */
export interface MigracionMapeosGuardarCuerpo {
    mapeos: Array<{
        destino_uuid?: Uuid | null;
        destino_valor?: string | null;
        tipo: 'sucursal' | 'producto' | 'frecuencia' | 'usuario' | 'estatus' | 'puesto' | 'cliente';
        valor_origen: string;
    }>;
}

/** Asignar — organizacion dispositivos — POST /api/v1/organizacion/dispositivos/{dispositivo}/asignar (permiso organizacion.dispositivo.asignar) */
export interface OrganizacionDispositivosAsignarRuta {
    dispositivo: Uuid;
}
/** Asignar — organizacion dispositivos — POST /api/v1/organizacion/dispositivos/{dispositivo}/asignar (permiso organizacion.dispositivo.asignar) */
export interface OrganizacionDispositivosAsignarCuerpo {
    /** Condicional: present */
    usuario: Uuid | null;
}

/** Autorizar — organizacion dispositivos — POST /api/v1/organizacion/dispositivos/{dispositivo}/autorizar (permiso organizacion.dispositivo.autorizar) */
export interface OrganizacionDispositivosAutorizarRuta {
    dispositivo: Uuid;
}
/** Autorizar — organizacion dispositivos — POST /api/v1/organizacion/dispositivos/{dispositivo}/autorizar (permiso organizacion.dispositivo.autorizar) */
export interface OrganizacionDispositivosAutorizarCuerpo {
    motivo?: string | null;
}

/** Bloquear — organizacion dispositivos — POST /api/v1/organizacion/dispositivos/{dispositivo}/bloquear (permiso organizacion.dispositivo.bloquear) */
export interface OrganizacionDispositivosBloquearRuta {
    dispositivo: Uuid;
}
/** Bloquear — organizacion dispositivos — POST /api/v1/organizacion/dispositivos/{dispositivo}/bloquear (permiso organizacion.dispositivo.bloquear) */
export interface OrganizacionDispositivosBloquearCuerpo {
    motivo?: string | null;
}

/** Revocar — organizacion dispositivos — POST /api/v1/organizacion/dispositivos/{dispositivo}/revocar (permiso organizacion.dispositivo.revocar) */
export interface OrganizacionDispositivosRevocarRuta {
    dispositivo: Uuid;
}
/** Revocar — organizacion dispositivos — POST /api/v1/organizacion/dispositivos/{dispositivo}/revocar (permiso organizacion.dispositivo.revocar) */
export interface OrganizacionDispositivosRevocarCuerpo {
    motivo?: string | null;
}

/** Ver — organizacion dispositivos — GET /api/v1/organizacion/dispositivos/{dispositivo} (permiso organizacion.dispositivo.ver) */
export interface OrganizacionDispositivosShowRuta {
    dispositivo: Uuid;
}

/** Cercanas — organizacion geocercas — GET /api/v1/organizacion/geocercas/cercanas (permiso organizacion.geocerca.ver) */
export interface OrganizacionGeocercasCercanasConsulta {
    latitud: number;
    longitud: number;
    radio_metros: number;
}

/** Evaluar — organizacion geocercas — POST /api/v1/organizacion/geocercas/{geocerca}/evaluar (permiso organizacion.geocerca.ver) */
export interface OrganizacionGeocercasEvaluarRuta {
    geocerca: Uuid;
}
/** Evaluar — organizacion geocercas — POST /api/v1/organizacion/geocercas/{geocerca}/evaluar (permiso organizacion.geocerca.ver) */
export interface OrganizacionGeocercasEvaluarCuerpo {
    latitud: number;
    longitud: number;
    precision_metros?: number | null;
}

/** Ver — organizacion geocercas — GET /api/v1/organizacion/geocercas/{geocerca} (permiso organizacion.geocerca.ver) */
export interface OrganizacionGeocercasShowRuta {
    geocerca: Uuid;
}

/** Crear — organizacion geocercas — POST /api/v1/organizacion/geocercas (permiso organizacion.geocerca.crear) */
export interface OrganizacionGeocercasStoreCuerpo {
    /** Condicional: sometimes */
    activa?: boolean;
    /** Condicional: required_if:tipo,poligono */
    geometria?: {
        /** Condicional: required_with:geometria */
        coordinates?: unknown[];
        /** Condicional: required_with:geometria */
        type?: 'Polygon' | 'MultiPolygon';
    } | null;
    /** Condicional: required_if:tipo,circulo */
    latitud?: number | null;
    /** Condicional: required_if:tipo,circulo */
    longitud?: number | null;
    nombre: string;
    /** Condicional: required_if:tipo,circulo */
    radio_metros?: number | null;
    tipo: 'circulo' | 'poligono';
    /** Condicional: sometimes */
    vinculo?: {
        /** Condicional: required_with:vinculo */
        tipo?: 'sucursal' | 'nodo_operativo' | 'ruta';
        /** Condicional: required_with:vinculo */
        uuid?: Uuid;
    } | null;
}

/** Actualizar — organizacion geocercas — PATCH /api/v1/organizacion/geocercas/{geocerca} (permiso organizacion.geocerca.desactivar) */
export interface OrganizacionGeocercasUpdateRuta {
    geocerca: Uuid;
}
/** Actualizar — organizacion geocercas — PATCH /api/v1/organizacion/geocercas/{geocerca} (permiso organizacion.geocerca.desactivar) */
export interface OrganizacionGeocercasUpdateCuerpo {
    /** Condicional: sometimes */
    activa?: boolean;
    /** Condicional: required_if:tipo,poligono */
    geometria?: {
        /** Condicional: required_with:geometria */
        coordinates?: unknown[];
        /** Condicional: required_with:geometria */
        type?: 'Polygon' | 'MultiPolygon';
    } | null;
    /** Condicional: required_if:tipo,circulo */
    latitud?: number | null;
    /** Condicional: required_if:tipo,circulo */
    longitud?: number | null;
    nombre: string;
    /** Condicional: required_if:tipo,circulo */
    radio_metros?: number | null;
    tipo: 'circulo' | 'poligono';
    /** Condicional: sometimes */
    vinculo?: {
        /** Condicional: required_with:vinculo */
        tipo?: 'sucursal' | 'nodo_operativo' | 'ruta';
        /** Condicional: required_with:vinculo */
        uuid?: Uuid;
    } | null;
}

/** Eliminar — organizacion horarios — DELETE /api/v1/organizacion/horarios/{horario} (permiso organizacion.horario.eliminar) */
export interface OrganizacionHorariosDestroyRuta {
    horario: Uuid;
}

/** Actualizar — organizacion horarios — PATCH /api/v1/organizacion/horarios/{horario} (permiso organizacion.horario.editar) */
export interface OrganizacionHorariosUpdateRuta {
    horario: Uuid;
}

/** Estado — organizacion nodos — POST /api/v1/organizacion/nodos/{nodo}/estado (permiso organizacion.nodo.cambiar_estado) */
export interface OrganizacionNodosEstadoRuta {
    nodo: Uuid;
}
/** Estado — organizacion nodos — POST /api/v1/organizacion/nodos/{nodo}/estado (permiso organizacion.nodo.cambiar_estado) */
export interface OrganizacionNodosEstadoCuerpo {
    estado_operativo: 'activo' | 'suspendido' | 'inactivo' | 'cerrado';
    motivo?: string | null;
}

/** Responsable — organizacion nodos — POST /api/v1/organizacion/nodos/{nodo}/responsable (permiso organizacion.nodo.asignar_responsable) */
export interface OrganizacionNodosResponsableRuta {
    nodo: Uuid;
}
/** Responsable — organizacion nodos — POST /api/v1/organizacion/nodos/{nodo}/responsable (permiso organizacion.nodo.asignar_responsable) */
export interface OrganizacionNodosResponsableCuerpo {
    motivo?: string | null;
    /** Condicional: present */
    responsable: Uuid | null;
}

/** Ver — organizacion nodos — GET /api/v1/organizacion/nodos/{nodo} (permiso organizacion.nodo.ver) */
export interface OrganizacionNodosShowRuta {
    nodo: Uuid;
}

/** Actualizar — organizacion nodos — PATCH /api/v1/organizacion/nodos/{nodo} (permiso organizacion.nodo.editar) */
export interface OrganizacionNodosUpdateRuta {
    nodo: Uuid;
}

/** Estado — organizacion regiones — POST /api/v1/organizacion/regiones/{region}/estado (permiso organizacion.region.desactivar) */
export interface OrganizacionRegionesEstadoRuta {
    region: Uuid;
}
/** Estado — organizacion regiones — POST /api/v1/organizacion/regiones/{region}/estado (permiso organizacion.region.desactivar) */
export interface OrganizacionRegionesEstadoCuerpo {
    estado: 'activa' | 'inactiva';
    motivo?: string | null;
}

/** Ver — organizacion regiones — GET /api/v1/organizacion/regiones/{region} (permiso organizacion.region.ver) */
export interface OrganizacionRegionesShowRuta {
    region: Uuid;
}

/** Actualizar — organizacion regiones — PATCH /api/v1/organizacion/regiones/{region} (permiso organizacion.region.editar) */
export interface OrganizacionRegionesUpdateRuta {
    region: Uuid;
}

/** Cercanas — organizacion sucursales — GET /api/v1/organizacion/sucursales/cercanas (permiso organizacion.sucursal.ver) */
export interface OrganizacionSucursalesCercanasConsulta {
    latitud: number;
    longitud: number;
    radio_metros: number;
}

/** Estado — organizacion sucursales — POST /api/v1/organizacion/sucursales/{sucursal}/estado (permiso organizacion.sucursal.desactivar) */
export interface OrganizacionSucursalesEstadoRuta {
    sucursal: Uuid;
}
/** Estado — organizacion sucursales — POST /api/v1/organizacion/sucursales/{sucursal}/estado (permiso organizacion.sucursal.desactivar) */
export interface OrganizacionSucursalesEstadoCuerpo {
    estado: 'activa' | 'inactiva';
    motivo?: string | null;
}

/** Ver — organizacion sucursales — GET /api/v1/organizacion/sucursales/{sucursal} (permiso organizacion.sucursal.ver) */
export interface OrganizacionSucursalesShowRuta {
    sucursal: Uuid;
}

/** Actualizar — organizacion sucursales — PATCH /api/v1/organizacion/sucursales/{sucursal} (permiso organizacion.sucursal.editar) */
export interface OrganizacionSucursalesUpdateRuta {
    sucursal: Uuid;
}

/** Actualizar — organizacion temporadas — PUT /api/v1/organizacion/temporadas (permiso organizacion.temporada.configurar) */
export interface OrganizacionTemporadasUpdateCuerpo {
    /** Condicional: sometimes */
    excluidas?: {
        array?: string;
    };
    /** Condicional: sometimes */
    forzada?: 'ano_nuevo' | 'dia_de_reyes' | 'amor_y_amistad' | 'dia_de_la_mujer' | 'primavera' | 'dia_del_nino' | 'dia_del_trabajo' | 'dia_de_las_madres' | 'dia_del_padre' | 'verano' | 'fiestas_patrias' | 'dia_de_muertos' | 'dia_del_hombre' | 'navidad' | 'fin_de_ano' | null;
    /** Condicional: sometimes */
    habilitadas?: boolean;
}

/** Actualizar — organizacion tipos-nodo — PATCH /api/v1/organizacion/tipos-nodo/{tipoNodo} (permiso organizacion.tipo_nodo.desactivar) */
export interface OrganizacionTiposNodoUpdateRuta {
    tipoNodo: Uuid;
}

/** Estado — organizacion zonas — POST /api/v1/organizacion/zonas/{zona}/estado (permiso organizacion.zona.desactivar) */
export interface OrganizacionZonasEstadoRuta {
    zona: Uuid;
}
/** Estado — organizacion zonas — POST /api/v1/organizacion/zonas/{zona}/estado (permiso organizacion.zona.desactivar) */
export interface OrganizacionZonasEstadoCuerpo {
    estado: 'activa' | 'inactiva';
    motivo?: string | null;
}

/** Ver — organizacion zonas — GET /api/v1/organizacion/zonas/{zona} (permiso organizacion.zona.ver) */
export interface OrganizacionZonasShowRuta {
    zona: Uuid;
}

/** Actualizar — organizacion zonas — PATCH /api/v1/organizacion/zonas/{zona} (permiso organizacion.zona.editar) */
export interface OrganizacionZonasUpdateRuta {
    zona: Uuid;
}

/** Agregar — originacion avales — POST /api/v1/originacion/solicitudes/{solicitud}/avales (permiso originacion.aval.gestionar) */
export interface OriginacionAvalesAgregarRuta {
    solicitud: string;
}
/** Agregar — originacion avales — POST /api/v1/originacion/solicitudes/{solicitud}/avales (permiso originacion.aval.gestionar) */
export interface OriginacionAvalesAgregarCuerpo {
    relacion: Uuid;
}

/** Retirar — originacion avales — DELETE /api/v1/originacion/avales/{aval} (permiso originacion.aval.gestionar) */
export interface OriginacionAvalesRetirarRuta {
    aval: string;
}

/** Agregar — originacion comites miembros — POST /api/v1/originacion/comites/{comite}/miembros (permiso originacion.comite.gestionar) */
export interface OriginacionComitesMiembrosAgregarRuta {
    comite: string;
}
/** Agregar — originacion comites miembros — POST /api/v1/originacion/comites/{comite}/miembros (permiso originacion.comite.gestionar) */
export interface OriginacionComitesMiembrosAgregarCuerpo {
    rol: 'presidente' | 'secretario' | 'vocal';
    usuario: Uuid;
}

/** Retirar — originacion comites miembros — DELETE /api/v1/originacion/miembros-comite/{miembro} (permiso originacion.comite.gestionar) */
export interface OriginacionComitesMiembrosRetirarRuta {
    miembro: string;
}

/** Crear — originacion comites — POST /api/v1/originacion/comites (permiso originacion.comite.gestionar) */
export interface OriginacionComitesStoreCuerpo {
    miembros: Array<{
        rol: 'presidente' | 'secretario' | 'vocal';
        usuario: Uuid;
    }>;
    nombre: string;
    quorum: number;
    /** Condicional: sometimes */
    sucursal?: Uuid | null;
}

/** Descargar — originacion contratos — GET /api/v1/originacion/contratos/{contrato}/descargar (permiso originacion.contrato.descargar) */
export interface OriginacionContratosDescargarRuta {
    contrato: string;
}

/** Listar — originacion contratos — GET /api/v1/originacion/contratos (permiso originacion.solicitud.ver) */
export interface OriginacionContratosIndexConsulta {
    /** Condicional: sometimes */
    estado?: 'generado' | 'firmado' | 'cancelado';
    /** Condicional: sometimes */
    numero_contrato?: string;
    /** Condicional: sometimes */
    prefijo?: boolean;
}

/** Ver — originacion contratos — GET /api/v1/originacion/contratos/{contrato} (permiso originacion.solicitud.ver) */
export interface OriginacionContratosShowRuta {
    contrato: string;
}

/** Guardar — originacion estudio — PUT /api/v1/originacion/solicitudes/{solicitud}/estudio (permiso originacion.expediente.capturar) */
export interface OriginacionEstudioGuardarRuta {
    solicitud: string;
}
/** Guardar — originacion estudio — PUT /api/v1/originacion/solicitudes/{solicitud}/estudio (permiso originacion.expediente.capturar) */
export interface OriginacionEstudioGuardarCuerpo {
    /** Condicional: sometimes */
    anios_residencia?: number | null;
    /** Condicional: sometimes */
    antiguedad_empleo_meses?: number | null;
    /** Condicional: sometimes */
    antiguedad_negocio_meses?: number | null;
    /** Condicional: sometimes */
    dependientes_economicos?: number | null;
    /** Condicional: sometimes */
    escolaridad?: string | null;
    fuente_ingresos: 'empleo' | 'negocio_propio' | 'pension' | 'remesas' | 'mixto' | 'otro';
    gastos_familiares_mensuales?: string;
    /** Condicional: sometimes */
    giro_negocio?: string | null;
    ingreso_principal_mensual?: string;
    /** Condicional: sometimes */
    observaciones?: string | null;
    /** Condicional: sometimes */
    ocupacion?: string | null;
    /** Condicional: sometimes */
    otros_egresos_mensuales?: string;
    /** Condicional: sometimes */
    otros_ingresos_mensuales?: string;
    /** Condicional: sometimes */
    pagos_deudas_mensuales?: string;
    /** Condicional: sometimes */
    renta_vivienda_mensual?: string;
    /** Condicional: sometimes */
    tipo_vivienda?: 'propia' | 'rentada' | 'familiar' | 'hipotecada' | 'otra' | null;
}

/** Agregar — originacion garantias — POST /api/v1/originacion/solicitudes/{solicitud}/garantias (permiso originacion.garantia.gestionar) */
export interface OriginacionGarantiasAgregarRuta {
    solicitud: string;
}
/** Agregar — originacion garantias — POST /api/v1/originacion/solicitudes/{solicitud}/garantias (permiso originacion.garantia.gestionar) */
export interface OriginacionGarantiasAgregarCuerpo {
    descripcion: string;
    /** Condicional: sometimes */
    documentos?: Uuid[];
    /** Condicional: sometimes */
    moneda?: string;
    /** Condicional: sometimes */
    propietario?: Uuid | null;
    tipo: 'prendaria' | 'hipotecaria' | 'liquida' | 'fiduciaria' | 'otra';
    /** Condicional: sometimes */
    valor_avaluo?: string | null;
    valor_estimado: string;
}

/** Retirar — originacion garantias — DELETE /api/v1/originacion/garantias/{garantia} (permiso originacion.garantia.gestionar) */
export interface OriginacionGarantiasRetirarRuta {
    garantia: string;
}

/** Tiempos — originacion metricas — GET /api/v1/originacion/metricas/tiempos-por-estado (permiso originacion.metricas.ver) */
export interface OriginacionMetricasTiemposConsulta {
    /** Condicional: sometimes */
    desde?: string;
    /** Condicional: sometimes */
    hasta?: string;
    /** Condicional: sometimes */
    producto?: Uuid;
    /** Condicional: sometimes */
    sucursal?: Uuid;
}

/** Crear — originacion motivos rechazo — POST /api/v1/originacion/motivos-rechazo (permiso originacion.motivo_rechazo.gestionar) */
export interface OriginacionMotivosRechazoStoreCuerpo {
    categoria: 'perfil_crediticio' | 'documentacion' | 'capacidad_pago' | 'buro' | 'pld' | 'otro';
    clave: string;
    nombre: string;
}

/** Actualizar — originacion motivos rechazo — PATCH /api/v1/originacion/motivos-rechazo/{motivo} (permiso originacion.motivo_rechazo.gestionar) */
export interface OriginacionMotivosRechazoUpdateRuta {
    motivo: string;
}
/** Actualizar — originacion motivos rechazo — PATCH /api/v1/originacion/motivos-rechazo/{motivo} (permiso originacion.motivo_rechazo.gestionar) */
export interface OriginacionMotivosRechazoUpdateCuerpo {
    /** Condicional: sometimes */
    activo?: boolean;
    /** Condicional: sometimes */
    categoria?: 'perfil_crediticio' | 'documentacion' | 'capacidad_pago' | 'buro' | 'pld' | 'otro';
    /** Condicional: sometimes */
    nombre?: string;
}

/** Guardar — originacion parametros — PUT /api/v1/originacion/parametros-evaluacion (permiso originacion.parametros_evaluacion.gestionar) */
export interface OriginacionParametrosGuardarCuerpo {
    /** Condicional: sometimes */
    distancia_maxima_visita_metros?: string;
    /** Condicional: sometimes */
    incluir_deudas_en_egresos?: boolean;
    /** Condicional: sometimes */
    producto?: Uuid | null;
    /** Condicional: sometimes */
    puntaje_minimo_sugerir_aprobar?: number;
    ratio_maximo_cuota_ingreso: string;
}

/** Rechazos — originacion personas — GET /api/v1/originacion/personas/{persona}/rechazos (permiso originacion.historial_rechazos.ver) */
export interface OriginacionPersonasRechazosRuta {
    persona: string;
}

/** Registrar — originacion plantillas — POST /api/v1/originacion/plantillas-contrato (permiso originacion.plantilla_contrato.gestionar) */
export interface OriginacionPlantillasRegistrarCuerpo {
    codigo: string;
    /** Condicional: sometimes */
    es_ejemplo?: boolean;
    /** Condicional: sometimes */
    producto?: Uuid | null;
    version: string;
    vista: string;
}

/** Convertir — originacion prospectos — POST /api/v1/originacion/prospectos/{prospecto}/convertir (permiso originacion.prospecto.convertir) */
export interface OriginacionProspectosConvertirRuta {
    prospecto: string;
}
/** Convertir — originacion prospectos — POST /api/v1/originacion/prospectos/{prospecto}/convertir (permiso originacion.prospecto.convertir) */
export interface OriginacionProspectosConvertirCuerpo {
    /** Condicional: required_without:persona */
    datos_persona?: {
        /** Condicional: sometimes */
        curp?: string | null;
        /** Condicional: sometimes */
        fecha_nacimiento?: string | null;
        /** Condicional: required_with:datos_persona */
        nombres?: string;
        /** Condicional: required_with:datos_persona */
        primer_apellido?: string;
        /** Condicional: sometimes */
        segundo_apellido?: string | null;
        /** Condicional: required_with:datos_persona */
        tipo?: 'fisica';
    } | null;
    /** Condicional: required_without:datos_persona */
    persona?: Uuid | null;
    /** Condicional: sometimes */
    segmento?: string | null;
}

/** Descartar — originacion prospectos — POST /api/v1/originacion/prospectos/{prospecto}/descartar (permiso originacion.prospecto.descartar) */
export interface OriginacionProspectosDescartarRuta {
    prospecto: string;
}
/** Descartar — originacion prospectos — POST /api/v1/originacion/prospectos/{prospecto}/descartar (permiso originacion.prospecto.descartar) */
export interface OriginacionProspectosDescartarCuerpo {
    motivo: string;
}

/** Listar — originacion prospectos — GET /api/v1/originacion/prospectos (permiso originacion.prospecto.ver) */
export interface OriginacionProspectosIndexConsulta {
    /** Condicional: sometimes */
    asignado_a?: Uuid;
    /** Condicional: sometimes */
    estado?: 'nuevo' | 'contactado' | 'calificado' | 'convertido' | 'descartado';
    /** Condicional: sometimes */
    origen?: 'referido' | 'campana' | 'visita_campo' | 'sucursal' | 'web' | 'app' | 'telefono' | 'otro';
    /** Condicional: sometimes */
    sucursal?: Uuid;
}

/** Ver — originacion prospectos — GET /api/v1/originacion/prospectos/{prospecto} (permiso originacion.prospecto.ver) */
export interface OriginacionProspectosShowRuta {
    prospecto: string;
}

/** Actualizar — originacion prospectos — PATCH /api/v1/originacion/prospectos/{prospecto} (permiso originacion.prospecto.editar) */
export interface OriginacionProspectosUpdateRuta {
    prospecto: string;
}

/** Publicar — originacion reglas — POST /api/v1/originacion/reglas-evaluacion (permiso originacion.regla_evaluacion.gestionar) */
export interface OriginacionReglasPublicarCuerpo {
    clave: string;
    /** Condicional: sometimes */
    decision_sugerida?: null;
    nombre: string;
    operador: 'lt' | 'lte' | 'gt' | 'gte' | 'eq' | 'neq';
    /** Condicional: sometimes */
    prioridad?: number;
    /** Condicional: sometimes */
    producto?: Uuid | null;
    /** Condicional: sometimes */
    puntaje?: number;
    valor: Decimal;
    variable: 'ratio_cuota_ingreso' | 'ingreso_disponible' | 'ingreso_total' | 'monto_solicitado' | 'plazo' | 'ciclo_cliente' | 'edad' | 'antiguedad_negocio_meses' | 'anios_residencia' | 'dependientes_economicos' | 'distancia_visita_metros' | 'visitas_negativas';
}

/** Retirar — originacion reglas — POST /api/v1/originacion/reglas-evaluacion/{regla}/retirar (permiso originacion.regla_evaluacion.gestionar) */
export interface OriginacionReglasRetirarRuta {
    regla: string;
}

/** Abrir — originacion sesiones — POST /api/v1/originacion/comites/{comite}/sesiones (permiso originacion.sesion_comite.gestionar) */
export interface OriginacionSesionesAbrirRuta {
    comite: string;
}
/** Abrir — originacion sesiones — POST /api/v1/originacion/comites/{comite}/sesiones (permiso originacion.sesion_comite.gestionar) */
export interface OriginacionSesionesAbrirCuerpo {
    /** Condicional: sometimes */
    fecha_sesion?: string;
}

/** Cerrar — originacion sesiones — POST /api/v1/originacion/sesiones-comite/{sesion}/cerrar (permiso originacion.sesion_comite.gestionar) */
export interface OriginacionSesionesCerrarRuta {
    sesion: string;
}

/** Listar — originacion sesiones — GET /api/v1/originacion/sesiones-comite (permiso originacion.comite.ver) */
export interface OriginacionSesionesIndexConsulta {
    /** Condicional: sometimes */
    estado?: 'abierta' | 'cerrada';
}

/** Ver — originacion sesiones — GET /api/v1/originacion/sesiones-comite/{sesion} (permiso originacion.comite.ver) */
export interface OriginacionSesionesShowRuta {
    sesion: string;
}

/** Simular — originacion simulaciones — POST /api/v1/originacion/simulaciones (permiso originacion.simulacion.simular) */
export interface OriginacionSimulacionesSimularCuerpo {
    /** Condicional: sometimes */
    cliente?: Uuid | null;
    /** Condicional: sometimes */
    fecha_desembolso?: string;
    /** Condicional: sometimes */
    fecha_primer_pago?: string | null;
    frecuencia: 'diaria' | 'semanal' | 'catorcenal' | 'quincenal' | 'mensual' | 'bimestral' | 'trimestral' | 'semestral' | 'anual';
    monto: string;
    /** Condicional: sometimes */
    periodos_gracia?: number;
    plazo: number;
    producto: Uuid;
    /** Condicional: sometimes */
    sucursal?: Uuid | null;
}

/** Aceptar contrapropuesta — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/aceptar_contrapropuesta (permiso originacion.solicitud.responder_contrapropuesta) */
export interface OriginacionSolicitudesAceptarContrapropuestaRuta {
    solicitud: string;
}
/** Aceptar contrapropuesta — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/aceptar_contrapropuesta (permiso originacion.solicitud.responder_contrapropuesta) */
export interface OriginacionSolicitudesAceptarContrapropuestaCuerpo {
    /** Condicional: sometimes */
    motivo?: string | null;
}

/** Aprobar — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/aprobar (permiso originacion.solicitud.aprobar) */
export interface OriginacionSolicitudesAprobarRuta {
    solicitud: string;
}
/** Aprobar — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/aprobar (permiso originacion.solicitud.aprobar) */
export interface OriginacionSolicitudesAprobarCuerpo {
    /** Condicional: sometimes */
    comentario?: string | null;
}

/** Cancelar — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/cancelar (permiso originacion.solicitud.cancelar) */
export interface OriginacionSolicitudesCancelarRuta {
    solicitud: string;
}
/** Cancelar — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/cancelar (permiso originacion.solicitud.cancelar) */
export interface OriginacionSolicitudesCancelarCuerpo {
    motivo: string;
}

/** Contraproponer — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/contraproponer (permiso originacion.solicitud.contraproponer) */
export interface OriginacionSolicitudesContraproponerRuta {
    solicitud: string;
}
/** Contraproponer — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/contraproponer (permiso originacion.solicitud.contraproponer) */
export interface OriginacionSolicitudesContraproponerCuerpo {
    /** Condicional: sometimes */
    fecha_desembolso_estimada?: string;
    /** Condicional: sometimes */
    fecha_primer_pago_estimada?: string | null;
    frecuencia: 'diaria' | 'semanal' | 'catorcenal' | 'quincenal' | 'mensual' | 'bimestral' | 'trimestral' | 'semestral' | 'anual';
    monto: string;
    motivo: string;
    /** Condicional: sometimes */
    periodos_gracia?: number;
    plazo: number;
}

/** Devolver — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/devolver (permiso originacion.solicitud.devolver) */
export interface OriginacionSolicitudesDevolverRuta {
    solicitud: string;
}
/** Devolver — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/devolver (permiso originacion.solicitud.devolver) */
export interface OriginacionSolicitudesDevolverCuerpo {
    observaciones: string;
}

/** Dictaminar — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/dictaminar (permiso originacion.solicitud.dictaminar) */
export interface OriginacionSolicitudesDictaminarRuta {
    solicitud: string;
}
/** Dictaminar — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/dictaminar (permiso originacion.solicitud.dictaminar) */
export interface OriginacionSolicitudesDictaminarCuerpo {
    /** Condicional: sometimes */
    condiciones_propuestas?: string | null;
    /** Condicional: sometimes */
    frecuencia_propuesta?: 'diaria' | 'semanal' | 'catorcenal' | 'quincenal' | 'mensual' | 'bimestral' | 'trimestral' | 'semestral' | 'anual' | null;
    justificacion: string;
    /** Condicional: sometimes */
    monto_propuesto?: string | null;
    /** Condicional: sometimes */
    plazo_propuesto?: number | null;
    recomendacion: 'aprobar' | 'rechazar' | 'contraproponer';
}

/** Enviar a comite — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/enviar_a_comite (permiso originacion.solicitud.enviar_a_comite) */
export interface OriginacionSolicitudesEnviarAComiteRuta {
    solicitud: string;
}
/** Enviar a comite — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/enviar_a_comite (permiso originacion.solicitud.enviar_a_comite) */
export interface OriginacionSolicitudesEnviarAComiteCuerpo {
    /** Condicional: sometimes */
    motivo?: string | null;
    sesion: Uuid;
}

/** Enviar a revision — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/enviar_a_revision (permiso originacion.solicitud.enviar_a_revision) */
export interface OriginacionSolicitudesEnviarARevisionRuta {
    solicitud: string;
}
/** Enviar a revision — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/enviar_a_revision (permiso originacion.solicitud.enviar_a_revision) */
export interface OriginacionSolicitudesEnviarARevisionCuerpo {
    /** Condicional: sometimes */
    motivo?: string | null;
}

/** Etiquetas — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/etiquetas (permiso originacion.solicitud.etiquetar) */
export interface OriginacionSolicitudesEtiquetasRuta {
    solicitud: string;
}
/** Etiquetas — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/etiquetas (permiso originacion.solicitud.etiquetar) */
export interface OriginacionSolicitudesEtiquetasCuerpo {
    /** Condicional: sometimes */
    agregar?: string[];
    /** Condicional: sometimes */
    quitar?: string[];
}

/** Evaluar — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/evaluar (permiso originacion.solicitud.evaluar) */
export interface OriginacionSolicitudesEvaluarRuta {
    solicitud: string;
}
/** Evaluar — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/evaluar (permiso originacion.solicitud.evaluar) */
export interface OriginacionSolicitudesEvaluarCuerpo {
    /** Condicional: sometimes */
    consentimiento?: Uuid | null;
    /** Condicional: sometimes */
    consultar_buro?: boolean;
    /** Condicional: sometimes */
    tipo_consulta?: 'prospector' | 'informe_completo' | 'score';
}

/** Excepciones — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/excepciones (permiso originacion.excepcion.autorizar) */
export interface OriginacionSolicitudesExcepcionesRuta {
    solicitud: string;
}
/** Excepciones — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/excepciones (permiso originacion.excepcion.autorizar) */
export interface OriginacionSolicitudesExcepcionesCuerpo {
    justificacion: string;
    tipo: 'elegibilidad' | 'exposicion' | 'capacidad_pago' | 'garantias';
}

/** Fuentes fondeo — originacion solicitudes — GET /api/v1/originacion/solicitudes/{solicitud}/fuentes-fondeo (permiso originacion.solicitud.ver) */
export interface OriginacionSolicitudesFuentesFondeoRuta {
    solicitud: string;
}

/** Generar contrato — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/generar_contrato (permiso originacion.contrato.generar) */
export interface OriginacionSolicitudesGenerarContratoRuta {
    solicitud: string;
}
/** Generar contrato — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/generar_contrato (permiso originacion.contrato.generar) */
export interface OriginacionSolicitudesGenerarContratoCuerpo {
    /** Condicional: sometimes */
    numero_reca?: string | null;
}

/** Historial — originacion solicitudes — GET /api/v1/originacion/solicitudes/{solicitud}/historial (permiso originacion.solicitud.ver) */
export interface OriginacionSolicitudesHistorialRuta {
    solicitud: string;
}

/** Listar — originacion solicitudes — GET /api/v1/originacion/solicitudes (permiso originacion.solicitud.ver) */
export interface OriginacionSolicitudesIndexConsulta {
    /** Condicional: sometimes */
    cliente?: Uuid;
    /** Condicional: sometimes */
    desde?: string;
    /** Condicional: sometimes */
    ejecutivo?: Uuid;
    /** Condicional: sometimes */
    estado?: 'captura' | 'en_mesa_control' | 'en_investigacion' | 'en_analisis' | 'dictaminada' | 'en_comite' | 'aprobada' | 'rechazada' | 'contrapropuesta' | 'aceptada_por_cliente' | 'rechazada_por_cliente' | 'contrato_generado' | 'contrato_firmado' | 'lista_para_desembolso' | 'cancelada' | 'expirada' | 'devuelta_a_promotor';
    /** Condicional: sometimes */
    etiqueta?: string;
    /** Condicional: sometimes */
    folio?: string;
    /** Condicional: sometimes */
    hasta?: string;
    /** Condicional: sometimes */
    numero_contrato?: string;
    /** Condicional: sometimes */
    origen_credito?: 'nuevo' | 'renovacion' | 'reestructura' | 'refinanciamiento' | 'unificacion';
    /** Condicional: sometimes */
    promotor?: Uuid;
    /** Condicional: sometimes */
    subestatus?: string;
    /** Condicional: sometimes */
    sucursal?: Uuid;
}

/** Marcar lista — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/marcar_lista (permiso originacion.solicitud.marcar_lista) */
export interface OriginacionSolicitudesMarcarListaRuta {
    solicitud: string;
}
/** Marcar lista — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/marcar_lista (permiso originacion.solicitud.marcar_lista) */
export interface OriginacionSolicitudesMarcarListaCuerpo {
    /** Condicional: sometimes */
    motivo?: string | null;
}

/** Rechazar — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/rechazar (permiso originacion.solicitud.rechazar) */
export interface OriginacionSolicitudesRechazarRuta {
    solicitud: string;
}
/** Rechazar — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/rechazar (permiso originacion.solicitud.rechazar) */
export interface OriginacionSolicitudesRechazarCuerpo {
    comentario: string;
    motivo_rechazo: Uuid;
}

/** Rechazar contrapropuesta — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/rechazar_contrapropuesta (permiso originacion.solicitud.responder_contrapropuesta) */
export interface OriginacionSolicitudesRechazarContrapropuestaRuta {
    solicitud: string;
}
/** Rechazar contrapropuesta — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/rechazar_contrapropuesta (permiso originacion.solicitud.responder_contrapropuesta) */
export interface OriginacionSolicitudesRechazarContrapropuestaCuerpo {
    /** Condicional: sometimes */
    motivo?: string | null;
}

/** Registrar firma — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/registrar_firma (permiso originacion.contrato.registrar_firma) */
export interface OriginacionSolicitudesRegistrarFirmaRuta {
    solicitud: string;
}
/** Registrar firma — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/registrar_firma (permiso originacion.contrato.registrar_firma) */
export interface OriginacionSolicitudesRegistrarFirmaCuerpo {
    /** Condicional: sometimes */
    evidencia?: unknown[] | null;
    /** Condicional: sometimes */
    firmado_en?: string;
    metodo: 'autografa' | 'electronica';
    /** Condicional: required_unless:rol,empresa */
    persona?: Uuid | null;
    rol: 'titular' | 'aval' | 'representante' | 'empresa';
}

/** Registrar investigacion — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/registrar_investigacion (permiso originacion.solicitud.registrar_investigacion) */
export interface OriginacionSolicitudesRegistrarInvestigacionRuta {
    solicitud: string;
}
/** Registrar investigacion — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/registrar_investigacion (permiso originacion.solicitud.registrar_investigacion) */
export interface OriginacionSolicitudesRegistrarInvestigacionCuerpo {
    /** Condicional: sometimes */
    motivo?: string | null;
}

/** Ver — originacion solicitudes — GET /api/v1/originacion/solicitudes/{solicitud} (permiso originacion.solicitud.ver) */
export interface OriginacionSolicitudesShowRuta {
    solicitud: string;
}

/** Crear — originacion solicitudes — POST /api/v1/originacion/solicitudes (permiso originacion.solicitud.crear) */
export interface OriginacionSolicitudesStoreCuerpo {
    canal: 'sucursal' | 'campo' | 'app' | 'web' | 'telefono';
    cliente: Uuid;
    /** Condicional: sometimes */
    coordinador?: Uuid | null;
    destino: 'capital_trabajo' | 'activo_fijo' | 'consumo' | 'vivienda' | 'educacion' | 'salud' | 'pago_deudas' | 'otro';
    /** Condicional: sometimes */
    destino_detalle?: string | null;
    /** Condicional: sometimes */
    ejecutivo?: Uuid | null;
    /** Condicional: sometimes */
    etiquetas?: string[];
    fecha_desembolso_estimada: string;
    /** Condicional: sometimes */
    fecha_primer_pago_estimada?: string | null;
    frecuencia: 'diaria' | 'semanal' | 'catorcenal' | 'quincenal' | 'mensual' | 'bimestral' | 'trimestral' | 'semestral' | 'anual';
    /** Condicional: sometimes */
    fuente_fondeo_uuid?: Uuid | null;
    /** Condicional: sometimes */
    gestor?: Uuid | null;
    /** Condicional: sometimes */
    grupo_uuid?: Uuid | null;
    /** Condicional: sometimes */
    medio_divulgacion?: string | null;
    monto: string;
    /** Condicional: sometimes */
    nodo?: Uuid | null;
    /** Condicional: sometimes */
    origen_credito?: 'nuevo' | 'renovacion' | 'reestructura' | 'refinanciamiento' | 'unificacion';
    /** Condicional: sometimes */
    periodos_gracia?: number;
    plazo: number;
    producto: Uuid;
    /** Condicional: sometimes */
    promotor?: Uuid | null;
    /** Condicional: sometimes */
    prospecto?: Uuid | null;
    /** Condicional: sometimes */
    ruta_uuid?: Uuid | null;
    /** Condicional: sometimes */
    subestatus?: string | null;
    sucursal: Uuid;
}

/** Subestatus — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/subestatus (permiso originacion.solicitud.etiquetar) */
export interface OriginacionSolicitudesSubestatusRuta {
    solicitud: string;
}
/** Subestatus — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/subestatus (permiso originacion.solicitud.etiquetar) */
export interface OriginacionSolicitudesSubestatusCuerpo {
    /** Condicional: present */
    subestatus: string | null;
}

/** Actualizar — originacion solicitudes — PATCH /api/v1/originacion/solicitudes/{solicitud} (permiso originacion.solicitud.editar) */
export interface OriginacionSolicitudesUpdateRuta {
    solicitud: string;
}
/** Actualizar — originacion solicitudes — PATCH /api/v1/originacion/solicitudes/{solicitud} (permiso originacion.solicitud.editar) */
export interface OriginacionSolicitudesUpdateCuerpo {
    /** Condicional: sometimes */
    destino?: 'capital_trabajo' | 'activo_fijo' | 'consumo' | 'vivienda' | 'educacion' | 'salud' | 'pago_deudas' | 'otro';
    /** Condicional: sometimes */
    destino_detalle?: string | null;
    /** Condicional: sometimes */
    fecha_desembolso_estimada?: string;
    /** Condicional: sometimes */
    fecha_primer_pago_estimada?: string | null;
    /** Condicional: sometimes */
    frecuencia?: 'diaria' | 'semanal' | 'catorcenal' | 'quincenal' | 'mensual' | 'bimestral' | 'trimestral' | 'semestral' | 'anual';
    /** Condicional: sometimes */
    fuente_fondeo_uuid?: Uuid | null;
    /** Condicional: sometimes */
    grupo_uuid?: Uuid | null;
    /** Condicional: sometimes */
    monto?: string;
    /** Condicional: sometimes */
    periodos_gracia?: number;
    /** Condicional: sometimes */
    plazo?: number;
    /** Condicional: sometimes */
    ruta_uuid?: Uuid | null;
}

/** Validar mesa — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/validar_mesa (permiso originacion.solicitud.validar_mesa) */
export interface OriginacionSolicitudesValidarMesaRuta {
    solicitud: string;
}
/** Validar mesa — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/validar_mesa (permiso originacion.solicitud.validar_mesa) */
export interface OriginacionSolicitudesValidarMesaCuerpo {
    /** Condicional: sometimes */
    motivo?: string | null;
}

/** Verificaciones — originacion solicitudes — GET /api/v1/originacion/solicitudes/{solicitud}/verificaciones (permiso originacion.solicitud.ver) */
export interface OriginacionSolicitudesVerificacionesRuta {
    solicitud: string;
}

/** Votar — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/votar (permiso originacion.comite.votar) */
export interface OriginacionSolicitudesVotarRuta {
    solicitud: string;
}
/** Votar — originacion solicitudes — POST /api/v1/originacion/solicitudes/{solicitud}/votar (permiso originacion.comite.votar) */
export interface OriginacionSolicitudesVotarCuerpo {
    /** Condicional: sometimes */
    comentario?: string | null;
    voto: 'a_favor' | 'en_contra' | 'abstencion';
}

/** Cancelar — originacion visitas — POST /api/v1/originacion/visitas/{visita}/cancelar (permiso originacion.visita.programar) */
export interface OriginacionVisitasCancelarRuta {
    visita: string;
}
/** Cancelar — originacion visitas — POST /api/v1/originacion/visitas/{visita}/cancelar (permiso originacion.visita.programar) */
export interface OriginacionVisitasCancelarCuerpo {
    motivo: string;
}

/** Programar — originacion visitas — POST /api/v1/originacion/solicitudes/{solicitud}/visitas (permiso originacion.visita.programar) */
export interface OriginacionVisitasProgramarRuta {
    solicitud: string;
}
/** Programar — originacion visitas — POST /api/v1/originacion/solicitudes/{solicitud}/visitas (permiso originacion.visita.programar) */
export interface OriginacionVisitasProgramarCuerpo {
    /** Condicional: sometimes */
    domicilio?: Uuid | null;
    investigador: Uuid;
    programada_para: string;
    tipo: 'domicilio' | 'negocio';
}

/** Resultado — originacion visitas — POST /api/v1/originacion/visitas/{visita}/resultado (permiso originacion.visita.registrar) */
export interface OriginacionVisitasResultadoRuta {
    visita: string;
}
/** Resultado — originacion visitas — POST /api/v1/originacion/visitas/{visita}/resultado (permiso originacion.visita.registrar) */
export interface OriginacionVisitasResultadoCuerpo {
    /** Condicional: sometimes */
    evidencias?: Array<{
        /** Condicional: sometimes */
        capturada_en?: string;
        /** Condicional: sometimes */
        descripcion?: string | null;
        hash_sha256: string;
        mime: string;
        ruta: string;
        tamano_bytes: number;
        tipo: 'fotografia' | 'documento' | 'firma' | 'audio' | 'otro';
    }>;
    latitud?: string;
    longitud?: string;
    /** Condicional: sometimes */
    observaciones?: string | null;
    /** Condicional: required_with:latitud */
    origen_ubicacion?: 'gps_dispositivo' | 'captura_manual';
    /** Condicional: sometimes */
    precision_metros?: string | null;
    /** Condicional: sometimes */
    realizada_en?: string;
    resultado: 'positiva' | 'negativa' | 'no_localizado';
}

/** Aplicar — pagos — POST /api/v1/pagos/{pago}/aplicar (permiso pagos.pago.aplicar_revision) */
export interface PagosAplicarRuta {
    pago: Uuid;
}
/** Aplicar — pagos — POST /api/v1/pagos/{pago}/aplicar (permiso pagos.pago.aplicar_revision) */
export interface PagosAplicarCuerpo {
    credito_uuid?: Uuid | null;
}

/** Bancarios — pagos — POST /api/v1/pagos/bancarios (permiso pagos.pago.registrar_bancario) */
export interface PagosBancariosCuerpo {
    canal?: 'banco' | 'conciliacion' | 'app' | 'nomina' | null;
    credito_uuid?: Uuid | null;
    medio?: string | null;
    movimiento_bancario_uuid: Uuid;
}

/** Caja — pagos — POST /api/v1/pagos/caja (permiso pagos.pago.registrar_caja) */
export interface PagosCajaCuerpo {
    caja_uuid?: Uuid | null;
    credito_uuid: Uuid;
    estrategia_excedente?: 'pago_adelantado' | 'abono_capital_reduce_plazo' | 'abono_capital_reduce_cuota' | 'saldo_a_favor' | null;
    fecha_valor?: string | null;
    medio?: string | null;
    monto: Decimal;
    operacion?: string | null;
    referencia_externa?: string | null;
}

/** Campo — pagos — POST /api/v1/pagos/campo (permiso pagos.pago.registrar_campo) */
export interface PagosCampoCuerpo {
    caja_uuid?: Uuid | null;
    capturado_en?: string | null;
    /** Condicional: required_without:numero_contrato */
    credito_uuid?: Uuid | null;
    fecha_valor: string;
    folio_ticket?: string | null;
    medio?: string | null;
    monto: Decimal;
    numero_contrato?: string | null;
    origen_offline_uuid: Uuid;
    referencia_externa?: string | null;
}

/** Estado cuenta — pagos cliente — GET /api/v1/pagos/cliente/creditos/{credito}/estado-cuenta (permiso pagos.cliente.consultar) */
export interface PagosClienteEstadoCuentaRuta {
    credito: Uuid;
}
/** Estado cuenta — pagos cliente — GET /api/v1/pagos/cliente/creditos/{credito}/estado-cuenta (permiso pagos.cliente.consultar) */
export interface PagosClienteEstadoCuentaConsulta {
    desde?: string | null;
    hasta?: string | null;
}

/** Historial — pagos cliente — GET /api/v1/pagos/cliente/creditos/{credito}/historial (permiso pagos.cliente.consultar) */
export interface PagosClienteHistorialRuta {
    credito: Uuid;
}

/** Recibo — pagos cliente — GET /api/v1/pagos/cliente/recibos/{recibo} (permiso pagos.cliente.consultar) */
export interface PagosClienteReciboRuta {
    recibo: Uuid;
}

/** Recibo pdf — pagos cliente — GET /api/v1/pagos/cliente/recibos/{recibo}/pdf (permiso pagos.cliente.consultar) */
export interface PagosClienteReciboPdfRuta {
    recibo: Uuid;
}

/** Comprobante — pagos — GET /api/v1/pagos/{pago}/comprobante (permiso pagos.comprobante.ver) */
export interface PagosComprobanteRuta {
    pago: Uuid;
}

/** Estado cuenta — pagos — GET /api/v1/pagos/creditos/{credito}/estado-cuenta (permiso pagos.estado_cuenta.generar) */
export interface PagosEstadoCuentaRuta {
    credito: Uuid;
}
/** Estado cuenta — pagos — GET /api/v1/pagos/creditos/{credito}/estado-cuenta (permiso pagos.estado_cuenta.generar) */
export interface PagosEstadoCuentaConsulta {
    desde?: string | null;
    formato?: 'pdf' | 'json' | null;
    hasta?: string | null;
}

/** Historial — pagos — GET /api/v1/pagos/creditos/{credito}/historial (permiso pagos.historial.ver) */
export interface PagosHistorialRuta {
    credito: Uuid;
}
/** Historial — pagos — GET /api/v1/pagos/creditos/{credito}/historial (permiso pagos.historial.ver) */
export interface PagosHistorialConsulta {
    formato?: 'pdf' | 'json' | null;
}

/** Confirmar — pagos importaciones — POST /api/v1/pagos/importaciones/{importacion}/confirmar (permiso pagos.importacion.confirmar) */
export interface PagosImportacionesConfirmarRuta {
    importacion: Uuid;
}

/** Ver — pagos importaciones — GET /api/v1/pagos/importaciones/{importacion} (permiso pagos.importacion.ver) */
export interface PagosImportacionesShowRuta {
    importacion: Uuid;
}

/** Crear — pagos importaciones — POST /api/v1/pagos/importaciones (permiso pagos.importacion.crear) */
export interface PagosImportacionesStoreCuerpo {
    archivo: Blob;
    medio?: string | null;
    operacion?: string | null;
}

/** Listar — pagos — GET /api/v1/pagos (permiso pagos.pago.ver) */
export interface PagosIndexConsulta {
    credito_uuid?: Uuid | null;
    desde?: string | null;
    estado?: 'registrado' | 'aplicado' | 'aplicado_con_observacion' | 'en_revision' | 'reversado' | null;
    hasta?: string | null;
    por_pagina?: number | null;
}

/** Descargar — pagos lotes — GET /api/v1/pagos/documentos/lotes/{lote}/descargar (permiso pagos.estado_cuenta.lote) */
export interface PagosLotesDescargarRuta {
    lote: Uuid;
}

/** Ver — pagos lotes — GET /api/v1/pagos/documentos/lotes/{lote} (permiso pagos.estado_cuenta.lote) */
export interface PagosLotesShowRuta {
    lote: Uuid;
}

/** Crear — pagos lotes — POST /api/v1/pagos/documentos/lotes (permiso pagos.estado_cuenta.lote) */
export interface PagosLotesStoreCuerpo {
    creditos: Uuid[];
    desde?: string | null;
    hasta?: string | null;
    tipo: 'estado_cuenta' | 'historial';
}

/** Crear — pagos medios — POST /api/v1/pagos/medios (permiso pagos.medio.crear) */
export interface PagosMediosStoreCuerpo {
    codigo: string;
    cuenta_bancaria_uuid?: Uuid | null;
    cuenta_contable?: string | null;
    nombre: string;
    requiere_caja?: boolean;
    requiere_referencia?: boolean;
    tipo: 'efectivo' | 'transferencia_spei' | 'deposito_referenciado' | 'tarjeta_terminal' | 'descuento_nomina' | 'corresponsal' | 'app';
}

/** Actualizar — pagos medios — PATCH /api/v1/pagos/medios/{medio} (permiso pagos.medio.editar) */
export interface PagosMediosUpdateRuta {
    medio: Uuid;
}
/** Actualizar — pagos medios — PATCH /api/v1/pagos/medios/{medio} (permiso pagos.medio.editar) */
export interface PagosMediosUpdateCuerpo {
    /** Condicional: sometimes */
    activo?: boolean;
    /** Condicional: sometimes */
    cuenta_bancaria_uuid?: Uuid | null;
    /** Condicional: sometimes */
    cuenta_contable?: string | null;
    /** Condicional: sometimes */
    nombre?: string;
    /** Condicional: sometimes */
    requiere_referencia?: boolean;
}

/** Pdf — pagos recibos — GET /api/v1/pagos/recibos/{recibo}/pdf (permiso pagos.recibo.descargar) */
export interface PagosRecibosPdfRuta {
    recibo: Uuid;
}

/** Reimprimir — pagos recibos — POST /api/v1/pagos/recibos/{recibo}/reimpresiones (permiso pagos.recibo.reimprimir) */
export interface PagosRecibosReimprimirRuta {
    recibo: Uuid;
}
/** Reimprimir — pagos recibos — POST /api/v1/pagos/recibos/{recibo}/reimpresiones (permiso pagos.recibo.reimprimir) */
export interface PagosRecibosReimprimirCuerpo {
    formato?: 'pdf' | 'ticket' | null;
    motivo?: string | null;
}

/** Ver — pagos recibos — GET /api/v1/pagos/recibos/{recibo} (permiso pagos.recibo.ver) */
export interface PagosRecibosShowRuta {
    recibo: Uuid;
}

/** Validar — pagos recibos — GET /api/v1/pagos/validar-recibo/{empresa}/{recibo} */
export interface PagosRecibosValidarRuta {
    empresa: Uuid;
    recibo: Uuid;
}

/** Autorizar — pagos reversos — POST /api/v1/pagos/reversos/{reverso}/autorizar */
export interface PagosReversosAutorizarRuta {
    reverso: Uuid;
}

/** Listar — pagos reversos — GET /api/v1/pagos/reversos (permiso pagos.reverso.ver) */
export interface PagosReversosIndexConsulta {
    estado?: 'solicitado' | 'ejecutado' | 'rechazado' | null;
}

/** Rechazar — pagos reversos — POST /api/v1/pagos/reversos/{reverso}/rechazar (permiso pagos.reverso.rechazar) */
export interface PagosReversosRechazarRuta {
    reverso: Uuid;
}
/** Rechazar — pagos reversos — POST /api/v1/pagos/reversos/{reverso}/rechazar (permiso pagos.reverso.rechazar) */
export interface PagosReversosRechazarCuerpo {
    motivo: string;
}

/** Solicitar — pagos reversos — POST /api/v1/pagos/{pago}/reversos (permiso pagos.reverso.solicitar) */
export interface PagosReversosSolicitarRuta {
    pago: Uuid;
}
/** Solicitar — pagos reversos — POST /api/v1/pagos/{pago}/reversos (permiso pagos.reverso.solicitar) */
export interface PagosReversosSolicitarCuerpo {
    motivo: string;
}

/** Ver — pagos — GET /api/v1/pagos/{pago} (permiso pagos.pago.ver) */
export interface PagosShowRuta {
    pago: Uuid;
}

/** Simular — pagos — POST /api/v1/pagos/simular (permiso pagos.pago.simular) */
export interface PagosSimularCuerpo {
    credito_uuid: Uuid;
    estrategia_excedente?: 'pago_adelantado' | 'abono_capital_reduce_plazo' | 'abono_capital_reduce_cuota' | 'saldo_a_favor' | null;
    fecha_valor?: string | null;
    monto: Decimal;
}

/** Listar — personas bloqueos — GET /api/v1/personas/{persona}/bloqueos (permiso personas.bloqueo.ver) */
export interface PersonasBloqueosIndexRuta {
    persona: Uuid;
}

/** Levantar — personas bloqueos — POST /api/v1/bloqueos/{bloqueo}/levantar (permiso personas.bloqueo.levantar) */
export interface PersonasBloqueosLevantarRuta {
    bloqueo: Uuid;
}
/** Levantar — personas bloqueos — POST /api/v1/bloqueos/{bloqueo}/levantar (permiso personas.bloqueo.levantar) */
export interface PersonasBloqueosLevantarCuerpo {
    motivo: string;
}

/** Crear — personas bloqueos — POST /api/v1/personas/{persona}/bloqueos (permiso personas.bloqueo.crear) */
export interface PersonasBloqueosStoreRuta {
    persona: Uuid;
}
/** Crear — personas bloqueos — POST /api/v1/personas/{persona}/bloqueos (permiso personas.bloqueo.crear) */
export interface PersonasBloqueosStoreCuerpo {
    alcance?: 'empresa' | 'corporativo' | null;
    motivo: string;
    operaciones?: Array<'originacion' | 'renovacion' | 'desembolso' | 'reestructura' | 'registro_app'> | null;
    tipo: 'impago' | 'castigo' | 'fraude' | 'pld' | 'decision_comite' | 'otro';
    vigente_desde?: string | null;
    vigente_hasta?: string | null;
}

/** Verificar — personas bloqueos — GET /api/v1/personas/{persona}/bloqueos/verificacion (permiso personas.bloqueo.ver) */
export interface PersonasBloqueosVerificarRuta {
    persona: Uuid;
}
/** Verificar — personas bloqueos — GET /api/v1/personas/{persona}/bloqueos/verificacion (permiso personas.bloqueo.ver) */
export interface PersonasBloqueosVerificarConsulta {
    operacion: 'originacion' | 'renovacion' | 'desembolso' | 'reestructura' | 'registro_app';
}

/** Estado — personas clientes — POST /api/v1/clientes/{cliente}/estado (permiso personas.cliente.cambiar_estado) */
export interface PersonasClientesEstadoRuta {
    cliente: Uuid;
}
/** Estado — personas clientes — POST /api/v1/clientes/{cliente}/estado (permiso personas.cliente.cambiar_estado) */
export interface PersonasClientesEstadoCuerpo {
    estado: 'prospecto' | 'activo' | 'inactivo' | 'bloqueado' | 'baja';
    motivo: string;
}

/** Listar — personas clientes — GET /api/v1/clientes (permiso personas.cliente.buscar) */
export interface PersonasClientesIndexConsulta {
    estado?: 'prospecto' | 'activo' | 'inactivo' | 'bloqueado' | 'baja' | null;
    numero_cliente?: string | null;
    por_pagina?: number | null;
    q?: string | null;
}

/** Ver — personas clientes — GET /api/v1/clientes/{cliente} (permiso personas.cliente.ver) */
export interface PersonasClientesShowRuta {
    cliente: Uuid;
}

/** Crear — personas clientes — POST /api/v1/clientes (permiso personas.cliente.crear) */
export interface PersonasClientesStoreCuerpo {
    clasificacion?: string | null;
    estado?: null;
    persona_uuid: Uuid;
    segmento?: string | null;
}

/** Actualizar — personas clientes — PATCH /api/v1/clientes/{cliente} (permiso personas.cliente.editar) */
export interface PersonasClientesUpdateRuta {
    cliente: Uuid;
}
/** Actualizar — personas clientes — PATCH /api/v1/clientes/{cliente} (permiso personas.cliente.editar) */
export interface PersonasClientesUpdateCuerpo {
    /** Condicional: sometimes */
    clasificacion?: string | null;
    /** Condicional: sometimes */
    segmento?: string | null;
}

/** Vista integral — personas clientes — GET /api/v1/clientes/{cliente}/vista-integral (permiso personas.cliente.vista_integral) */
export interface PersonasClientesVistaIntegralRuta {
    cliente: Uuid;
}

/** Baja — personas colaboradores — POST /api/v1/colaboradores/{colaborador}/baja (permiso personas.colaborador.dar_baja) */
export interface PersonasColaboradoresBajaRuta {
    colaborador: Uuid;
}
/** Baja — personas colaboradores — POST /api/v1/colaboradores/{colaborador}/baja (permiso personas.colaborador.dar_baja) */
export interface PersonasColaboradoresBajaCuerpo {
    /** Condicional: sometimes */
    dejar_cartera_pendiente?: boolean;
    fecha_baja: string;
    motivo: string;
}

/** Listar — personas colaboradores — GET /api/v1/colaboradores (permiso personas.colaborador.ver) */
export interface PersonasColaboradoresIndexConsulta {
    estado?: 'activo' | 'suspendido' | 'baja' | null;
    numero_empleado?: string | null;
    por_pagina?: number | null;
}

/** Reactivar — personas colaboradores — POST /api/v1/colaboradores/{colaborador}/reactivar (permiso personas.colaborador.reactivar) */
export interface PersonasColaboradoresReactivarRuta {
    colaborador: Uuid;
}

/** Ver — personas colaboradores — GET /api/v1/colaboradores/{colaborador} (permiso personas.colaborador.ver) */
export interface PersonasColaboradoresShowRuta {
    colaborador: Uuid;
}

/** Crear — personas colaboradores — POST /api/v1/colaboradores (permiso personas.colaborador.crear) */
export interface PersonasColaboradoresStoreCuerpo {
    fecha_alta?: string | null;
    numero_empleado: string;
    persona_uuid: Uuid;
    puesto_uuid?: Uuid | null;
    sucursal_uuid?: Uuid | null;
    usuario_uuid?: Uuid | null;
}

/** Actualizar — personas colaboradores — PATCH /api/v1/colaboradores/{colaborador} (permiso personas.colaborador.editar) */
export interface PersonasColaboradoresUpdateRuta {
    colaborador: Uuid;
}
/** Actualizar — personas colaboradores — PATCH /api/v1/colaboradores/{colaborador} (permiso personas.colaborador.editar) */
export interface PersonasColaboradoresUpdateCuerpo {
    /** Condicional: sometimes */
    numero_empleado?: string;
    /** Condicional: sometimes */
    puesto_uuid?: Uuid | null;
    /** Condicional: sometimes */
    sucursal_uuid?: Uuid | null;
    /** Condicional: sometimes */
    usuario_uuid?: Uuid | null;
}

/** Revocar — personas consentimientos — POST /api/v1/consentimientos/{consentimiento}/revocar (permiso personas.consentimiento.revocar) */
export interface PersonasConsentimientosRevocarRuta {
    consentimiento: Uuid;
}
/** Revocar — personas consentimientos — POST /api/v1/consentimientos/{consentimiento}/revocar (permiso personas.consentimiento.revocar) */
export interface PersonasConsentimientosRevocarCuerpo {
    motivo: string;
}

/** Crear — personas consentimientos — POST /api/v1/personas/{persona}/consentimientos (permiso personas.consentimiento.registrar) */
export interface PersonasConsentimientosStoreRuta {
    persona: Uuid;
}
/** Crear — personas consentimientos — POST /api/v1/personas/{persona}/consentimientos (permiso personas.consentimiento.registrar) */
export interface PersonasConsentimientosStoreCuerpo {
    evidencia?: {
        dispositivo_id?: string | null;
        documento_uuid?: Uuid | null;
    } | null;
    medio: 'firma_autografa' | 'firma_electronica' | 'app' | 'web' | 'verbal_grabado';
    otorgado_en?: string | null;
    texto: string;
    tipo: 'tratamiento_datos' | 'consulta_buro' | 'geolocalizacion' | 'comunicaciones' | 'comunicaciones_comerciales';
    version_texto: string;
}

/** Crear — personas contactos — POST /api/v1/personas/{persona}/contactos (permiso personas.contacto.gestionar) */
export interface PersonasContactosStoreRuta {
    persona: Uuid;
}
/** Crear — personas contactos — POST /api/v1/personas/{persona}/contactos (permiso personas.contacto.gestionar) */
export interface PersonasContactosStoreCuerpo {
    etiqueta?: string | null;
    principal?: boolean | null;
    tipo: 'celular' | 'telefono_fijo' | 'correo' | 'whatsapp' | 'otro';
    valor: string;
}

/** Descargar — personas documentos — GET /api/v1/documentos/{documento}/descarga (permiso personas.documento.ver) */
export interface PersonasDocumentosDescargarRuta {
    documento: Uuid;
}

/** Listar — personas documentos — GET /api/v1/personas/{persona}/documentos (permiso personas.documento.ver) */
export interface PersonasDocumentosIndexRuta {
    persona: Uuid;
}

/** Crear — personas documentos — POST /api/v1/personas/{persona}/documentos (permiso personas.documento.subir) */
export interface PersonasDocumentosStoreRuta {
    persona: Uuid;
}
/** Crear — personas documentos — POST /api/v1/personas/{persona}/documentos (permiso personas.documento.subir) */
export interface PersonasDocumentosStoreCuerpo {
    archivo: Blob;
    tipo: 'identificacion_oficial' | 'comprobante_domicilio' | 'curp' | 'rfc_constancia' | 'comprobante_ingresos' | 'acta_constitutiva' | 'poder_notarial' | 'contrato' | 'fotografia' | 'otro';
    vigente_hasta?: string | null;
}

/** Validar — personas documentos — POST /api/v1/documentos/{documento}/validacion (permiso personas.documento.validar) */
export interface PersonasDocumentosValidarRuta {
    documento: Uuid;
}
/** Validar — personas documentos — POST /api/v1/documentos/{documento}/validacion (permiso personas.documento.validar) */
export interface PersonasDocumentosValidarCuerpo {
    /** Condicional: required_if:resultado,rechazado */
    motivo_rechazo?: string | null;
    resultado: 'validado' | 'rechazado';
}

/** Crear — personas domicilios — POST /api/v1/personas/{persona}/domicilios (permiso personas.domicilio.gestionar) */
export interface PersonasDomiciliosStoreRuta {
    persona: Uuid;
}
/** Crear — personas domicilios — POST /api/v1/personas/{persona}/domicilios (permiso personas.domicilio.gestionar) */
export interface PersonasDomiciliosStoreCuerpo {
    anios_residencia?: number | null;
    calle: string;
    codigo_postal?: string | null;
    colonia?: string | null;
    /** Condicional: required_with:latitud */
    consentimiento_uuid?: Uuid | null;
    entre_calles?: string | null;
    estado?: string | null;
    /** Condicional: required_with:longitud */
    latitud?: number | null;
    localidad?: string | null;
    /** Condicional: required_with:latitud */
    longitud?: number | null;
    municipio?: string | null;
    numero_exterior?: string | null;
    numero_interior?: string | null;
    /** Condicional: required_with:latitud */
    origen_ubicacion?: 'gps_dispositivo' | 'geocodificacion' | 'captura_manual' | null;
    pais?: string | null;
    precision_metros?: Decimal | null;
    referencias?: string | null;
    tipo: 'particular' | 'laboral' | 'negocio' | 'fiscal' | 'correspondencia' | 'otro';
    tipo_vivienda?: string | null;
}

/** Aplicar — personas fusiones — POST /api/v1/fusiones/{solicitud}/aplicar */
export interface PersonasFusionesAplicarRuta {
    solicitud: Uuid;
}

/** Crear — personas identificaciones — POST /api/v1/personas/{persona}/identificaciones (permiso personas.identificacion.gestionar) */
export interface PersonasIdentificacionesStoreRuta {
    persona: Uuid;
}
/** Crear — personas identificaciones — POST /api/v1/personas/{persona}/identificaciones (permiso personas.identificacion.gestionar) */
export interface PersonasIdentificacionesStoreCuerpo {
    emisor?: string | null;
    emitida_en?: string | null;
    numero: string;
    principal?: boolean | null;
    tipo: 'ine' | 'pasaporte' | 'cedula_profesional' | 'licencia' | 'forma_migratoria' | 'otra';
    vigente_hasta?: string | null;
}

/** Emitir — personas invitaciones — POST /api/v1/clientes/{cliente}/invitaciones (permiso personas.invitacion.emitir) */
export interface PersonasInvitacionesEmitirRuta {
    cliente: Uuid;
}

/** Listar — personas invitaciones — GET /api/v1/clientes/{cliente}/invitaciones (permiso personas.invitacion.ver) */
export interface PersonasInvitacionesIndexRuta {
    cliente: Uuid;
}

/** Revocar — personas invitaciones — POST /api/v1/invitaciones/{invitacion}/revocar (permiso personas.invitacion.revocar) */
export interface PersonasInvitacionesRevocarRuta {
    invitacion: Uuid;
}
/** Revocar — personas invitaciones — POST /api/v1/invitaciones/{invitacion}/revocar (permiso personas.invitacion.revocar) */
export interface PersonasInvitacionesRevocarCuerpo {
    motivo: string;
}

/** Mapear — personas people sucursales — PUT /api/v1/integraciones/people/sucursales/{peopleSucursal} (permiso personas.colaborador.sincronizar_people) */
export interface PersonasPeopleSucursalesMapearRuta {
    peopleSucursal: string;
}
/** Mapear — personas people sucursales — PUT /api/v1/integraciones/people/sucursales/{peopleSucursal} (permiso personas.colaborador.sincronizar_people) */
export interface PersonasPeopleSucursalesMapearCuerpo {
    /** Condicional: present */
    sucursal_uuid: {
        present?: string;
        uuid?: string;
    } | null;
}

/** Webhook — personas people — POST /api/v1/integraciones/people/webhook/{empresa} */
export interface PersonasPeopleWebhookRuta {
    empresa: string;
}
/** Webhook — personas people — POST /api/v1/integraciones/people/webhook/{empresa} */
export interface PersonasPeopleWebhookCuerpo {
    colaborador_id: number;
    evento: string;
    id_evento: Uuid;
}

/** Listar — personas personas datos — GET /api/v1/personas/{persona}/{tipo} (permiso personas.persona.ver_datos_sensibles) */
export interface PersonasPersonasDatosIndexRuta {
    persona: Uuid;
    tipo: string;
}

/** Duplicados — personas personas — GET /api/v1/personas/{persona}/duplicados (permiso personas.persona.buscar) */
export interface PersonasPersonasDuplicadosRuta {
    persona: Uuid;
}

/** Solicitar — personas personas fusiones — POST /api/v1/personas/{persona}/fusiones (permiso personas.persona.fusionar) */
export interface PersonasPersonasFusionesSolicitarRuta {
    persona: Uuid;
}
/** Solicitar — personas personas fusiones — POST /api/v1/personas/{persona}/fusiones (permiso personas.persona.fusionar) */
export interface PersonasPersonasFusionesSolicitarCuerpo {
    motivo: string;
    persona_destino_uuid: Uuid;
}

/** Listar — personas personas — GET /api/v1/personas (permiso personas.persona.buscar) */
export interface PersonasPersonasIndexConsulta {
    curp?: string | null;
    por_pagina?: number | null;
    q?: string | null;
    rfc?: string | null;
    tipo?: 'fisica' | 'moral' | null;
}

/** Ver — personas personas — GET /api/v1/personas/{persona} (permiso personas.persona.ver) */
export interface PersonasPersonasShowRuta {
    persona: Uuid;
}

/** Crear — personas personas — POST /api/v1/personas (permiso personas.persona.crear) */
export interface PersonasPersonasStoreCuerpo {
    actividad_economica?: string | null;
    curp?: string | null;
    dependientes_economicos?: number | null;
    egresos_mensuales?: Decimal | null;
    estado_civil?: string | null;
    fecha_constitucion?: string | null;
    fecha_nacimiento?: string | null;
    ingresos_mensuales?: Decimal | null;
    nacionalidad?: string | null;
    nombre_comercial?: string | null;
    /** Condicional: sometimes */
    nombres?: string;
    ocupacion?: string | null;
    /** Condicional: sometimes */
    primer_apellido?: string;
    /** Condicional: sometimes */
    razon_social?: string;
    rfc?: string | null;
    segundo_apellido?: string | null;
    sexo?: 'H' | 'M' | 'X' | null;
    /** Condicional: prohibited */
    tipo?: 'fisica' | 'moral';
}

/** Actualizar — personas personas — PATCH /api/v1/personas/{persona} (permiso personas.persona.editar) */
export interface PersonasPersonasUpdateRuta {
    persona: Uuid;
}
/** Actualizar — personas personas — PATCH /api/v1/personas/{persona} (permiso personas.persona.editar) */
export interface PersonasPersonasUpdateCuerpo {
    actividad_economica?: string | null;
    curp?: string | null;
    dependientes_economicos?: number | null;
    egresos_mensuales?: Decimal | null;
    estado_civil?: string | null;
    fecha_constitucion?: string | null;
    fecha_nacimiento?: string | null;
    ingresos_mensuales?: Decimal | null;
    nacionalidad?: string | null;
    nombre_comercial?: string | null;
    /** Condicional: sometimes */
    nombres?: string;
    ocupacion?: string | null;
    /** Condicional: sometimes */
    primer_apellido?: string;
    /** Condicional: sometimes */
    razon_social?: string;
    rfc?: string | null;
    segundo_apellido?: string | null;
    sexo?: 'H' | 'M' | 'X' | null;
    /** Condicional: prohibited */
    tipo?: 'fisica' | 'moral';
}

/** Crear — personas puestos — POST /api/v1/puestos (permiso personas.puesto.gestionar) */
export interface PersonasPuestosStoreCuerpo {
    clave: string;
    descripcion?: string | null;
    nombre: string;
}

/** Actualizar — personas puestos — PATCH /api/v1/puestos/{puesto} (permiso personas.puesto.gestionar) */
export interface PersonasPuestosUpdateRuta {
    puesto: Uuid;
}
/** Actualizar — personas puestos — PATCH /api/v1/puestos/{puesto} (permiso personas.puesto.gestionar) */
export interface PersonasPuestosUpdateCuerpo {
    /** Condicional: sometimes */
    activo?: boolean;
    /** Condicional: sometimes */
    descripcion?: string | null;
    /** Condicional: sometimes */
    nombre?: string;
}

/** Crear — personas referencias — POST /api/v1/personas/{persona}/referencias (permiso personas.referencia.gestionar) */
export interface PersonasReferenciasStoreRuta {
    persona: Uuid;
}
/** Crear — personas referencias — POST /api/v1/personas/{persona}/referencias (permiso personas.referencia.gestionar) */
export interface PersonasReferenciasStoreCuerpo {
    anios_conocerse?: number | null;
    nombre: string;
    parentesco?: string | null;
    persona_referencia_uuid?: Uuid | null;
    telefono?: string | null;
    tipo: 'personal' | 'familiar' | 'laboral' | 'comercial';
}

/** Completar — personas registro cliente — POST /api/v1/registro-cliente/completar */
export interface PersonasRegistroClienteCompletarCuerpo {
    correo: string;
    dispositivo: {
        id: string;
        modelo?: string | null;
        plataforma?: 'android' | 'ios' | null;
    };
    empresa_uuid: Uuid;
    fecha_nacimiento: string;
    password: string;
    token: string;
}

/** Validar — personas registro cliente — POST /api/v1/registro-cliente/validar */
export interface PersonasRegistroClienteValidarCuerpo {
    empresa_uuid: Uuid;
    token: string;
}

/** Cerrar — personas relaciones — POST /api/v1/relaciones/{relacion}/cerrar (permiso personas.relacion.gestionar) */
export interface PersonasRelacionesCerrarRuta {
    relacion: Uuid;
}

/** Crear — personas relaciones — POST /api/v1/personas/{persona}/relaciones (permiso personas.relacion.gestionar) */
export interface PersonasRelacionesStoreRuta {
    persona: Uuid;
}
/** Crear — personas relaciones — POST /api/v1/personas/{persona}/relaciones (permiso personas.relacion.gestionar) */
export interface PersonasRelacionesStoreCuerpo {
    detalle?: string | null;
    persona_relacionada_uuid: Uuid;
    porcentaje?: Decimal | null;
    tipo: 'aval' | 'obligado_solidario' | 'representante_legal' | 'beneficiario' | 'conyuge' | 'familiar' | 'socio' | 'apoderado' | 'dependiente_economico';
    vigente_desde?: string | null;
}

/** Ver — productos calendarios — GET /api/v1/calendarios-operativos/{calendario} (permiso productos.calendario.ver) */
export interface ProductosCalendariosShowRuta {
    calendario: string;
}

/** Crear — productos calendarios — POST /api/v1/calendarios-operativos */
export interface ProductosCalendariosStoreCuerpo {
    /** Condicional: sometimes */
    activo?: boolean;
    /** Condicional: sometimes */
    clave?: string;
    /** Condicional: sometimes */
    dias_descanso?: number[];
    /** Condicional: sometimes */
    nombre?: string;
    /** Condicional: sometimes */
    sucursal?: Uuid | null;
}

/** Actualizar — productos calendarios — PATCH /api/v1/calendarios-operativos/{calendario} */
export interface ProductosCalendariosUpdateRuta {
    calendario: string;
}
/** Actualizar — productos calendarios — PATCH /api/v1/calendarios-operativos/{calendario} */
export interface ProductosCalendariosUpdateCuerpo {
    /** Condicional: sometimes */
    activo?: boolean;
    /** Condicional: sometimes */
    clave?: string;
    /** Condicional: sometimes */
    dias_descanso?: number[];
    /** Condicional: sometimes */
    nombre?: string;
    /** Condicional: sometimes */
    sucursal?: Uuid | null;
}

/** Eliminar — productos cargos — DELETE /api/v1/cargos-producto/{cargo} (permiso productos.version.editar_borrador) */
export interface ProductosCargosDestroyRuta {
    cargo: string;
}

/** Listar — productos cargos — GET /api/v1/versiones-producto/{version}/cargos (permiso productos.version.ver) */
export interface ProductosCargosIndexRuta {
    version: string;
}

/** Crear — productos cargos — POST /api/v1/versiones-producto/{version}/cargos */
export interface ProductosCargosStoreRuta {
    version: string;
}
/** Crear — productos cargos — POST /api/v1/versiones-producto/{version}/cargos */
export interface ProductosCargosStoreCuerpo {
    /** Condicional: sometimes */
    aplica_iva?: boolean;
    /** Condicional: sometimes */
    clave?: string;
    /** Condicional: sometimes */
    cuenta_contable_concepto?: string;
    /** Condicional: sometimes */
    forma_cobro?: 'descontado_desembolso' | 'financiado' | 'en_cuotas' | 'al_evento';
    /** Condicional: sometimes */
    momento?: 'al_inicio' | 'periodico' | 'eventual';
    /** Condicional: sometimes */
    monto?: string | null;
    /** Condicional: sometimes */
    nombre?: string;
    /** Condicional: sometimes */
    periodicidad?: 'diaria' | 'semanal' | 'catorcenal' | 'quincenal' | 'mensual' | 'bimestral' | 'trimestral' | 'semestral' | 'anual' | null;
    /** Condicional: sometimes */
    tasa?: string | null;
    /** Condicional: sometimes */
    tipo_calculo?: 'monto_fijo' | 'porcentaje_monto' | 'porcentaje_saldo' | 'por_cuota';
    /** Condicional: sometimes */
    tipo_concepto?: 'comision' | 'cargo_inicial' | 'cargo_adicional';
}

/** Actualizar — productos cargos — PATCH /api/v1/cargos-producto/{cargo} */
export interface ProductosCargosUpdateRuta {
    cargo: string;
}
/** Actualizar — productos cargos — PATCH /api/v1/cargos-producto/{cargo} */
export interface ProductosCargosUpdateCuerpo {
    /** Condicional: sometimes */
    aplica_iva?: boolean;
    /** Condicional: sometimes */
    clave?: string;
    /** Condicional: sometimes */
    cuenta_contable_concepto?: string;
    /** Condicional: sometimes */
    forma_cobro?: 'descontado_desembolso' | 'financiado' | 'en_cuotas' | 'al_evento';
    /** Condicional: sometimes */
    momento?: 'al_inicio' | 'periodico' | 'eventual';
    /** Condicional: sometimes */
    monto?: string | null;
    /** Condicional: sometimes */
    nombre?: string;
    /** Condicional: sometimes */
    periodicidad?: 'diaria' | 'semanal' | 'catorcenal' | 'quincenal' | 'mensual' | 'bimestral' | 'trimestral' | 'semestral' | 'anual' | null;
    /** Condicional: sometimes */
    tasa?: string | null;
    /** Condicional: sometimes */
    tipo_calculo?: 'monto_fijo' | 'porcentaje_monto' | 'porcentaje_saldo' | 'por_cuota';
    /** Condicional: sometimes */
    tipo_concepto?: 'comision' | 'cargo_inicial' | 'cargo_adicional';
}

/** Eliminar — productos dias inhabiles — DELETE /api/v1/dias-inhabiles/{dia} (permiso productos.calendario.gestionar) */
export interface ProductosDiasInhabilesDestroyRuta {
    dia: string;
}

/** Listar — productos dias inhabiles — GET /api/v1/calendarios-operativos/{calendario}/dias-inhabiles (permiso productos.calendario.ver) */
export interface ProductosDiasInhabilesIndexRuta {
    calendario: string;
}
/** Listar — productos dias inhabiles — GET /api/v1/calendarios-operativos/{calendario}/dias-inhabiles (permiso productos.calendario.ver) */
export interface ProductosDiasInhabilesIndexConsulta {
    /** Condicional: sometimes */
    desde?: string;
    /** Condicional: sometimes */
    hasta?: string;
}

/** Crear — productos dias inhabiles — POST /api/v1/calendarios-operativos/{calendario}/dias-inhabiles */
export interface ProductosDiasInhabilesStoreRuta {
    calendario: string;
}
/** Crear — productos dias inhabiles — POST /api/v1/calendarios-operativos/{calendario}/dias-inhabiles */
export interface ProductosDiasInhabilesStoreCuerpo {
    descripcion: string;
    fecha: string;
}

/** Listar — productos — GET /api/v1/productos (permiso productos.producto.ver) */
export interface ProductosIndexConsulta {
    /** Condicional: sometimes */
    buscar?: string;
    /** Condicional: sometimes */
    estado?: 'borrador' | 'activo' | 'suspendido' | 'retirado';
    /** Condicional: sometimes */
    tipo?: string;
}

/** Reactivar — productos — POST /api/v1/productos/{producto}/reactivar (permiso productos.producto.reactivar) */
export interface ProductosReactivarRuta {
    producto: string;
}
/** Reactivar — productos — POST /api/v1/productos/{producto}/reactivar (permiso productos.producto.reactivar) */
export interface ProductosReactivarCuerpo {
    /** Condicional: sometimes */
    motivo?: string | null;
}

/** Eliminar — productos reglas tasa — DELETE /api/v1/reglas-tasa/{regla} (permiso productos.version.editar_borrador) */
export interface ProductosReglasTasaDestroyRuta {
    regla: string;
}

/** Listar — productos reglas tasa — GET /api/v1/versiones-producto/{version}/reglas-tasa (permiso productos.version.ver) */
export interface ProductosReglasTasaIndexRuta {
    version: string;
}

/** Crear — productos reglas tasa — POST /api/v1/versiones-producto/{version}/reglas-tasa */
export interface ProductosReglasTasaStoreRuta {
    version: string;
}
/** Crear — productos reglas tasa — POST /api/v1/versiones-producto/{version}/reglas-tasa */
export interface ProductosReglasTasaStoreCuerpo {
    /** Condicional: sometimes */
    ciclo_maximo?: number | null;
    /** Condicional: sometimes */
    ciclo_minimo?: number | null;
    /** Condicional: sometimes */
    frecuencias?: Array<'diaria' | 'semanal' | 'catorcenal' | 'quincenal' | 'mensual' | 'bimestral' | 'trimestral' | 'semestral' | 'anual'> | null;
    /** Condicional: sometimes */
    monto_maximo?: string | null;
    /** Condicional: sometimes */
    monto_minimo?: string | null;
    /** Condicional: sometimes */
    nombre?: string | null;
    /** Condicional: sometimes */
    plazo_maximo?: number | null;
    /** Condicional: sometimes */
    plazo_minimo?: number | null;
    /** Condicional: sometimes */
    prioridad?: number;
    /** Condicional: sometimes */
    segmentos?: string[] | null;
    /** Condicional: sometimes */
    sucursales?: Uuid[] | null;
    /** Condicional: sometimes */
    tasa_anual?: string;
    /** Condicional: sometimes */
    tasa_moratoria_anual?: string | null;
    /** Condicional: sometimes */
    vigente_desde?: string | null;
    /** Condicional: sometimes */
    vigente_hasta?: string | null;
}

/** Actualizar — productos reglas tasa — PATCH /api/v1/reglas-tasa/{regla} */
export interface ProductosReglasTasaUpdateRuta {
    regla: string;
}
/** Actualizar — productos reglas tasa — PATCH /api/v1/reglas-tasa/{regla} */
export interface ProductosReglasTasaUpdateCuerpo {
    /** Condicional: sometimes */
    ciclo_maximo?: number | null;
    /** Condicional: sometimes */
    ciclo_minimo?: number | null;
    /** Condicional: sometimes */
    frecuencias?: Array<'diaria' | 'semanal' | 'catorcenal' | 'quincenal' | 'mensual' | 'bimestral' | 'trimestral' | 'semestral' | 'anual'> | null;
    /** Condicional: sometimes */
    monto_maximo?: string | null;
    /** Condicional: sometimes */
    monto_minimo?: string | null;
    /** Condicional: sometimes */
    nombre?: string | null;
    /** Condicional: sometimes */
    plazo_maximo?: number | null;
    /** Condicional: sometimes */
    plazo_minimo?: number | null;
    /** Condicional: sometimes */
    prioridad?: number;
    /** Condicional: sometimes */
    segmentos?: string[] | null;
    /** Condicional: sometimes */
    sucursales?: Uuid[] | null;
    /** Condicional: sometimes */
    tasa_anual?: string;
    /** Condicional: sometimes */
    tasa_moratoria_anual?: string | null;
    /** Condicional: sometimes */
    vigente_desde?: string | null;
    /** Condicional: sometimes */
    vigente_hasta?: string | null;
}

/** Retirar — productos — POST /api/v1/productos/{producto}/retirar (permiso productos.producto.retirar) */
export interface ProductosRetirarRuta {
    producto: string;
}
/** Retirar — productos — POST /api/v1/productos/{producto}/retirar (permiso productos.producto.retirar) */
export interface ProductosRetirarCuerpo {
    /** Condicional: sometimes */
    motivo?: string | null;
}

/** Eliminar — productos seguros — DELETE /api/v1/seguros-producto/{seguro} (permiso productos.version.editar_borrador) */
export interface ProductosSegurosDestroyRuta {
    seguro: string;
}

/** Listar — productos seguros — GET /api/v1/versiones-producto/{version}/seguros (permiso productos.version.ver) */
export interface ProductosSegurosIndexRuta {
    version: string;
}

/** Crear — productos seguros — POST /api/v1/versiones-producto/{version}/seguros */
export interface ProductosSegurosStoreRuta {
    version: string;
}
/** Crear — productos seguros — POST /api/v1/versiones-producto/{version}/seguros */
export interface ProductosSegurosStoreCuerpo {
    /** Condicional: sometimes */
    aplica_iva?: boolean;
    /** Condicional: sometimes */
    clave?: string;
    /** Condicional: sometimes */
    cuenta_contable_concepto?: string;
    /** Condicional: sometimes */
    forma_cobro?: 'descontado_desembolso' | 'financiado' | 'en_cuotas' | 'al_evento';
    /** Condicional: sometimes */
    momento?: 'al_inicio' | 'periodico' | 'eventual';
    /** Condicional: sometimes */
    monto?: string | null;
    /** Condicional: sometimes */
    nombre?: string;
    /** Condicional: sometimes */
    periodicidad?: 'diaria' | 'semanal' | 'catorcenal' | 'quincenal' | 'mensual' | 'bimestral' | 'trimestral' | 'semestral' | 'anual' | null;
    /** Condicional: sometimes */
    tasa?: string | null;
    /** Condicional: sometimes */
    tipo_calculo?: 'monto_fijo' | 'porcentaje_monto' | 'porcentaje_saldo' | 'por_cuota';
    /** Condicional: sometimes */
    tipo_concepto?: 'comision' | 'cargo_inicial' | 'cargo_adicional';
}

/** Actualizar — productos seguros — PATCH /api/v1/seguros-producto/{seguro} */
export interface ProductosSegurosUpdateRuta {
    seguro: string;
}
/** Actualizar — productos seguros — PATCH /api/v1/seguros-producto/{seguro} */
export interface ProductosSegurosUpdateCuerpo {
    /** Condicional: sometimes */
    aplica_iva?: boolean;
    /** Condicional: sometimes */
    clave?: string;
    /** Condicional: sometimes */
    cuenta_contable_concepto?: string;
    /** Condicional: sometimes */
    forma_cobro?: 'descontado_desembolso' | 'financiado' | 'en_cuotas' | 'al_evento';
    /** Condicional: sometimes */
    momento?: 'al_inicio' | 'periodico' | 'eventual';
    /** Condicional: sometimes */
    monto?: string | null;
    /** Condicional: sometimes */
    nombre?: string;
    /** Condicional: sometimes */
    periodicidad?: 'diaria' | 'semanal' | 'catorcenal' | 'quincenal' | 'mensual' | 'bimestral' | 'trimestral' | 'semestral' | 'anual' | null;
    /** Condicional: sometimes */
    tasa?: string | null;
    /** Condicional: sometimes */
    tipo_calculo?: 'monto_fijo' | 'porcentaje_monto' | 'porcentaje_saldo' | 'por_cuota';
    /** Condicional: sometimes */
    tipo_concepto?: 'comision' | 'cargo_inicial' | 'cargo_adicional';
}

/** Ver — productos — GET /api/v1/productos/{producto} (permiso productos.producto.ver) */
export interface ProductosShowRuta {
    producto: string;
}

/** Simular — productos — POST /api/v1/productos/{producto}/simular */
export interface ProductosSimularRuta {
    producto: string;
}
/** Simular — productos — POST /api/v1/productos/{producto}/simular */
export interface ProductosSimularCuerpo {
    /** Condicional: sometimes */
    cliente?: {
        /** Condicional: sometimes */
        antiguedad_meses?: number | null;
        /** Condicional: sometimes */
        ciclo?: number | null;
        /** Condicional: sometimes */
        edad?: number | null;
        /** Condicional: sometimes */
        ingreso_mensual?: string | null;
        /** Condicional: sometimes */
        segmento?: string | null;
    };
    /** Condicional: sometimes */
    fecha_desembolso?: string;
    /** Condicional: sometimes */
    fecha_primer_pago?: string | null;
    frecuencia: 'diaria' | 'semanal' | 'catorcenal' | 'quincenal' | 'mensual' | 'bimestral' | 'trimestral' | 'semestral' | 'anual';
    monto: string;
    /** Condicional: sometimes */
    periodos_gracia?: number;
    plazo: number;
    /** Condicional: sometimes */
    sucursal?: Uuid | null;
}

/** Crear — productos — POST /api/v1/productos */
export interface ProductosStoreCuerpo {
    /** Condicional: sometimes */
    clave?: string;
    /** Condicional: sometimes */
    con_garantia?: boolean;
    /** Condicional: sometimes */
    descripcion?: string | null;
    /** Condicional: sometimes */
    nombre?: string;
    /** Condicional: sometimes */
    requiere_autorizacion_dual?: boolean;
    /** Condicional: sometimes */
    tipo?: 'individual' | 'grupal' | 'microcredito' | 'comercial' | 'personal' | 'empresarial' | 'revolvente';
}

/** Suspender — productos — POST /api/v1/productos/{producto}/suspender (permiso productos.producto.suspender) */
export interface ProductosSuspenderRuta {
    producto: string;
}
/** Suspender — productos — POST /api/v1/productos/{producto}/suspender (permiso productos.producto.suspender) */
export interface ProductosSuspenderCuerpo {
    /** Condicional: sometimes */
    motivo?: string | null;
}

/** Actualizar — productos — PATCH /api/v1/productos/{producto} */
export interface ProductosUpdateRuta {
    producto: string;
}
/** Actualizar — productos — PATCH /api/v1/productos/{producto} */
export interface ProductosUpdateCuerpo {
    /** Condicional: sometimes */
    clave?: string;
    /** Condicional: sometimes */
    con_garantia?: boolean;
    /** Condicional: sometimes */
    descripcion?: string | null;
    /** Condicional: sometimes */
    nombre?: string;
    /** Condicional: sometimes */
    requiere_autorizacion_dual?: boolean;
    /** Condicional: sometimes */
    tipo?: 'individual' | 'grupal' | 'microcredito' | 'comercial' | 'personal' | 'empresarial' | 'revolvente';
}

/** Clonar — productos versiones — POST /api/v1/versiones-producto/{version}/clonar (permiso productos.version.clonar) */
export interface ProductosVersionesClonarRuta {
    version: string;
}

/** Eliminar — productos versiones — DELETE /api/v1/versiones-producto/{version} (permiso productos.version.eliminar_borrador) */
export interface ProductosVersionesDestroyRuta {
    version: string;
}

/** Exportar — productos versiones — GET /api/v1/versiones-producto/{version}/exportar (permiso productos.producto.exportar) */
export interface ProductosVersionesExportarRuta {
    version: string;
}

/** Listar — productos versiones — GET /api/v1/productos/{producto}/versiones (permiso productos.version.ver) */
export interface ProductosVersionesIndexRuta {
    producto: string;
}

/** Publicar — productos versiones — POST /api/v1/versiones-producto/{version}/publicar (permiso productos.version.publicar) */
export interface ProductosVersionesPublicarRuta {
    version: string;
}

/** Retirar — productos versiones — POST /api/v1/versiones-producto/{version}/retirar (permiso productos.version.retirar) */
export interface ProductosVersionesRetirarRuta {
    version: string;
}
/** Retirar — productos versiones — POST /api/v1/versiones-producto/{version}/retirar (permiso productos.version.retirar) */
export interface ProductosVersionesRetirarCuerpo {
    /** Condicional: sometimes */
    motivo?: string | null;
}

/** Ver — productos versiones — GET /api/v1/versiones-producto/{version} (permiso productos.version.ver) */
export interface ProductosVersionesShowRuta {
    version: string;
}

/** Solicitar publicacion — productos versiones — POST /api/v1/versiones-producto/{version}/solicitar-publicacion (permiso productos.version.solicitar_publicacion) */
export interface ProductosVersionesSolicitarPublicacionRuta {
    version: string;
}

/** Crear — productos versiones — POST /api/v1/productos/{producto}/versiones (permiso productos.version.crear_borrador) */
export interface ProductosVersionesStoreRuta {
    producto: string;
}

/** Actualizar — productos versiones — PATCH /api/v1/versiones-producto/{version} */
export interface ProductosVersionesUpdateRuta {
    version: string;
}
/** Actualizar — productos versiones — PATCH /api/v1/versiones-producto/{version} */
export interface ProductosVersionesUpdateCuerpo {
    /** Condicional: sometimes */
    ajuste_dia_inhabil?: 'ninguno' | 'siguiente_habil' | 'anterior_habil';
    /** Condicional: sometimes */
    ajuste_diferencia_redondeo?: 'ultima_cuota';
    /** Condicional: sometimes */
    base_moratorio?: 'capital_vencido' | 'cuota_vencida';
    /** Condicional: sometimes */
    calendario_operativo?: Uuid | null;
    /** Condicional: sometimes */
    convencion_dias?: 'periodica' | '30_360' | 'real_360' | 'real_365' | 'real_real' | null;
    /** Condicional: sometimes */
    cuota_incluye_iva?: boolean;
    /** Condicional: sometimes */
    dias_gracia_primer_pago_max?: number;
    /** Condicional: sometimes */
    escala_redondeo?: number;
    /** Condicional: sometimes */
    estrategia_prelacion?: 'por_cuota' | 'por_concepto';
    /** Condicional: sometimes */
    factor_moratorio?: string | null;
    /** Condicional: sometimes */
    frecuencias?: Array<'diaria' | 'semanal' | 'catorcenal' | 'quincenal' | 'mensual' | 'bimestral' | 'trimestral' | 'semestral' | 'anual'>;
    /** Condicional: sometimes */
    iva_sobre_comisiones?: boolean;
    /** Condicional: sometimes */
    iva_sobre_interes?: boolean;
    /** Condicional: sometimes */
    iva_sobre_moratorios?: boolean;
    /** Condicional: sometimes */
    iva_tasa?: string;
    /** Condicional: sometimes */
    metodo_amortizacion?: 'cuota_nivelada' | 'capital_constante' | 'interes_global' | 'al_vencimiento' | null;
    /** Condicional: sometimes */
    modo_redondeo?: 'half_up' | 'half_even' | 'up' | 'down' | 'ceiling' | 'floor';
    /** Condicional: sometimes */
    moneda?: string;
    /** Condicional: sometimes */
    monto_maximo?: string | null;
    /** Condicional: sometimes */
    monto_minimo?: string | null;
    /** Condicional: sometimes */
    niveles_autorizacion?: Array<{
        /** Condicional: sometimes */
        aprobaciones_requeridas?: number;
        instancia: string;
        monto_desde: string;
        monto_hasta?: string | null;
        nivel: number;
    }>;
    /** Condicional: sometimes */
    notas?: string | null;
    /** Condicional: sometimes */
    orden_prelacion?: Array<'capital' | 'interes_ordinario' | 'iva_interes_ordinario' | 'interes_moratorio' | 'iva_interes_moratorio' | 'comision' | 'iva_comision' | 'seguro' | 'iva_seguro' | 'cargo_inicial' | 'cargo_adicional' | 'iva_cargo'>;
    /** Condicional: sometimes */
    periodos_gracia_max?: number;
    /** Condicional: sometimes */
    plazo_maximo?: number | null;
    /** Condicional: sometimes */
    plazo_minimo?: number | null;
    /** Condicional: sometimes */
    politicas?: {
        /** Condicional: sometimes */
        antiguedad_minima_meses?: number | null;
        /** Condicional: sometimes */
        ciclo_minimo?: number | null;
        /** Condicional: sometimes */
        edad_maxima?: number | null;
        /** Condicional: sometimes */
        edad_minima?: number | null;
        /** Condicional: sometimes */
        ingreso_minimo_mensual?: string | null;
        /** Condicional: sometimes */
        liquidacion_anticipada_permitida?: boolean;
        /** Condicional: sometimes */
        liquidacion_intereses?: 'devengados_a_la_fecha' | 'periodo_completo';
        /** Condicional: sometimes */
        max_creditos_activos?: number | null;
        /** Condicional: sometimes */
        max_exposicion?: string | null;
        /** Condicional: sometimes */
        monto_requiere_comite?: string | null;
        /** Condicional: sometimes */
        pago_anticipado_aplicacion?: 'reduccion_plazo' | 'reduccion_cuota' | 'elegible';
        /** Condicional: sometimes */
        pago_anticipado_permitido?: boolean;
        /** Condicional: sometimes */
        penalizacion_liquidacion?: string;
        /** Condicional: sometimes */
        penalizacion_pago_anticipado?: string;
        /** Condicional: sometimes */
        reestructura_maximo?: number | null;
        /** Condicional: sometimes */
        reestructura_permitida?: boolean;
        /** Condicional: sometimes */
        reestructura_requiere_comite?: boolean;
        /** Condicional: sometimes */
        renovacion_cuotas_pagadas_minimas?: number | null;
        /** Condicional: sometimes */
        renovacion_liquidar_con_nuevo?: boolean;
        /** Condicional: sometimes */
        renovacion_permitida?: boolean;
        /** Condicional: sometimes */
        renovacion_porcentaje_pagado_minimo?: string | null;
        /** Condicional: sometimes */
        segmentos_permitidos?: string[] | null;
    };
    /** Condicional: sometimes */
    punto_redondeo?: 'por_concepto' | 'por_cuota';
    /** Condicional: sometimes */
    tasa_base_anual?: string | null;
    /** Condicional: sometimes */
    tasa_moratoria_anual?: string | null;
    /** Condicional: sometimes */
    tipo_gracia?: 'capital' | 'capital_e_interes' | null;
    /** Condicional: sometimes */
    tipo_moratorio?: 'tasa_anual' | 'factor_ordinaria' | null;
    /** Condicional: sometimes */
    tolerancia_dias_moratorio?: number;
    /** Condicional: sometimes */
    tratamiento_interes_gracia?: 'capitalizar' | 'diferir';
}

/** Validar — productos versiones — POST /api/v1/versiones-producto/{version}/validar (permiso productos.version.validar) */
export interface ProductosVersionesValidarRuta {
    version: string;
}

/** Arbol — reestructuras creditos — GET /api/v1/reestructuras/creditos/{credito}/arbol (permiso reestructuras.relacion.ver) */
export interface ReestructurasCreditosArbolRuta {
    credito: Uuid;
}

/** Registros — reestructuras creditos — GET /api/v1/reestructuras/creditos/{credito}/registros (permiso reestructuras.registro.ver) */
export interface ReestructurasCreditosRegistrosRuta {
    credito: Uuid;
}

/** Aplicar — reestructuras solicitudes — POST /api/v1/reestructuras/solicitudes/{solicitud}/aplicar (permiso reestructuras.solicitud.aplicar) */
export interface ReestructurasSolicitudesAplicarRuta {
    solicitud: Uuid;
}
/** Aplicar — reestructuras solicitudes — POST /api/v1/reestructuras/solicitudes/{solicitud}/aplicar (permiso reestructuras.solicitud.aplicar) */
export interface ReestructurasSolicitudesAplicarCuerpo {
    credito_nuevo?: Uuid | null;
    solicitud_credito?: Uuid | null;
}

/** Autorizar — reestructuras solicitudes — POST /api/v1/reestructuras/solicitudes/{solicitud}/autorizar */
export interface ReestructurasSolicitudesAutorizarRuta {
    solicitud: Uuid;
}
/** Autorizar — reestructuras solicitudes — POST /api/v1/reestructuras/solicitudes/{solicitud}/autorizar */
export interface ReestructurasSolicitudesAutorizarCuerpo {
    comentario?: string | null;
}

/** Cancelar — reestructuras solicitudes — POST /api/v1/reestructuras/solicitudes/{solicitud}/cancelar */
export interface ReestructurasSolicitudesCancelarRuta {
    solicitud: Uuid;
}
/** Cancelar — reestructuras solicitudes — POST /api/v1/reestructuras/solicitudes/{solicitud}/cancelar */
export interface ReestructurasSolicitudesCancelarCuerpo {
    motivo: string;
}

/** Convenio — reestructuras solicitudes — POST /api/v1/reestructuras/solicitudes/{solicitud}/convenio (permiso reestructuras.convenio.generar) */
export interface ReestructurasSolicitudesConvenioRuta {
    solicitud: Uuid;
}

/** Enviar — reestructuras solicitudes — POST /api/v1/reestructuras/solicitudes/{solicitud}/enviar-autorizacion */
export interface ReestructurasSolicitudesEnviarRuta {
    solicitud: Uuid;
}

/** Liquidacion — reestructuras solicitudes — GET /api/v1/reestructuras/solicitudes/{solicitud}/liquidacion (permiso reestructuras.liquidacion.cotizar) */
export interface ReestructurasSolicitudesLiquidacionRuta {
    solicitud: Uuid;
}
/** Liquidacion — reestructuras solicitudes — GET /api/v1/reestructuras/solicitudes/{solicitud}/liquidacion (permiso reestructuras.liquidacion.cotizar) */
export interface ReestructurasSolicitudesLiquidacionConsulta {
    fecha?: string | null;
}

/** Rechazar — reestructuras solicitudes — POST /api/v1/reestructuras/solicitudes/{solicitud}/rechazar */
export interface ReestructurasSolicitudesRechazarRuta {
    solicitud: Uuid;
}
/** Rechazar — reestructuras solicitudes — POST /api/v1/reestructuras/solicitudes/{solicitud}/rechazar */
export interface ReestructurasSolicitudesRechazarCuerpo {
    motivo: string;
}

/** Ver — reestructuras solicitudes — GET /api/v1/reestructuras/solicitudes/{solicitud} (permiso reestructuras.solicitud.ver) */
export interface ReestructurasSolicitudesShowRuta {
    solicitud: Uuid;
}

/** Simulacion pdf — reestructuras solicitudes — POST /api/v1/reestructuras/solicitudes/{solicitud}/simulaciones/{simulacion}/pdf (permiso reestructuras.simulacion.imprimir) */
export interface ReestructurasSolicitudesSimulacionPdfRuta {
    simulacion: Uuid;
    solicitud: Uuid;
}

/** Simulaciones — reestructuras solicitudes — GET /api/v1/reestructuras/solicitudes/{solicitud}/simulaciones (permiso reestructuras.solicitud.ver) */
export interface ReestructurasSolicitudesSimulacionesRuta {
    solicitud: Uuid;
}

/** Simular — reestructuras solicitudes — POST /api/v1/reestructuras/solicitudes/{solicitud}/simular */
export interface ReestructurasSolicitudesSimularRuta {
    solicitud: Uuid;
}

/** Cerrar periodo — reportes calendarios — POST /api/v1/reportes/calendarios/{calendario}/periodos/{clave}/cerrar (permiso reportes.periodo.cerrar) */
export interface ReportesCalendariosCerrarPeriodoRuta {
    calendario: Uuid;
    clave: string;
}

/** Generar — reportes calendarios — POST /api/v1/reportes/calendarios/{calendario}/generar (permiso reportes.calendario.gestionar) */
export interface ReportesCalendariosGenerarRuta {
    calendario: Uuid;
}
/** Generar — reportes calendarios — POST /api/v1/reportes/calendarios/{calendario}/generar (permiso reportes.calendario.gestionar) */
export interface ReportesCalendariosGenerarCuerpo {
    anio: number;
}

/** Periodos — reportes calendarios — GET /api/v1/reportes/calendarios/{calendario}/periodos (permiso reportes.calendario.ver) */
export interface ReportesCalendariosPeriodosRuta {
    calendario: Uuid;
}

/** Actualizar — reportes calendarios — PATCH /api/v1/reportes/calendarios/{calendario} (permiso reportes.calendario.gestionar) */
export interface ReportesCalendariosUpdateRuta {
    calendario: Uuid;
}

/** Vista previa — reportes calendarios — POST /api/v1/reportes/calendarios/vista-previa (permiso reportes.calendario.ver) */
export interface ReportesCalendariosVistaPreviaCuerpo {
    anio: number;
    dia_inicio_semana?: number | null;
    /** Condicional: required_if:tipo,mes_operativo_4_semanas */
    fecha_ancla?: string | null;
    periodo_semana_extra?: number | null;
    tipo: 'mes_natural' | 'mes_operativo_4_semanas' | 'semanal' | 'quincenal';
}

/** Agregados — reportes cortes — GET /api/v1/reportes/cortes/{corte}/agregados (permiso reportes.snapshot.ver) */
export interface ReportesCortesAgregadosRuta {
    corte: Uuid;
}

/** Cerrar — reportes cortes — POST /api/v1/reportes/cortes/cerrar (permiso reportes.corte.cerrar) */
export interface ReportesCortesCerrarCuerpo {
    corrige?: Uuid | null;
    fecha_corte: string;
    observaciones?: string | null;
    tipo: 'cartera' | 'cobranza' | 'caja' | 'contable';
}

/** Listar — reportes cortes — GET /api/v1/reportes/cortes (permiso reportes.corte.ver) */
export interface ReportesCortesIndexConsulta {
    estado?: string | null;
    tipo?: 'cartera' | 'cobranza' | 'caja' | 'contable' | null;
}

/** Ver — reportes cortes — GET /api/v1/reportes/cortes/{corte} (permiso reportes.corte.ver) */
export interface ReportesCortesShowRuta {
    corte: Uuid;
}

/** Archivo — reportes descargas — GET /api/v1/reportes/descargas/{solicitud} (permiso reportes.solicitud.descargar) */
export interface ReportesDescargasArchivoRuta {
    solicitud: Uuid;
}

/** Crear — reportes equivalencias — POST /api/v1/reportes/equivalencias (permiso reportes.equivalencia.gestionar) */
export interface ReportesEquivalenciasStoreCuerpo {
    catalogo: 'estado_credito' | 'subestado_credito' | 'producto' | 'sucursal' | 'oficina' | 'clase_transaccion' | 'operacion' | 'concepto' | 'frecuencia' | 'origen_credito' | 'tipo_credito' | 'tipo_cliente' | 'estado_pago' | 'estado_gasto' | 'medio_desembolso' | 'puesto';
    valor_corelana: string;
    valor_lendus: string;
}

/** Actualizar — reportes equivalencias — PATCH /api/v1/reportes/equivalencias/{equivalencia} (permiso reportes.equivalencia.gestionar) */
export interface ReportesEquivalenciasUpdateRuta {
    equivalencia: Uuid;
}
/** Actualizar — reportes equivalencias — PATCH /api/v1/reportes/equivalencias/{equivalencia} (permiso reportes.equivalencia.gestionar) */
export interface ReportesEquivalenciasUpdateCuerpo {
    /** Condicional: sometimes */
    activa?: boolean;
    /** Condicional: sometimes */
    valor_lendus?: string;
}

/** Publicar — reportes kpi — POST /api/v1/reportes/kpi/{kpi}/publicar (permiso reportes.kpi.publicar) */
export interface ReportesKpiPublicarRuta {
    kpi: Uuid;
}

/** Retirar — reportes kpi — POST /api/v1/reportes/kpi/{kpi}/retirar (permiso reportes.kpi.publicar) */
export interface ReportesKpiRetirarRuta {
    kpi: Uuid;
}
/** Retirar — reportes kpi — POST /api/v1/reportes/kpi/{kpi}/retirar (permiso reportes.kpi.publicar) */
export interface ReportesKpiRetirarCuerpo {
    vigente_hasta: string;
}

/** Ver — reportes kpi — GET /api/v1/reportes/kpi/{kpi} (permiso reportes.kpi.ver) */
export interface ReportesKpiShowRuta {
    kpi: Uuid;
}

/** Crear — reportes kpi — POST /api/v1/reportes/kpi (permiso reportes.kpi.gestionar) */
export interface ReportesKpiStoreCuerpo {
    clave: string;
    descripcion?: string | null;
    formula: string;
    nombre: string;
    parametros?: unknown[] | null;
    vigente_desde: string;
}

/** Actualizar — reportes kpi — PATCH /api/v1/reportes/kpi/{kpi} (permiso reportes.kpi.gestionar) */
export interface ReportesKpiUpdateRuta {
    kpi: Uuid;
}
/** Actualizar — reportes kpi — PATCH /api/v1/reportes/kpi/{kpi} (permiso reportes.kpi.gestionar) */
export interface ReportesKpiUpdateCuerpo {
    descripcion?: string | null;
    /** Condicional: sometimes */
    formula?: string;
    /** Condicional: sometimes */
    nombre?: string;
    /** Condicional: sometimes */
    parametros?: unknown[];
    /** Condicional: sometimes */
    vigente_desde?: string;
}

/** Cancelar — reportes solicitudes — POST /api/v1/reportes/solicitudes/{solicitud}/cancelar (permiso reportes.solicitud.cancelar) */
export interface ReportesSolicitudesCancelarRuta {
    solicitud: Uuid;
}

/** Enlace — reportes solicitudes — POST /api/v1/reportes/solicitudes/{solicitud}/enlace (permiso reportes.solicitud.descargar) */
export interface ReportesSolicitudesEnlaceRuta {
    solicitud: Uuid;
}

/** Progreso — reportes solicitudes — GET /api/v1/reportes/solicitudes/{solicitud}/progreso (permiso reportes.solicitud.ver_propias) */
export interface ReportesSolicitudesProgresoRuta {
    solicitud: Uuid;
}

/** Ver — reportes solicitudes — GET /api/v1/reportes/solicitudes/{solicitud} (permiso reportes.solicitud.ver_propias) */
export interface ReportesSolicitudesShowRuta {
    solicitud: Uuid;
}

/** Crear — reportes solicitudes — POST /api/v1/reportes/solicitudes */
export interface ReportesSolicitudesStoreCuerpo {
    diseno?: unknown[] | null;
    formato: 'xlsx' | 'csv' | 'pdf';
    parametros?: unknown[] | null;
    tipo: string;
    vista?: Uuid | null;
}

/** Ver — reportes tipos — GET /api/v1/reportes/tipos/{tipo} */
export interface ReportesTiposShowRuta {
    tipo: string;
}

/** Ver — reportes vistas — GET /api/v1/reportes/vistas/{vista} (permiso reportes.vista.ver) */
export interface ReportesVistasShowRuta {
    vista: Uuid;
}

/** Crear — reportes vistas — POST /api/v1/reportes/vistas (permiso reportes.vista.gestionar_compartidas) */
export interface ReportesVistasStoreCuerpo {
    /** Condicional: sometimes */
    compartida?: boolean;
    configuracion: unknown[];
    descripcion?: string | null;
    nombre: string;
    tipo_reporte: string;
}

/** Actualizar — reportes vistas — PATCH /api/v1/reportes/vistas/{vista} (permiso reportes.vista.gestionar_compartidas) */
export interface ReportesVistasUpdateRuta {
    vista: Uuid;
}
/** Actualizar — reportes vistas — PATCH /api/v1/reportes/vistas/{vista} (permiso reportes.vista.gestionar_compartidas) */
export interface ReportesVistasUpdateCuerpo {
    /** Condicional: sometimes */
    activa?: boolean;
    /** Condicional: sometimes */
    configuracion?: unknown[];
    descripcion?: string | null;
    /** Condicional: sometimes */
    nombre?: string;
}

/** Asignar — revisiones casos — POST /api/v1/revisiones/casos/{caso}/asignar */
export interface RevisionesCasosAsignarRuta {
    caso: string;
}
/** Asignar — revisiones casos — POST /api/v1/revisiones/casos/{caso}/asignar */
export interface RevisionesCasosAsignarCuerpo {
    usuario_uuid: Uuid;
}

/** Descartar — revisiones casos — POST /api/v1/revisiones/casos/{caso}/descartar (permiso revisiones.caso.resolver) */
export interface RevisionesCasosDescartarRuta {
    caso: string;
}
/** Descartar — revisiones casos — POST /api/v1/revisiones/casos/{caso}/descartar (permiso revisiones.caso.resolver) */
export interface RevisionesCasosDescartarCuerpo {
    motivo: string;
}

/** Listar — revisiones casos — GET /api/v1/revisiones/casos */
export interface RevisionesCasosIndexConsulta {
    asignado?: string | null;
    desde?: string | null;
    estado?: 'vigentes' | 'todos' | null;
    fuente_uuid?: Uuid | null;
    hasta?: string | null;
    monto_maximo?: Decimal | null;
    monto_minimo?: Decimal | null;
    ruta_uuid?: Uuid | null;
    sucursal_uuid?: Uuid | null;
    tipo?: string | null;
    vencidos?: boolean | null;
}

/** Resolver — revisiones casos — POST /api/v1/revisiones/casos/{caso}/resolver (permiso revisiones.caso.resolver) */
export interface RevisionesCasosResolverRuta {
    caso: string;
}
/** Resolver — revisiones casos — POST /api/v1/revisiones/casos/{caso}/resolver (permiso revisiones.caso.resolver) */
export interface RevisionesCasosResolverCuerpo {
    accion: string;
    /** Condicional: sometimes */
    datos?: unknown[];
}

/** Ver — revisiones casos — GET /api/v1/revisiones/casos/{caso} */
export interface RevisionesCasosShowRuta {
    caso: string;
}

/** Tomar — revisiones casos — POST /api/v1/revisiones/casos/{caso}/tomar (permiso revisiones.caso.tomar) */
export interface RevisionesCasosTomarRuta {
    caso: string;
}

/** Exportar — revisiones — GET /api/v1/revisiones/exportar (permiso revisiones.bandeja.exportar) */
export interface RevisionesExportarConsulta {
    asignado?: string | null;
    desde?: string | null;
    estado?: 'vigentes' | 'todos' | null;
    fuente_uuid?: Uuid | null;
    hasta?: string | null;
    monto_maximo?: Decimal | null;
    monto_minimo?: Decimal | null;
    ruta_uuid?: Uuid | null;
    sucursal_uuid?: Uuid | null;
    tipo?: string | null;
    vencidos?: boolean | null;
}

/** Metricas — revisiones — GET /api/v1/revisiones/metricas (permiso revisiones.metricas.ver) */
export interface RevisionesMetricasConsulta {
    desde?: string | null;
    hasta?: string | null;
    sucursal_uuid?: Uuid | null;
    tipo?: string | null;
}

/** Sla — revisiones tipos — PUT /api/v1/revisiones/tipos/{tipo}/sla (permiso revisiones.sla.editar) */
export interface RevisionesTiposSlaRuta {
    tipo: string;
}
/** Sla — revisiones tipos — PUT /api/v1/revisiones/tipos/{tipo}/sla (permiso revisiones.sla.editar) */
export interface RevisionesTiposSlaCuerpo {
    activa?: boolean | null;
    horas_atencion: number;
    horas_escalamiento?: number | null;
    prioridad?: 1 | 2 | 3 | null;
}

/** Atender — riesgos alertas — POST /api/v1/riesgos/alertas/{alerta}/atender (permiso riesgos.alerta.atender) */
export interface RiesgosAlertasAtenderRuta {
    alerta: string;
}
/** Atender — riesgos alertas — POST /api/v1/riesgos/alertas/{alerta}/atender (permiso riesgos.alerta.atender) */
export interface RiesgosAlertasAtenderCuerpo {
    comentario: string;
    estado: unknown;
}

/** Listar — riesgos alertas — GET /api/v1/riesgos/alertas (permiso riesgos.alerta.ver) */
export interface RiesgosAlertasIndexConsulta {
    estado?: 'abierta' | 'atendida' | 'descartada' | null;
    por_pagina?: number | null;
    tipo?: 'concentracion' | 'atraso_creciente' | 'multiples_creditos' | 'garantia_cruzada' | null;
}

/** Listar — riesgos coincidencias — GET /api/v1/riesgos/coincidencias (permiso riesgos.coincidencia.ver) */
export interface RiesgosCoincidenciasIndexConsulta {
    estado?: 'pendiente' | 'descartada' | 'confirmada' | null;
    persona_uuid?: Uuid | null;
    por_pagina?: number | null;
}

/** Revisar — riesgos coincidencias — POST /api/v1/riesgos/coincidencias/{coincidencia}/revisar (permiso riesgos.coincidencia.revisar) */
export interface RiesgosCoincidenciasRevisarRuta {
    coincidencia: string;
}
/** Revisar — riesgos coincidencias — POST /api/v1/riesgos/coincidencias/{coincidencia}/revisar (permiso riesgos.coincidencia.revisar) */
export interface RiesgosCoincidenciasRevisarCuerpo {
    comentario: string;
    decision: unknown;
}

/** Ver — riesgos coincidencias — GET /api/v1/riesgos/coincidencias/{coincidencia} (permiso riesgos.coincidencia.ver) */
export interface RiesgosCoincidenciasShowRuta {
    coincidencia: string;
}

/** Ver — riesgos configuraciones — GET /api/v1/riesgos/configuraciones-buro/{configuracion} (permiso riesgos.proveedor.ver) */
export interface RiesgosConfiguracionesShowRuta {
    configuracion: string;
}

/** Actualizar — riesgos configuraciones — PATCH /api/v1/riesgos/configuraciones-buro/{configuracion} (permiso riesgos.proveedor.configurar) */
export interface RiesgosConfiguracionesUpdateRuta {
    configuracion: string;
}

/** Listar — riesgos consultas — GET /api/v1/riesgos/consultas-buro (permiso riesgos.consulta.ver) */
export interface RiesgosConsultasIndexConsulta {
    estado?: 'pendiente' | 'exitosa' | 'sin_hit' | 'fallida' | null;
    persona_uuid?: Uuid | null;
    por_pagina?: number | null;
}

/** Reporte — riesgos consultas — GET /api/v1/riesgos/consultas-buro/{consulta}/reporte (permiso riesgos.consulta.descargar_reporte) */
export interface RiesgosConsultasReporteRuta {
    consulta: string;
}

/** Ver — riesgos consultas — GET /api/v1/riesgos/consultas-buro/{consulta} (permiso riesgos.consulta.ver) */
export interface RiesgosConsultasShowRuta {
    consulta: string;
}

/** Crear — riesgos consultas — POST /api/v1/riesgos/consultas-buro (permiso riesgos.consulta.solicitar) */
export interface RiesgosConsultasStoreCuerpo {
    consentimiento_uuid: Uuid;
    /** Condicional: sometimes */
    forzar?: boolean;
    persona_uuid: Uuid;
    proveedor?: 'buro_de_credito' | 'circulo_de_credito' | 'simulador' | null;
    solicitud_credito_uuid?: Uuid | null;
    tipo: 'prospector' | 'informe_completo' | 'score';
}

/** Ver — riesgos evaluaciones — GET /api/v1/riesgos/evaluaciones/{evaluacion} (permiso riesgos.evaluacion.ver) */
export interface RiesgosEvaluacionesShowRuta {
    evaluacion: string;
}

/** Crear — riesgos evaluaciones — POST /api/v1/riesgos/evaluaciones (permiso riesgos.evaluacion.ejecutar) */
export interface RiesgosEvaluacionesStoreCuerpo {
    persona_uuid: Uuid;
    producto_uuid?: Uuid | null;
    solicitud_credito_uuid?: Uuid | null;
    /** Condicional: sometimes */
    variables?: Array<Decimal | null>;
}

/** Cribar persona — riesgos listas — POST /api/v1/riesgos/personas/{persona}/cribado (permiso riesgos.lista.cribar) */
export interface RiesgosListasCribarPersonaRuta {
    persona: string;
}

/** Ver — riesgos listas — GET /api/v1/riesgos/listas-control/{lista} (permiso riesgos.lista.ver) */
export interface RiesgosListasShowRuta {
    lista: string;
}

/** Crear — riesgos listas — POST /api/v1/riesgos/listas-control (permiso riesgos.lista.importar) */
export interface RiesgosListasStoreCuerpo {
    archivo: Blob;
    fuente?: string | null;
    nombre: string;
    tipo: 'interna' | 'lista_negra' | 'pep' | 'ofac' | 'uif' | 'otra';
}

/** Listar — riesgos politicas — GET /api/v1/riesgos/politicas (permiso riesgos.politica.ver) */
export interface RiesgosPoliticasIndexConsulta {
    clave?: string | null;
    estado?: 'borrador' | 'publicada' | 'retirada' | null;
}

/** Nueva version — riesgos politicas — POST /api/v1/riesgos/politicas/{politica}/nueva-version (permiso riesgos.politica.crear) */
export interface RiesgosPoliticasNuevaVersionRuta {
    politica: string;
}

/** Publicar — riesgos politicas — POST /api/v1/riesgos/politicas/{politica}/publicar (permiso riesgos.politica.publicar) */
export interface RiesgosPoliticasPublicarRuta {
    politica: string;
}

/** Retirar — riesgos politicas — POST /api/v1/riesgos/politicas/{politica}/retirar (permiso riesgos.politica.retirar) */
export interface RiesgosPoliticasRetirarRuta {
    politica: string;
}

/** Ver — riesgos politicas — GET /api/v1/riesgos/politicas/{politica} (permiso riesgos.politica.ver) */
export interface RiesgosPoliticasShowRuta {
    politica: string;
}

/** Actualizar — riesgos politicas — PATCH /api/v1/riesgos/politicas/{politica} (permiso riesgos.politica.editar) */
export interface RiesgosPoliticasUpdateRuta {
    politica: string;
}

/** Atender — rutas alertas — POST /api/v1/rutas/alertas/{alerta}/atender (permiso rutas.alerta.gestionar) */
export interface RutasAlertasAtenderRuta {
    alerta: Uuid;
}
/** Atender — rutas alertas — POST /api/v1/rutas/alertas/{alerta}/atender (permiso rutas.alerta.gestionar) */
export interface RutasAlertasAtenderCuerpo {
    accion: 'atender' | 'descartar';
    nota?: string | null;
}

/** Listar — rutas alertas — GET /api/v1/rutas/alertas (permiso rutas.alerta.ver) */
export interface RutasAlertasIndexConsulta {
    estado?: 'abierta' | 'cerrada' | 'descartada' | null;
    jornada_uuid?: Uuid | null;
    tipo?: 'fuera_de_ruta' | 'velocidad_imposible' | 'ubicacion_simulada' | 'inactividad' | null;
}

/** Ver — rutas alertas — GET /api/v1/rutas/alertas/{alerta} (permiso rutas.jornada.ver_propia) */
export interface RutasAlertasShowRuta {
    alerta: Uuid;
}

/** Cobertura — rutas — GET /api/v1/rutas/{ruta}/cobertura (permiso rutas.ruta.ver_cobertura) */
export interface RutasCoberturaRuta {
    ruta: Uuid;
}
/** Cobertura — rutas — GET /api/v1/rutas/{ruta}/cobertura (permiso rutas.ruta.ver_cobertura) */
export interface RutasCoberturaConsulta {
    desde: string;
    hasta: string;
}

/** Autorizar — rutas coberturas — POST /api/v1/rutas/coberturas/{cobertura}/autorizar (permiso rutas.cobertura.autorizar) */
export interface RutasCoberturasAutorizarRuta {
    cobertura: Uuid;
}

/** Finalizar — rutas coberturas — POST /api/v1/rutas/coberturas/{cobertura}/finalizar (permiso rutas.cobertura.finalizar) */
export interface RutasCoberturasFinalizarRuta {
    cobertura: Uuid;
}
/** Finalizar — rutas coberturas — POST /api/v1/rutas/coberturas/{cobertura}/finalizar (permiso rutas.cobertura.finalizar) */
export interface RutasCoberturasFinalizarCuerpo {
    motivo?: string | null;
}

/** Ver — rutas coberturas — GET /api/v1/rutas/coberturas/{cobertura} (permiso rutas.cobertura.ver) */
export interface RutasCoberturasShowRuta {
    cobertura: Uuid;
}

/** Crear — rutas coberturas — POST /api/v1/rutas/coberturas (permiso rutas.cobertura.crear) */
export interface RutasCoberturasStoreCuerpo {
    desde: string;
    detalle?: string | null;
    gestor_volante_uuid: Uuid;
    hasta?: string | null;
    motivo: 'incapacidad' | 'enfermedad' | 'vacaciones' | 'baja' | 'permiso' | 'otro';
    ruta_uuid: Uuid;
}

/** Historial-rutas — rutas colaboradores — GET /api/v1/rutas/colaboradores/historial-rutas (permiso rutas.ruta.ver_propia) */
export interface RutasColaboradoresHistorialRutasConsulta {
    /** Condicional: required_without:usuario_uuid */
    persona_uuid?: Uuid | null;
    /** Condicional: required_without:persona_uuid */
    usuario_uuid?: Uuid | null;
}

/** Url — rutas evidencias — GET /api/v1/rutas/evidencias/{evidencia}/url (permiso rutas.evidencia.subir) */
export interface RutasEvidenciasUrlRuta {
    evidencia: Uuid;
}

/** Gestor-vigente — rutas — GET /api/v1/rutas/{ruta}/gestor-vigente (permiso rutas.ruta.ver) */
export interface RutasGestorVigenteRuta {
    ruta: Uuid;
}
/** Gestor-vigente — rutas — GET /api/v1/rutas/{ruta}/gestor-vigente (permiso rutas.ruta.ver) */
export interface RutasGestorVigenteConsulta {
    fecha: string;
    rol?: 'titular' | 'suplente' | 'volante' | null;
}

/** Gestores — rutas — POST /api/v1/rutas/{ruta}/gestores (permiso rutas.ruta.asignar) */
export interface RutasGestoresRuta {
    ruta: Uuid;
}
/** Gestores — rutas — POST /api/v1/rutas/{ruta}/gestores (permiso rutas.ruta.asignar) */
export interface RutasGestoresCuerpo {
    motivo?: string | null;
    rol: unknown;
    /** Condicional: present */
    usuario_uuid: Uuid | null;
    vigente_desde?: string | null;
}

/** Historial — rutas — GET /api/v1/rutas/{ruta}/historial (permiso rutas.ruta.ver) */
export interface RutasHistorialRuta {
    ruta: Uuid;
}

/** Cerrar — rutas jornadas — POST /api/v1/rutas/jornadas/{jornada}/cerrar (permiso rutas.jornada.cerrar) */
export interface RutasJornadasCerrarRuta {
    jornada: Uuid;
}
/** Cerrar — rutas jornadas — POST /api/v1/rutas/jornadas/{jornada}/cerrar (permiso rutas.jornada.cerrar) */
export interface RutasJornadasCerrarCuerpo {
    /** Condicional: required_with:longitud */
    latitud?: number | null;
    /** Condicional: required_with:latitud */
    longitud?: number | null;
    motivo?: string | null;
    precision_metros?: number | null;
}

/** Iniciar — rutas jornadas — POST /api/v1/rutas/jornadas (permiso rutas.jornada.iniciar) */
export interface RutasJornadasIniciarCuerpo {
    acepta_aviso_privacidad: boolean;
    aviso_privacidad_version: string;
    /** Condicional: required_with:longitud */
    latitud?: number | null;
    /** Condicional: required_with:latitud */
    longitud?: number | null;
    precision_metros?: number | null;
    ruta_uuid: Uuid;
}

/** Puntos — rutas jornadas — POST /api/v1/rutas/jornadas/{jornada}/puntos (permiso rutas.rastreo.registrar) */
export interface RutasJornadasPuntosRuta {
    jornada: Uuid;
}
/** Puntos — rutas jornadas — POST /api/v1/rutas/jornadas/{jornada}/puntos (permiso rutas.rastreo.registrar) */
export interface RutasJornadasPuntosCuerpo {
    lote?: Uuid | null;
    puntos: {
        max?: string;
        required?: string;
    };
}

/** Recorrido — rutas jornadas — GET /api/v1/rutas/jornadas/{jornada}/recorrido (permiso rutas.jornada.ver_propia) */
export interface RutasJornadasRecorridoRuta {
    jornada: Uuid;
}
/** Recorrido — rutas jornadas — GET /api/v1/rutas/jornadas/{jornada}/recorrido (permiso rutas.jornada.ver_propia) */
export interface RutasJornadasRecorridoConsulta {
    tolerancia_metros?: number | null;
}

/** Ver — rutas jornadas — GET /api/v1/rutas/jornadas/{jornada} (permiso rutas.jornada.ver_propia) */
export interface RutasJornadasShowRuta {
    jornada: Uuid;
}

/** Puntos — rutas — PUT /api/v1/rutas/{ruta}/puntos (permiso rutas.ruta.editar) */
export interface RutasPuntosRuta {
    ruta: Uuid;
}
/** Puntos — rutas — PUT /api/v1/rutas/{ruta}/puntos (permiso rutas.ruta.editar) */
export interface RutasPuntosCuerpo {
    /** Condicional: present */
    puntos: Array<{
        cliente_uuid?: Uuid | null;
        dias_semana?: number[] | null;
        domicilio_uuid?: Uuid | null;
        nombre?: string | null;
        notas?: string | null;
        ventana_fin?: string | null;
        ventana_inicio?: string | null;
    }>;
}

/** Aceptar — rutas rastreo aviso — POST /api/v1/rutas/rastreo/aviso/aceptar (permiso rutas.rastreo.registrar) */
export interface RutasRastreoAvisoAceptarCuerpo {
    acepta: boolean;
    version: string;
}

/** Publicar — rutas rastreo avisos — POST /api/v1/rutas/rastreo/avisos (permiso rutas.aviso_rastreo.publicar) */
export interface RutasRastreoAvisosPublicarCuerpo {
    texto: string;
    titulo: string;
    version: string;
    vigente_desde?: string | null;
}

/** Autorizar — rutas rotaciones — POST /api/v1/rutas/rotaciones/{plan}/autorizar (permiso rutas.rotacion.autorizar) */
export interface RutasRotacionesAutorizarRuta {
    plan: Uuid;
}

/** Cancelar — rutas rotaciones — POST /api/v1/rutas/rotaciones/{plan}/cancelar (permiso rutas.rotacion.crear) */
export interface RutasRotacionesCancelarRuta {
    plan: Uuid;
}
/** Cancelar — rutas rotaciones — POST /api/v1/rutas/rotaciones/{plan}/cancelar (permiso rutas.rotacion.crear) */
export interface RutasRotacionesCancelarCuerpo {
    motivo?: string | null;
}

/** Ejecutar — rutas rotaciones — POST /api/v1/rutas/rotaciones/{plan}/ejecutar (permiso rutas.rotacion.ejecutar) */
export interface RutasRotacionesEjecutarRuta {
    plan: Uuid;
}

/** Progreso — rutas rotaciones — GET /api/v1/rutas/rotaciones/{plan}/progreso (permiso rutas.rotacion.ver) */
export interface RutasRotacionesProgresoRuta {
    plan: Uuid;
}

/** Ver — rutas rotaciones — GET /api/v1/rutas/rotaciones/{plan} (permiso rutas.rotacion.ver) */
export interface RutasRotacionesShowRuta {
    plan: Uuid;
}

/** Crear — rutas rotaciones — POST /api/v1/rutas/rotaciones (permiso rutas.rotacion.crear) */
export interface RutasRotacionesStoreCuerpo {
    fecha_efectiva: string;
    motivo: string;
    movimientos: Array<{
        /** Condicional: present */
        gestor_entrante_uuid: Uuid | null;
        ruta_uuid: Uuid;
    }>;
    /** Condicional: sometimes */
    permite_sin_asignar?: boolean;
}

/** Validar — rutas rotaciones — POST /api/v1/rutas/rotaciones/{plan}/validar (permiso rutas.rotacion.validar) */
export interface RutasRotacionesValidarRuta {
    plan: Uuid;
}

/** Ver — rutas — GET /api/v1/rutas/{ruta} (permiso rutas.ruta.ver_propia) */
export interface RutasShowRuta {
    ruta: Uuid;
}

/** Crear — rutas — POST /api/v1/rutas (permiso rutas.ruta.crear) */
export interface RutasStoreCuerpo {
    /** Condicional: sometimes */
    caja_uuid?: Uuid | null;
    clave?: string;
    descripcion?: string | null;
    /** Condicional: sometimes */
    dias_operacion?: number[];
    /** Condicional: sometimes */
    estado?: 'activa' | 'suspendida' | 'inactiva';
    /** Condicional: sometimes */
    geocerca_uuid?: Uuid | null;
    /** Condicional: sometimes */
    gestor_suplente_uuid?: Uuid | null;
    /** Condicional: sometimes */
    gestor_titular_uuid?: Uuid | null;
    /** Condicional: sometimes */
    nodo_uuid?: Uuid | null;
    nombre?: string;
    /** Condicional: required_with:trayecto */
    radio_corredor_metros?: number | null;
    /** Condicional: sometimes */
    radio_visita_metros?: number;
    sucursal_uuid?: Uuid;
    /** Condicional: sometimes */
    tolerancia_metros?: number;
    /** Condicional: sometimes */
    trayecto?: Array<{
        '0'?: number;
        '1'?: number;
    }> | null;
}

/** Actualizar — rutas — PATCH /api/v1/rutas/{ruta} (permiso rutas.ruta.desactivar) */
export interface RutasUpdateRuta {
    ruta: Uuid;
}
/** Actualizar — rutas — PATCH /api/v1/rutas/{ruta} (permiso rutas.ruta.desactivar) */
export interface RutasUpdateCuerpo {
    /** Condicional: sometimes */
    caja_uuid?: Uuid | null;
    clave?: string;
    descripcion?: string | null;
    /** Condicional: sometimes */
    dias_operacion?: number[];
    /** Condicional: sometimes */
    estado?: 'activa' | 'suspendida' | 'inactiva';
    /** Condicional: sometimes */
    geocerca_uuid?: Uuid | null;
    /** Condicional: sometimes */
    gestor_suplente_uuid?: Uuid | null;
    /** Condicional: sometimes */
    gestor_titular_uuid?: Uuid | null;
    /** Condicional: sometimes */
    nodo_uuid?: Uuid | null;
    nombre?: string;
    /** Condicional: required_with:trayecto */
    radio_corredor_metros?: number | null;
    /** Condicional: sometimes */
    radio_visita_metros?: number;
    sucursal_uuid?: Uuid;
    /** Condicional: sometimes */
    tolerancia_metros?: number;
    /** Condicional: sometimes */
    trayecto?: Array<{
        '0'?: number;
        '1'?: number;
    }> | null;
}

/** Evidencias — rutas visitas — POST /api/v1/rutas/visitas/{visita}/evidencias (permiso rutas.evidencia.subir) */
export interface RutasVisitasEvidenciasRuta {
    visita: Uuid;
}
/** Evidencias — rutas visitas — POST /api/v1/rutas/visitas/{visita}/evidencias (permiso rutas.evidencia.subir) */
export interface RutasVisitasEvidenciasCuerpo {
    archivo: Blob;
    capturado_en?: string | null;
    /** Condicional: required_with:longitud */
    latitud?: number | null;
    /** Condicional: required_with:latitud */
    longitud?: number | null;
    offline?: boolean | null;
    precision_metros?: number | null;
    tipo?: 'foto' | 'firma' | 'documento' | null;
}

/** Planear — rutas visitas — POST /api/v1/rutas/visitas/planeadas (permiso rutas.visita.planear) */
export interface RutasVisitasPlanearCuerpo {
    cliente_uuid?: Uuid | null;
    domicilio_uuid?: Uuid | null;
    gestor_uuid: Uuid;
    notas?: string | null;
    programada_para: string;
    punto_ruta_uuid?: Uuid | null;
    /** Condicional: required_with:referencia_tipo */
    referencia_id?: number | null;
    /** Condicional: required_with:referencia_id */
    referencia_tipo?: string | null;
    ruta_uuid?: Uuid | null;
    /** Condicional: required_without:ruta_uuid */
    sucursal_uuid?: Uuid | null;
    tipo?: 'cobranza' | 'verificacion' | 'promocion' | 'seguimiento' | 'entrega' | 'otro' | null;
    ventana_fin?: string | null;
    ventana_inicio?: string | null;
}

/** Ver — rutas visitas — GET /api/v1/rutas/visitas/{visita} (permiso rutas.visita.registrar) */
export interface RutasVisitasShowRuta {
    visita: Uuid;
}

/** Crear — rutas visitas — POST /api/v1/rutas/visitas (permiso rutas.visita.registrar) */
export interface RutasVisitasStoreCuerpo {
    capturado_en: string;
    cliente_uuid?: Uuid | null;
    domicilio_uuid?: Uuid | null;
    estado?: null;
    jornada_uuid?: Uuid | null;
    /** Condicional: required_with:longitud */
    latitud?: number | null;
    /** Condicional: required_with:latitud */
    longitud?: number | null;
    lote_sincronizacion?: Uuid | null;
    notas?: string | null;
    offline?: boolean | null;
    precision_metros?: number | null;
    punto_ruta_uuid?: Uuid | null;
    /** Condicional: required_with:referencia_tipo */
    referencia_id?: number | null;
    /** Condicional: required_with:referencia_id */
    referencia_tipo?: string | null;
    resultado: 'contactado' | 'no_localizado' | 'cliente_ausente' | 'domicilio_incorrecto' | 'promesa_pago' | 'pago_recibido' | 'negativa' | 'otro';
    ruta_uuid?: Uuid | null;
    simulada?: boolean | null;
    tipo?: 'cobranza' | 'verificacion' | 'promocion' | 'seguimiento' | 'entrega' | 'otro' | null;
    uuid: Uuid;
}

/** Crear — seguridad asignaciones — POST /api/v1/seguridad/asignaciones */
export interface SeguridadAsignacionesCrearCuerpo {
    nivel: 'empresa' | 'region' | 'zona' | 'sucursal' | 'nodo' | 'caja';
    /** Condicional: sometimes */
    rol?: string | null;
    /** Condicional: required_unless:nivel,empresa */
    unidad?: Uuid | null;
    usuario: Uuid;
    /** Condicional: sometimes */
    vigente_desde?: string | null;
    /** Condicional: sometimes */
    vigente_hasta?: string | null;
}

/** Editar — seguridad asignaciones — PATCH /api/v1/seguridad/asignaciones/{asignacion} (permiso seguridad.asignacion.editar) */
export interface SeguridadAsignacionesEditarRuta {
    asignacion: Uuid;
}
/** Editar — seguridad asignaciones — PATCH /api/v1/seguridad/asignaciones/{asignacion} (permiso seguridad.asignacion.editar) */
export interface SeguridadAsignacionesEditarCuerpo {
    /** Condicional: present */
    vigente_hasta: string | null;
}

/** Listar — seguridad asignaciones — GET /api/v1/seguridad/asignaciones (permiso seguridad.asignacion.ver) */
export interface SeguridadAsignacionesListarConsulta {
    /** Condicional: sometimes */
    por_pagina?: number;
    /** Condicional: sometimes */
    solo_vigentes?: boolean;
    /** Condicional: sometimes */
    usuario?: Uuid;
}

/** Revocar — seguridad asignaciones — DELETE /api/v1/seguridad/asignaciones/{asignacion} (permiso seguridad.asignacion.revocar) */
export interface SeguridadAsignacionesRevocarRuta {
    asignacion: Uuid;
}

/** Crear — seguridad delegaciones — POST /api/v1/seguridad/delegaciones */
export interface SeguridadDelegacionesCrearCuerpo {
    delegado: Uuid;
    motivo: string;
    permisos: string[];
    /** Condicional: sometimes */
    vigente_desde?: string | null;
    vigente_hasta: string;
}

/** Revocar — seguridad delegaciones — DELETE /api/v1/seguridad/delegaciones/{delegacion} */
export interface SeguridadDelegacionesRevocarRuta {
    delegacion: Uuid;
}

/** Crear — seguridad limites — POST /api/v1/seguridad/limites (permiso seguridad.limite.crear) */
export interface SeguridadLimitesCrearCuerpo {
    monto_maximo?: string;
    permiso: string;
    /** Condicional: required_without:usuario */
    rol?: string | null;
    /** Condicional: required_without:rol */
    usuario?: Uuid | null;
}

/** Editar — seguridad limites — PUT /api/v1/seguridad/limites/{limite} (permiso seguridad.limite.editar) */
export interface SeguridadLimitesEditarRuta {
    limite: Uuid;
}
/** Editar — seguridad limites — PUT /api/v1/seguridad/limites/{limite} (permiso seguridad.limite.editar) */
export interface SeguridadLimitesEditarCuerpo {
    monto_maximo?: string;
}

/** Eliminar — seguridad limites — DELETE /api/v1/seguridad/limites/{limite} (permiso seguridad.limite.eliminar) */
export interface SeguridadLimitesEliminarRuta {
    limite: Uuid;
}

/** Crear — seguridad roles — POST /api/v1/seguridad/roles */
export interface SeguridadRolesCrearCuerpo {
    descripcion?: string | null;
    nombre: string;
    permisos: string[];
}

/** Editar — seguridad roles — PUT /api/v1/seguridad/roles/{rol} */
export interface SeguridadRolesEditarRuta {
    rol: string;
}
/** Editar — seguridad roles — PUT /api/v1/seguridad/roles/{rol} */
export interface SeguridadRolesEditarCuerpo {
    /** Condicional: sometimes */
    descripcion?: string | null;
    /** Condicional: sometimes */
    permisos?: string[];
}

/** Eliminar — seguridad roles — DELETE /api/v1/seguridad/roles/{rol} */
export interface SeguridadRolesEliminarRuta {
    rol: string;
}

/** Mostrar — seguridad roles — GET /api/v1/seguridad/roles/{rol} (permiso seguridad.rol.ver) */
export interface SeguridadRolesMostrarRuta {
    rol: string;
}

/** Cerrar — seguridad sesiones — POST /api/v1/seguridad/sesiones/{sesion}/cerrar (permiso seguridad.sesion.cerrar_propias) */
export interface SeguridadSesionesCerrarRuta {
    sesion: Uuid;
}

/** Cerrar todas — seguridad sesiones — POST /api/v1/seguridad/sesiones/cerrar-todas (permiso seguridad.sesion.cerrar_propias) */
export interface SeguridadSesionesCerrarTodasCuerpo {
    /** Condicional: sometimes */
    excepto_actual?: boolean;
}

/** Eliminar — seguridad sesiones — DELETE /api/v1/seguridad/sesiones/{sesion} (permiso seguridad.sesion.eliminar_propias) */
export interface SeguridadSesionesEliminarRuta {
    sesion: Uuid;
}

/** Listar — seguridad sesiones — GET /api/v1/seguridad/sesiones (permiso seguridad.sesion.ver_propias) */
export interface SeguridadSesionesListarConsulta {
    /** Condicional: sometimes */
    cursor?: string | null;
    /** Condicional: sometimes */
    estado?: 'activas' | 'cerradas' | 'activa' | 'cerrada' | 'revocada' | 'expirada' | null;
    /** Condicional: sometimes */
    por_pagina?: number;
}

/** Baja — seguridad usuarios — POST /api/v1/seguridad/usuarios/{usuario}/baja */
export interface SeguridadUsuariosBajaRuta {
    usuario: Uuid;
}
/** Baja — seguridad usuarios — POST /api/v1/seguridad/usuarios/{usuario}/baja */
export interface SeguridadUsuariosBajaCuerpo {
    /** Condicional: sometimes */
    dejar_cartera_pendiente?: boolean;
    motivo: string;
}

/** Listar — seguridad usuarios — GET /api/v1/seguridad/usuarios (permiso seguridad.usuario.ver) */
export interface SeguridadUsuariosListarConsulta {
    /** Condicional: sometimes */
    permiso?: string;
    /** Condicional: sometimes */
    por_pagina?: number;
    /** Condicional: sometimes */
    q?: string;
    /** Condicional: sometimes */
    rol?: string;
    /** Condicional: sometimes */
    sucursal?: Uuid;
}

/** Reactivar — seguridad usuarios — POST /api/v1/seguridad/usuarios/{usuario}/reactivar */
export interface SeguridadUsuariosReactivarRuta {
    usuario: Uuid;
}
/** Reactivar — seguridad usuarios — POST /api/v1/seguridad/usuarios/{usuario}/reactivar */
export interface SeguridadUsuariosReactivarCuerpo {
    motivo: string;
}

/** Asignar — seguridad usuarios roles — POST /api/v1/seguridad/usuarios/{usuario}/roles */
export interface SeguridadUsuariosRolesAsignarRuta {
    usuario: Uuid;
}
/** Asignar — seguridad usuarios roles — POST /api/v1/seguridad/usuarios/{usuario}/roles */
export interface SeguridadUsuariosRolesAsignarCuerpo {
    rol: string;
}

/** Listar — seguridad usuarios roles — GET /api/v1/seguridad/usuarios/{usuario}/roles (permiso seguridad.rol.ver) */
export interface SeguridadUsuariosRolesListarRuta {
    usuario: Uuid;
}

/** Retirar — seguridad usuarios roles — DELETE /api/v1/seguridad/usuarios/{usuario}/roles/{rol} */
export interface SeguridadUsuariosRolesRetirarRuta {
    rol: string;
    usuario: Uuid;
}

/** Cerrar — seguridad usuarios sesiones — POST /api/v1/seguridad/usuarios/{usuario}/sesiones/{sesion}/cerrar (permiso seguridad.sesion.cerrar_todas) */
export interface SeguridadUsuariosSesionesCerrarRuta {
    sesion: Uuid;
    usuario: Uuid;
}

/** Cerrar todas — seguridad usuarios sesiones — POST /api/v1/seguridad/usuarios/{usuario}/sesiones/cerrar-todas (permiso seguridad.sesion.cerrar_todas) */
export interface SeguridadUsuariosSesionesCerrarTodasRuta {
    usuario: Uuid;
}

/** Eliminar — seguridad usuarios sesiones — DELETE /api/v1/seguridad/usuarios/{usuario}/sesiones/{sesion} (permiso seguridad.sesion.eliminar_todas) */
export interface SeguridadUsuariosSesionesEliminarRuta {
    sesion: Uuid;
    usuario: Uuid;
}

/** Eliminar cerradas — seguridad usuarios sesiones — DELETE /api/v1/seguridad/usuarios/{usuario}/sesiones (permiso seguridad.sesion.eliminar_todas) */
export interface SeguridadUsuariosSesionesEliminarCerradasRuta {
    usuario: Uuid;
}

/** Listar — seguridad usuarios sesiones — GET /api/v1/seguridad/usuarios/{usuario}/sesiones (permiso seguridad.sesion.ver_todas) */
export interface SeguridadUsuariosSesionesListarRuta {
    usuario: Uuid;
}
/** Listar — seguridad usuarios sesiones — GET /api/v1/seguridad/usuarios/{usuario}/sesiones (permiso seguridad.sesion.ver_todas) */
export interface SeguridadUsuariosSesionesListarConsulta {
    /** Condicional: sometimes */
    cursor?: string | null;
    /** Condicional: sometimes */
    estado?: 'activas' | 'cerradas' | 'activa' | 'cerrada' | 'revocada' | 'expirada' | null;
    /** Condicional: sometimes */
    por_pagina?: number;
}

/** Acuse — sincronizacion — POST /api/v1/sincronizacion/acuse (permiso sincronizacion.dispositivo.sincronizar) */
export interface SincronizacionAcuseCuerpo {
    cambios_pendientes?: Uuid[] | null;
    /** Condicional: required_without:cambios_pendientes */
    paquete_uuid?: Uuid | null;
}

/** Estadisticas — sincronizacion — GET /api/v1/sincronizacion/estadisticas (permiso sincronizacion.estadistica.ver) */
export interface SincronizacionEstadisticasConsulta {
    desde?: string | null;
    gestor_uuid?: Uuid | null;
    hasta?: string | null;
}

/** Reportar — sincronizacion folios — POST /api/v1/sincronizacion/folios/reportar (permiso sincronizacion.folio.reportar) */
export interface SincronizacionFoliosReportarCuerpo {
    bloque_uuid: Uuid;
    cerrar?: boolean | null;
    motivo?: string | null;
    usados?: Array<{
        numero: number;
        operacion_uuid_cliente?: Uuid | null;
        tipo_comprobante?: string | null;
        usado_en?: string | null;
    }> | null;
}

/** Reservar — sincronizacion folios — POST /api/v1/sincronizacion/folios/reservar (permiso sincronizacion.folio.reservar) */
export interface SincronizacionFoliosReservarCuerpo {
    cantidad?: number | null;
    jornada_uuid?: Uuid | null;
    serie?: string | null;
}

/** Impresiones — sincronizacion — POST /api/v1/sincronizacion/impresiones (permiso sincronizacion.impresion.registrar) */
export interface SincronizacionImpresionesCuerpo {
    impresiones: unknown[];
}

/** Inicio — sincronizacion — POST /api/v1/sincronizacion/inicio (permiso sincronizacion.dispositivo.sincronizar) */
export interface SincronizacionInicioCuerpo {
    reloj_dispositivo: string;
    version_app: string;
    version_protocolo?: string | null;
}

/** Estado — sincronizacion operaciones — GET /api/v1/sincronizacion/operaciones/estado (permiso sincronizacion.operacion.ver_propia) */
export interface SincronizacionOperacionesEstadoConsulta {
    uuids: string;
}

/** Crear — sincronizacion operaciones — POST /api/v1/sincronizacion/operaciones (permiso sincronizacion.operacion.enviar) */
export interface SincronizacionOperacionesStoreCuerpo {
    lote_uuid?: Uuid | null;
    operaciones: unknown[];
}

/** Paquete — sincronizacion — GET /api/v1/sincronizacion/paquete (permiso sincronizacion.dispositivo.sincronizar) */
export interface SincronizacionPaqueteConsulta {
    cursores?: Array<string | null> | null;
    limite?: number | null;
    secciones?: string | null;
}

/** Listar — sincronizacion revisiones — GET /api/v1/sincronizacion/revisiones (permiso sincronizacion.revision.ver) */
export interface SincronizacionRevisionesIndexConsulta {
    desde?: string | null;
    estado?: 'recibida' | 'aplicada' | 'aplicada_con_observacion' | 'en_revision' | 'resuelta' | null;
    gestor_uuid?: Uuid | null;
    hasta?: string | null;
    sucursal_uuid?: Uuid | null;
    tipo?: string | null;
}

/** Resolver — sincronizacion revisiones — POST /api/v1/sincronizacion/revisiones/{operacion}/resolver (permiso sincronizacion.revision.resolver) */
export interface SincronizacionRevisionesResolverRuta {
    operacion: Uuid;
}
/** Resolver — sincronizacion revisiones — POST /api/v1/sincronizacion/revisiones/{operacion}/resolver (permiso sincronizacion.revision.resolver) */
export interface SincronizacionRevisionesResolverCuerpo {
    accion: 'resolver' | 'reprocesar';
    motivo: string;
}

/** Ver — sincronizacion revisiones — GET /api/v1/sincronizacion/revisiones/{operacion} (permiso sincronizacion.revision.ver) */
export interface SincronizacionRevisionesShowRuta {
    operacion: Uuid;
}

/** Crear — tesoreria bancos — POST /api/v1/tesoreria/bancos (permiso tesoreria.banco.crear) */
export interface TesoreriaBancosStoreCuerpo {
    clave_banxico: string;
    codigo_spei?: string | null;
    nombre: string;
    nombre_corto?: string | null;
}

/** Actualizar — tesoreria bancos — PATCH /api/v1/tesoreria/bancos/{banco} (permiso tesoreria.banco.editar) */
export interface TesoreriaBancosUpdateRuta {
    banco: string;
}
/** Actualizar — tesoreria bancos — PATCH /api/v1/tesoreria/bancos/{banco} (permiso tesoreria.banco.editar) */
export interface TesoreriaBancosUpdateCuerpo {
    /** Condicional: sometimes */
    activo?: boolean;
    /** Condicional: sometimes */
    codigo_spei?: string | null;
    /** Condicional: sometimes */
    nombre?: string;
    /** Condicional: sometimes */
    nombre_corto?: string | null;
}

/** Automatica — tesoreria conciliaciones — POST /api/v1/tesoreria/conciliaciones/automatica (permiso tesoreria.conciliacion.ejecutar) */
export interface TesoreriaConciliacionesAutomaticaCuerpo {
    cuenta: Uuid;
    desde?: string | null;
    hasta?: string | null;
}

/** Deshacer — tesoreria conciliaciones — POST /api/v1/tesoreria/conciliaciones/{conciliacion}/deshacer (permiso tesoreria.conciliacion.deshacer) */
export interface TesoreriaConciliacionesDeshacerRuta {
    conciliacion: string;
}
/** Deshacer — tesoreria conciliaciones — POST /api/v1/tesoreria/conciliaciones/{conciliacion}/deshacer (permiso tesoreria.conciliacion.deshacer) */
export interface TesoreriaConciliacionesDeshacerCuerpo {
    motivo: string;
}

/** Excepciones — tesoreria conciliaciones — GET /api/v1/tesoreria/conciliaciones/excepciones (permiso tesoreria.conciliacion.ver) */
export interface TesoreriaConciliacionesExcepcionesConsulta {
    cuenta?: Uuid | null;
}

/** Listar — tesoreria conciliaciones — GET /api/v1/tesoreria/conciliaciones (permiso tesoreria.conciliacion.ver) */
export interface TesoreriaConciliacionesIndexConsulta {
    cuenta?: Uuid | null;
    estado?: 'conciliado' | 'deshecha' | 'excepcion' | 'resuelta' | null;
    por_pagina?: number | null;
}

/** Manual — tesoreria conciliaciones — POST /api/v1/tesoreria/conciliaciones/manual (permiso tesoreria.conciliacion.conciliar_manual) */
export interface TesoreriaConciliacionesManualCuerpo {
    motivo?: string | null;
    movimientos: Uuid[];
    operaciones: Array<{
        tipo: string;
        uuid: Uuid;
    }>;
}

/** Pendientes — tesoreria conciliaciones — GET /api/v1/tesoreria/conciliaciones/pendientes (permiso tesoreria.conciliacion.ver) */
export interface TesoreriaConciliacionesPendientesConsulta {
    cuenta?: Uuid | null;
    desde?: string | null;
    hasta?: string | null;
    por_pagina?: number | null;
}

/** Actualizar — tesoreria configuracion — PATCH /api/v1/tesoreria/configuracion (permiso tesoreria.configuracion.editar) */
export interface TesoreriaConfiguracionUpdateCuerpo {
    /** Condicional: sometimes */
    longitud_secuencia_referencia?: number;
    /** Condicional: sometimes */
    prefijo_referencia?: string | null;
    /** Condicional: sometimes */
    tolerancia_dias_conciliacion?: number;
    /** Condicional: sometimes */
    umbral_dual_fondeo?: Decimal | null;
    /** Condicional: sometimes */
    umbral_dual_remesa?: Decimal | null;
}

/** Resolver — tesoreria cuenta deposito — GET /api/v1/tesoreria/cuenta-deposito (permiso tesoreria.cuenta_deposito.ver) */
export interface TesoreriaCuentaDepositoResolverConsulta {
    completa?: boolean | null;
    producto?: Uuid | null;
    sucursal?: Uuid | null;
}

/** Listar — tesoreria cuentas — GET /api/v1/tesoreria/cuentas-bancarias (permiso tesoreria.cuenta_bancaria.ver) */
export interface TesoreriaCuentasIndexConsulta {
    estado?: 'activa' | 'inactiva' | null;
    tipo?: 'operativa' | 'concentradora' | 'dispersion' | 'recaudacion' | 'nomina' | null;
}

/** Integracion — tesoreria cuentas — PUT /api/v1/tesoreria/cuentas-bancarias/{cuenta}/integracion (permiso tesoreria.cuenta_bancaria.configurar_integracion) */
export interface TesoreriaCuentasIntegracionRuta {
    cuenta: string;
}
/** Integracion — tesoreria cuentas — PUT /api/v1/tesoreria/cuentas-bancarias/{cuenta}/integracion (permiso tesoreria.cuenta_bancaria.configurar_integracion) */
export interface TesoreriaCuentasIntegracionCuerpo {
    /** Condicional: present */
    credenciales: string[];
}

/** Saldo — tesoreria cuentas — GET /api/v1/tesoreria/cuentas-bancarias/{cuenta}/saldo (permiso tesoreria.posicion.ver) */
export interface TesoreriaCuentasSaldoRuta {
    cuenta: string;
}
/** Saldo — tesoreria cuentas — GET /api/v1/tesoreria/cuentas-bancarias/{cuenta}/saldo (permiso tesoreria.posicion.ver) */
export interface TesoreriaCuentasSaldoConsulta {
    al?: string | null;
}

/** Ver — tesoreria cuentas — GET /api/v1/tesoreria/cuentas-bancarias/{cuenta} (permiso tesoreria.cuenta_bancaria.ver) */
export interface TesoreriaCuentasShowRuta {
    cuenta: string;
}

/** Crear — tesoreria cuentas — POST /api/v1/tesoreria/cuentas-bancarias (permiso tesoreria.cuenta_bancaria.crear) */
export interface TesoreriaCuentasStoreCuerpo {
    alias: string;
    banco: Uuid;
    clabe?: string | null;
    cuenta_contable?: Uuid | null;
    fecha_apertura?: string | null;
    moneda?: string | null;
    numero_cuenta: string;
    saldo_apertura?: Decimal | null;
    sucursal?: Uuid | null;
    tipo: 'operativa' | 'concentradora' | 'dispersion' | 'recaudacion' | 'nomina';
    titular: string;
}

/** Actualizar — tesoreria cuentas — PATCH /api/v1/tesoreria/cuentas-bancarias/{cuenta} (permiso tesoreria.cuenta_bancaria.editar) */
export interface TesoreriaCuentasUpdateRuta {
    cuenta: string;
}
/** Actualizar — tesoreria cuentas — PATCH /api/v1/tesoreria/cuentas-bancarias/{cuenta} (permiso tesoreria.cuenta_bancaria.editar) */
export interface TesoreriaCuentasUpdateCuerpo {
    /** Condicional: sometimes */
    alias?: string;
    /** Condicional: sometimes */
    clabe?: string | null;
    /** Condicional: sometimes */
    cuenta_contable?: Uuid | null;
    /** Condicional: sometimes */
    estado?: 'activa' | 'inactiva';
    /** Condicional: sometimes */
    sucursal?: Uuid | null;
    /** Condicional: sometimes */
    tipo?: 'operativa' | 'concentradora' | 'dispersion' | 'recaudacion' | 'nomina';
    /** Condicional: sometimes */
    titular?: string;
}

/** Cerrar — tesoreria cuentas deposito — POST /api/v1/tesoreria/cuentas-deposito/{configuracion}/cerrar (permiso tesoreria.cuenta_deposito.cerrar) */
export interface TesoreriaCuentasDepositoCerrarRuta {
    configuracion: string;
}
/** Cerrar — tesoreria cuentas deposito — POST /api/v1/tesoreria/cuentas-deposito/{configuracion}/cerrar (permiso tesoreria.cuenta_deposito.cerrar) */
export interface TesoreriaCuentasDepositoCerrarCuerpo {
    motivo: string;
}

/** Listar — tesoreria cuentas deposito — GET /api/v1/tesoreria/cuentas-deposito (permiso tesoreria.cuenta_deposito.ver) */
export interface TesoreriaCuentasDepositoIndexConsulta {
    alcance?: 'empresa' | 'region' | 'producto' | 'sucursal' | 'producto_sucursal' | null;
    solo_vigentes?: boolean | null;
}

/** Crear — tesoreria cuentas deposito — POST /api/v1/tesoreria/cuentas-deposito (permiso tesoreria.cuenta_deposito.configurar) */
export interface TesoreriaCuentasDepositoStoreCuerpo {
    beneficiario?: string | null;
    convenio?: string | null;
    cuenta_bancaria: Uuid;
    instrucciones?: string | null;
    producto?: Uuid | null;
    region?: Uuid | null;
    sucursal?: Uuid | null;
    vigente_desde?: string | null;
}

/** Importar — tesoreria estados cuenta — POST /api/v1/tesoreria/estados-cuenta (permiso tesoreria.estado_cuenta.importar) */
export interface TesoreriaEstadosCuentaImportarCuerpo {
    archivo: Blob;
    cuenta: Uuid;
    layout: Uuid;
    saldo_final?: Decimal | null;
    saldo_inicial?: Decimal | null;
}

/** Listar — tesoreria estados cuenta — GET /api/v1/tesoreria/estados-cuenta (permiso tesoreria.estado_cuenta.ver) */
export interface TesoreriaEstadosCuentaIndexConsulta {
    cuenta?: Uuid | null;
    por_pagina?: number | null;
}

/** Ver — tesoreria estados cuenta — GET /api/v1/tesoreria/estados-cuenta/{estadoCuenta} (permiso tesoreria.estado_cuenta.ver) */
export interface TesoreriaEstadosCuentaShowRuta {
    estadoCuenta: string;
}

/** Flujo — tesoreria — GET /api/v1/tesoreria/flujo (permiso tesoreria.flujo.ver) */
export interface TesoreriaFlujoConsulta {
    desde?: string | null;
    hasta?: string | null;
    moneda?: string | null;
}

/** Autorizar — tesoreria fondeos — POST /api/v1/tesoreria/fondeos/{traslado}/autorizar */
export interface TesoreriaFondeosAutorizarRuta {
    traslado: string;
}

/** Cancelar — tesoreria fondeos — POST /api/v1/tesoreria/fondeos/{traslado}/cancelar */
export interface TesoreriaFondeosCancelarRuta {
    traslado: string;
}
/** Cancelar — tesoreria fondeos — POST /api/v1/tesoreria/fondeos/{traslado}/cancelar */
export interface TesoreriaFondeosCancelarCuerpo {
    motivo: string;
}

/** Confirmar recepcion — tesoreria fondeos — POST /api/v1/tesoreria/fondeos/{traslado}/confirmar-recepcion */
export interface TesoreriaFondeosConfirmarRecepcionRuta {
    traslado: string;
}
/** Confirmar recepcion — tesoreria fondeos — POST /api/v1/tesoreria/fondeos/{traslado}/confirmar-recepcion */
export interface TesoreriaFondeosConfirmarRecepcionCuerpo {
    evidencia?: {
        archivo_hash?: string | null;
        archivo_ruta?: string | null;
        descripcion?: string | null;
        folio?: string | null;
    } | null;
    fecha?: string | null;
}

/** Enviar — tesoreria fondeos — POST /api/v1/tesoreria/fondeos/{traslado}/enviar */
export interface TesoreriaFondeosEnviarRuta {
    traslado: string;
}
/** Enviar — tesoreria fondeos — POST /api/v1/tesoreria/fondeos/{traslado}/enviar */
export interface TesoreriaFondeosEnviarCuerpo {
    evidencia?: {
        archivo_hash?: string | null;
        archivo_ruta?: string | null;
        descripcion?: string | null;
        folio?: string | null;
    } | null;
    fecha_valor?: string | null;
    referencia?: string | null;
}

/** Listar — tesoreria fondeos — GET /api/v1/tesoreria/fondeos */
export interface TesoreriaFondeosIndexConsulta {
    estado?: 'solicitado' | 'autorizado' | 'enviado' | 'recibido' | 'rechazado' | 'cancelado' | null;
    por_pagina?: number | null;
}

/** Rechazar — tesoreria fondeos — POST /api/v1/tesoreria/fondeos/{traslado}/rechazar */
export interface TesoreriaFondeosRechazarRuta {
    traslado: string;
}
/** Rechazar — tesoreria fondeos — POST /api/v1/tesoreria/fondeos/{traslado}/rechazar */
export interface TesoreriaFondeosRechazarCuerpo {
    motivo: string;
}

/** Ver — tesoreria fondeos — GET /api/v1/tesoreria/fondeos/{traslado} */
export interface TesoreriaFondeosShowRuta {
    traslado: string;
}

/** Crear — tesoreria fondeos — POST /api/v1/tesoreria/fondeos (permiso tesoreria.fondeo.solicitar) */
export interface TesoreriaFondeosStoreCuerpo {
    caja_uuid?: Uuid | null;
    concepto?: string | null;
    cuenta_destino?: Uuid | null;
    cuenta_origen: Uuid;
    destino_tipo: 'sucursal' | 'caja' | 'cuenta_bancaria';
    fecha_valor?: string | null;
    medio: 'transferencia' | 'efectivo' | 'cheque' | 'deposito';
    moneda?: string | null;
    monto: Decimal;
    sucursal?: Uuid | null;
}

/** Crear — tesoreria layouts — POST /api/v1/tesoreria/layouts (permiso tesoreria.layout.gestionar) */
export interface TesoreriaLayoutsStoreCuerpo {
    /** Condicional: sometimes */
    activo?: boolean;
    /** Condicional: sometimes */
    banco?: Uuid | null;
    /** Condicional: sometimes */
    codificacion?: 'UTF-8' | 'ISO-8859-1' | 'Windows-1252';
    /** Condicional: sometimes */
    delimitador?: string;
    /** Condicional: sometimes */
    filas_encabezado?: number;
    formato?: 'csv' | 'xlsx';
    /** Condicional: sometimes */
    formato_fecha?: string;
    mapeo?: number[];
    nombre?: string;
    /** Condicional: sometimes */
    separador_decimal?: '.' | '\\' | '';
    /** Condicional: sometimes */
    separador_miles?: string | null;
}

/** Actualizar — tesoreria layouts — PATCH /api/v1/tesoreria/layouts/{layout} (permiso tesoreria.layout.gestionar) */
export interface TesoreriaLayoutsUpdateRuta {
    layout: string;
}
/** Actualizar — tesoreria layouts — PATCH /api/v1/tesoreria/layouts/{layout} (permiso tesoreria.layout.gestionar) */
export interface TesoreriaLayoutsUpdateCuerpo {
    /** Condicional: sometimes */
    activo?: boolean;
    /** Condicional: sometimes */
    banco?: Uuid | null;
    /** Condicional: sometimes */
    codificacion?: 'UTF-8' | 'ISO-8859-1' | 'Windows-1252';
    /** Condicional: sometimes */
    delimitador?: string;
    /** Condicional: sometimes */
    filas_encabezado?: number;
    formato?: 'csv' | 'xlsx';
    /** Condicional: sometimes */
    formato_fecha?: string;
    mapeo?: number[];
    nombre?: string;
    /** Condicional: sometimes */
    separador_decimal?: '.' | '\\' | '';
    /** Condicional: sometimes */
    separador_miles?: string | null;
}

/** Listar — tesoreria movimientos — GET /api/v1/tesoreria/movimientos (permiso tesoreria.movimiento.ver) */
export interface TesoreriaMovimientosIndexConsulta {
    cuenta?: Uuid | null;
    desde?: string | null;
    estado_conciliacion?: 'pendiente' | null;
    estado_cuenta?: Uuid | null;
    hasta?: string | null;
    origen?: 'estado_cuenta' | 'manual' | 'sistema' | null;
    por_pagina?: number | null;
    referencia?: string | null;
    sentido?: 'cargo' | 'abono' | null;
}

/** Reversar — tesoreria movimientos — POST /api/v1/tesoreria/movimientos/{movimiento}/reversar (permiso tesoreria.movimiento.reversar) */
export interface TesoreriaMovimientosReversarRuta {
    movimiento: string;
}
/** Reversar — tesoreria movimientos — POST /api/v1/tesoreria/movimientos/{movimiento}/reversar (permiso tesoreria.movimiento.reversar) */
export interface TesoreriaMovimientosReversarCuerpo {
    motivo: string;
}

/** Ver — tesoreria movimientos — GET /api/v1/tesoreria/movimientos/{movimiento} (permiso tesoreria.movimiento.ver) */
export interface TesoreriaMovimientosShowRuta {
    movimiento: string;
}

/** Crear — tesoreria movimientos — POST /api/v1/tesoreria/movimientos (permiso tesoreria.movimiento.registrar) */
export interface TesoreriaMovimientosStoreCuerpo {
    abono?: Decimal | null;
    cargo?: Decimal | null;
    concepto: string;
    cuenta: Uuid;
    fecha_operacion?: string | null;
    fecha_valor?: string | null;
    referencia?: string | null;
}

/** Posicion — tesoreria — GET /api/v1/tesoreria/posicion (permiso tesoreria.posicion.ver) */
export interface TesoreriaPosicionConsulta {
    al?: string | null;
}

/** Validar — tesoreria referencias — POST /api/v1/tesoreria/referencias-pago/validar (permiso tesoreria.referencia_pago.validar) */
export interface TesoreriaReferenciasValidarCuerpo {
    referencia: string;
}

/** Autorizar — tesoreria remesas — POST /api/v1/tesoreria/remesas/{traslado}/autorizar */
export interface TesoreriaRemesasAutorizarRuta {
    traslado: string;
}

/** Cancelar — tesoreria remesas — POST /api/v1/tesoreria/remesas/{traslado}/cancelar */
export interface TesoreriaRemesasCancelarRuta {
    traslado: string;
}
/** Cancelar — tesoreria remesas — POST /api/v1/tesoreria/remesas/{traslado}/cancelar */
export interface TesoreriaRemesasCancelarCuerpo {
    motivo: string;
}

/** Confirmar recepcion — tesoreria remesas — POST /api/v1/tesoreria/remesas/{traslado}/confirmar-recepcion */
export interface TesoreriaRemesasConfirmarRecepcionRuta {
    traslado: string;
}
/** Confirmar recepcion — tesoreria remesas — POST /api/v1/tesoreria/remesas/{traslado}/confirmar-recepcion */
export interface TesoreriaRemesasConfirmarRecepcionCuerpo {
    evidencia?: {
        archivo_hash?: string | null;
        archivo_ruta?: string | null;
        descripcion?: string | null;
        folio?: string | null;
    } | null;
    fecha?: string | null;
}

/** Enviar — tesoreria remesas — POST /api/v1/tesoreria/remesas/{traslado}/enviar */
export interface TesoreriaRemesasEnviarRuta {
    traslado: string;
}
/** Enviar — tesoreria remesas — POST /api/v1/tesoreria/remesas/{traslado}/enviar */
export interface TesoreriaRemesasEnviarCuerpo {
    evidencia?: {
        archivo_hash?: string | null;
        archivo_ruta?: string | null;
        descripcion?: string | null;
        folio?: string | null;
    } | null;
    fecha_valor?: string | null;
    referencia?: string | null;
}

/** Listar — tesoreria remesas — GET /api/v1/tesoreria/remesas */
export interface TesoreriaRemesasIndexConsulta {
    estado?: 'solicitado' | 'autorizado' | 'enviado' | 'recibido' | 'rechazado' | 'cancelado' | null;
    por_pagina?: number | null;
}

/** Rechazar — tesoreria remesas — POST /api/v1/tesoreria/remesas/{traslado}/rechazar */
export interface TesoreriaRemesasRechazarRuta {
    traslado: string;
}
/** Rechazar — tesoreria remesas — POST /api/v1/tesoreria/remesas/{traslado}/rechazar */
export interface TesoreriaRemesasRechazarCuerpo {
    motivo: string;
}

/** Ver — tesoreria remesas — GET /api/v1/tesoreria/remesas/{traslado} */
export interface TesoreriaRemesasShowRuta {
    traslado: string;
}

/** Crear — tesoreria remesas — POST /api/v1/tesoreria/remesas (permiso tesoreria.remesa.solicitar) */
export interface TesoreriaRemesasStoreCuerpo {
    caja_uuid?: Uuid | null;
    concepto?: string | null;
    cuenta_destino: Uuid;
    evidencia?: {
        archivo_hash?: string | null;
        archivo_ruta?: string | null;
        descripcion?: string | null;
        folio?: string | null;
    } | null;
    medio: 'transferencia' | 'efectivo' | 'cheque' | 'deposito';
    moneda?: string | null;
    monto: Decimal;
    origen_tipo: 'sucursal' | 'caja';
    referencia?: string | null;
    sucursal: Uuid;
}

/** Parámetros de ruta, consulta y cuerpo por operationId. */
export interface OperacionesApi {
    'auditoria.bitacora.index': { ruta: Record<string, never>; consulta: AuditoriaBitacoraIndexConsulta; cuerpo: never };
    'auditoria.bitacora.show': { ruta: AuditoriaBitacoraShowRuta; consulta: Record<string, never>; cuerpo: never };
    'auditoria.entidades.historial': { ruta: AuditoriaEntidadesHistorialRuta; consulta: AuditoriaEntidadesHistorialConsulta; cuerpo: never };
    'auditoria.retencion.politicas': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'auditoria.retencion.registros': { ruta: Record<string, never>; consulta: AuditoriaRetencionRegistrosConsulta; cuerpo: never };
    'auditoria.retencion.simular': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: AuditoriaRetencionSimularCuerpo };
    'autenticacion.sesiones.listar': { ruta: Record<string, never>; consulta: AutenticacionSesionesListarConsulta; cuerpo: never };
    'autenticacion.sesiones.revocar': { ruta: AutenticacionSesionesRevocarRuta; consulta: Record<string, never>; cuerpo: never };
    'autenticacion.token.cambiar_empresa': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: AutenticacionTokenCambiarEmpresaCuerpo };
    'autenticacion.token.cerrar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'autenticacion.token.emitir': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: AutenticacionTokenEmitirCuerpo };
    'busqueda': { ruta: Record<string, never>; consulta: BusquedaConsulta; cuerpo: never };
    'caja.asignaciones.finalizar': { ruta: CajaAsignacionesFinalizarRuta; consulta: Record<string, never>; cuerpo: CajaAsignacionesFinalizarCuerpo };
    'caja.asignaciones.index': { ruta: CajaAsignacionesIndexRuta; consulta: Record<string, never>; cuerpo: never };
    'caja.asignaciones.store': { ruta: CajaAsignacionesStoreRuta; consulta: Record<string, never>; cuerpo: CajaAsignacionesStoreCuerpo };
    'caja.bovedas.exportar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'caja.bovedas.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'caja.cajas.coordinadoras': { ruta: CajaCajasCoordinadorasRuta; consulta: Record<string, never>; cuerpo: never };
    'caja.cajas.dispositivos': { ruta: CajaCajasDispositivosRuta; consulta: Record<string, never>; cuerpo: CajaCajasDispositivosCuerpo };
    'caja.cajas.estado': { ruta: CajaCajasEstadoRuta; consulta: Record<string, never>; cuerpo: CajaCajasEstadoCuerpo };
    'caja.cajas.index': { ruta: Record<string, never>; consulta: CajaCajasIndexConsulta; cuerpo: never };
    'caja.cajas.show': { ruta: CajaCajasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'caja.cajas.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'caja.cajas.update': { ruta: CajaCajasUpdateRuta; consulta: Record<string, never>; cuerpo: never };
    'caja.comprobantes.pdf': { ruta: CajaComprobantesPdfRuta; consulta: Record<string, never>; cuerpo: never };
    'caja.comprobantes.reimprimir': { ruta: CajaComprobantesReimprimirRuta; consulta: Record<string, never>; cuerpo: CajaComprobantesReimprimirCuerpo };
    'caja.comprobantes.show': { ruta: CajaComprobantesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'caja.denominaciones.index': { ruta: Record<string, never>; consulta: CajaDenominacionesIndexConsulta; cuerpo: never };
    'caja.denominaciones.instalar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: CajaDenominacionesInstalarCuerpo };
    'caja.diferencias.autorizar': { ruta: CajaDiferenciasAutorizarRuta; consulta: Record<string, never>; cuerpo: CajaDiferenciasAutorizarCuerpo };
    'caja.diferencias.index': { ruta: Record<string, never>; consulta: CajaDiferenciasIndexConsulta; cuerpo: never };
    'caja.diferencias.justificar': { ruta: CajaDiferenciasJustificarRuta; consulta: Record<string, never>; cuerpo: CajaDiferenciasJustificarCuerpo };
    'caja.entregas.depositar': { ruta: CajaEntregasDepositarRuta; consulta: Record<string, never>; cuerpo: CajaEntregasDepositarCuerpo };
    'caja.entregas.exportar': { ruta: Record<string, never>; consulta: CajaEntregasExportarConsulta; cuerpo: never };
    'caja.entregas.index': { ruta: Record<string, never>; consulta: CajaEntregasIndexConsulta; cuerpo: never };
    'caja.entregas.pdf': { ruta: CajaEntregasPdfRuta; consulta: Record<string, never>; cuerpo: never };
    'caja.entregas.rechazar': { ruta: CajaEntregasRechazarRuta; consulta: Record<string, never>; cuerpo: CajaEntregasRechazarCuerpo };
    'caja.entregas.recibir': { ruta: CajaEntregasRecibirRuta; consulta: Record<string, never>; cuerpo: never };
    'caja.entregas.show': { ruta: CajaEntregasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'caja.entregas.trasladar': { ruta: CajaEntregasTrasladarRuta; consulta: Record<string, never>; cuerpo: CajaEntregasTrasladarCuerpo };
    'caja.mi_caja': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'caja.movimientos.reversar': { ruta: CajaMovimientosReversarRuta; consulta: Record<string, never>; cuerpo: CajaMovimientosReversarCuerpo };
    'caja.reglas_contables.instalar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'caja.sesiones.abrir': { ruta: CajaSesionesAbrirRuta; consulta: Record<string, never>; cuerpo: never };
    'caja.sesiones.arqueos': { ruta: CajaSesionesArqueosRuta; consulta: Record<string, never>; cuerpo: never };
    'caja.sesiones.cancelar': { ruta: CajaSesionesCancelarRuta; consulta: Record<string, never>; cuerpo: CajaSesionesCancelarCuerpo };
    'caja.sesiones.cerrar': { ruta: CajaSesionesCerrarRuta; consulta: Record<string, never>; cuerpo: never };
    'caja.sesiones.comprobantes': { ruta: CajaSesionesComprobantesRuta; consulta: Record<string, never>; cuerpo: never };
    'caja.sesiones.cortes_parciales': { ruta: CajaSesionesCortesParcialesRuta; consulta: Record<string, never>; cuerpo: never };
    'caja.sesiones.diferencias': { ruta: CajaSesionesDiferenciasRuta; consulta: Record<string, never>; cuerpo: CajaSesionesDiferenciasCuerpo };
    'caja.sesiones.egresos': { ruta: CajaSesionesEgresosRuta; consulta: Record<string, never>; cuerpo: CajaSesionesEgresosCuerpo };
    'caja.sesiones.entregas': { ruta: CajaSesionesEntregasRuta; consulta: Record<string, never>; cuerpo: never };
    'caja.sesiones.index': { ruta: Record<string, never>; consulta: CajaSesionesIndexConsulta; cuerpo: never };
    'caja.sesiones.ingresos': { ruta: CajaSesionesIngresosRuta; consulta: Record<string, never>; cuerpo: CajaSesionesIngresosCuerpo };
    'caja.sesiones.iniciar_corte': { ruta: CajaSesionesIniciarCorteRuta; consulta: Record<string, never>; cuerpo: never };
    'caja.sesiones.movimientos': { ruta: CajaSesionesMovimientosRuta; consulta: Record<string, never>; cuerpo: never };
    'caja.sesiones.reanudar': { ruta: CajaSesionesReanudarRuta; consulta: Record<string, never>; cuerpo: never };
    'caja.sesiones.show': { ruta: CajaSesionesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'caja.sesiones.transferencias': { ruta: CajaSesionesTransferenciasRuta; consulta: Record<string, never>; cuerpo: CajaSesionesTransferenciasCuerpo };
    'caja.transferencias.index': { ruta: Record<string, never>; consulta: CajaTransferenciasIndexConsulta; cuerpo: never };
    'caja.transferencias.rechazar': { ruta: CajaTransferenciasRechazarRuta; consulta: Record<string, never>; cuerpo: CajaTransferenciasRechazarCuerpo };
    'caja.transferencias.recibir': { ruta: CajaTransferenciasRecibirRuta; consulta: Record<string, never>; cuerpo: never };
    'caja.transferencias.show': { ruta: CajaTransferenciasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'cobranza.alertas.index': { ruta: Record<string, never>; consulta: CobranzaAlertasIndexConsulta; cuerpo: never };
    'cobranza.cola.equipo': { ruta: CobranzaColaEquipoRuta; consulta: Record<string, never>; cuerpo: never };
    'cobranza.cola.propia': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'cobranza.configuracion.show': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'cobranza.configuracion.update': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: CobranzaConfiguracionUpdateCuerpo };
    'cobranza.convenios.autorizar': { ruta: CobranzaConveniosAutorizarRuta; consulta: Record<string, never>; cuerpo: never };
    'cobranza.convenios.cancelar': { ruta: CobranzaConveniosCancelarRuta; consulta: Record<string, never>; cuerpo: CobranzaConveniosCancelarCuerpo };
    'cobranza.convenios.escalar': { ruta: CobranzaConveniosEscalarRuta; consulta: Record<string, never>; cuerpo: CobranzaConveniosEscalarCuerpo };
    'cobranza.convenios.index': { ruta: Record<string, never>; consulta: CobranzaConveniosIndexConsulta; cuerpo: never };
    'cobranza.convenios.pdf': { ruta: CobranzaConveniosPdfRuta; consulta: Record<string, never>; cuerpo: never };
    'cobranza.convenios.show': { ruta: CobranzaConveniosShowRuta; consulta: Record<string, never>; cuerpo: never };
    'cobranza.convenios.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: CobranzaConveniosStoreCuerpo };
    'cobranza.gestiones.index': { ruta: Record<string, never>; consulta: CobranzaGestionesIndexConsulta; cuerpo: never };
    'cobranza.gestiones.show': { ruta: CobranzaGestionesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'cobranza.gestiones.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: CobranzaGestionesStoreCuerpo };
    'cobranza.periodos.cerrar': { ruta: CobranzaPeriodosCerrarRuta; consulta: Record<string, never>; cuerpo: never };
    'cobranza.periodos.efectividad': { ruta: CobranzaPeriodosEfectividadRuta; consulta: CobranzaPeriodosEfectividadConsulta; cuerpo: never };
    'cobranza.periodos.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'cobranza.periodos.mi_efectividad': { ruta: CobranzaPeriodosMiEfectividadRuta; consulta: Record<string, never>; cuerpo: never };
    'cobranza.periodos.show': { ruta: CobranzaPeriodosShowRuta; consulta: Record<string, never>; cuerpo: never };
    'cobranza.periodos.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: CobranzaPeriodosStoreCuerpo };
    'cobranza.promesas.cancelar': { ruta: CobranzaPromesasCancelarRuta; consulta: Record<string, never>; cuerpo: CobranzaPromesasCancelarCuerpo };
    'cobranza.promesas.index': { ruta: Record<string, never>; consulta: CobranzaPromesasIndexConsulta; cuerpo: never };
    'cobranza.promesas.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: CobranzaPromesasStoreCuerpo };
    'cobranza.resultados.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'cobranza.resultados.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: CobranzaResultadosStoreCuerpo };
    'cobranza.resultados.update': { ruta: CobranzaResultadosUpdateRuta; consulta: Record<string, never>; cuerpo: CobranzaResultadosUpdateCuerpo };
    'cobranza.tareas.index': { ruta: Record<string, never>; consulta: CobranzaTareasIndexConsulta; cuerpo: never };
    'cobranza.tareas.revocar': { ruta: CobranzaTareasRevocarRuta; consulta: Record<string, never>; cuerpo: CobranzaTareasRevocarCuerpo };
    'cobranza.tareas.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: CobranzaTareasStoreCuerpo };
    'comunicaciones.configuracion.actualizar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: ComunicacionesConfiguracionActualizarCuerpo };
    'comunicaciones.configuracion.fcm': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: ComunicacionesConfiguracionFcmCuerpo };
    'comunicaciones.configuracion.mostrar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'comunicaciones.dispositivos_push.eliminar': { ruta: ComunicacionesDispositivosPushEliminarRuta; consulta: Record<string, never>; cuerpo: never };
    'comunicaciones.dispositivos_push.registrar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: ComunicacionesDispositivosPushRegistrarCuerpo };
    'comunicaciones.envios.index': { ruta: Record<string, never>; consulta: ComunicacionesEnviosIndexConsulta; cuerpo: never };
    'comunicaciones.envios.show': { ruta: ComunicacionesEnviosShowRuta; consulta: Record<string, never>; cuerpo: never };
    'comunicaciones.notificaciones.conteo': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'comunicaciones.notificaciones.index': { ruta: Record<string, never>; consulta: ComunicacionesNotificacionesIndexConsulta; cuerpo: never };
    'comunicaciones.notificaciones.marcar_leida': { ruta: ComunicacionesNotificacionesMarcarLeidaRuta; consulta: Record<string, never>; cuerpo: never };
    'comunicaciones.notificaciones.marcar_todas': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'comunicaciones.plantillas.desactivar': { ruta: ComunicacionesPlantillasDesactivarRuta; consulta: Record<string, never>; cuerpo: never };
    'comunicaciones.plantillas.index': { ruta: Record<string, never>; consulta: ComunicacionesPlantillasIndexConsulta; cuerpo: never };
    'comunicaciones.plantillas.marcadores': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'comunicaciones.plantillas.previsualizar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: ComunicacionesPlantillasPrevisualizarCuerpo };
    'comunicaciones.plantillas.show': { ruta: ComunicacionesPlantillasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'comunicaciones.plantillas.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: ComunicacionesPlantillasStoreCuerpo };
    'comunicaciones.plantillas.update': { ruta: ComunicacionesPlantillasUpdateRuta; consulta: Record<string, never>; cuerpo: ComunicacionesPlantillasUpdateCuerpo };
    'comunicaciones.preferencias.actualizar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: ComunicacionesPreferenciasActualizarCuerpo };
    'comunicaciones.preferencias.mostrar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'comunicaciones.programaciones.ejecuciones': { ruta: ComunicacionesProgramacionesEjecucionesRuta; consulta: Record<string, never>; cuerpo: never };
    'comunicaciones.programaciones.index': { ruta: Record<string, never>; consulta: ComunicacionesProgramacionesIndexConsulta; cuerpo: never };
    'comunicaciones.programaciones.pausar': { ruta: ComunicacionesProgramacionesPausarRuta; consulta: Record<string, never>; cuerpo: never };
    'comunicaciones.programaciones.probar': { ruta: ComunicacionesProgramacionesProbarRuta; consulta: Record<string, never>; cuerpo: never };
    'comunicaciones.programaciones.reanudar': { ruta: ComunicacionesProgramacionesReanudarRuta; consulta: Record<string, never>; cuerpo: never };
    'comunicaciones.programaciones.show': { ruta: ComunicacionesProgramacionesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'comunicaciones.programaciones.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'comunicaciones.programaciones.update': { ruta: ComunicacionesProgramacionesUpdateRuta; consulta: Record<string, never>; cuerpo: never };
    'contabilidad.catalogo.instalar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'contabilidad.conciliacion.saldo_auxiliar': { ruta: Record<string, never>; consulta: ContabilidadConciliacionSaldoAuxiliarConsulta; cuerpo: never };
    'contabilidad.cuentas.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'contabilidad.cuentas.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: ContabilidadCuentasStoreCuerpo };
    'contabilidad.cuentas.update': { ruta: ContabilidadCuentasUpdateRuta; consulta: Record<string, never>; cuerpo: ContabilidadCuentasUpdateCuerpo };
    'contabilidad.periodos.abrir': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: ContabilidadPeriodosAbrirCuerpo };
    'contabilidad.periodos.cancelar_cierre': { ruta: ContabilidadPeriodosCancelarCierreRuta; consulta: Record<string, never>; cuerpo: never };
    'contabilidad.periodos.cerrar': { ruta: ContabilidadPeriodosCerrarRuta; consulta: Record<string, never>; cuerpo: never };
    'contabilidad.periodos.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'contabilidad.periodos.iniciar_cierre': { ruta: ContabilidadPeriodosIniciarCierreRuta; consulta: Record<string, never>; cuerpo: never };
    'contabilidad.periodos.reabrir': { ruta: ContabilidadPeriodosReabrirRuta; consulta: Record<string, never>; cuerpo: ContabilidadPeriodosReabrirCuerpo };
    'contabilidad.polizas.contabilizar': { ruta: ContabilidadPolizasContabilizarRuta; consulta: Record<string, never>; cuerpo: never };
    'contabilidad.polizas.destroy': { ruta: ContabilidadPolizasDestroyRuta; consulta: Record<string, never>; cuerpo: never };
    'contabilidad.polizas.index': { ruta: Record<string, never>; consulta: ContabilidadPolizasIndexConsulta; cuerpo: never };
    'contabilidad.polizas.reversar': { ruta: ContabilidadPolizasReversarRuta; consulta: Record<string, never>; cuerpo: ContabilidadPolizasReversarCuerpo };
    'contabilidad.polizas.show': { ruta: ContabilidadPolizasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'contabilidad.polizas.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: ContabilidadPolizasStoreCuerpo };
    'contabilidad.reglas.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'contabilidad.reportes.balance_general': { ruta: Record<string, never>; consulta: ContabilidadReportesBalanceGeneralConsulta; cuerpo: never };
    'contabilidad.reportes.balanza': { ruta: Record<string, never>; consulta: ContabilidadReportesBalanzaConsulta; cuerpo: never };
    'contabilidad.reportes.balanza.exportar': { ruta: Record<string, never>; consulta: ContabilidadReportesBalanzaExportarConsulta; cuerpo: never };
    'contabilidad.reportes.diario': { ruta: Record<string, never>; consulta: ContabilidadReportesDiarioConsulta; cuerpo: never };
    'contabilidad.reportes.estado_resultados': { ruta: Record<string, never>; consulta: ContabilidadReportesEstadoResultadosConsulta; cuerpo: never };
    'contabilidad.reportes.mayor': { ruta: Record<string, never>; consulta: ContabilidadReportesMayorConsulta; cuerpo: never };
    'creditos.calendario': { ruta: CreditosCalendarioRuta; consulta: Record<string, never>; cuerpo: never };
    'creditos.cargos.store': { ruta: CreditosCargosStoreRuta; consulta: Record<string, never>; cuerpo: CreditosCargosStoreCuerpo };
    'creditos.cartera.pendiente': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'creditos.cliente.calendario': { ruta: CreditosClienteCalendarioRuta; consulta: Record<string, never>; cuerpo: never };
    'creditos.cliente.cuenta_deposito': { ruta: CreditosClienteCuentaDepositoRuta; consulta: Record<string, never>; cuerpo: never };
    'creditos.cliente.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'creditos.cliente.saldo': { ruta: CreditosClienteSaldoRuta; consulta: Record<string, never>; cuerpo: never };
    'creditos.cliente.show': { ruta: CreditosClienteShowRuta; consulta: Record<string, never>; cuerpo: never };
    'creditos.condonaciones.store': { ruta: CreditosCondonacionesStoreRuta; consulta: Record<string, never>; cuerpo: CreditosCondonacionesStoreCuerpo };
    'creditos.cotizacion': { ruta: CreditosCotizacionRuta; consulta: CreditosCotizacionConsulta; cuerpo: never };
    'creditos.estado_cuenta': { ruta: CreditosEstadoCuentaRuta; consulta: Record<string, never>; cuerpo: never };
    'creditos.index': { ruta: Record<string, never>; consulta: CreditosIndexConsulta; cuerpo: never };
    'creditos.movimientos': { ruta: CreditosMovimientosRuta; consulta: Record<string, never>; cuerpo: never };
    'creditos.politica_cartera.show': { ruta: Record<string, never>; consulta: CreditosPoliticaCarteraShowConsulta; cuerpo: never };
    'creditos.politica_cartera.update': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: CreditosPoliticaCarteraUpdateCuerpo };
    'creditos.relaciones': { ruta: CreditosRelacionesRuta; consulta: Record<string, never>; cuerpo: never };
    'creditos.saldo_favor.aplicar': { ruta: CreditosSaldoFavorAplicarRuta; consulta: Record<string, never>; cuerpo: CreditosSaldoFavorAplicarCuerpo };
    'creditos.show': { ruta: CreditosShowRuta; consulta: Record<string, never>; cuerpo: never };
    'creditos.traspasos.autorizar': { ruta: CreditosTraspasosAutorizarRuta; consulta: Record<string, never>; cuerpo: never };
    'creditos.traspasos.cancelar': { ruta: CreditosTraspasosCancelarRuta; consulta: Record<string, never>; cuerpo: never };
    'creditos.traspasos.ejecutar': { ruta: CreditosTraspasosEjecutarRuta; consulta: Record<string, never>; cuerpo: never };
    'creditos.traspasos.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'creditos.traspasos.show': { ruta: CreditosTraspasosShowRuta; consulta: Record<string, never>; cuerpo: never };
    'creditos.traspasos.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: CreditosTraspasosStoreCuerpo };
    'creditos.traspasos.validar': { ruta: CreditosTraspasosValidarRuta; consulta: Record<string, never>; cuerpo: never };
    'desembolsos.campo.index': { ruta: Record<string, never>; consulta: DesembolsosCampoIndexConsulta; cuerpo: never };
    'desembolsos.campo.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: DesembolsosCampoStoreCuerpo };
    'desembolsos.colocacion.exportar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: DesembolsosColocacionExportarCuerpo };
    'desembolsos.comprobante': { ruta: DesembolsosComprobanteRuta; consulta: Record<string, never>; cuerpo: never };
    'desembolsos.comprobante.pdf': { ruta: DesembolsosComprobantePdfRuta; consulta: Record<string, never>; cuerpo: never };
    'desembolsos.confirmaciones.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: DesembolsosConfirmacionesStoreCuerpo };
    'desembolsos.intentos.confirmar': { ruta: DesembolsosIntentosConfirmarRuta; consulta: Record<string, never>; cuerpo: DesembolsosIntentosConfirmarCuerpo };
    'desembolsos.intentos.consultar': { ruta: DesembolsosIntentosConsultarRuta; consulta: Record<string, never>; cuerpo: never };
    'desembolsos.layouts.descargar': { ruta: DesembolsosLayoutsDescargarRuta; consulta: Record<string, never>; cuerpo: never };
    'desembolsos.layouts.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: DesembolsosLayoutsStoreCuerpo };
    'desembolsos.reglas_contables.instalar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'desembolsos.show': { ruta: DesembolsosShowRuta; consulta: Record<string, never>; cuerpo: never };
    'desembolsos.solicitudes.autorizar': { ruta: DesembolsosSolicitudesAutorizarRuta; consulta: Record<string, never>; cuerpo: DesembolsosSolicitudesAutorizarCuerpo };
    'desembolsos.solicitudes.cancelar': { ruta: DesembolsosSolicitudesCancelarRuta; consulta: Record<string, never>; cuerpo: DesembolsosSolicitudesCancelarCuerpo };
    'desembolsos.solicitudes.descuentos.destroy': { ruta: DesembolsosSolicitudesDescuentosDestroyRuta; consulta: Record<string, never>; cuerpo: never };
    'desembolsos.solicitudes.descuentos.store': { ruta: DesembolsosSolicitudesDescuentosStoreRuta; consulta: Record<string, never>; cuerpo: DesembolsosSolicitudesDescuentosStoreCuerpo };
    'desembolsos.solicitudes.ejecutar_documento': { ruta: DesembolsosSolicitudesEjecutarDocumentoRuta; consulta: Record<string, never>; cuerpo: DesembolsosSolicitudesEjecutarDocumentoCuerpo };
    'desembolsos.solicitudes.ejecutar_efectivo': { ruta: DesembolsosSolicitudesEjecutarEfectivoRuta; consulta: Record<string, never>; cuerpo: DesembolsosSolicitudesEjecutarEfectivoCuerpo };
    'desembolsos.solicitudes.ejecutar_spei': { ruta: DesembolsosSolicitudesEjecutarSpeiRuta; consulta: Record<string, never>; cuerpo: never };
    'desembolsos.solicitudes.entrega': { ruta: DesembolsosSolicitudesEntregaRuta; consulta: Record<string, never>; cuerpo: DesembolsosSolicitudesEntregaCuerpo };
    'desembolsos.solicitudes.index': { ruta: Record<string, never>; consulta: DesembolsosSolicitudesIndexConsulta; cuerpo: never };
    'desembolsos.solicitudes.reaplicar': { ruta: DesembolsosSolicitudesReaplicarRuta; consulta: Record<string, never>; cuerpo: never };
    'desembolsos.solicitudes.recotizar': { ruta: DesembolsosSolicitudesRecotizarRuta; consulta: Record<string, never>; cuerpo: DesembolsosSolicitudesRecotizarCuerpo };
    'desembolsos.solicitudes.reintentar': { ruta: DesembolsosSolicitudesReintentarRuta; consulta: Record<string, never>; cuerpo: DesembolsosSolicitudesReintentarCuerpo };
    'desembolsos.solicitudes.show': { ruta: DesembolsosSolicitudesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'desembolsos.solicitudes.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: DesembolsosSolicitudesStoreCuerpo };
    'desembolsos.tabla_amortizacion.pdf': { ruta: DesembolsosTablaAmortizacionPdfRuta; consulta: Record<string, never>; cuerpo: never };
    'dispositivos_push.eliminar': { ruta: Record<string, never>; consulta: DispositivosPushEliminarConsulta; cuerpo: never };
    'dispositivos_push.registrar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: DispositivosPushRegistrarCuerpo };
    'fondeo.asignaciones.index': { ruta: Record<string, never>; consulta: FondeoAsignacionesIndexConsulta; cuerpo: never };
    'fondeo.asignaciones.liberar': { ruta: FondeoAsignacionesLiberarRuta; consulta: Record<string, never>; cuerpo: FondeoAsignacionesLiberarCuerpo };
    'fondeo.devengos.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: FondeoDevengosStoreCuerpo };
    'fondeo.disposiciones.index': { ruta: Record<string, never>; consulta: FondeoDisposicionesIndexConsulta; cuerpo: never };
    'fondeo.disposiciones.show': { ruta: FondeoDisposicionesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'fondeo.disposiciones.simular': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'fondeo.disposiciones.store': { ruta: FondeoDisposicionesStoreRuta; consulta: Record<string, never>; cuerpo: never };
    'fondeo.elegibilidad': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: FondeoElegibilidadCuerpo };
    'fondeo.exposicion': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'fondeo.fuentes.estado': { ruta: FondeoFuentesEstadoRuta; consulta: Record<string, never>; cuerpo: FondeoFuentesEstadoCuerpo };
    'fondeo.fuentes.exposicion': { ruta: FondeoFuentesExposicionRuta; consulta: Record<string, never>; cuerpo: never };
    'fondeo.fuentes.index': { ruta: Record<string, never>; consulta: FondeoFuentesIndexConsulta; cuerpo: never };
    'fondeo.fuentes.show': { ruta: FondeoFuentesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'fondeo.fuentes.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'fondeo.fuentes.update': { ruta: FondeoFuentesUpdateRuta; consulta: Record<string, never>; cuerpo: never };
    'fondeo.lineas.estado': { ruta: FondeoLineasEstadoRuta; consulta: Record<string, never>; cuerpo: FondeoLineasEstadoCuerpo };
    'fondeo.lineas.index': { ruta: Record<string, never>; consulta: FondeoLineasIndexConsulta; cuerpo: never };
    'fondeo.lineas.show': { ruta: FondeoLineasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'fondeo.lineas.store': { ruta: FondeoLineasStoreRuta; consulta: Record<string, never>; cuerpo: FondeoLineasStoreCuerpo };
    'fondeo.pagos.index': { ruta: FondeoPagosIndexRuta; consulta: Record<string, never>; cuerpo: never };
    'fondeo.pagos.store': { ruta: FondeoPagosStoreRuta; consulta: Record<string, never>; cuerpo: FondeoPagosStoreCuerpo };
    'fondeo.reglas.instalar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'gastos.autorizar': { ruta: GastosAutorizarRuta; consulta: Record<string, never>; cuerpo: GastosAutorizarCuerpo };
    'gastos.cancelar': { ruta: GastosCancelarRuta; consulta: Record<string, never>; cuerpo: GastosCancelarCuerpo };
    'gastos.catalogo.instalar_base': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'gastos.categorias.desactivar': { ruta: GastosCategoriasDesactivarRuta; consulta: Record<string, never>; cuerpo: never };
    'gastos.categorias.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'gastos.categorias.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'gastos.categorias.update': { ruta: GastosCategoriasUpdateRuta; consulta: Record<string, never>; cuerpo: never };
    'gastos.clasificaciones.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'gastos.clasificaciones.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: GastosClasificacionesStoreCuerpo };
    'gastos.clasificaciones.update': { ruta: GastosClasificacionesUpdateRuta; consulta: Record<string, never>; cuerpo: GastosClasificacionesUpdateCuerpo };
    'gastos.comprobantes.index': { ruta: GastosComprobantesIndexRuta; consulta: Record<string, never>; cuerpo: never };
    'gastos.comprobantes.show': { ruta: GastosComprobantesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'gastos.comprobantes.store': { ruta: GastosComprobantesStoreRuta; consulta: Record<string, never>; cuerpo: GastosComprobantesStoreCuerpo };
    'gastos.comprobar': { ruta: GastosComprobarRuta; consulta: Record<string, never>; cuerpo: never };
    'gastos.historial': { ruta: GastosHistorialRuta; consulta: Record<string, never>; cuerpo: never };
    'gastos.index': { ruta: Record<string, never>; consulta: GastosIndexConsulta; cuerpo: never };
    'gastos.pagar': { ruta: GastosPagarRuta; consulta: Record<string, never>; cuerpo: GastosPagarCuerpo };
    'gastos.proveedores.desactivar': { ruta: GastosProveedoresDesactivarRuta; consulta: Record<string, never>; cuerpo: never };
    'gastos.proveedores.index': { ruta: Record<string, never>; consulta: GastosProveedoresIndexConsulta; cuerpo: never };
    'gastos.proveedores.show': { ruta: GastosProveedoresShowRuta; consulta: Record<string, never>; cuerpo: never };
    'gastos.proveedores.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: GastosProveedoresStoreCuerpo };
    'gastos.proveedores.update': { ruta: GastosProveedoresUpdateRuta; consulta: Record<string, never>; cuerpo: GastosProveedoresUpdateCuerpo };
    'gastos.rechazar': { ruta: GastosRechazarRuta; consulta: Record<string, never>; cuerpo: GastosRechazarCuerpo };
    'gastos.recurrentes.desactivar': { ruta: GastosRecurrentesDesactivarRuta; consulta: Record<string, never>; cuerpo: never };
    'gastos.recurrentes.generar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'gastos.recurrentes.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'gastos.recurrentes.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'gastos.recurrentes.update': { ruta: GastosRecurrentesUpdateRuta; consulta: Record<string, never>; cuerpo: never };
    'gastos.reportes.exportacion_lendus': { ruta: Record<string, never>; consulta: GastosReportesExportacionLendusConsulta; cuerpo: never };
    'gastos.reportes.relacion_pdf': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: GastosReportesRelacionPdfCuerpo };
    'gastos.reportes.resumen': { ruta: Record<string, never>; consulta: GastosReportesResumenConsulta; cuerpo: never };
    'gastos.reversar': { ruta: GastosReversarRuta; consulta: Record<string, never>; cuerpo: GastosReversarCuerpo };
    'gastos.show': { ruta: GastosShowRuta; consulta: Record<string, never>; cuerpo: never };
    'gastos.solicitar': { ruta: GastosSolicitarRuta; consulta: Record<string, never>; cuerpo: never };
    'gastos.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: GastosStoreCuerpo };
    'gastos.update': { ruta: GastosUpdateRuta; consulta: Record<string, never>; cuerpo: GastosUpdateCuerpo };
    'grupos.ciclos.cerrar': { ruta: GruposCiclosCerrarRuta; consulta: Record<string, never>; cuerpo: GruposCiclosCerrarCuerpo };
    'grupos.ciclos.index': { ruta: GruposCiclosIndexRuta; consulta: Record<string, never>; cuerpo: never };
    'grupos.ciclos.store': { ruta: GruposCiclosStoreRuta; consulta: Record<string, never>; cuerpo: GruposCiclosStoreCuerpo };
    'grupos.elegibilidad': { ruta: GruposElegibilidadRuta; consulta: GruposElegibilidadConsulta; cuerpo: never };
    'grupos.estado': { ruta: GruposEstadoRuta; consulta: Record<string, never>; cuerpo: GruposEstadoCuerpo };
    'grupos.index': { ruta: Record<string, never>; consulta: GruposIndexConsulta; cuerpo: never };
    'grupos.integrantes.baja': { ruta: GruposIntegrantesBajaRuta; consulta: Record<string, never>; cuerpo: GruposIntegrantesBajaCuerpo };
    'grupos.integrantes.cargo': { ruta: GruposIntegrantesCargoRuta; consulta: Record<string, never>; cuerpo: GruposIntegrantesCargoCuerpo };
    'grupos.integrantes.index': { ruta: GruposIntegrantesIndexRuta; consulta: GruposIntegrantesIndexConsulta; cuerpo: never };
    'grupos.integrantes.store': { ruta: GruposIntegrantesStoreRuta; consulta: Record<string, never>; cuerpo: GruposIntegrantesStoreCuerpo };
    'grupos.politicas.guardar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: GruposPoliticasGuardarCuerpo };
    'grupos.politicas.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'grupos.show': { ruta: GruposShowRuta; consulta: Record<string, never>; cuerpo: never };
    'grupos.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'grupos.update': { ruta: GruposUpdateRuta; consulta: Record<string, never>; cuerpo: never };
    'impresion.plantillas.archivar': { ruta: ImpresionPlantillasArchivarRuta; consulta: Record<string, never>; cuerpo: never };
    'impresion.plantillas.bitacora': { ruta: ImpresionPlantillasBitacoraRuta; consulta: Record<string, never>; cuerpo: never };
    'impresion.plantillas.index': { ruta: Record<string, never>; consulta: ImpresionPlantillasIndexConsulta; cuerpo: never };
    'impresion.plantillas.publicar': { ruta: ImpresionPlantillasPublicarRuta; consulta: Record<string, never>; cuerpo: ImpresionPlantillasPublicarCuerpo };
    'impresion.plantillas.restaurar': { ruta: ImpresionPlantillasRestaurarRuta; consulta: Record<string, never>; cuerpo: ImpresionPlantillasRestaurarCuerpo };
    'impresion.plantillas.show': { ruta: ImpresionPlantillasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'impresion.plantillas.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: ImpresionPlantillasStoreCuerpo };
    'impresion.plantillas.update': { ruta: ImpresionPlantillasUpdateRuta; consulta: Record<string, never>; cuerpo: ImpresionPlantillasUpdateCuerpo };
    'impresion.plantillas.versiones': { ruta: ImpresionPlantillasVersionesRuta; consulta: Record<string, never>; cuerpo: never };
    'impresion.plantillas.vista_previa': { ruta: ImpresionPlantillasVistaPreviaRuta; consulta: Record<string, never>; cuerpo: ImpresionPlantillasVistaPreviaCuerpo };
    'impresion.recursos.destroy': { ruta: ImpresionRecursosDestroyRuta; consulta: Record<string, never>; cuerpo: never };
    'impresion.recursos.index': { ruta: Record<string, never>; consulta: ImpresionRecursosIndexConsulta; cuerpo: never };
    'impresion.recursos.show': { ruta: ImpresionRecursosShowRuta; consulta: Record<string, never>; cuerpo: never };
    'impresion.recursos.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: ImpresionRecursosStoreCuerpo };
    'impresion.resolver': { ruta: Record<string, never>; consulta: ImpresionResolverConsulta; cuerpo: never };
    'impresion.variables': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'impresion.vista_previa': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: ImpresionVistaPreviaCuerpo };
    'migracion.lotes.aplicar': { ruta: MigracionLotesAplicarRuta; consulta: Record<string, never>; cuerpo: never };
    'migracion.lotes.autorizar': { ruta: MigracionLotesAutorizarRuta; consulta: Record<string, never>; cuerpo: never };
    'migracion.lotes.conciliacion': { ruta: MigracionLotesConciliacionRuta; consulta: Record<string, never>; cuerpo: never };
    'migracion.lotes.conciliacion.exportar': { ruta: MigracionLotesConciliacionExportarRuta; consulta: Record<string, never>; cuerpo: never };
    'migracion.lotes.conciliar': { ruta: MigracionLotesConciliarRuta; consulta: Record<string, never>; cuerpo: never };
    'migracion.lotes.filas': { ruta: MigracionLotesFilasRuta; consulta: Record<string, never>; cuerpo: never };
    'migracion.lotes.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'migracion.lotes.revertir': { ruta: MigracionLotesRevertirRuta; consulta: Record<string, never>; cuerpo: MigracionLotesRevertirCuerpo };
    'migracion.lotes.show': { ruta: MigracionLotesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'migracion.lotes.simular': { ruta: MigracionLotesSimularRuta; consulta: Record<string, never>; cuerpo: MigracionLotesSimularCuerpo };
    'migracion.lotes.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: MigracionLotesStoreCuerpo };
    'migracion.lotes.validar': { ruta: MigracionLotesValidarRuta; consulta: Record<string, never>; cuerpo: never };
    'migracion.mapeos.guardar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: MigracionMapeosGuardarCuerpo };
    'migracion.mapeos.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'migracion.plantillas': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'organizacion.dispositivos.asignar': { ruta: OrganizacionDispositivosAsignarRuta; consulta: Record<string, never>; cuerpo: OrganizacionDispositivosAsignarCuerpo };
    'organizacion.dispositivos.autorizar': { ruta: OrganizacionDispositivosAutorizarRuta; consulta: Record<string, never>; cuerpo: OrganizacionDispositivosAutorizarCuerpo };
    'organizacion.dispositivos.bloquear': { ruta: OrganizacionDispositivosBloquearRuta; consulta: Record<string, never>; cuerpo: OrganizacionDispositivosBloquearCuerpo };
    'organizacion.dispositivos.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'organizacion.dispositivos.revocar': { ruta: OrganizacionDispositivosRevocarRuta; consulta: Record<string, never>; cuerpo: OrganizacionDispositivosRevocarCuerpo };
    'organizacion.dispositivos.show': { ruta: OrganizacionDispositivosShowRuta; consulta: Record<string, never>; cuerpo: never };
    'organizacion.geocercas.cercanas': { ruta: Record<string, never>; consulta: OrganizacionGeocercasCercanasConsulta; cuerpo: never };
    'organizacion.geocercas.evaluar': { ruta: OrganizacionGeocercasEvaluarRuta; consulta: Record<string, never>; cuerpo: OrganizacionGeocercasEvaluarCuerpo };
    'organizacion.geocercas.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'organizacion.geocercas.show': { ruta: OrganizacionGeocercasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'organizacion.geocercas.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: OrganizacionGeocercasStoreCuerpo };
    'organizacion.geocercas.update': { ruta: OrganizacionGeocercasUpdateRuta; consulta: Record<string, never>; cuerpo: OrganizacionGeocercasUpdateCuerpo };
    'organizacion.horarios.destroy': { ruta: OrganizacionHorariosDestroyRuta; consulta: Record<string, never>; cuerpo: never };
    'organizacion.horarios.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'organizacion.horarios.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'organizacion.horarios.update': { ruta: OrganizacionHorariosUpdateRuta; consulta: Record<string, never>; cuerpo: never };
    'organizacion.nodos.estado': { ruta: OrganizacionNodosEstadoRuta; consulta: Record<string, never>; cuerpo: OrganizacionNodosEstadoCuerpo };
    'organizacion.nodos.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'organizacion.nodos.responsable': { ruta: OrganizacionNodosResponsableRuta; consulta: Record<string, never>; cuerpo: OrganizacionNodosResponsableCuerpo };
    'organizacion.nodos.show': { ruta: OrganizacionNodosShowRuta; consulta: Record<string, never>; cuerpo: never };
    'organizacion.nodos.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'organizacion.nodos.update': { ruta: OrganizacionNodosUpdateRuta; consulta: Record<string, never>; cuerpo: never };
    'organizacion.regiones.estado': { ruta: OrganizacionRegionesEstadoRuta; consulta: Record<string, never>; cuerpo: OrganizacionRegionesEstadoCuerpo };
    'organizacion.regiones.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'organizacion.regiones.show': { ruta: OrganizacionRegionesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'organizacion.regiones.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'organizacion.regiones.update': { ruta: OrganizacionRegionesUpdateRuta; consulta: Record<string, never>; cuerpo: never };
    'organizacion.sucursales.cercanas': { ruta: Record<string, never>; consulta: OrganizacionSucursalesCercanasConsulta; cuerpo: never };
    'organizacion.sucursales.estado': { ruta: OrganizacionSucursalesEstadoRuta; consulta: Record<string, never>; cuerpo: OrganizacionSucursalesEstadoCuerpo };
    'organizacion.sucursales.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'organizacion.sucursales.show': { ruta: OrganizacionSucursalesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'organizacion.sucursales.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'organizacion.sucursales.update': { ruta: OrganizacionSucursalesUpdateRuta; consulta: Record<string, never>; cuerpo: never };
    'organizacion.temporadas.show': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'organizacion.temporadas.update': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: OrganizacionTemporadasUpdateCuerpo };
    'organizacion.tipos-nodo.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'organizacion.tipos-nodo.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'organizacion.tipos-nodo.update': { ruta: OrganizacionTiposNodoUpdateRuta; consulta: Record<string, never>; cuerpo: never };
    'organizacion.zonas.estado': { ruta: OrganizacionZonasEstadoRuta; consulta: Record<string, never>; cuerpo: OrganizacionZonasEstadoCuerpo };
    'organizacion.zonas.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'organizacion.zonas.show': { ruta: OrganizacionZonasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'organizacion.zonas.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'organizacion.zonas.update': { ruta: OrganizacionZonasUpdateRuta; consulta: Record<string, never>; cuerpo: never };
    'originacion.avales.agregar': { ruta: OriginacionAvalesAgregarRuta; consulta: Record<string, never>; cuerpo: OriginacionAvalesAgregarCuerpo };
    'originacion.avales.retirar': { ruta: OriginacionAvalesRetirarRuta; consulta: Record<string, never>; cuerpo: never };
    'originacion.comites.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'originacion.comites.miembros.agregar': { ruta: OriginacionComitesMiembrosAgregarRuta; consulta: Record<string, never>; cuerpo: OriginacionComitesMiembrosAgregarCuerpo };
    'originacion.comites.miembros.retirar': { ruta: OriginacionComitesMiembrosRetirarRuta; consulta: Record<string, never>; cuerpo: never };
    'originacion.comites.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: OriginacionComitesStoreCuerpo };
    'originacion.contratos.descargar': { ruta: OriginacionContratosDescargarRuta; consulta: Record<string, never>; cuerpo: never };
    'originacion.contratos.index': { ruta: Record<string, never>; consulta: OriginacionContratosIndexConsulta; cuerpo: never };
    'originacion.contratos.show': { ruta: OriginacionContratosShowRuta; consulta: Record<string, never>; cuerpo: never };
    'originacion.estudio.guardar': { ruta: OriginacionEstudioGuardarRuta; consulta: Record<string, never>; cuerpo: OriginacionEstudioGuardarCuerpo };
    'originacion.garantias.agregar': { ruta: OriginacionGarantiasAgregarRuta; consulta: Record<string, never>; cuerpo: OriginacionGarantiasAgregarCuerpo };
    'originacion.garantias.retirar': { ruta: OriginacionGarantiasRetirarRuta; consulta: Record<string, never>; cuerpo: never };
    'originacion.metricas.tiempos': { ruta: Record<string, never>; consulta: OriginacionMetricasTiemposConsulta; cuerpo: never };
    'originacion.motivos_rechazo.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'originacion.motivos_rechazo.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: OriginacionMotivosRechazoStoreCuerpo };
    'originacion.motivos_rechazo.update': { ruta: OriginacionMotivosRechazoUpdateRuta; consulta: Record<string, never>; cuerpo: OriginacionMotivosRechazoUpdateCuerpo };
    'originacion.parametros.guardar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: OriginacionParametrosGuardarCuerpo };
    'originacion.personas.rechazos': { ruta: OriginacionPersonasRechazosRuta; consulta: Record<string, never>; cuerpo: never };
    'originacion.plantillas.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'originacion.plantillas.registrar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: OriginacionPlantillasRegistrarCuerpo };
    'originacion.prospectos.convertir': { ruta: OriginacionProspectosConvertirRuta; consulta: Record<string, never>; cuerpo: OriginacionProspectosConvertirCuerpo };
    'originacion.prospectos.descartar': { ruta: OriginacionProspectosDescartarRuta; consulta: Record<string, never>; cuerpo: OriginacionProspectosDescartarCuerpo };
    'originacion.prospectos.index': { ruta: Record<string, never>; consulta: OriginacionProspectosIndexConsulta; cuerpo: never };
    'originacion.prospectos.show': { ruta: OriginacionProspectosShowRuta; consulta: Record<string, never>; cuerpo: never };
    'originacion.prospectos.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'originacion.prospectos.update': { ruta: OriginacionProspectosUpdateRuta; consulta: Record<string, never>; cuerpo: never };
    'originacion.reglas.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'originacion.reglas.publicar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: OriginacionReglasPublicarCuerpo };
    'originacion.reglas.retirar': { ruta: OriginacionReglasRetirarRuta; consulta: Record<string, never>; cuerpo: never };
    'originacion.sesiones.abrir': { ruta: OriginacionSesionesAbrirRuta; consulta: Record<string, never>; cuerpo: OriginacionSesionesAbrirCuerpo };
    'originacion.sesiones.cerrar': { ruta: OriginacionSesionesCerrarRuta; consulta: Record<string, never>; cuerpo: never };
    'originacion.sesiones.index': { ruta: Record<string, never>; consulta: OriginacionSesionesIndexConsulta; cuerpo: never };
    'originacion.sesiones.show': { ruta: OriginacionSesionesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'originacion.simulaciones.simular': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: OriginacionSimulacionesSimularCuerpo };
    'originacion.solicitudes.aceptar_contrapropuesta': { ruta: OriginacionSolicitudesAceptarContrapropuestaRuta; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesAceptarContrapropuestaCuerpo };
    'originacion.solicitudes.aprobar': { ruta: OriginacionSolicitudesAprobarRuta; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesAprobarCuerpo };
    'originacion.solicitudes.cancelar': { ruta: OriginacionSolicitudesCancelarRuta; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesCancelarCuerpo };
    'originacion.solicitudes.contraproponer': { ruta: OriginacionSolicitudesContraproponerRuta; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesContraproponerCuerpo };
    'originacion.solicitudes.devolver': { ruta: OriginacionSolicitudesDevolverRuta; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesDevolverCuerpo };
    'originacion.solicitudes.dictaminar': { ruta: OriginacionSolicitudesDictaminarRuta; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesDictaminarCuerpo };
    'originacion.solicitudes.enviar_a_comite': { ruta: OriginacionSolicitudesEnviarAComiteRuta; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesEnviarAComiteCuerpo };
    'originacion.solicitudes.enviar_a_revision': { ruta: OriginacionSolicitudesEnviarARevisionRuta; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesEnviarARevisionCuerpo };
    'originacion.solicitudes.etiquetas': { ruta: OriginacionSolicitudesEtiquetasRuta; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesEtiquetasCuerpo };
    'originacion.solicitudes.evaluar': { ruta: OriginacionSolicitudesEvaluarRuta; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesEvaluarCuerpo };
    'originacion.solicitudes.excepciones': { ruta: OriginacionSolicitudesExcepcionesRuta; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesExcepcionesCuerpo };
    'originacion.solicitudes.fuentes_fondeo': { ruta: OriginacionSolicitudesFuentesFondeoRuta; consulta: Record<string, never>; cuerpo: never };
    'originacion.solicitudes.generar_contrato': { ruta: OriginacionSolicitudesGenerarContratoRuta; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesGenerarContratoCuerpo };
    'originacion.solicitudes.historial': { ruta: OriginacionSolicitudesHistorialRuta; consulta: Record<string, never>; cuerpo: never };
    'originacion.solicitudes.index': { ruta: Record<string, never>; consulta: OriginacionSolicitudesIndexConsulta; cuerpo: never };
    'originacion.solicitudes.marcar_lista': { ruta: OriginacionSolicitudesMarcarListaRuta; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesMarcarListaCuerpo };
    'originacion.solicitudes.rechazar': { ruta: OriginacionSolicitudesRechazarRuta; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesRechazarCuerpo };
    'originacion.solicitudes.rechazar_contrapropuesta': { ruta: OriginacionSolicitudesRechazarContrapropuestaRuta; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesRechazarContrapropuestaCuerpo };
    'originacion.solicitudes.registrar_firma': { ruta: OriginacionSolicitudesRegistrarFirmaRuta; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesRegistrarFirmaCuerpo };
    'originacion.solicitudes.registrar_investigacion': { ruta: OriginacionSolicitudesRegistrarInvestigacionRuta; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesRegistrarInvestigacionCuerpo };
    'originacion.solicitudes.show': { ruta: OriginacionSolicitudesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'originacion.solicitudes.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesStoreCuerpo };
    'originacion.solicitudes.subestatus': { ruta: OriginacionSolicitudesSubestatusRuta; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesSubestatusCuerpo };
    'originacion.solicitudes.update': { ruta: OriginacionSolicitudesUpdateRuta; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesUpdateCuerpo };
    'originacion.solicitudes.validar_mesa': { ruta: OriginacionSolicitudesValidarMesaRuta; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesValidarMesaCuerpo };
    'originacion.solicitudes.verificaciones': { ruta: OriginacionSolicitudesVerificacionesRuta; consulta: Record<string, never>; cuerpo: never };
    'originacion.solicitudes.votar': { ruta: OriginacionSolicitudesVotarRuta; consulta: Record<string, never>; cuerpo: OriginacionSolicitudesVotarCuerpo };
    'originacion.visitas.cancelar': { ruta: OriginacionVisitasCancelarRuta; consulta: Record<string, never>; cuerpo: OriginacionVisitasCancelarCuerpo };
    'originacion.visitas.programar': { ruta: OriginacionVisitasProgramarRuta; consulta: Record<string, never>; cuerpo: OriginacionVisitasProgramarCuerpo };
    'originacion.visitas.resultado': { ruta: OriginacionVisitasResultadoRuta; consulta: Record<string, never>; cuerpo: OriginacionVisitasResultadoCuerpo };
    'pagos.aplicar': { ruta: PagosAplicarRuta; consulta: Record<string, never>; cuerpo: PagosAplicarCuerpo };
    'pagos.bancarios': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: PagosBancariosCuerpo };
    'pagos.caja': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: PagosCajaCuerpo };
    'pagos.campo': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: PagosCampoCuerpo };
    'pagos.cliente.estado_cuenta': { ruta: PagosClienteEstadoCuentaRuta; consulta: PagosClienteEstadoCuentaConsulta; cuerpo: never };
    'pagos.cliente.historial': { ruta: PagosClienteHistorialRuta; consulta: Record<string, never>; cuerpo: never };
    'pagos.cliente.pagos': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'pagos.cliente.recibo': { ruta: PagosClienteReciboRuta; consulta: Record<string, never>; cuerpo: never };
    'pagos.cliente.recibo_pdf': { ruta: PagosClienteReciboPdfRuta; consulta: Record<string, never>; cuerpo: never };
    'pagos.comprobante': { ruta: PagosComprobanteRuta; consulta: Record<string, never>; cuerpo: never };
    'pagos.estado_cuenta': { ruta: PagosEstadoCuentaRuta; consulta: PagosEstadoCuentaConsulta; cuerpo: never };
    'pagos.historial': { ruta: PagosHistorialRuta; consulta: PagosHistorialConsulta; cuerpo: never };
    'pagos.importaciones.confirmar': { ruta: PagosImportacionesConfirmarRuta; consulta: Record<string, never>; cuerpo: never };
    'pagos.importaciones.show': { ruta: PagosImportacionesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'pagos.importaciones.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: PagosImportacionesStoreCuerpo };
    'pagos.index': { ruta: Record<string, never>; consulta: PagosIndexConsulta; cuerpo: never };
    'pagos.lotes.descargar': { ruta: PagosLotesDescargarRuta; consulta: Record<string, never>; cuerpo: never };
    'pagos.lotes.show': { ruta: PagosLotesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'pagos.lotes.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: PagosLotesStoreCuerpo };
    'pagos.medios.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'pagos.medios.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: PagosMediosStoreCuerpo };
    'pagos.medios.update': { ruta: PagosMediosUpdateRuta; consulta: Record<string, never>; cuerpo: PagosMediosUpdateCuerpo };
    'pagos.recibos.pdf': { ruta: PagosRecibosPdfRuta; consulta: Record<string, never>; cuerpo: never };
    'pagos.recibos.reimprimir': { ruta: PagosRecibosReimprimirRuta; consulta: Record<string, never>; cuerpo: PagosRecibosReimprimirCuerpo };
    'pagos.recibos.show': { ruta: PagosRecibosShowRuta; consulta: Record<string, never>; cuerpo: never };
    'pagos.recibos.validar': { ruta: PagosRecibosValidarRuta; consulta: Record<string, never>; cuerpo: never };
    'pagos.reversos.autorizar': { ruta: PagosReversosAutorizarRuta; consulta: Record<string, never>; cuerpo: never };
    'pagos.reversos.index': { ruta: Record<string, never>; consulta: PagosReversosIndexConsulta; cuerpo: never };
    'pagos.reversos.rechazar': { ruta: PagosReversosRechazarRuta; consulta: Record<string, never>; cuerpo: PagosReversosRechazarCuerpo };
    'pagos.reversos.solicitar': { ruta: PagosReversosSolicitarRuta; consulta: Record<string, never>; cuerpo: PagosReversosSolicitarCuerpo };
    'pagos.show': { ruta: PagosShowRuta; consulta: Record<string, never>; cuerpo: never };
    'pagos.simular': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: PagosSimularCuerpo };
    'personas.bloqueos.index': { ruta: PersonasBloqueosIndexRuta; consulta: Record<string, never>; cuerpo: never };
    'personas.bloqueos.levantar': { ruta: PersonasBloqueosLevantarRuta; consulta: Record<string, never>; cuerpo: PersonasBloqueosLevantarCuerpo };
    'personas.bloqueos.store': { ruta: PersonasBloqueosStoreRuta; consulta: Record<string, never>; cuerpo: PersonasBloqueosStoreCuerpo };
    'personas.bloqueos.verificar': { ruta: PersonasBloqueosVerificarRuta; consulta: PersonasBloqueosVerificarConsulta; cuerpo: never };
    'personas.clientes.estado': { ruta: PersonasClientesEstadoRuta; consulta: Record<string, never>; cuerpo: PersonasClientesEstadoCuerpo };
    'personas.clientes.index': { ruta: Record<string, never>; consulta: PersonasClientesIndexConsulta; cuerpo: never };
    'personas.clientes.show': { ruta: PersonasClientesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'personas.clientes.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: PersonasClientesStoreCuerpo };
    'personas.clientes.update': { ruta: PersonasClientesUpdateRuta; consulta: Record<string, never>; cuerpo: PersonasClientesUpdateCuerpo };
    'personas.clientes.vista_integral': { ruta: PersonasClientesVistaIntegralRuta; consulta: Record<string, never>; cuerpo: never };
    'personas.colaboradores.baja': { ruta: PersonasColaboradoresBajaRuta; consulta: Record<string, never>; cuerpo: PersonasColaboradoresBajaCuerpo };
    'personas.colaboradores.index': { ruta: Record<string, never>; consulta: PersonasColaboradoresIndexConsulta; cuerpo: never };
    'personas.colaboradores.reactivar': { ruta: PersonasColaboradoresReactivarRuta; consulta: Record<string, never>; cuerpo: never };
    'personas.colaboradores.show': { ruta: PersonasColaboradoresShowRuta; consulta: Record<string, never>; cuerpo: never };
    'personas.colaboradores.sincronizar_people': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'personas.colaboradores.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: PersonasColaboradoresStoreCuerpo };
    'personas.colaboradores.update': { ruta: PersonasColaboradoresUpdateRuta; consulta: Record<string, never>; cuerpo: PersonasColaboradoresUpdateCuerpo };
    'personas.consentimientos.revocar': { ruta: PersonasConsentimientosRevocarRuta; consulta: Record<string, never>; cuerpo: PersonasConsentimientosRevocarCuerpo };
    'personas.consentimientos.store': { ruta: PersonasConsentimientosStoreRuta; consulta: Record<string, never>; cuerpo: PersonasConsentimientosStoreCuerpo };
    'personas.contactos.store': { ruta: PersonasContactosStoreRuta; consulta: Record<string, never>; cuerpo: PersonasContactosStoreCuerpo };
    'personas.documentos.descargar': { ruta: PersonasDocumentosDescargarRuta; consulta: Record<string, never>; cuerpo: never };
    'personas.documentos.index': { ruta: PersonasDocumentosIndexRuta; consulta: Record<string, never>; cuerpo: never };
    'personas.documentos.store': { ruta: PersonasDocumentosStoreRuta; consulta: Record<string, never>; cuerpo: PersonasDocumentosStoreCuerpo };
    'personas.documentos.validar': { ruta: PersonasDocumentosValidarRuta; consulta: Record<string, never>; cuerpo: PersonasDocumentosValidarCuerpo };
    'personas.domicilios.store': { ruta: PersonasDomiciliosStoreRuta; consulta: Record<string, never>; cuerpo: PersonasDomiciliosStoreCuerpo };
    'personas.fusiones.aplicar': { ruta: PersonasFusionesAplicarRuta; consulta: Record<string, never>; cuerpo: never };
    'personas.identificaciones.store': { ruta: PersonasIdentificacionesStoreRuta; consulta: Record<string, never>; cuerpo: PersonasIdentificacionesStoreCuerpo };
    'personas.invitaciones.emitir': { ruta: PersonasInvitacionesEmitirRuta; consulta: Record<string, never>; cuerpo: never };
    'personas.invitaciones.index': { ruta: PersonasInvitacionesIndexRuta; consulta: Record<string, never>; cuerpo: never };
    'personas.invitaciones.revocar': { ruta: PersonasInvitacionesRevocarRuta; consulta: Record<string, never>; cuerpo: PersonasInvitacionesRevocarCuerpo };
    'personas.people.sucursales': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'personas.people.sucursales.mapear': { ruta: PersonasPeopleSucursalesMapearRuta; consulta: Record<string, never>; cuerpo: PersonasPeopleSucursalesMapearCuerpo };
    'personas.people.webhook': { ruta: PersonasPeopleWebhookRuta; consulta: Record<string, never>; cuerpo: PersonasPeopleWebhookCuerpo };
    'personas.personas.datos.index': { ruta: PersonasPersonasDatosIndexRuta; consulta: Record<string, never>; cuerpo: never };
    'personas.personas.duplicados': { ruta: PersonasPersonasDuplicadosRuta; consulta: Record<string, never>; cuerpo: never };
    'personas.personas.fusiones.solicitar': { ruta: PersonasPersonasFusionesSolicitarRuta; consulta: Record<string, never>; cuerpo: PersonasPersonasFusionesSolicitarCuerpo };
    'personas.personas.index': { ruta: Record<string, never>; consulta: PersonasPersonasIndexConsulta; cuerpo: never };
    'personas.personas.show': { ruta: PersonasPersonasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'personas.personas.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: PersonasPersonasStoreCuerpo };
    'personas.personas.update': { ruta: PersonasPersonasUpdateRuta; consulta: Record<string, never>; cuerpo: PersonasPersonasUpdateCuerpo };
    'personas.puestos.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'personas.puestos.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: PersonasPuestosStoreCuerpo };
    'personas.puestos.update': { ruta: PersonasPuestosUpdateRuta; consulta: Record<string, never>; cuerpo: PersonasPuestosUpdateCuerpo };
    'personas.referencias.store': { ruta: PersonasReferenciasStoreRuta; consulta: Record<string, never>; cuerpo: PersonasReferenciasStoreCuerpo };
    'personas.registro_cliente.completar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: PersonasRegistroClienteCompletarCuerpo };
    'personas.registro_cliente.validar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: PersonasRegistroClienteValidarCuerpo };
    'personas.relaciones.cerrar': { ruta: PersonasRelacionesCerrarRuta; consulta: Record<string, never>; cuerpo: never };
    'personas.relaciones.store': { ruta: PersonasRelacionesStoreRuta; consulta: Record<string, never>; cuerpo: PersonasRelacionesStoreCuerpo };
    'productos.calendarios.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'productos.calendarios.show': { ruta: ProductosCalendariosShowRuta; consulta: Record<string, never>; cuerpo: never };
    'productos.calendarios.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: ProductosCalendariosStoreCuerpo };
    'productos.calendarios.update': { ruta: ProductosCalendariosUpdateRuta; consulta: Record<string, never>; cuerpo: ProductosCalendariosUpdateCuerpo };
    'productos.cargos.destroy': { ruta: ProductosCargosDestroyRuta; consulta: Record<string, never>; cuerpo: never };
    'productos.cargos.index': { ruta: ProductosCargosIndexRuta; consulta: Record<string, never>; cuerpo: never };
    'productos.cargos.store': { ruta: ProductosCargosStoreRuta; consulta: Record<string, never>; cuerpo: ProductosCargosStoreCuerpo };
    'productos.cargos.update': { ruta: ProductosCargosUpdateRuta; consulta: Record<string, never>; cuerpo: ProductosCargosUpdateCuerpo };
    'productos.dias_inhabiles.destroy': { ruta: ProductosDiasInhabilesDestroyRuta; consulta: Record<string, never>; cuerpo: never };
    'productos.dias_inhabiles.index': { ruta: ProductosDiasInhabilesIndexRuta; consulta: ProductosDiasInhabilesIndexConsulta; cuerpo: never };
    'productos.dias_inhabiles.store': { ruta: ProductosDiasInhabilesStoreRuta; consulta: Record<string, never>; cuerpo: ProductosDiasInhabilesStoreCuerpo };
    'productos.index': { ruta: Record<string, never>; consulta: ProductosIndexConsulta; cuerpo: never };
    'productos.reactivar': { ruta: ProductosReactivarRuta; consulta: Record<string, never>; cuerpo: ProductosReactivarCuerpo };
    'productos.reglas_tasa.destroy': { ruta: ProductosReglasTasaDestroyRuta; consulta: Record<string, never>; cuerpo: never };
    'productos.reglas_tasa.index': { ruta: ProductosReglasTasaIndexRuta; consulta: Record<string, never>; cuerpo: never };
    'productos.reglas_tasa.store': { ruta: ProductosReglasTasaStoreRuta; consulta: Record<string, never>; cuerpo: ProductosReglasTasaStoreCuerpo };
    'productos.reglas_tasa.update': { ruta: ProductosReglasTasaUpdateRuta; consulta: Record<string, never>; cuerpo: ProductosReglasTasaUpdateCuerpo };
    'productos.retirar': { ruta: ProductosRetirarRuta; consulta: Record<string, never>; cuerpo: ProductosRetirarCuerpo };
    'productos.seguros.destroy': { ruta: ProductosSegurosDestroyRuta; consulta: Record<string, never>; cuerpo: never };
    'productos.seguros.index': { ruta: ProductosSegurosIndexRuta; consulta: Record<string, never>; cuerpo: never };
    'productos.seguros.store': { ruta: ProductosSegurosStoreRuta; consulta: Record<string, never>; cuerpo: ProductosSegurosStoreCuerpo };
    'productos.seguros.update': { ruta: ProductosSegurosUpdateRuta; consulta: Record<string, never>; cuerpo: ProductosSegurosUpdateCuerpo };
    'productos.show': { ruta: ProductosShowRuta; consulta: Record<string, never>; cuerpo: never };
    'productos.simular': { ruta: ProductosSimularRuta; consulta: Record<string, never>; cuerpo: ProductosSimularCuerpo };
    'productos.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: ProductosStoreCuerpo };
    'productos.suspender': { ruta: ProductosSuspenderRuta; consulta: Record<string, never>; cuerpo: ProductosSuspenderCuerpo };
    'productos.update': { ruta: ProductosUpdateRuta; consulta: Record<string, never>; cuerpo: ProductosUpdateCuerpo };
    'productos.versiones.clonar': { ruta: ProductosVersionesClonarRuta; consulta: Record<string, never>; cuerpo: never };
    'productos.versiones.destroy': { ruta: ProductosVersionesDestroyRuta; consulta: Record<string, never>; cuerpo: never };
    'productos.versiones.exportar': { ruta: ProductosVersionesExportarRuta; consulta: Record<string, never>; cuerpo: never };
    'productos.versiones.index': { ruta: ProductosVersionesIndexRuta; consulta: Record<string, never>; cuerpo: never };
    'productos.versiones.publicar': { ruta: ProductosVersionesPublicarRuta; consulta: Record<string, never>; cuerpo: never };
    'productos.versiones.retirar': { ruta: ProductosVersionesRetirarRuta; consulta: Record<string, never>; cuerpo: ProductosVersionesRetirarCuerpo };
    'productos.versiones.show': { ruta: ProductosVersionesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'productos.versiones.solicitar_publicacion': { ruta: ProductosVersionesSolicitarPublicacionRuta; consulta: Record<string, never>; cuerpo: never };
    'productos.versiones.store': { ruta: ProductosVersionesStoreRuta; consulta: Record<string, never>; cuerpo: never };
    'productos.versiones.update': { ruta: ProductosVersionesUpdateRuta; consulta: Record<string, never>; cuerpo: ProductosVersionesUpdateCuerpo };
    'productos.versiones.validar': { ruta: ProductosVersionesValidarRuta; consulta: Record<string, never>; cuerpo: never };
    'reestructuras.creditos.arbol': { ruta: ReestructurasCreditosArbolRuta; consulta: Record<string, never>; cuerpo: never };
    'reestructuras.creditos.registros': { ruta: ReestructurasCreditosRegistrosRuta; consulta: Record<string, never>; cuerpo: never };
    'reestructuras.politica.show': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'reestructuras.politica.update': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'reestructuras.recuperacion': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'reestructuras.solicitudes.aplicar': { ruta: ReestructurasSolicitudesAplicarRuta; consulta: Record<string, never>; cuerpo: ReestructurasSolicitudesAplicarCuerpo };
    'reestructuras.solicitudes.autorizar': { ruta: ReestructurasSolicitudesAutorizarRuta; consulta: Record<string, never>; cuerpo: ReestructurasSolicitudesAutorizarCuerpo };
    'reestructuras.solicitudes.cancelar': { ruta: ReestructurasSolicitudesCancelarRuta; consulta: Record<string, never>; cuerpo: ReestructurasSolicitudesCancelarCuerpo };
    'reestructuras.solicitudes.convenio': { ruta: ReestructurasSolicitudesConvenioRuta; consulta: Record<string, never>; cuerpo: never };
    'reestructuras.solicitudes.enviar': { ruta: ReestructurasSolicitudesEnviarRuta; consulta: Record<string, never>; cuerpo: never };
    'reestructuras.solicitudes.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'reestructuras.solicitudes.liquidacion': { ruta: ReestructurasSolicitudesLiquidacionRuta; consulta: ReestructurasSolicitudesLiquidacionConsulta; cuerpo: never };
    'reestructuras.solicitudes.rechazar': { ruta: ReestructurasSolicitudesRechazarRuta; consulta: Record<string, never>; cuerpo: ReestructurasSolicitudesRechazarCuerpo };
    'reestructuras.solicitudes.show': { ruta: ReestructurasSolicitudesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'reestructuras.solicitudes.simulacion_pdf': { ruta: ReestructurasSolicitudesSimulacionPdfRuta; consulta: Record<string, never>; cuerpo: never };
    'reestructuras.solicitudes.simulaciones': { ruta: ReestructurasSolicitudesSimulacionesRuta; consulta: Record<string, never>; cuerpo: never };
    'reestructuras.solicitudes.simular': { ruta: ReestructurasSolicitudesSimularRuta; consulta: Record<string, never>; cuerpo: never };
    'reestructuras.solicitudes.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'reportes.calendarios.cerrar_periodo': { ruta: ReportesCalendariosCerrarPeriodoRuta; consulta: Record<string, never>; cuerpo: never };
    'reportes.calendarios.generar': { ruta: ReportesCalendariosGenerarRuta; consulta: Record<string, never>; cuerpo: ReportesCalendariosGenerarCuerpo };
    'reportes.calendarios.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'reportes.calendarios.periodos': { ruta: ReportesCalendariosPeriodosRuta; consulta: Record<string, never>; cuerpo: never };
    'reportes.calendarios.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'reportes.calendarios.update': { ruta: ReportesCalendariosUpdateRuta; consulta: Record<string, never>; cuerpo: never };
    'reportes.calendarios.vista_previa': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: ReportesCalendariosVistaPreviaCuerpo };
    'reportes.cortes.agregados': { ruta: ReportesCortesAgregadosRuta; consulta: Record<string, never>; cuerpo: never };
    'reportes.cortes.cerrar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: ReportesCortesCerrarCuerpo };
    'reportes.cortes.index': { ruta: Record<string, never>; consulta: ReportesCortesIndexConsulta; cuerpo: never };
    'reportes.cortes.show': { ruta: ReportesCortesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'reportes.descargas.archivo': { ruta: ReportesDescargasArchivoRuta; consulta: Record<string, never>; cuerpo: never };
    'reportes.equivalencias.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'reportes.equivalencias.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: ReportesEquivalenciasStoreCuerpo };
    'reportes.equivalencias.update': { ruta: ReportesEquivalenciasUpdateRuta; consulta: Record<string, never>; cuerpo: ReportesEquivalenciasUpdateCuerpo };
    'reportes.kpi.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'reportes.kpi.instalar_base': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'reportes.kpi.publicar': { ruta: ReportesKpiPublicarRuta; consulta: Record<string, never>; cuerpo: never };
    'reportes.kpi.retirar': { ruta: ReportesKpiRetirarRuta; consulta: Record<string, never>; cuerpo: ReportesKpiRetirarCuerpo };
    'reportes.kpi.show': { ruta: ReportesKpiShowRuta; consulta: Record<string, never>; cuerpo: never };
    'reportes.kpi.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: ReportesKpiStoreCuerpo };
    'reportes.kpi.update': { ruta: ReportesKpiUpdateRuta; consulta: Record<string, never>; cuerpo: ReportesKpiUpdateCuerpo };
    'reportes.solicitudes.cancelar': { ruta: ReportesSolicitudesCancelarRuta; consulta: Record<string, never>; cuerpo: never };
    'reportes.solicitudes.enlace': { ruta: ReportesSolicitudesEnlaceRuta; consulta: Record<string, never>; cuerpo: never };
    'reportes.solicitudes.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'reportes.solicitudes.progreso': { ruta: ReportesSolicitudesProgresoRuta; consulta: Record<string, never>; cuerpo: never };
    'reportes.solicitudes.show': { ruta: ReportesSolicitudesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'reportes.solicitudes.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: ReportesSolicitudesStoreCuerpo };
    'reportes.tablero': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'reportes.tipos.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'reportes.tipos.show': { ruta: ReportesTiposShowRuta; consulta: Record<string, never>; cuerpo: never };
    'reportes.vistas.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'reportes.vistas.show': { ruta: ReportesVistasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'reportes.vistas.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: ReportesVistasStoreCuerpo };
    'reportes.vistas.update': { ruta: ReportesVistasUpdateRuta; consulta: Record<string, never>; cuerpo: ReportesVistasUpdateCuerpo };
    'revisiones.casos.asignar': { ruta: RevisionesCasosAsignarRuta; consulta: Record<string, never>; cuerpo: RevisionesCasosAsignarCuerpo };
    'revisiones.casos.descartar': { ruta: RevisionesCasosDescartarRuta; consulta: Record<string, never>; cuerpo: RevisionesCasosDescartarCuerpo };
    'revisiones.casos.index': { ruta: Record<string, never>; consulta: RevisionesCasosIndexConsulta; cuerpo: never };
    'revisiones.casos.resolver': { ruta: RevisionesCasosResolverRuta; consulta: Record<string, never>; cuerpo: RevisionesCasosResolverCuerpo };
    'revisiones.casos.show': { ruta: RevisionesCasosShowRuta; consulta: Record<string, never>; cuerpo: never };
    'revisiones.casos.tomar': { ruta: RevisionesCasosTomarRuta; consulta: Record<string, never>; cuerpo: never };
    'revisiones.conciliar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'revisiones.exportar': { ruta: Record<string, never>; consulta: RevisionesExportarConsulta; cuerpo: never };
    'revisiones.metricas': { ruta: Record<string, never>; consulta: RevisionesMetricasConsulta; cuerpo: never };
    'revisiones.tipos.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'revisiones.tipos.sla': { ruta: RevisionesTiposSlaRuta; consulta: Record<string, never>; cuerpo: RevisionesTiposSlaCuerpo };
    'riesgos.alertas.atender': { ruta: RiesgosAlertasAtenderRuta; consulta: Record<string, never>; cuerpo: RiesgosAlertasAtenderCuerpo };
    'riesgos.alertas.index': { ruta: Record<string, never>; consulta: RiesgosAlertasIndexConsulta; cuerpo: never };
    'riesgos.coincidencias.index': { ruta: Record<string, never>; consulta: RiesgosCoincidenciasIndexConsulta; cuerpo: never };
    'riesgos.coincidencias.revisar': { ruta: RiesgosCoincidenciasRevisarRuta; consulta: Record<string, never>; cuerpo: RiesgosCoincidenciasRevisarCuerpo };
    'riesgos.coincidencias.show': { ruta: RiesgosCoincidenciasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'riesgos.configuraciones.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'riesgos.configuraciones.show': { ruta: RiesgosConfiguracionesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'riesgos.configuraciones.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'riesgos.configuraciones.update': { ruta: RiesgosConfiguracionesUpdateRuta; consulta: Record<string, never>; cuerpo: never };
    'riesgos.consultas.index': { ruta: Record<string, never>; consulta: RiesgosConsultasIndexConsulta; cuerpo: never };
    'riesgos.consultas.reporte': { ruta: RiesgosConsultasReporteRuta; consulta: Record<string, never>; cuerpo: never };
    'riesgos.consultas.show': { ruta: RiesgosConsultasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'riesgos.consultas.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: RiesgosConsultasStoreCuerpo };
    'riesgos.evaluaciones.show': { ruta: RiesgosEvaluacionesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'riesgos.evaluaciones.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: RiesgosEvaluacionesStoreCuerpo };
    'riesgos.listas.cribar_persona': { ruta: RiesgosListasCribarPersonaRuta; consulta: Record<string, never>; cuerpo: never };
    'riesgos.listas.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'riesgos.listas.show': { ruta: RiesgosListasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'riesgos.listas.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: RiesgosListasStoreCuerpo };
    'riesgos.politicas.index': { ruta: Record<string, never>; consulta: RiesgosPoliticasIndexConsulta; cuerpo: never };
    'riesgos.politicas.nueva_version': { ruta: RiesgosPoliticasNuevaVersionRuta; consulta: Record<string, never>; cuerpo: never };
    'riesgos.politicas.publicar': { ruta: RiesgosPoliticasPublicarRuta; consulta: Record<string, never>; cuerpo: never };
    'riesgos.politicas.retirar': { ruta: RiesgosPoliticasRetirarRuta; consulta: Record<string, never>; cuerpo: never };
    'riesgos.politicas.show': { ruta: RiesgosPoliticasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'riesgos.politicas.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'riesgos.politicas.update': { ruta: RiesgosPoliticasUpdateRuta; consulta: Record<string, never>; cuerpo: never };
    'riesgos.proveedores.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'rutas.alertas.atender': { ruta: RutasAlertasAtenderRuta; consulta: Record<string, never>; cuerpo: RutasAlertasAtenderCuerpo };
    'rutas.alertas.index': { ruta: Record<string, never>; consulta: RutasAlertasIndexConsulta; cuerpo: never };
    'rutas.alertas.show': { ruta: RutasAlertasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'rutas.cobertura': { ruta: RutasCoberturaRuta; consulta: RutasCoberturaConsulta; cuerpo: never };
    'rutas.coberturas.autorizar': { ruta: RutasCoberturasAutorizarRuta; consulta: Record<string, never>; cuerpo: never };
    'rutas.coberturas.finalizar': { ruta: RutasCoberturasFinalizarRuta; consulta: Record<string, never>; cuerpo: RutasCoberturasFinalizarCuerpo };
    'rutas.coberturas.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'rutas.coberturas.show': { ruta: RutasCoberturasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'rutas.coberturas.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: RutasCoberturasStoreCuerpo };
    'rutas.colaboradores.historial-rutas': { ruta: Record<string, never>; consulta: RutasColaboradoresHistorialRutasConsulta; cuerpo: never };
    'rutas.evidencias.url': { ruta: RutasEvidenciasUrlRuta; consulta: Record<string, never>; cuerpo: never };
    'rutas.gestor-vigente': { ruta: RutasGestorVigenteRuta; consulta: RutasGestorVigenteConsulta; cuerpo: never };
    'rutas.gestores': { ruta: RutasGestoresRuta; consulta: Record<string, never>; cuerpo: RutasGestoresCuerpo };
    'rutas.historial': { ruta: RutasHistorialRuta; consulta: Record<string, never>; cuerpo: never };
    'rutas.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'rutas.jornadas.actual': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'rutas.jornadas.cerrar': { ruta: RutasJornadasCerrarRuta; consulta: Record<string, never>; cuerpo: RutasJornadasCerrarCuerpo };
    'rutas.jornadas.en-vivo': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'rutas.jornadas.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'rutas.jornadas.iniciar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: RutasJornadasIniciarCuerpo };
    'rutas.jornadas.puntos': { ruta: RutasJornadasPuntosRuta; consulta: Record<string, never>; cuerpo: RutasJornadasPuntosCuerpo };
    'rutas.jornadas.recorrido': { ruta: RutasJornadasRecorridoRuta; consulta: RutasJornadasRecorridoConsulta; cuerpo: never };
    'rutas.jornadas.show': { ruta: RutasJornadasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'rutas.mias': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'rutas.puntos': { ruta: RutasPuntosRuta; consulta: Record<string, never>; cuerpo: RutasPuntosCuerpo };
    'rutas.rastreo.aviso': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'rutas.rastreo.aviso.aceptar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: RutasRastreoAvisoAceptarCuerpo };
    'rutas.rastreo.avisos.publicar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: RutasRastreoAvisosPublicarCuerpo };
    'rutas.rastreo.estado': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'rutas.rotaciones.autorizar': { ruta: RutasRotacionesAutorizarRuta; consulta: Record<string, never>; cuerpo: never };
    'rutas.rotaciones.cancelar': { ruta: RutasRotacionesCancelarRuta; consulta: Record<string, never>; cuerpo: RutasRotacionesCancelarCuerpo };
    'rutas.rotaciones.ejecutar': { ruta: RutasRotacionesEjecutarRuta; consulta: Record<string, never>; cuerpo: never };
    'rutas.rotaciones.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'rutas.rotaciones.progreso': { ruta: RutasRotacionesProgresoRuta; consulta: Record<string, never>; cuerpo: never };
    'rutas.rotaciones.show': { ruta: RutasRotacionesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'rutas.rotaciones.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: RutasRotacionesStoreCuerpo };
    'rutas.rotaciones.validar': { ruta: RutasRotacionesValidarRuta; consulta: Record<string, never>; cuerpo: never };
    'rutas.show': { ruta: RutasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'rutas.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: RutasStoreCuerpo };
    'rutas.update': { ruta: RutasUpdateRuta; consulta: Record<string, never>; cuerpo: RutasUpdateCuerpo };
    'rutas.visitas.evidencias': { ruta: RutasVisitasEvidenciasRuta; consulta: Record<string, never>; cuerpo: RutasVisitasEvidenciasCuerpo };
    'rutas.visitas.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'rutas.visitas.planear': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: RutasVisitasPlanearCuerpo };
    'rutas.visitas.show': { ruta: RutasVisitasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'rutas.visitas.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: RutasVisitasStoreCuerpo };
    'salud': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'seguridad.asignaciones.crear': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: SeguridadAsignacionesCrearCuerpo };
    'seguridad.asignaciones.editar': { ruta: SeguridadAsignacionesEditarRuta; consulta: Record<string, never>; cuerpo: SeguridadAsignacionesEditarCuerpo };
    'seguridad.asignaciones.listar': { ruta: Record<string, never>; consulta: SeguridadAsignacionesListarConsulta; cuerpo: never };
    'seguridad.asignaciones.revocar': { ruta: SeguridadAsignacionesRevocarRuta; consulta: Record<string, never>; cuerpo: never };
    'seguridad.delegaciones.crear': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: SeguridadDelegacionesCrearCuerpo };
    'seguridad.delegaciones.listar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'seguridad.delegaciones.revocar': { ruta: SeguridadDelegacionesRevocarRuta; consulta: Record<string, never>; cuerpo: never };
    'seguridad.limites.crear': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: SeguridadLimitesCrearCuerpo };
    'seguridad.limites.editar': { ruta: SeguridadLimitesEditarRuta; consulta: Record<string, never>; cuerpo: SeguridadLimitesEditarCuerpo };
    'seguridad.limites.eliminar': { ruta: SeguridadLimitesEliminarRuta; consulta: Record<string, never>; cuerpo: never };
    'seguridad.limites.listar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'seguridad.permisos.listar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'seguridad.roles.crear': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: SeguridadRolesCrearCuerpo };
    'seguridad.roles.editar': { ruta: SeguridadRolesEditarRuta; consulta: Record<string, never>; cuerpo: SeguridadRolesEditarCuerpo };
    'seguridad.roles.eliminar': { ruta: SeguridadRolesEliminarRuta; consulta: Record<string, never>; cuerpo: never };
    'seguridad.roles.listar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'seguridad.roles.mostrar': { ruta: SeguridadRolesMostrarRuta; consulta: Record<string, never>; cuerpo: never };
    'seguridad.sesiones.cerrar': { ruta: SeguridadSesionesCerrarRuta; consulta: Record<string, never>; cuerpo: never };
    'seguridad.sesiones.cerrar_todas': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: SeguridadSesionesCerrarTodasCuerpo };
    'seguridad.sesiones.eliminar': { ruta: SeguridadSesionesEliminarRuta; consulta: Record<string, never>; cuerpo: never };
    'seguridad.sesiones.eliminar_cerradas': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'seguridad.sesiones.listar': { ruta: Record<string, never>; consulta: SeguridadSesionesListarConsulta; cuerpo: never };
    'seguridad.usuarios.baja': { ruta: SeguridadUsuariosBajaRuta; consulta: Record<string, never>; cuerpo: SeguridadUsuariosBajaCuerpo };
    'seguridad.usuarios.listar': { ruta: Record<string, never>; consulta: SeguridadUsuariosListarConsulta; cuerpo: never };
    'seguridad.usuarios.reactivar': { ruta: SeguridadUsuariosReactivarRuta; consulta: Record<string, never>; cuerpo: SeguridadUsuariosReactivarCuerpo };
    'seguridad.usuarios.roles.asignar': { ruta: SeguridadUsuariosRolesAsignarRuta; consulta: Record<string, never>; cuerpo: SeguridadUsuariosRolesAsignarCuerpo };
    'seguridad.usuarios.roles.listar': { ruta: SeguridadUsuariosRolesListarRuta; consulta: Record<string, never>; cuerpo: never };
    'seguridad.usuarios.roles.retirar': { ruta: SeguridadUsuariosRolesRetirarRuta; consulta: Record<string, never>; cuerpo: never };
    'seguridad.usuarios.sesiones.cerrar': { ruta: SeguridadUsuariosSesionesCerrarRuta; consulta: Record<string, never>; cuerpo: never };
    'seguridad.usuarios.sesiones.cerrar_todas': { ruta: SeguridadUsuariosSesionesCerrarTodasRuta; consulta: Record<string, never>; cuerpo: never };
    'seguridad.usuarios.sesiones.eliminar': { ruta: SeguridadUsuariosSesionesEliminarRuta; consulta: Record<string, never>; cuerpo: never };
    'seguridad.usuarios.sesiones.eliminar_cerradas': { ruta: SeguridadUsuariosSesionesEliminarCerradasRuta; consulta: Record<string, never>; cuerpo: never };
    'seguridad.usuarios.sesiones.listar': { ruta: SeguridadUsuariosSesionesListarRuta; consulta: SeguridadUsuariosSesionesListarConsulta; cuerpo: never };
    'sincronizacion.acuse': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: SincronizacionAcuseCuerpo };
    'sincronizacion.configuracion': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'sincronizacion.configuracion.editar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'sincronizacion.estadisticas': { ruta: Record<string, never>; consulta: SincronizacionEstadisticasConsulta; cuerpo: never };
    'sincronizacion.folios.bloques': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'sincronizacion.folios.reportar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: SincronizacionFoliosReportarCuerpo };
    'sincronizacion.folios.reservar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: SincronizacionFoliosReservarCuerpo };
    'sincronizacion.impresiones': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: SincronizacionImpresionesCuerpo };
    'sincronizacion.inicio': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: SincronizacionInicioCuerpo };
    'sincronizacion.operaciones.estado': { ruta: Record<string, never>; consulta: SincronizacionOperacionesEstadoConsulta; cuerpo: never };
    'sincronizacion.operaciones.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: SincronizacionOperacionesStoreCuerpo };
    'sincronizacion.paquete': { ruta: Record<string, never>; consulta: SincronizacionPaqueteConsulta; cuerpo: never };
    'sincronizacion.revisiones.index': { ruta: Record<string, never>; consulta: SincronizacionRevisionesIndexConsulta; cuerpo: never };
    'sincronizacion.revisiones.resolver': { ruta: SincronizacionRevisionesResolverRuta; consulta: Record<string, never>; cuerpo: SincronizacionRevisionesResolverCuerpo };
    'sincronizacion.revisiones.show': { ruta: SincronizacionRevisionesShowRuta; consulta: Record<string, never>; cuerpo: never };
    'tesoreria.bancos.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'tesoreria.bancos.instalar_catalogo': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'tesoreria.bancos.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: TesoreriaBancosStoreCuerpo };
    'tesoreria.bancos.update': { ruta: TesoreriaBancosUpdateRuta; consulta: Record<string, never>; cuerpo: TesoreriaBancosUpdateCuerpo };
    'tesoreria.conciliaciones.automatica': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: TesoreriaConciliacionesAutomaticaCuerpo };
    'tesoreria.conciliaciones.deshacer': { ruta: TesoreriaConciliacionesDeshacerRuta; consulta: Record<string, never>; cuerpo: TesoreriaConciliacionesDeshacerCuerpo };
    'tesoreria.conciliaciones.excepciones': { ruta: Record<string, never>; consulta: TesoreriaConciliacionesExcepcionesConsulta; cuerpo: never };
    'tesoreria.conciliaciones.index': { ruta: Record<string, never>; consulta: TesoreriaConciliacionesIndexConsulta; cuerpo: never };
    'tesoreria.conciliaciones.manual': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: TesoreriaConciliacionesManualCuerpo };
    'tesoreria.conciliaciones.pendientes': { ruta: Record<string, never>; consulta: TesoreriaConciliacionesPendientesConsulta; cuerpo: never };
    'tesoreria.configuracion.show': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'tesoreria.configuracion.update': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: TesoreriaConfiguracionUpdateCuerpo };
    'tesoreria.cuenta_deposito.resolver': { ruta: Record<string, never>; consulta: TesoreriaCuentaDepositoResolverConsulta; cuerpo: never };
    'tesoreria.cuentas.index': { ruta: Record<string, never>; consulta: TesoreriaCuentasIndexConsulta; cuerpo: never };
    'tesoreria.cuentas.integracion': { ruta: TesoreriaCuentasIntegracionRuta; consulta: Record<string, never>; cuerpo: TesoreriaCuentasIntegracionCuerpo };
    'tesoreria.cuentas.saldo': { ruta: TesoreriaCuentasSaldoRuta; consulta: TesoreriaCuentasSaldoConsulta; cuerpo: never };
    'tesoreria.cuentas.show': { ruta: TesoreriaCuentasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'tesoreria.cuentas.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: TesoreriaCuentasStoreCuerpo };
    'tesoreria.cuentas.update': { ruta: TesoreriaCuentasUpdateRuta; consulta: Record<string, never>; cuerpo: TesoreriaCuentasUpdateCuerpo };
    'tesoreria.cuentas_deposito.cerrar': { ruta: TesoreriaCuentasDepositoCerrarRuta; consulta: Record<string, never>; cuerpo: TesoreriaCuentasDepositoCerrarCuerpo };
    'tesoreria.cuentas_deposito.index': { ruta: Record<string, never>; consulta: TesoreriaCuentasDepositoIndexConsulta; cuerpo: never };
    'tesoreria.cuentas_deposito.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: TesoreriaCuentasDepositoStoreCuerpo };
    'tesoreria.estados_cuenta.importar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: TesoreriaEstadosCuentaImportarCuerpo };
    'tesoreria.estados_cuenta.index': { ruta: Record<string, never>; consulta: TesoreriaEstadosCuentaIndexConsulta; cuerpo: never };
    'tesoreria.estados_cuenta.show': { ruta: TesoreriaEstadosCuentaShowRuta; consulta: Record<string, never>; cuerpo: never };
    'tesoreria.flujo': { ruta: Record<string, never>; consulta: TesoreriaFlujoConsulta; cuerpo: never };
    'tesoreria.fondeos.autorizar': { ruta: TesoreriaFondeosAutorizarRuta; consulta: Record<string, never>; cuerpo: never };
    'tesoreria.fondeos.cancelar': { ruta: TesoreriaFondeosCancelarRuta; consulta: Record<string, never>; cuerpo: TesoreriaFondeosCancelarCuerpo };
    'tesoreria.fondeos.confirmar_recepcion': { ruta: TesoreriaFondeosConfirmarRecepcionRuta; consulta: Record<string, never>; cuerpo: TesoreriaFondeosConfirmarRecepcionCuerpo };
    'tesoreria.fondeos.enviar': { ruta: TesoreriaFondeosEnviarRuta; consulta: Record<string, never>; cuerpo: TesoreriaFondeosEnviarCuerpo };
    'tesoreria.fondeos.index': { ruta: Record<string, never>; consulta: TesoreriaFondeosIndexConsulta; cuerpo: never };
    'tesoreria.fondeos.rechazar': { ruta: TesoreriaFondeosRechazarRuta; consulta: Record<string, never>; cuerpo: TesoreriaFondeosRechazarCuerpo };
    'tesoreria.fondeos.show': { ruta: TesoreriaFondeosShowRuta; consulta: Record<string, never>; cuerpo: never };
    'tesoreria.fondeos.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: TesoreriaFondeosStoreCuerpo };
    'tesoreria.layouts.index': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
    'tesoreria.layouts.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: TesoreriaLayoutsStoreCuerpo };
    'tesoreria.layouts.update': { ruta: TesoreriaLayoutsUpdateRuta; consulta: Record<string, never>; cuerpo: TesoreriaLayoutsUpdateCuerpo };
    'tesoreria.movimientos.index': { ruta: Record<string, never>; consulta: TesoreriaMovimientosIndexConsulta; cuerpo: never };
    'tesoreria.movimientos.reversar': { ruta: TesoreriaMovimientosReversarRuta; consulta: Record<string, never>; cuerpo: TesoreriaMovimientosReversarCuerpo };
    'tesoreria.movimientos.show': { ruta: TesoreriaMovimientosShowRuta; consulta: Record<string, never>; cuerpo: never };
    'tesoreria.movimientos.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: TesoreriaMovimientosStoreCuerpo };
    'tesoreria.posicion': { ruta: Record<string, never>; consulta: TesoreriaPosicionConsulta; cuerpo: never };
    'tesoreria.referencias.validar': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: TesoreriaReferenciasValidarCuerpo };
    'tesoreria.remesas.autorizar': { ruta: TesoreriaRemesasAutorizarRuta; consulta: Record<string, never>; cuerpo: never };
    'tesoreria.remesas.cancelar': { ruta: TesoreriaRemesasCancelarRuta; consulta: Record<string, never>; cuerpo: TesoreriaRemesasCancelarCuerpo };
    'tesoreria.remesas.confirmar_recepcion': { ruta: TesoreriaRemesasConfirmarRecepcionRuta; consulta: Record<string, never>; cuerpo: TesoreriaRemesasConfirmarRecepcionCuerpo };
    'tesoreria.remesas.enviar': { ruta: TesoreriaRemesasEnviarRuta; consulta: Record<string, never>; cuerpo: TesoreriaRemesasEnviarCuerpo };
    'tesoreria.remesas.index': { ruta: Record<string, never>; consulta: TesoreriaRemesasIndexConsulta; cuerpo: never };
    'tesoreria.remesas.rechazar': { ruta: TesoreriaRemesasRechazarRuta; consulta: Record<string, never>; cuerpo: TesoreriaRemesasRechazarCuerpo };
    'tesoreria.remesas.show': { ruta: TesoreriaRemesasShowRuta; consulta: Record<string, never>; cuerpo: never };
    'tesoreria.remesas.store': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: TesoreriaRemesasStoreCuerpo };
    'yo': { ruta: Record<string, never>; consulta: Record<string, never>; cuerpo: never };
}

/** Método, ruta (relativa al servidor), permiso exigido e idempotencia por operationId. */
export const operacionesApi = {
    'auditoria.bitacora.index': { metodo: 'GET', ruta: '/api/v1/auditoria/bitacora', permiso: 'auditoria.bitacora.ver', idempotente: false },
    'auditoria.bitacora.show': { metodo: 'GET', ruta: '/api/v1/auditoria/bitacora/{referencia}', permiso: 'auditoria.bitacora.ver_detalle', idempotente: false },
    'auditoria.entidades.historial': { metodo: 'GET', ruta: '/api/v1/auditoria/entidades/{tipo}/{uuid}', permiso: 'auditoria.bitacora.ver', idempotente: false },
    'auditoria.retencion.politicas': { metodo: 'GET', ruta: '/api/v1/auditoria/retencion/politicas', permiso: 'plataforma.retencion.ver', idempotente: false },
    'auditoria.retencion.registros': { metodo: 'GET', ruta: '/api/v1/auditoria/retencion/registros', permiso: 'plataforma.retencion.ver', idempotente: false },
    'auditoria.retencion.simular': { metodo: 'POST', ruta: '/api/v1/auditoria/retencion/simular', permiso: 'plataforma.retencion.simular', idempotente: false },
    'autenticacion.sesiones.listar': { metodo: 'GET', ruta: '/api/v1/autenticacion/sesiones', permiso: 'seguridad.sesion.ver_propias', idempotente: false },
    'autenticacion.sesiones.revocar': { metodo: 'DELETE', ruta: '/api/v1/autenticacion/sesiones/{sesion}', permiso: 'seguridad.sesion.cerrar_propias', idempotente: false },
    'autenticacion.token.cambiar_empresa': { metodo: 'POST', ruta: '/api/v1/autenticacion/token/empresa', permiso: null, idempotente: false },
    'autenticacion.token.cerrar': { metodo: 'DELETE', ruta: '/api/v1/autenticacion/token', permiso: null, idempotente: false },
    'autenticacion.token.emitir': { metodo: 'POST', ruta: '/api/v1/autenticacion/token', permiso: null, idempotente: false },
    'busqueda': { metodo: 'GET', ruta: '/api/v1/busqueda', permiso: null, idempotente: false },
    'caja.asignaciones.finalizar': { metodo: 'POST', ruta: '/api/v1/caja/asignaciones/{asignacion}/finalizar', permiso: 'caja.asignacion.gestionar', idempotente: false },
    'caja.asignaciones.index': { metodo: 'GET', ruta: '/api/v1/caja/cajas/{caja}/asignaciones', permiso: 'caja.asignacion.ver', idempotente: false },
    'caja.asignaciones.store': { metodo: 'POST', ruta: '/api/v1/caja/cajas/{caja}/asignaciones', permiso: 'caja.asignacion.gestionar', idempotente: false },
    'caja.bovedas.exportar': { metodo: 'GET', ruta: '/api/v1/caja/bovedas/exportar', permiso: 'caja.boveda.exportar', idempotente: false },
    'caja.bovedas.index': { metodo: 'GET', ruta: '/api/v1/caja/bovedas', permiso: 'caja.boveda.ver', idempotente: false },
    'caja.cajas.coordinadoras': { metodo: 'GET', ruta: '/api/v1/caja/cajas/{caja}/coordinadoras', permiso: 'caja.sesion.cerrar', idempotente: false },
    'caja.cajas.dispositivos': { metodo: 'PUT', ruta: '/api/v1/caja/cajas/{caja}/dispositivos', permiso: 'caja.caja.gestionar_dispositivos', idempotente: false },
    'caja.cajas.estado': { metodo: 'POST', ruta: '/api/v1/caja/cajas/{caja}/estado', permiso: 'caja.caja.cambiar_estado', idempotente: false },
    'caja.cajas.index': { metodo: 'GET', ruta: '/api/v1/caja/cajas', permiso: 'caja.caja.ver', idempotente: false },
    'caja.cajas.show': { metodo: 'GET', ruta: '/api/v1/caja/cajas/{caja}', permiso: 'caja.caja.ver', idempotente: false },
    'caja.cajas.store': { metodo: 'POST', ruta: '/api/v1/caja/cajas', permiso: 'caja.boveda.crear', idempotente: false },
    'caja.cajas.update': { metodo: 'PATCH', ruta: '/api/v1/caja/cajas/{caja}', permiso: 'caja.boveda.editar', idempotente: false },
    'caja.comprobantes.pdf': { metodo: 'GET', ruta: '/api/v1/caja/comprobantes/{comprobante}/pdf', permiso: 'caja.comprobante.ver', idempotente: false },
    'caja.comprobantes.reimprimir': { metodo: 'POST', ruta: '/api/v1/caja/comprobantes/{comprobante}/reimprimir', permiso: 'caja.comprobante.reimprimir', idempotente: false },
    'caja.comprobantes.show': { metodo: 'GET', ruta: '/api/v1/caja/comprobantes/{comprobante}', permiso: 'caja.comprobante.ver', idempotente: false },
    'caja.denominaciones.index': { metodo: 'GET', ruta: '/api/v1/caja/denominaciones', permiso: 'caja.denominacion.ver', idempotente: false },
    'caja.denominaciones.instalar': { metodo: 'POST', ruta: '/api/v1/caja/denominaciones/instalar-base', permiso: 'caja.denominacion.gestionar', idempotente: false },
    'caja.diferencias.autorizar': { metodo: 'POST', ruta: '/api/v1/caja/diferencias/{diferencia}/autorizar', permiso: 'caja.diferencia.autorizar', idempotente: true },
    'caja.diferencias.index': { metodo: 'GET', ruta: '/api/v1/caja/diferencias', permiso: 'caja.diferencia.ver', idempotente: false },
    'caja.diferencias.justificar': { metodo: 'POST', ruta: '/api/v1/caja/diferencias/{diferencia}/justificar', permiso: 'caja.diferencia.justificar', idempotente: false },
    'caja.entregas.depositar': { metodo: 'POST', ruta: '/api/v1/caja/entregas/{entrega}/depositar', permiso: 'caja.resguardo.destinar', idempotente: true },
    'caja.entregas.exportar': { metodo: 'GET', ruta: '/api/v1/caja/entregas/exportar', permiso: 'caja.entrega.exportar', idempotente: false },
    'caja.entregas.index': { metodo: 'GET', ruta: '/api/v1/caja/entregas', permiso: 'caja.entrega.ver', idempotente: false },
    'caja.entregas.pdf': { metodo: 'GET', ruta: '/api/v1/caja/entregas/{entrega}/pdf', permiso: 'caja.entrega.ver', idempotente: false },
    'caja.entregas.rechazar': { metodo: 'POST', ruta: '/api/v1/caja/entregas/{entrega}/rechazar', permiso: 'caja.entrega.rechazar', idempotente: true },
    'caja.entregas.recibir': { metodo: 'POST', ruta: '/api/v1/caja/entregas/{entrega}/recibir', permiso: 'caja.entrega.recibir', idempotente: true },
    'caja.entregas.show': { metodo: 'GET', ruta: '/api/v1/caja/entregas/{entrega}', permiso: 'caja.entrega.ver', idempotente: false },
    'caja.entregas.trasladar': { metodo: 'POST', ruta: '/api/v1/caja/entregas/{entrega}/trasladar', permiso: 'caja.resguardo.destinar', idempotente: true },
    'caja.mi_caja': { metodo: 'GET', ruta: '/api/v1/caja/mi-caja', permiso: 'caja.caja.ver', idempotente: false },
    'caja.movimientos.reversar': { metodo: 'POST', ruta: '/api/v1/caja/movimientos/{movimiento}/reversar', permiso: 'caja.movimiento.reversar', idempotente: true },
    'caja.reglas_contables.instalar': { metodo: 'POST', ruta: '/api/v1/caja/reglas-contables/instalar', permiso: 'caja.reglas_contables.instalar', idempotente: false },
    'caja.sesiones.abrir': { metodo: 'POST', ruta: '/api/v1/caja/cajas/{caja}/sesiones', permiso: 'caja.sesion.abrir', idempotente: true },
    'caja.sesiones.arqueos': { metodo: 'POST', ruta: '/api/v1/caja/sesiones/{sesion}/arqueos', permiso: 'caja.arqueo.registrar', idempotente: true },
    'caja.sesiones.cancelar': { metodo: 'POST', ruta: '/api/v1/caja/sesiones/{sesion}/cancelar', permiso: 'caja.sesion.cancelar', idempotente: true },
    'caja.sesiones.cerrar': { metodo: 'POST', ruta: '/api/v1/caja/sesiones/{sesion}/cerrar', permiso: 'caja.sesion.cerrar', idempotente: true },
    'caja.sesiones.comprobantes': { metodo: 'GET', ruta: '/api/v1/caja/sesiones/{sesion}/comprobantes', permiso: 'caja.comprobante.ver', idempotente: false },
    'caja.sesiones.cortes_parciales': { metodo: 'POST', ruta: '/api/v1/caja/sesiones/{sesion}/cortes-parciales', permiso: 'caja.corte.registrar', idempotente: true },
    'caja.sesiones.diferencias': { metodo: 'POST', ruta: '/api/v1/caja/sesiones/{sesion}/diferencias', permiso: 'caja.diferencia.registrar', idempotente: true },
    'caja.sesiones.egresos': { metodo: 'POST', ruta: '/api/v1/caja/sesiones/{sesion}/egresos', permiso: 'caja.deposito.registrar', idempotente: true },
    'caja.sesiones.entregas': { metodo: 'POST', ruta: '/api/v1/caja/sesiones/{sesion}/entregas', permiso: 'caja.entrega.registrar', idempotente: true },
    'caja.sesiones.index': { metodo: 'GET', ruta: '/api/v1/caja/sesiones', permiso: 'caja.historial.ver', idempotente: false },
    'caja.sesiones.ingresos': { metodo: 'POST', ruta: '/api/v1/caja/sesiones/{sesion}/ingresos', permiso: 'caja.ingreso.registrar', idempotente: true },
    'caja.sesiones.iniciar_corte': { metodo: 'POST', ruta: '/api/v1/caja/sesiones/{sesion}/iniciar-corte', permiso: 'caja.sesion.iniciar_corte', idempotente: false },
    'caja.sesiones.movimientos': { metodo: 'GET', ruta: '/api/v1/caja/sesiones/{sesion}/movimientos', permiso: 'caja.movimiento.ver', idempotente: false },
    'caja.sesiones.reanudar': { metodo: 'POST', ruta: '/api/v1/caja/sesiones/{sesion}/reanudar', permiso: 'caja.sesion.iniciar_corte', idempotente: false },
    'caja.sesiones.show': { metodo: 'GET', ruta: '/api/v1/caja/sesiones/{sesion}', permiso: 'caja.sesion.ver', idempotente: false },
    'caja.sesiones.transferencias': { metodo: 'POST', ruta: '/api/v1/caja/sesiones/{sesion}/transferencias', permiso: 'caja.transferencia.enviar', idempotente: true },
    'caja.transferencias.index': { metodo: 'GET', ruta: '/api/v1/caja/transferencias', permiso: 'caja.transferencia.ver', idempotente: false },
    'caja.transferencias.rechazar': { metodo: 'POST', ruta: '/api/v1/caja/transferencias/{transferencia}/rechazar', permiso: 'caja.transferencia.rechazar', idempotente: true },
    'caja.transferencias.recibir': { metodo: 'POST', ruta: '/api/v1/caja/transferencias/{transferencia}/recibir', permiso: 'caja.transferencia.recibir', idempotente: true },
    'caja.transferencias.show': { metodo: 'GET', ruta: '/api/v1/caja/transferencias/{transferencia}', permiso: 'caja.transferencia.ver', idempotente: false },
    'cobranza.alertas.index': { metodo: 'GET', ruta: '/api/v1/cobranza/alertas', permiso: 'cobranza.alerta.ver', idempotente: false },
    'cobranza.cola.equipo': { metodo: 'GET', ruta: '/api/v1/cobranza/cola/gestores/{gestor}', permiso: 'cobranza.cola.ver_equipo', idempotente: false },
    'cobranza.cola.propia': { metodo: 'GET', ruta: '/api/v1/cobranza/cola', permiso: 'cobranza.cola.ver_propia', idempotente: false },
    'cobranza.configuracion.show': { metodo: 'GET', ruta: '/api/v1/cobranza/configuracion', permiso: 'cobranza.configuracion.ver', idempotente: false },
    'cobranza.configuracion.update': { metodo: 'PUT', ruta: '/api/v1/cobranza/configuracion', permiso: 'cobranza.configuracion.editar', idempotente: false },
    'cobranza.convenios.autorizar': { metodo: 'POST', ruta: '/api/v1/cobranza/convenios/{convenio}/autorizar', permiso: null, idempotente: false },
    'cobranza.convenios.cancelar': { metodo: 'POST', ruta: '/api/v1/cobranza/convenios/{convenio}/cancelar', permiso: 'cobranza.convenio.cancelar', idempotente: false },
    'cobranza.convenios.escalar': { metodo: 'POST', ruta: '/api/v1/cobranza/convenios/{convenio}/escalar', permiso: 'cobranza.convenio.escalar', idempotente: false },
    'cobranza.convenios.index': { metodo: 'GET', ruta: '/api/v1/cobranza/convenios', permiso: 'cobranza.convenio.ver', idempotente: false },
    'cobranza.convenios.pdf': { metodo: 'GET', ruta: '/api/v1/cobranza/convenios/{convenio}/pdf', permiso: 'cobranza.convenio.pdf', idempotente: false },
    'cobranza.convenios.show': { metodo: 'GET', ruta: '/api/v1/cobranza/convenios/{convenio}', permiso: 'cobranza.convenio.ver', idempotente: false },
    'cobranza.convenios.store': { metodo: 'POST', ruta: '/api/v1/cobranza/convenios', permiso: 'cobranza.convenio.crear', idempotente: false },
    'cobranza.gestiones.index': { metodo: 'GET', ruta: '/api/v1/cobranza/gestiones', permiso: 'cobranza.gestion.ver', idempotente: false },
    'cobranza.gestiones.show': { metodo: 'GET', ruta: '/api/v1/cobranza/gestiones/{gestion}', permiso: 'cobranza.gestion.ver', idempotente: false },
    'cobranza.gestiones.store': { metodo: 'POST', ruta: '/api/v1/cobranza/gestiones', permiso: 'cobranza.gestion.registrar', idempotente: false },
    'cobranza.periodos.cerrar': { metodo: 'POST', ruta: '/api/v1/cobranza/periodos/{periodo}/cerrar', permiso: 'cobranza.periodo.cerrar', idempotente: false },
    'cobranza.periodos.efectividad': { metodo: 'GET', ruta: '/api/v1/cobranza/periodos/{periodo}/efectividad', permiso: 'cobranza.efectividad.ver_equipo', idempotente: false },
    'cobranza.periodos.index': { metodo: 'GET', ruta: '/api/v1/cobranza/periodos', permiso: 'cobranza.meta.ver', idempotente: false },
    'cobranza.periodos.mi_efectividad': { metodo: 'GET', ruta: '/api/v1/cobranza/periodos/{periodo}/mi-efectividad', permiso: 'cobranza.efectividad.ver_propia', idempotente: false },
    'cobranza.periodos.show': { metodo: 'GET', ruta: '/api/v1/cobranza/periodos/{periodo}', permiso: 'cobranza.meta.ver', idempotente: false },
    'cobranza.periodos.store': { metodo: 'POST', ruta: '/api/v1/cobranza/periodos', permiso: 'cobranza.meta.configurar', idempotente: false },
    'cobranza.promesas.cancelar': { metodo: 'POST', ruta: '/api/v1/cobranza/promesas/{promesa}/cancelar', permiso: 'cobranza.promesa.cancelar', idempotente: false },
    'cobranza.promesas.index': { metodo: 'GET', ruta: '/api/v1/cobranza/promesas', permiso: 'cobranza.promesa.ver', idempotente: false },
    'cobranza.promesas.store': { metodo: 'POST', ruta: '/api/v1/cobranza/promesas', permiso: 'cobranza.promesa.registrar', idempotente: false },
    'cobranza.resultados.index': { metodo: 'GET', ruta: '/api/v1/cobranza/resultados-gestion', permiso: 'cobranza.resultado.ver', idempotente: false },
    'cobranza.resultados.store': { metodo: 'POST', ruta: '/api/v1/cobranza/resultados-gestion', permiso: 'cobranza.resultado.configurar', idempotente: false },
    'cobranza.resultados.update': { metodo: 'PATCH', ruta: '/api/v1/cobranza/resultados-gestion/{resultado}', permiso: 'cobranza.resultado.configurar', idempotente: false },
    'cobranza.tareas.index': { metodo: 'GET', ruta: '/api/v1/cobranza/tareas-volante', permiso: 'cobranza.tarea.ver', idempotente: false },
    'cobranza.tareas.revocar': { metodo: 'POST', ruta: '/api/v1/cobranza/tareas-volante/{tarea}/revocar', permiso: 'cobranza.tarea.asignar', idempotente: false },
    'cobranza.tareas.store': { metodo: 'POST', ruta: '/api/v1/cobranza/tareas-volante', permiso: null, idempotente: false },
    'comunicaciones.configuracion.actualizar': { metodo: 'PUT', ruta: '/api/v1/comunicaciones/configuracion', permiso: 'comunicaciones.configuracion.editar', idempotente: false },
    'comunicaciones.configuracion.fcm': { metodo: 'PUT', ruta: '/api/v1/comunicaciones/configuracion/fcm', permiso: 'comunicaciones.integracion.configurar', idempotente: false },
    'comunicaciones.configuracion.mostrar': { metodo: 'GET', ruta: '/api/v1/comunicaciones/configuracion', permiso: 'comunicaciones.configuracion.ver', idempotente: false },
    'comunicaciones.dispositivos_push.eliminar': { metodo: 'DELETE', ruta: '/api/v1/comunicaciones/dispositivos-push/{dispositivoPush}', permiso: 'comunicaciones.dispositivo_push.eliminar_propio', idempotente: false },
    'comunicaciones.dispositivos_push.registrar': { metodo: 'POST', ruta: '/api/v1/comunicaciones/dispositivos-push', permiso: 'comunicaciones.dispositivo_push.registrar_propio', idempotente: false },
    'comunicaciones.envios.index': { metodo: 'GET', ruta: '/api/v1/comunicaciones/envios', permiso: 'comunicaciones.envio.ver', idempotente: false },
    'comunicaciones.envios.show': { metodo: 'GET', ruta: '/api/v1/comunicaciones/envios/{envio}', permiso: 'comunicaciones.envio.ver', idempotente: false },
    'comunicaciones.notificaciones.conteo': { metodo: 'GET', ruta: '/api/v1/comunicaciones/notificaciones/no-leidas', permiso: 'comunicaciones.notificacion.ver_propio', idempotente: false },
    'comunicaciones.notificaciones.index': { metodo: 'GET', ruta: '/api/v1/comunicaciones/notificaciones', permiso: 'comunicaciones.notificacion.ver_propio', idempotente: false },
    'comunicaciones.notificaciones.marcar_leida': { metodo: 'POST', ruta: '/api/v1/comunicaciones/notificaciones/{notificacion}/leida', permiso: 'comunicaciones.notificacion.marcar_leida_propio', idempotente: false },
    'comunicaciones.notificaciones.marcar_todas': { metodo: 'POST', ruta: '/api/v1/comunicaciones/notificaciones/leidas', permiso: 'comunicaciones.notificacion.marcar_leida_propio', idempotente: false },
    'comunicaciones.plantillas.desactivar': { metodo: 'POST', ruta: '/api/v1/comunicaciones/plantillas/{plantilla}/desactivar', permiso: 'comunicaciones.plantilla.desactivar', idempotente: false },
    'comunicaciones.plantillas.index': { metodo: 'GET', ruta: '/api/v1/comunicaciones/plantillas', permiso: 'comunicaciones.plantilla.ver', idempotente: false },
    'comunicaciones.plantillas.marcadores': { metodo: 'GET', ruta: '/api/v1/comunicaciones/plantillas/marcadores', permiso: 'comunicaciones.plantilla.ver', idempotente: false },
    'comunicaciones.plantillas.previsualizar': { metodo: 'POST', ruta: '/api/v1/comunicaciones/plantillas/previsualizacion', permiso: 'comunicaciones.plantilla.previsualizar', idempotente: false },
    'comunicaciones.plantillas.show': { metodo: 'GET', ruta: '/api/v1/comunicaciones/plantillas/{plantilla}', permiso: 'comunicaciones.plantilla.ver', idempotente: false },
    'comunicaciones.plantillas.store': { metodo: 'POST', ruta: '/api/v1/comunicaciones/plantillas', permiso: 'comunicaciones.plantilla.crear', idempotente: false },
    'comunicaciones.plantillas.update': { metodo: 'PUT', ruta: '/api/v1/comunicaciones/plantillas/{plantilla}', permiso: 'comunicaciones.plantilla.editar', idempotente: false },
    'comunicaciones.preferencias.actualizar': { metodo: 'PUT', ruta: '/api/v1/comunicaciones/preferencias', permiso: 'comunicaciones.preferencia.editar_propio', idempotente: false },
    'comunicaciones.preferencias.mostrar': { metodo: 'GET', ruta: '/api/v1/comunicaciones/preferencias', permiso: 'comunicaciones.preferencia.ver_propio', idempotente: false },
    'comunicaciones.programaciones.ejecuciones': { metodo: 'GET', ruta: '/api/v1/comunicaciones/programaciones/{programacion}/ejecuciones', permiso: 'comunicaciones.ejecucion.ver', idempotente: false },
    'comunicaciones.programaciones.index': { metodo: 'GET', ruta: '/api/v1/comunicaciones/programaciones', permiso: 'comunicaciones.programacion.ver', idempotente: false },
    'comunicaciones.programaciones.pausar': { metodo: 'POST', ruta: '/api/v1/comunicaciones/programaciones/{programacion}/pausar', permiso: 'comunicaciones.programacion.pausar', idempotente: false },
    'comunicaciones.programaciones.probar': { metodo: 'POST', ruta: '/api/v1/comunicaciones/programaciones/{programacion}/prueba', permiso: 'comunicaciones.programacion.probar', idempotente: false },
    'comunicaciones.programaciones.reanudar': { metodo: 'POST', ruta: '/api/v1/comunicaciones/programaciones/{programacion}/reanudar', permiso: 'comunicaciones.programacion.reanudar', idempotente: false },
    'comunicaciones.programaciones.show': { metodo: 'GET', ruta: '/api/v1/comunicaciones/programaciones/{programacion}', permiso: 'comunicaciones.programacion.ver', idempotente: false },
    'comunicaciones.programaciones.store': { metodo: 'POST', ruta: '/api/v1/comunicaciones/programaciones', permiso: 'comunicaciones.programacion.crear', idempotente: false },
    'comunicaciones.programaciones.update': { metodo: 'PUT', ruta: '/api/v1/comunicaciones/programaciones/{programacion}', permiso: 'comunicaciones.programacion.editar', idempotente: false },
    'contabilidad.catalogo.instalar': { metodo: 'POST', ruta: '/api/v1/contabilidad/catalogo/instalar-base', permiso: 'contabilidad.catalogo.instalar', idempotente: false },
    'contabilidad.conciliacion.saldo_auxiliar': { metodo: 'GET', ruta: '/api/v1/contabilidad/conciliacion/saldo-auxiliar', permiso: 'contabilidad.conciliacion.ver', idempotente: false },
    'contabilidad.cuentas.index': { metodo: 'GET', ruta: '/api/v1/contabilidad/cuentas', permiso: 'contabilidad.catalogo.ver', idempotente: false },
    'contabilidad.cuentas.store': { metodo: 'POST', ruta: '/api/v1/contabilidad/cuentas', permiso: 'contabilidad.cuenta.crear', idempotente: false },
    'contabilidad.cuentas.update': { metodo: 'PATCH', ruta: '/api/v1/contabilidad/cuentas/{cuenta}', permiso: 'contabilidad.cuenta.editar', idempotente: false },
    'contabilidad.periodos.abrir': { metodo: 'POST', ruta: '/api/v1/contabilidad/periodos', permiso: 'contabilidad.periodo.abrir', idempotente: false },
    'contabilidad.periodos.cancelar_cierre': { metodo: 'POST', ruta: '/api/v1/contabilidad/periodos/{periodo}/cancelar-cierre', permiso: 'contabilidad.periodo.iniciar_cierre', idempotente: false },
    'contabilidad.periodos.cerrar': { metodo: 'POST', ruta: '/api/v1/contabilidad/periodos/{periodo}/cerrar', permiso: 'contabilidad.periodo.cerrar', idempotente: false },
    'contabilidad.periodos.index': { metodo: 'GET', ruta: '/api/v1/contabilidad/periodos', permiso: 'contabilidad.periodo.ver', idempotente: false },
    'contabilidad.periodos.iniciar_cierre': { metodo: 'POST', ruta: '/api/v1/contabilidad/periodos/{periodo}/iniciar-cierre', permiso: 'contabilidad.periodo.iniciar_cierre', idempotente: false },
    'contabilidad.periodos.reabrir': { metodo: 'POST', ruta: '/api/v1/contabilidad/periodos/{periodo}/reabrir', permiso: 'contabilidad.periodo.reabrir', idempotente: false },
    'contabilidad.polizas.contabilizar': { metodo: 'POST', ruta: '/api/v1/contabilidad/polizas/{poliza}/contabilizar', permiso: 'contabilidad.poliza.contabilizar', idempotente: true },
    'contabilidad.polizas.destroy': { metodo: 'DELETE', ruta: '/api/v1/contabilidad/polizas/{poliza}', permiso: 'contabilidad.poliza.eliminar_borrador', idempotente: false },
    'contabilidad.polizas.index': { metodo: 'GET', ruta: '/api/v1/contabilidad/polizas', permiso: 'contabilidad.poliza.ver', idempotente: false },
    'contabilidad.polizas.reversar': { metodo: 'POST', ruta: '/api/v1/contabilidad/polizas/{poliza}/reversar', permiso: 'contabilidad.poliza.reversar', idempotente: true },
    'contabilidad.polizas.show': { metodo: 'GET', ruta: '/api/v1/contabilidad/polizas/{poliza}', permiso: 'contabilidad.poliza.ver', idempotente: false },
    'contabilidad.polizas.store': { metodo: 'POST', ruta: '/api/v1/contabilidad/polizas', permiso: 'contabilidad.poliza.crear', idempotente: true },
    'contabilidad.reglas.index': { metodo: 'GET', ruta: '/api/v1/contabilidad/reglas', permiso: 'contabilidad.regla.ver', idempotente: false },
    'contabilidad.reportes.balance_general': { metodo: 'GET', ruta: '/api/v1/contabilidad/reportes/balance-general', permiso: 'contabilidad.estados_financieros.ver', idempotente: false },
    'contabilidad.reportes.balanza': { metodo: 'GET', ruta: '/api/v1/contabilidad/reportes/balanza', permiso: 'contabilidad.balanza.ver', idempotente: false },
    'contabilidad.reportes.balanza.exportar': { metodo: 'GET', ruta: '/api/v1/contabilidad/reportes/balanza/exportar', permiso: 'contabilidad.balanza.exportar', idempotente: false },
    'contabilidad.reportes.diario': { metodo: 'GET', ruta: '/api/v1/contabilidad/reportes/diario', permiso: 'contabilidad.diario.ver', idempotente: false },
    'contabilidad.reportes.estado_resultados': { metodo: 'GET', ruta: '/api/v1/contabilidad/reportes/estado-resultados', permiso: 'contabilidad.estados_financieros.ver', idempotente: false },
    'contabilidad.reportes.mayor': { metodo: 'GET', ruta: '/api/v1/contabilidad/reportes/mayor', permiso: 'contabilidad.mayor.ver', idempotente: false },
    'creditos.calendario': { metodo: 'GET', ruta: '/api/v1/creditos/{credito}/calendario', permiso: 'creditos.calendario.ver', idempotente: false },
    'creditos.cargos.store': { metodo: 'POST', ruta: '/api/v1/creditos/{credito}/cargos', permiso: 'creditos.cargo.registrar', idempotente: true },
    'creditos.cartera.pendiente': { metodo: 'GET', ruta: '/api/v1/creditos/cartera/pendiente-traspaso', permiso: 'creditos.cartera.ver', idempotente: false },
    'creditos.cliente.calendario': { metodo: 'GET', ruta: '/api/v1/creditos/mis-creditos/{credito}/calendario', permiso: null, idempotente: false },
    'creditos.cliente.cuenta_deposito': { metodo: 'GET', ruta: '/api/v1/creditos/mis-creditos/{credito}/cuenta-deposito', permiso: null, idempotente: false },
    'creditos.cliente.index': { metodo: 'GET', ruta: '/api/v1/creditos/mis-creditos', permiso: 'creditos.cliente.consultar', idempotente: false },
    'creditos.cliente.saldo': { metodo: 'GET', ruta: '/api/v1/creditos/mis-creditos/{credito}/saldo', permiso: null, idempotente: false },
    'creditos.cliente.show': { metodo: 'GET', ruta: '/api/v1/creditos/mis-creditos/{credito}', permiso: null, idempotente: false },
    'creditos.condonaciones.store': { metodo: 'POST', ruta: '/api/v1/creditos/{credito}/condonaciones', permiso: 'creditos.condonacion.solicitar', idempotente: true },
    'creditos.cotizacion': { metodo: 'GET', ruta: '/api/v1/creditos/{credito}/cotizacion-liquidacion', permiso: 'creditos.liquidacion.cotizar', idempotente: false },
    'creditos.estado_cuenta': { metodo: 'GET', ruta: '/api/v1/creditos/{credito}/estado-cuenta', permiso: 'creditos.estado_cuenta.ver', idempotente: false },
    'creditos.index': { metodo: 'GET', ruta: '/api/v1/creditos', permiso: 'creditos.credito.ver', idempotente: false },
    'creditos.movimientos': { metodo: 'GET', ruta: '/api/v1/creditos/{credito}/movimientos', permiso: 'creditos.movimiento.ver', idempotente: false },
    'creditos.politica_cartera.show': { metodo: 'GET', ruta: '/api/v1/creditos/politica-cartera', permiso: 'creditos.politica_cartera.ver', idempotente: false },
    'creditos.politica_cartera.update': { metodo: 'PUT', ruta: '/api/v1/creditos/politica-cartera', permiso: 'creditos.politica_cartera.configurar', idempotente: false },
    'creditos.relaciones': { metodo: 'GET', ruta: '/api/v1/creditos/{credito}/relaciones', permiso: 'reestructuras.relacion.ver', idempotente: false },
    'creditos.saldo_favor.aplicar': { metodo: 'POST', ruta: '/api/v1/creditos/{credito}/saldo-a-favor/aplicar', permiso: 'creditos.saldo_favor.aplicar', idempotente: true },
    'creditos.show': { metodo: 'GET', ruta: '/api/v1/creditos/{credito}', permiso: 'creditos.credito.ver', idempotente: false },
    'creditos.traspasos.autorizar': { metodo: 'POST', ruta: '/api/v1/creditos/traspasos/{traspaso}/autorizar', permiso: null, idempotente: false },
    'creditos.traspasos.cancelar': { metodo: 'POST', ruta: '/api/v1/creditos/traspasos/{traspaso}/cancelar', permiso: null, idempotente: false },
    'creditos.traspasos.ejecutar': { metodo: 'POST', ruta: '/api/v1/creditos/traspasos/{traspaso}/ejecutar', permiso: 'creditos.traspaso.ejecutar', idempotente: true },
    'creditos.traspasos.index': { metodo: 'GET', ruta: '/api/v1/creditos/traspasos', permiso: 'creditos.traspaso.ver', idempotente: false },
    'creditos.traspasos.show': { metodo: 'GET', ruta: '/api/v1/creditos/traspasos/{traspaso}', permiso: 'creditos.traspaso.ver', idempotente: false },
    'creditos.traspasos.store': { metodo: 'POST', ruta: '/api/v1/creditos/traspasos', permiso: null, idempotente: false },
    'creditos.traspasos.validar': { metodo: 'POST', ruta: '/api/v1/creditos/traspasos/{traspaso}/validar', permiso: null, idempotente: false },
    'desembolsos.campo.index': { metodo: 'GET', ruta: '/api/v1/desembolsos/campo', permiso: 'desembolsos.campo.ver', idempotente: false },
    'desembolsos.campo.store': { metodo: 'POST', ruta: '/api/v1/desembolsos/campo', permiso: 'desembolsos.desembolso.ejecutar_campo', idempotente: false },
    'desembolsos.colocacion.exportar': { metodo: 'POST', ruta: '/api/v1/desembolsos/colocacion/exportar', permiso: 'desembolsos.colocacion.exportar', idempotente: false },
    'desembolsos.comprobante': { metodo: 'GET', ruta: '/api/v1/desembolsos/{desembolso}/comprobante', permiso: 'desembolsos.comprobante.ver', idempotente: false },
    'desembolsos.comprobante.pdf': { metodo: 'GET', ruta: '/api/v1/desembolsos/{desembolso}/comprobante.pdf', permiso: null, idempotente: false },
    'desembolsos.confirmaciones.store': { metodo: 'POST', ruta: '/api/v1/desembolsos/confirmaciones', permiso: null, idempotente: true },
    'desembolsos.intentos.confirmar': { metodo: 'POST', ruta: '/api/v1/desembolsos/intentos/{intento}/confirmar', permiso: null, idempotente: false },
    'desembolsos.intentos.consultar': { metodo: 'POST', ruta: '/api/v1/desembolsos/intentos/{intento}/consultar', permiso: null, idempotente: false },
    'desembolsos.layouts.descargar': { metodo: 'GET', ruta: '/api/v1/desembolsos/layouts/{lote}/descargar', permiso: 'desembolsos.layout.exportar', idempotente: false },
    'desembolsos.layouts.store': { metodo: 'POST', ruta: '/api/v1/desembolsos/layouts', permiso: null, idempotente: true },
    'desembolsos.reglas_contables.instalar': { metodo: 'POST', ruta: '/api/v1/desembolsos/reglas-contables/instalar', permiso: 'desembolsos.reglas_contables.instalar', idempotente: false },
    'desembolsos.show': { metodo: 'GET', ruta: '/api/v1/desembolsos/{desembolso}', permiso: 'desembolsos.desembolso.ver', idempotente: false },
    'desembolsos.solicitudes.autorizar': { metodo: 'POST', ruta: '/api/v1/desembolsos/solicitudes/{solicitud}/autorizar', permiso: null, idempotente: false },
    'desembolsos.solicitudes.cancelar': { metodo: 'POST', ruta: '/api/v1/desembolsos/solicitudes/{solicitud}/cancelar', permiso: null, idempotente: false },
    'desembolsos.solicitudes.descuentos.destroy': { metodo: 'DELETE', ruta: '/api/v1/desembolsos/solicitudes/{solicitud}/descuentos/{descuento}', permiso: null, idempotente: false },
    'desembolsos.solicitudes.descuentos.store': { metodo: 'POST', ruta: '/api/v1/desembolsos/solicitudes/{solicitud}/descuentos', permiso: null, idempotente: false },
    'desembolsos.solicitudes.ejecutar_documento': { metodo: 'POST', ruta: '/api/v1/desembolsos/solicitudes/{solicitud}/ejecutar-documento', permiso: null, idempotente: true },
    'desembolsos.solicitudes.ejecutar_efectivo': { metodo: 'POST', ruta: '/api/v1/desembolsos/solicitudes/{solicitud}/ejecutar-efectivo', permiso: null, idempotente: true },
    'desembolsos.solicitudes.ejecutar_spei': { metodo: 'POST', ruta: '/api/v1/desembolsos/solicitudes/{solicitud}/ejecutar-spei', permiso: null, idempotente: true },
    'desembolsos.solicitudes.entrega': { metodo: 'PATCH', ruta: '/api/v1/desembolsos/solicitudes/{solicitud}/entrega', permiso: null, idempotente: false },
    'desembolsos.solicitudes.index': { metodo: 'GET', ruta: '/api/v1/desembolsos/solicitudes', permiso: 'desembolsos.solicitud.ver', idempotente: false },
    'desembolsos.solicitudes.reaplicar': { metodo: 'POST', ruta: '/api/v1/desembolsos/solicitudes/{solicitud}/reaplicar', permiso: null, idempotente: false },
    'desembolsos.solicitudes.recotizar': { metodo: 'POST', ruta: '/api/v1/desembolsos/solicitudes/{solicitud}/recotizar', permiso: null, idempotente: false },
    'desembolsos.solicitudes.reintentar': { metodo: 'POST', ruta: '/api/v1/desembolsos/solicitudes/{solicitud}/reintentar', permiso: null, idempotente: false },
    'desembolsos.solicitudes.show': { metodo: 'GET', ruta: '/api/v1/desembolsos/solicitudes/{solicitud}', permiso: 'desembolsos.solicitud.ver', idempotente: false },
    'desembolsos.solicitudes.store': { metodo: 'POST', ruta: '/api/v1/desembolsos/solicitudes', permiso: null, idempotente: false },
    'desembolsos.tabla_amortizacion.pdf': { metodo: 'GET', ruta: '/api/v1/desembolsos/{desembolso}/tabla-amortizacion.pdf', permiso: null, idempotente: false },
    'dispositivos_push.eliminar': { metodo: 'DELETE', ruta: '/api/v1/dispositivos/push', permiso: 'comunicaciones.dispositivo_push.eliminar_propio', idempotente: false },
    'dispositivos_push.registrar': { metodo: 'POST', ruta: '/api/v1/dispositivos/push', permiso: 'comunicaciones.dispositivo_push.registrar_propio', idempotente: false },
    'fondeo.asignaciones.index': { metodo: 'GET', ruta: '/api/v1/fondeo/asignaciones', permiso: 'fondeo.asignacion.ver', idempotente: false },
    'fondeo.asignaciones.liberar': { metodo: 'POST', ruta: '/api/v1/fondeo/asignaciones/{asignacion}/liberar', permiso: 'fondeo.asignacion.liberar', idempotente: false },
    'fondeo.devengos.store': { metodo: 'POST', ruta: '/api/v1/fondeo/devengos', permiso: 'fondeo.devengo.ejecutar', idempotente: false },
    'fondeo.disposiciones.index': { metodo: 'GET', ruta: '/api/v1/fondeo/disposiciones', permiso: 'fondeo.disposicion.ver', idempotente: false },
    'fondeo.disposiciones.show': { metodo: 'GET', ruta: '/api/v1/fondeo/disposiciones/{disposicion}', permiso: 'fondeo.disposicion.ver', idempotente: false },
    'fondeo.disposiciones.simular': { metodo: 'POST', ruta: '/api/v1/fondeo/disposiciones/simular', permiso: 'fondeo.disposicion.ver', idempotente: false },
    'fondeo.disposiciones.store': { metodo: 'POST', ruta: '/api/v1/fondeo/lineas/{linea}/disposiciones', permiso: 'fondeo.disposicion.registrar', idempotente: true },
    'fondeo.elegibilidad': { metodo: 'POST', ruta: '/api/v1/fondeo/elegibilidad', permiso: 'fondeo.fuente.evaluar_elegibilidad', idempotente: false },
    'fondeo.exposicion': { metodo: 'GET', ruta: '/api/v1/fondeo/exposicion', permiso: 'fondeo.exposicion.ver', idempotente: false },
    'fondeo.fuentes.estado': { metodo: 'POST', ruta: '/api/v1/fondeo/fuentes/{fuente}/estado', permiso: 'fondeo.fuente.cambiar_estado', idempotente: false },
    'fondeo.fuentes.exposicion': { metodo: 'GET', ruta: '/api/v1/fondeo/fuentes/{fuente}/exposicion', permiso: 'fondeo.exposicion.ver', idempotente: false },
    'fondeo.fuentes.index': { metodo: 'GET', ruta: '/api/v1/fondeo/fuentes', permiso: 'fondeo.fuente.ver', idempotente: false },
    'fondeo.fuentes.show': { metodo: 'GET', ruta: '/api/v1/fondeo/fuentes/{fuente}', permiso: 'fondeo.fuente.ver', idempotente: false },
    'fondeo.fuentes.store': { metodo: 'POST', ruta: '/api/v1/fondeo/fuentes', permiso: 'fondeo.fuente.crear', idempotente: true },
    'fondeo.fuentes.update': { metodo: 'PATCH', ruta: '/api/v1/fondeo/fuentes/{fuente}', permiso: 'fondeo.fuente.editar', idempotente: false },
    'fondeo.lineas.estado': { metodo: 'POST', ruta: '/api/v1/fondeo/lineas/{linea}/estado', permiso: 'fondeo.linea.cambiar_estado', idempotente: false },
    'fondeo.lineas.index': { metodo: 'GET', ruta: '/api/v1/fondeo/lineas', permiso: 'fondeo.linea.ver', idempotente: false },
    'fondeo.lineas.show': { metodo: 'GET', ruta: '/api/v1/fondeo/lineas/{linea}', permiso: 'fondeo.linea.ver', idempotente: false },
    'fondeo.lineas.store': { metodo: 'POST', ruta: '/api/v1/fondeo/fuentes/{fuente}/lineas', permiso: 'fondeo.linea.crear', idempotente: true },
    'fondeo.pagos.index': { metodo: 'GET', ruta: '/api/v1/fondeo/disposiciones/{disposicion}/pagos', permiso: 'fondeo.pago_pasivo.ver', idempotente: false },
    'fondeo.pagos.store': { metodo: 'POST', ruta: '/api/v1/fondeo/disposiciones/{disposicion}/pagos', permiso: 'fondeo.pago_pasivo.registrar', idempotente: true },
    'fondeo.reglas.instalar': { metodo: 'POST', ruta: '/api/v1/fondeo/reglas-contables/instalar', permiso: 'fondeo.reglas_contables.instalar', idempotente: false },
    'gastos.autorizar': { metodo: 'POST', ruta: '/api/v1/gastos/{gasto}/autorizar', permiso: null, idempotente: false },
    'gastos.cancelar': { metodo: 'POST', ruta: '/api/v1/gastos/{gasto}/cancelar', permiso: null, idempotente: false },
    'gastos.catalogo.instalar_base': { metodo: 'POST', ruta: '/api/v1/gastos/catalogo/instalar-base', permiso: 'gastos.catalogo.instalar', idempotente: false },
    'gastos.categorias.desactivar': { metodo: 'POST', ruta: '/api/v1/gastos/categorias/{categoria}/desactivar', permiso: 'gastos.categoria.desactivar', idempotente: false },
    'gastos.categorias.index': { metodo: 'GET', ruta: '/api/v1/gastos/categorias', permiso: 'gastos.categoria.ver', idempotente: false },
    'gastos.categorias.store': { metodo: 'POST', ruta: '/api/v1/gastos/categorias', permiso: 'gastos.categoria.crear', idempotente: false },
    'gastos.categorias.update': { metodo: 'PATCH', ruta: '/api/v1/gastos/categorias/{categoria}', permiso: 'gastos.categoria.editar', idempotente: false },
    'gastos.clasificaciones.index': { metodo: 'GET', ruta: '/api/v1/gastos/clasificaciones', permiso: 'gastos.clasificacion.ver', idempotente: false },
    'gastos.clasificaciones.store': { metodo: 'POST', ruta: '/api/v1/gastos/clasificaciones', permiso: 'gastos.clasificacion.gestionar', idempotente: false },
    'gastos.clasificaciones.update': { metodo: 'PATCH', ruta: '/api/v1/gastos/clasificaciones/{clasificacion}', permiso: 'gastos.clasificacion.gestionar', idempotente: false },
    'gastos.comprobantes.index': { metodo: 'GET', ruta: '/api/v1/gastos/{gasto}/comprobantes', permiso: 'gastos.comprobante.ver', idempotente: false },
    'gastos.comprobantes.show': { metodo: 'GET', ruta: '/api/v1/gastos/{gasto}/comprobantes/{comprobante}', permiso: 'gastos.comprobante.ver', idempotente: false },
    'gastos.comprobantes.store': { metodo: 'POST', ruta: '/api/v1/gastos/{gasto}/comprobantes', permiso: null, idempotente: false },
    'gastos.comprobar': { metodo: 'POST', ruta: '/api/v1/gastos/{gasto}/comprobar', permiso: null, idempotente: false },
    'gastos.historial': { metodo: 'GET', ruta: '/api/v1/gastos/{gasto}/historial', permiso: 'gastos.gasto.ver', idempotente: false },
    'gastos.index': { metodo: 'GET', ruta: '/api/v1/gastos', permiso: 'gastos.gasto.ver', idempotente: false },
    'gastos.pagar': { metodo: 'POST', ruta: '/api/v1/gastos/{gasto}/pagar', permiso: 'gastos.gasto.pagar', idempotente: true },
    'gastos.proveedores.desactivar': { metodo: 'POST', ruta: '/api/v1/gastos/proveedores/{proveedor}/desactivar', permiso: 'gastos.proveedor.desactivar', idempotente: false },
    'gastos.proveedores.index': { metodo: 'GET', ruta: '/api/v1/gastos/proveedores', permiso: 'gastos.proveedor.ver', idempotente: false },
    'gastos.proveedores.show': { metodo: 'GET', ruta: '/api/v1/gastos/proveedores/{proveedor}', permiso: 'gastos.proveedor.ver', idempotente: false },
    'gastos.proveedores.store': { metodo: 'POST', ruta: '/api/v1/gastos/proveedores', permiso: 'gastos.proveedor.crear', idempotente: false },
    'gastos.proveedores.update': { metodo: 'PATCH', ruta: '/api/v1/gastos/proveedores/{proveedor}', permiso: 'gastos.proveedor.editar', idempotente: false },
    'gastos.rechazar': { metodo: 'POST', ruta: '/api/v1/gastos/{gasto}/rechazar', permiso: null, idempotente: false },
    'gastos.recurrentes.desactivar': { metodo: 'POST', ruta: '/api/v1/gastos/recurrentes/{plantilla}/desactivar', permiso: 'gastos.recurrente.desactivar', idempotente: false },
    'gastos.recurrentes.generar': { metodo: 'POST', ruta: '/api/v1/gastos/recurrentes/generar', permiso: 'gastos.recurrente.generar', idempotente: false },
    'gastos.recurrentes.index': { metodo: 'GET', ruta: '/api/v1/gastos/recurrentes', permiso: 'gastos.recurrente.ver', idempotente: false },
    'gastos.recurrentes.store': { metodo: 'POST', ruta: '/api/v1/gastos/recurrentes', permiso: 'gastos.recurrente.crear', idempotente: false },
    'gastos.recurrentes.update': { metodo: 'PUT', ruta: '/api/v1/gastos/recurrentes/{plantilla}', permiso: 'gastos.recurrente.editar', idempotente: false },
    'gastos.reportes.exportacion_lendus': { metodo: 'GET', ruta: '/api/v1/gastos/reportes/exportacion-lendus', permiso: 'gastos.gasto.exportar', idempotente: false },
    'gastos.reportes.relacion_pdf': { metodo: 'POST', ruta: '/api/v1/gastos/reportes/relacion-pdf', permiso: 'gastos.reporte.exportar', idempotente: false },
    'gastos.reportes.resumen': { metodo: 'GET', ruta: '/api/v1/gastos/reportes/resumen', permiso: 'gastos.reporte.ver', idempotente: false },
    'gastos.reversar': { metodo: 'POST', ruta: '/api/v1/gastos/{gasto}/reversar', permiso: 'gastos.gasto.reversar', idempotente: true },
    'gastos.show': { metodo: 'GET', ruta: '/api/v1/gastos/{gasto}', permiso: 'gastos.gasto.ver', idempotente: false },
    'gastos.solicitar': { metodo: 'POST', ruta: '/api/v1/gastos/{gasto}/solicitar', permiso: null, idempotente: false },
    'gastos.store': { metodo: 'POST', ruta: '/api/v1/gastos', permiso: null, idempotente: false },
    'gastos.update': { metodo: 'PATCH', ruta: '/api/v1/gastos/{gasto}', permiso: null, idempotente: false },
    'grupos.ciclos.cerrar': { metodo: 'POST', ruta: '/api/v1/grupos/{grupo}/ciclos/{ciclo}/cerrar', permiso: 'grupos.ciclo.cerrar', idempotente: false },
    'grupos.ciclos.index': { metodo: 'GET', ruta: '/api/v1/grupos/{grupo}/ciclos', permiso: 'grupos.ciclo.ver', idempotente: false },
    'grupos.ciclos.store': { metodo: 'POST', ruta: '/api/v1/grupos/{grupo}/ciclos', permiso: 'grupos.ciclo.iniciar', idempotente: true },
    'grupos.elegibilidad': { metodo: 'GET', ruta: '/api/v1/grupos/{grupo}/elegibilidad', permiso: 'grupos.grupo.validar_elegibilidad', idempotente: false },
    'grupos.estado': { metodo: 'POST', ruta: '/api/v1/grupos/{grupo}/estado', permiso: 'grupos.grupo.cambiar_estado', idempotente: false },
    'grupos.index': { metodo: 'GET', ruta: '/api/v1/grupos', permiso: 'grupos.grupo.ver', idempotente: false },
    'grupos.integrantes.baja': { metodo: 'POST', ruta: '/api/v1/grupos/{grupo}/integrantes/{integrante}/baja', permiso: 'grupos.integrante.quitar', idempotente: false },
    'grupos.integrantes.cargo': { metodo: 'POST', ruta: '/api/v1/grupos/{grupo}/integrantes/{integrante}/cargo', permiso: 'grupos.integrante.cambiar_cargo', idempotente: false },
    'grupos.integrantes.index': { metodo: 'GET', ruta: '/api/v1/grupos/{grupo}/integrantes', permiso: 'grupos.integrante.ver', idempotente: false },
    'grupos.integrantes.store': { metodo: 'POST', ruta: '/api/v1/grupos/{grupo}/integrantes', permiso: 'grupos.integrante.agregar', idempotente: true },
    'grupos.politicas.guardar': { metodo: 'PUT', ruta: '/api/v1/grupos/politicas', permiso: 'grupos.politica.gestionar', idempotente: false },
    'grupos.politicas.index': { metodo: 'GET', ruta: '/api/v1/grupos/politicas', permiso: 'grupos.politica.ver', idempotente: false },
    'grupos.show': { metodo: 'GET', ruta: '/api/v1/grupos/{grupo}', permiso: 'grupos.grupo.ver', idempotente: false },
    'grupos.store': { metodo: 'POST', ruta: '/api/v1/grupos', permiso: 'grupos.grupo.formar', idempotente: true },
    'grupos.update': { metodo: 'PATCH', ruta: '/api/v1/grupos/{grupo}', permiso: 'grupos.grupo.editar', idempotente: false },
    'impresion.plantillas.archivar': { metodo: 'POST', ruta: '/api/v1/impresion/plantillas/{plantilla}/archivar', permiso: 'impresion.plantilla.archivar', idempotente: false },
    'impresion.plantillas.bitacora': { metodo: 'GET', ruta: '/api/v1/impresion/plantillas/{plantilla}/bitacora', permiso: 'impresion.bitacora.ver', idempotente: false },
    'impresion.plantillas.index': { metodo: 'GET', ruta: '/api/v1/impresion/plantillas', permiso: 'impresion.plantilla.ver', idempotente: false },
    'impresion.plantillas.publicar': { metodo: 'POST', ruta: '/api/v1/impresion/plantillas/{plantilla}/publicar', permiso: 'impresion.plantilla.publicar', idempotente: false },
    'impresion.plantillas.restaurar': { metodo: 'POST', ruta: '/api/v1/impresion/plantillas/{plantilla}/restaurar', permiso: 'impresion.plantilla.restaurar', idempotente: false },
    'impresion.plantillas.show': { metodo: 'GET', ruta: '/api/v1/impresion/plantillas/{plantilla}', permiso: 'impresion.plantilla.ver', idempotente: false },
    'impresion.plantillas.store': { metodo: 'POST', ruta: '/api/v1/impresion/plantillas', permiso: 'impresion.plantilla.crear', idempotente: false },
    'impresion.plantillas.update': { metodo: 'PUT', ruta: '/api/v1/impresion/plantillas/{plantilla}', permiso: 'impresion.plantilla.editar', idempotente: false },
    'impresion.plantillas.versiones': { metodo: 'GET', ruta: '/api/v1/impresion/plantillas/{plantilla}/versiones', permiso: 'impresion.plantilla.ver', idempotente: false },
    'impresion.plantillas.vista_previa': { metodo: 'POST', ruta: '/api/v1/impresion/plantillas/{plantilla}/vista-previa', permiso: 'impresion.vista_previa.ver', idempotente: false },
    'impresion.recursos.destroy': { metodo: 'DELETE', ruta: '/api/v1/impresion/recursos/{recurso}', permiso: 'impresion.recurso.eliminar', idempotente: false },
    'impresion.recursos.index': { metodo: 'GET', ruta: '/api/v1/impresion/recursos', permiso: 'impresion.plantilla.ver', idempotente: false },
    'impresion.recursos.show': { metodo: 'GET', ruta: '/api/v1/impresion/recursos/{recurso}', permiso: 'impresion.vista_previa.ver', idempotente: false },
    'impresion.recursos.store': { metodo: 'POST', ruta: '/api/v1/impresion/recursos', permiso: 'impresion.recurso.subir', idempotente: false },
    'impresion.resolver': { metodo: 'GET', ruta: '/api/v1/impresion/resolver', permiso: 'impresion.plantilla.ver', idempotente: false },
    'impresion.variables': { metodo: 'GET', ruta: '/api/v1/impresion/variables', permiso: 'impresion.plantilla.ver', idempotente: false },
    'impresion.vista_previa': { metodo: 'POST', ruta: '/api/v1/impresion/vista-previa', permiso: 'impresion.vista_previa.ver', idempotente: false },
    'migracion.lotes.aplicar': { metodo: 'POST', ruta: '/api/v1/migracion/lotes/{lote}/aplicar', permiso: 'migracion.lote.aplicar', idempotente: true },
    'migracion.lotes.autorizar': { metodo: 'POST', ruta: '/api/v1/migracion/lotes/{lote}/autorizar', permiso: null, idempotente: false },
    'migracion.lotes.conciliacion': { metodo: 'GET', ruta: '/api/v1/migracion/lotes/{lote}/conciliacion', permiso: 'migracion.conciliacion.ver', idempotente: false },
    'migracion.lotes.conciliacion.exportar': { metodo: 'GET', ruta: '/api/v1/migracion/lotes/{lote}/conciliacion/exportar', permiso: 'migracion.conciliacion.exportar', idempotente: false },
    'migracion.lotes.conciliar': { metodo: 'POST', ruta: '/api/v1/migracion/lotes/{lote}/conciliar', permiso: 'migracion.conciliacion.ver', idempotente: false },
    'migracion.lotes.filas': { metodo: 'GET', ruta: '/api/v1/migracion/lotes/{lote}/filas', permiso: 'migracion.lote.ver', idempotente: false },
    'migracion.lotes.index': { metodo: 'GET', ruta: '/api/v1/migracion/lotes', permiso: 'migracion.lote.ver', idempotente: false },
    'migracion.lotes.revertir': { metodo: 'POST', ruta: '/api/v1/migracion/lotes/{lote}/revertir', permiso: 'migracion.lote.revertir', idempotente: true },
    'migracion.lotes.show': { metodo: 'GET', ruta: '/api/v1/migracion/lotes/{lote}', permiso: 'migracion.lote.ver', idempotente: false },
    'migracion.lotes.simular': { metodo: 'POST', ruta: '/api/v1/migracion/lotes/{lote}/simular', permiso: 'migracion.lote.simular', idempotente: false },
    'migracion.lotes.store': { metodo: 'POST', ruta: '/api/v1/migracion/lotes', permiso: 'migracion.lote.cargar', idempotente: false },
    'migracion.lotes.validar': { metodo: 'POST', ruta: '/api/v1/migracion/lotes/{lote}/validar', permiso: 'migracion.lote.validar', idempotente: false },
    'migracion.mapeos.guardar': { metodo: 'PUT', ruta: '/api/v1/migracion/mapeos', permiso: 'migracion.mapeo.configurar', idempotente: false },
    'migracion.mapeos.index': { metodo: 'GET', ruta: '/api/v1/migracion/mapeos', permiso: 'migracion.mapeo.ver', idempotente: false },
    'migracion.plantillas': { metodo: 'GET', ruta: '/api/v1/migracion/plantillas', permiso: 'migracion.plantilla.ver', idempotente: false },
    'organizacion.dispositivos.asignar': { metodo: 'POST', ruta: '/api/v1/organizacion/dispositivos/{dispositivo}/asignar', permiso: 'organizacion.dispositivo.asignar', idempotente: false },
    'organizacion.dispositivos.autorizar': { metodo: 'POST', ruta: '/api/v1/organizacion/dispositivos/{dispositivo}/autorizar', permiso: 'organizacion.dispositivo.autorizar', idempotente: false },
    'organizacion.dispositivos.bloquear': { metodo: 'POST', ruta: '/api/v1/organizacion/dispositivos/{dispositivo}/bloquear', permiso: 'organizacion.dispositivo.bloquear', idempotente: false },
    'organizacion.dispositivos.index': { metodo: 'GET', ruta: '/api/v1/organizacion/dispositivos', permiso: 'organizacion.dispositivo.ver', idempotente: false },
    'organizacion.dispositivos.revocar': { metodo: 'POST', ruta: '/api/v1/organizacion/dispositivos/{dispositivo}/revocar', permiso: 'organizacion.dispositivo.revocar', idempotente: false },
    'organizacion.dispositivos.show': { metodo: 'GET', ruta: '/api/v1/organizacion/dispositivos/{dispositivo}', permiso: 'organizacion.dispositivo.ver', idempotente: false },
    'organizacion.geocercas.cercanas': { metodo: 'GET', ruta: '/api/v1/organizacion/geocercas/cercanas', permiso: 'organizacion.geocerca.ver', idempotente: false },
    'organizacion.geocercas.evaluar': { metodo: 'POST', ruta: '/api/v1/organizacion/geocercas/{geocerca}/evaluar', permiso: 'organizacion.geocerca.ver', idempotente: false },
    'organizacion.geocercas.index': { metodo: 'GET', ruta: '/api/v1/organizacion/geocercas', permiso: 'organizacion.geocerca.ver', idempotente: false },
    'organizacion.geocercas.show': { metodo: 'GET', ruta: '/api/v1/organizacion/geocercas/{geocerca}', permiso: 'organizacion.geocerca.ver', idempotente: false },
    'organizacion.geocercas.store': { metodo: 'POST', ruta: '/api/v1/organizacion/geocercas', permiso: 'organizacion.geocerca.crear', idempotente: false },
    'organizacion.geocercas.update': { metodo: 'PATCH', ruta: '/api/v1/organizacion/geocercas/{geocerca}', permiso: 'organizacion.geocerca.desactivar', idempotente: false },
    'organizacion.horarios.destroy': { metodo: 'DELETE', ruta: '/api/v1/organizacion/horarios/{horario}', permiso: 'organizacion.horario.eliminar', idempotente: false },
    'organizacion.horarios.index': { metodo: 'GET', ruta: '/api/v1/organizacion/horarios', permiso: 'organizacion.horario.ver', idempotente: false },
    'organizacion.horarios.store': { metodo: 'POST', ruta: '/api/v1/organizacion/horarios', permiso: 'organizacion.horario.crear', idempotente: false },
    'organizacion.horarios.update': { metodo: 'PATCH', ruta: '/api/v1/organizacion/horarios/{horario}', permiso: 'organizacion.horario.editar', idempotente: false },
    'organizacion.nodos.estado': { metodo: 'POST', ruta: '/api/v1/organizacion/nodos/{nodo}/estado', permiso: 'organizacion.nodo.cambiar_estado', idempotente: false },
    'organizacion.nodos.index': { metodo: 'GET', ruta: '/api/v1/organizacion/nodos', permiso: 'organizacion.nodo.ver', idempotente: false },
    'organizacion.nodos.responsable': { metodo: 'POST', ruta: '/api/v1/organizacion/nodos/{nodo}/responsable', permiso: 'organizacion.nodo.asignar_responsable', idempotente: false },
    'organizacion.nodos.show': { metodo: 'GET', ruta: '/api/v1/organizacion/nodos/{nodo}', permiso: 'organizacion.nodo.ver', idempotente: false },
    'organizacion.nodos.store': { metodo: 'POST', ruta: '/api/v1/organizacion/nodos', permiso: 'organizacion.nodo.crear', idempotente: false },
    'organizacion.nodos.update': { metodo: 'PATCH', ruta: '/api/v1/organizacion/nodos/{nodo}', permiso: 'organizacion.nodo.editar', idempotente: false },
    'organizacion.regiones.estado': { metodo: 'POST', ruta: '/api/v1/organizacion/regiones/{region}/estado', permiso: 'organizacion.region.desactivar', idempotente: false },
    'organizacion.regiones.index': { metodo: 'GET', ruta: '/api/v1/organizacion/regiones', permiso: 'organizacion.region.ver', idempotente: false },
    'organizacion.regiones.show': { metodo: 'GET', ruta: '/api/v1/organizacion/regiones/{region}', permiso: 'organizacion.region.ver', idempotente: false },
    'organizacion.regiones.store': { metodo: 'POST', ruta: '/api/v1/organizacion/regiones', permiso: 'organizacion.region.crear', idempotente: false },
    'organizacion.regiones.update': { metodo: 'PATCH', ruta: '/api/v1/organizacion/regiones/{region}', permiso: 'organizacion.region.editar', idempotente: false },
    'organizacion.sucursales.cercanas': { metodo: 'GET', ruta: '/api/v1/organizacion/sucursales/cercanas', permiso: 'organizacion.sucursal.ver', idempotente: false },
    'organizacion.sucursales.estado': { metodo: 'POST', ruta: '/api/v1/organizacion/sucursales/{sucursal}/estado', permiso: 'organizacion.sucursal.desactivar', idempotente: false },
    'organizacion.sucursales.index': { metodo: 'GET', ruta: '/api/v1/organizacion/sucursales', permiso: 'organizacion.sucursal.ver', idempotente: false },
    'organizacion.sucursales.show': { metodo: 'GET', ruta: '/api/v1/organizacion/sucursales/{sucursal}', permiso: 'organizacion.sucursal.ver', idempotente: false },
    'organizacion.sucursales.store': { metodo: 'POST', ruta: '/api/v1/organizacion/sucursales', permiso: 'organizacion.sucursal.crear', idempotente: false },
    'organizacion.sucursales.update': { metodo: 'PATCH', ruta: '/api/v1/organizacion/sucursales/{sucursal}', permiso: 'organizacion.sucursal.editar', idempotente: false },
    'organizacion.temporadas.show': { metodo: 'GET', ruta: '/api/v1/organizacion/temporadas', permiso: 'organizacion.temporada.ver', idempotente: false },
    'organizacion.temporadas.update': { metodo: 'PUT', ruta: '/api/v1/organizacion/temporadas', permiso: 'organizacion.temporada.configurar', idempotente: false },
    'organizacion.tipos-nodo.index': { metodo: 'GET', ruta: '/api/v1/organizacion/tipos-nodo', permiso: 'organizacion.tipo_nodo.ver', idempotente: false },
    'organizacion.tipos-nodo.store': { metodo: 'POST', ruta: '/api/v1/organizacion/tipos-nodo', permiso: 'organizacion.tipo_nodo.crear', idempotente: false },
    'organizacion.tipos-nodo.update': { metodo: 'PATCH', ruta: '/api/v1/organizacion/tipos-nodo/{tipoNodo}', permiso: 'organizacion.tipo_nodo.desactivar', idempotente: false },
    'organizacion.zonas.estado': { metodo: 'POST', ruta: '/api/v1/organizacion/zonas/{zona}/estado', permiso: 'organizacion.zona.desactivar', idempotente: false },
    'organizacion.zonas.index': { metodo: 'GET', ruta: '/api/v1/organizacion/zonas', permiso: 'organizacion.zona.ver', idempotente: false },
    'organizacion.zonas.show': { metodo: 'GET', ruta: '/api/v1/organizacion/zonas/{zona}', permiso: 'organizacion.zona.ver', idempotente: false },
    'organizacion.zonas.store': { metodo: 'POST', ruta: '/api/v1/organizacion/zonas', permiso: 'organizacion.zona.crear', idempotente: false },
    'organizacion.zonas.update': { metodo: 'PATCH', ruta: '/api/v1/organizacion/zonas/{zona}', permiso: 'organizacion.zona.editar', idempotente: false },
    'originacion.avales.agregar': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/avales', permiso: 'originacion.aval.gestionar', idempotente: false },
    'originacion.avales.retirar': { metodo: 'DELETE', ruta: '/api/v1/originacion/avales/{aval}', permiso: 'originacion.aval.gestionar', idempotente: false },
    'originacion.comites.index': { metodo: 'GET', ruta: '/api/v1/originacion/comites', permiso: 'originacion.comite.ver', idempotente: false },
    'originacion.comites.miembros.agregar': { metodo: 'POST', ruta: '/api/v1/originacion/comites/{comite}/miembros', permiso: 'originacion.comite.gestionar', idempotente: false },
    'originacion.comites.miembros.retirar': { metodo: 'DELETE', ruta: '/api/v1/originacion/miembros-comite/{miembro}', permiso: 'originacion.comite.gestionar', idempotente: false },
    'originacion.comites.store': { metodo: 'POST', ruta: '/api/v1/originacion/comites', permiso: 'originacion.comite.gestionar', idempotente: false },
    'originacion.contratos.descargar': { metodo: 'GET', ruta: '/api/v1/originacion/contratos/{contrato}/descargar', permiso: 'originacion.contrato.descargar', idempotente: false },
    'originacion.contratos.index': { metodo: 'GET', ruta: '/api/v1/originacion/contratos', permiso: 'originacion.solicitud.ver', idempotente: false },
    'originacion.contratos.show': { metodo: 'GET', ruta: '/api/v1/originacion/contratos/{contrato}', permiso: 'originacion.solicitud.ver', idempotente: false },
    'originacion.estudio.guardar': { metodo: 'PUT', ruta: '/api/v1/originacion/solicitudes/{solicitud}/estudio', permiso: 'originacion.expediente.capturar', idempotente: false },
    'originacion.garantias.agregar': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/garantias', permiso: 'originacion.garantia.gestionar', idempotente: false },
    'originacion.garantias.retirar': { metodo: 'DELETE', ruta: '/api/v1/originacion/garantias/{garantia}', permiso: 'originacion.garantia.gestionar', idempotente: false },
    'originacion.metricas.tiempos': { metodo: 'GET', ruta: '/api/v1/originacion/metricas/tiempos-por-estado', permiso: 'originacion.metricas.ver', idempotente: false },
    'originacion.motivos_rechazo.index': { metodo: 'GET', ruta: '/api/v1/originacion/motivos-rechazo', permiso: 'originacion.motivo_rechazo.ver', idempotente: false },
    'originacion.motivos_rechazo.store': { metodo: 'POST', ruta: '/api/v1/originacion/motivos-rechazo', permiso: 'originacion.motivo_rechazo.gestionar', idempotente: false },
    'originacion.motivos_rechazo.update': { metodo: 'PATCH', ruta: '/api/v1/originacion/motivos-rechazo/{motivo}', permiso: 'originacion.motivo_rechazo.gestionar', idempotente: false },
    'originacion.parametros.guardar': { metodo: 'PUT', ruta: '/api/v1/originacion/parametros-evaluacion', permiso: 'originacion.parametros_evaluacion.gestionar', idempotente: false },
    'originacion.personas.rechazos': { metodo: 'GET', ruta: '/api/v1/originacion/personas/{persona}/rechazos', permiso: 'originacion.historial_rechazos.ver', idempotente: false },
    'originacion.plantillas.index': { metodo: 'GET', ruta: '/api/v1/originacion/plantillas-contrato', permiso: 'originacion.plantilla_contrato.ver', idempotente: false },
    'originacion.plantillas.registrar': { metodo: 'POST', ruta: '/api/v1/originacion/plantillas-contrato', permiso: 'originacion.plantilla_contrato.gestionar', idempotente: false },
    'originacion.prospectos.convertir': { metodo: 'POST', ruta: '/api/v1/originacion/prospectos/{prospecto}/convertir', permiso: 'originacion.prospecto.convertir', idempotente: false },
    'originacion.prospectos.descartar': { metodo: 'POST', ruta: '/api/v1/originacion/prospectos/{prospecto}/descartar', permiso: 'originacion.prospecto.descartar', idempotente: false },
    'originacion.prospectos.index': { metodo: 'GET', ruta: '/api/v1/originacion/prospectos', permiso: 'originacion.prospecto.ver', idempotente: false },
    'originacion.prospectos.show': { metodo: 'GET', ruta: '/api/v1/originacion/prospectos/{prospecto}', permiso: 'originacion.prospecto.ver', idempotente: false },
    'originacion.prospectos.store': { metodo: 'POST', ruta: '/api/v1/originacion/prospectos', permiso: 'originacion.prospecto.crear', idempotente: true },
    'originacion.prospectos.update': { metodo: 'PATCH', ruta: '/api/v1/originacion/prospectos/{prospecto}', permiso: 'originacion.prospecto.editar', idempotente: false },
    'originacion.reglas.index': { metodo: 'GET', ruta: '/api/v1/originacion/reglas-evaluacion', permiso: 'originacion.regla_evaluacion.ver', idempotente: false },
    'originacion.reglas.publicar': { metodo: 'POST', ruta: '/api/v1/originacion/reglas-evaluacion', permiso: 'originacion.regla_evaluacion.gestionar', idempotente: false },
    'originacion.reglas.retirar': { metodo: 'POST', ruta: '/api/v1/originacion/reglas-evaluacion/{regla}/retirar', permiso: 'originacion.regla_evaluacion.gestionar', idempotente: false },
    'originacion.sesiones.abrir': { metodo: 'POST', ruta: '/api/v1/originacion/comites/{comite}/sesiones', permiso: 'originacion.sesion_comite.gestionar', idempotente: false },
    'originacion.sesiones.cerrar': { metodo: 'POST', ruta: '/api/v1/originacion/sesiones-comite/{sesion}/cerrar', permiso: 'originacion.sesion_comite.gestionar', idempotente: false },
    'originacion.sesiones.index': { metodo: 'GET', ruta: '/api/v1/originacion/sesiones-comite', permiso: 'originacion.comite.ver', idempotente: false },
    'originacion.sesiones.show': { metodo: 'GET', ruta: '/api/v1/originacion/sesiones-comite/{sesion}', permiso: 'originacion.comite.ver', idempotente: false },
    'originacion.simulaciones.simular': { metodo: 'POST', ruta: '/api/v1/originacion/simulaciones', permiso: 'originacion.simulacion.simular', idempotente: false },
    'originacion.solicitudes.aceptar_contrapropuesta': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/aceptar_contrapropuesta', permiso: 'originacion.solicitud.responder_contrapropuesta', idempotente: false },
    'originacion.solicitudes.aprobar': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/aprobar', permiso: 'originacion.solicitud.aprobar', idempotente: true },
    'originacion.solicitudes.cancelar': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/cancelar', permiso: 'originacion.solicitud.cancelar', idempotente: false },
    'originacion.solicitudes.contraproponer': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/contraproponer', permiso: 'originacion.solicitud.contraproponer', idempotente: true },
    'originacion.solicitudes.devolver': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/devolver', permiso: 'originacion.solicitud.devolver', idempotente: false },
    'originacion.solicitudes.dictaminar': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/dictaminar', permiso: 'originacion.solicitud.dictaminar', idempotente: false },
    'originacion.solicitudes.enviar_a_comite': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/enviar_a_comite', permiso: 'originacion.solicitud.enviar_a_comite', idempotente: false },
    'originacion.solicitudes.enviar_a_revision': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/enviar_a_revision', permiso: 'originacion.solicitud.enviar_a_revision', idempotente: false },
    'originacion.solicitudes.etiquetas': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/etiquetas', permiso: 'originacion.solicitud.etiquetar', idempotente: false },
    'originacion.solicitudes.evaluar': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/evaluar', permiso: 'originacion.solicitud.evaluar', idempotente: false },
    'originacion.solicitudes.excepciones': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/excepciones', permiso: 'originacion.excepcion.autorizar', idempotente: false },
    'originacion.solicitudes.fuentes_fondeo': { metodo: 'GET', ruta: '/api/v1/originacion/solicitudes/{solicitud}/fuentes-fondeo', permiso: 'originacion.solicitud.ver', idempotente: false },
    'originacion.solicitudes.generar_contrato': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/generar_contrato', permiso: 'originacion.contrato.generar', idempotente: true },
    'originacion.solicitudes.historial': { metodo: 'GET', ruta: '/api/v1/originacion/solicitudes/{solicitud}/historial', permiso: 'originacion.solicitud.ver', idempotente: false },
    'originacion.solicitudes.index': { metodo: 'GET', ruta: '/api/v1/originacion/solicitudes', permiso: 'originacion.solicitud.ver', idempotente: false },
    'originacion.solicitudes.marcar_lista': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/marcar_lista', permiso: 'originacion.solicitud.marcar_lista', idempotente: false },
    'originacion.solicitudes.rechazar': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/rechazar', permiso: 'originacion.solicitud.rechazar', idempotente: false },
    'originacion.solicitudes.rechazar_contrapropuesta': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/rechazar_contrapropuesta', permiso: 'originacion.solicitud.responder_contrapropuesta', idempotente: false },
    'originacion.solicitudes.registrar_firma': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/registrar_firma', permiso: 'originacion.contrato.registrar_firma', idempotente: true },
    'originacion.solicitudes.registrar_investigacion': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/registrar_investigacion', permiso: 'originacion.solicitud.registrar_investigacion', idempotente: false },
    'originacion.solicitudes.show': { metodo: 'GET', ruta: '/api/v1/originacion/solicitudes/{solicitud}', permiso: 'originacion.solicitud.ver', idempotente: false },
    'originacion.solicitudes.store': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes', permiso: 'originacion.solicitud.crear', idempotente: true },
    'originacion.solicitudes.subestatus': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/subestatus', permiso: 'originacion.solicitud.etiquetar', idempotente: false },
    'originacion.solicitudes.update': { metodo: 'PATCH', ruta: '/api/v1/originacion/solicitudes/{solicitud}', permiso: 'originacion.solicitud.editar', idempotente: false },
    'originacion.solicitudes.validar_mesa': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/validar_mesa', permiso: 'originacion.solicitud.validar_mesa', idempotente: false },
    'originacion.solicitudes.verificaciones': { metodo: 'GET', ruta: '/api/v1/originacion/solicitudes/{solicitud}/verificaciones', permiso: 'originacion.solicitud.ver', idempotente: false },
    'originacion.solicitudes.votar': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/votar', permiso: 'originacion.comite.votar', idempotente: true },
    'originacion.visitas.cancelar': { metodo: 'POST', ruta: '/api/v1/originacion/visitas/{visita}/cancelar', permiso: 'originacion.visita.programar', idempotente: false },
    'originacion.visitas.programar': { metodo: 'POST', ruta: '/api/v1/originacion/solicitudes/{solicitud}/visitas', permiso: 'originacion.visita.programar', idempotente: false },
    'originacion.visitas.resultado': { metodo: 'POST', ruta: '/api/v1/originacion/visitas/{visita}/resultado', permiso: 'originacion.visita.registrar', idempotente: false },
    'pagos.aplicar': { metodo: 'POST', ruta: '/api/v1/pagos/{pago}/aplicar', permiso: 'pagos.pago.aplicar_revision', idempotente: true },
    'pagos.bancarios': { metodo: 'POST', ruta: '/api/v1/pagos/bancarios', permiso: 'pagos.pago.registrar_bancario', idempotente: true },
    'pagos.caja': { metodo: 'POST', ruta: '/api/v1/pagos/caja', permiso: 'pagos.pago.registrar_caja', idempotente: true },
    'pagos.campo': { metodo: 'POST', ruta: '/api/v1/pagos/campo', permiso: 'pagos.pago.registrar_campo', idempotente: true },
    'pagos.cliente.estado_cuenta': { metodo: 'GET', ruta: '/api/v1/pagos/cliente/creditos/{credito}/estado-cuenta', permiso: 'pagos.cliente.consultar', idempotente: false },
    'pagos.cliente.historial': { metodo: 'GET', ruta: '/api/v1/pagos/cliente/creditos/{credito}/historial', permiso: 'pagos.cliente.consultar', idempotente: false },
    'pagos.cliente.pagos': { metodo: 'GET', ruta: '/api/v1/pagos/cliente/pagos', permiso: 'pagos.cliente.consultar', idempotente: false },
    'pagos.cliente.recibo': { metodo: 'GET', ruta: '/api/v1/pagos/cliente/recibos/{recibo}', permiso: 'pagos.cliente.consultar', idempotente: false },
    'pagos.cliente.recibo_pdf': { metodo: 'GET', ruta: '/api/v1/pagos/cliente/recibos/{recibo}/pdf', permiso: 'pagos.cliente.consultar', idempotente: false },
    'pagos.comprobante': { metodo: 'GET', ruta: '/api/v1/pagos/{pago}/comprobante', permiso: 'pagos.comprobante.ver', idempotente: false },
    'pagos.estado_cuenta': { metodo: 'GET', ruta: '/api/v1/pagos/creditos/{credito}/estado-cuenta', permiso: 'pagos.estado_cuenta.generar', idempotente: false },
    'pagos.historial': { metodo: 'GET', ruta: '/api/v1/pagos/creditos/{credito}/historial', permiso: 'pagos.historial.ver', idempotente: false },
    'pagos.importaciones.confirmar': { metodo: 'POST', ruta: '/api/v1/pagos/importaciones/{importacion}/confirmar', permiso: 'pagos.importacion.confirmar', idempotente: true },
    'pagos.importaciones.show': { metodo: 'GET', ruta: '/api/v1/pagos/importaciones/{importacion}', permiso: 'pagos.importacion.ver', idempotente: false },
    'pagos.importaciones.store': { metodo: 'POST', ruta: '/api/v1/pagos/importaciones', permiso: 'pagos.importacion.crear', idempotente: false },
    'pagos.index': { metodo: 'GET', ruta: '/api/v1/pagos', permiso: 'pagos.pago.ver', idempotente: false },
    'pagos.lotes.descargar': { metodo: 'GET', ruta: '/api/v1/pagos/documentos/lotes/{lote}/descargar', permiso: 'pagos.estado_cuenta.lote', idempotente: false },
    'pagos.lotes.show': { metodo: 'GET', ruta: '/api/v1/pagos/documentos/lotes/{lote}', permiso: 'pagos.estado_cuenta.lote', idempotente: false },
    'pagos.lotes.store': { metodo: 'POST', ruta: '/api/v1/pagos/documentos/lotes', permiso: 'pagos.estado_cuenta.lote', idempotente: false },
    'pagos.medios.index': { metodo: 'GET', ruta: '/api/v1/pagos/medios', permiso: 'pagos.medio.ver', idempotente: false },
    'pagos.medios.store': { metodo: 'POST', ruta: '/api/v1/pagos/medios', permiso: 'pagos.medio.crear', idempotente: false },
    'pagos.medios.update': { metodo: 'PATCH', ruta: '/api/v1/pagos/medios/{medio}', permiso: 'pagos.medio.editar', idempotente: false },
    'pagos.recibos.pdf': { metodo: 'GET', ruta: '/api/v1/pagos/recibos/{recibo}/pdf', permiso: 'pagos.recibo.descargar', idempotente: false },
    'pagos.recibos.reimprimir': { metodo: 'POST', ruta: '/api/v1/pagos/recibos/{recibo}/reimpresiones', permiso: 'pagos.recibo.reimprimir', idempotente: false },
    'pagos.recibos.show': { metodo: 'GET', ruta: '/api/v1/pagos/recibos/{recibo}', permiso: 'pagos.recibo.ver', idempotente: false },
    'pagos.recibos.validar': { metodo: 'GET', ruta: '/api/v1/pagos/validar-recibo/{empresa}/{recibo}', permiso: null, idempotente: false },
    'pagos.reversos.autorizar': { metodo: 'POST', ruta: '/api/v1/pagos/reversos/{reverso}/autorizar', permiso: null, idempotente: true },
    'pagos.reversos.index': { metodo: 'GET', ruta: '/api/v1/pagos/reversos', permiso: 'pagos.reverso.ver', idempotente: false },
    'pagos.reversos.rechazar': { metodo: 'POST', ruta: '/api/v1/pagos/reversos/{reverso}/rechazar', permiso: 'pagos.reverso.rechazar', idempotente: true },
    'pagos.reversos.solicitar': { metodo: 'POST', ruta: '/api/v1/pagos/{pago}/reversos', permiso: 'pagos.reverso.solicitar', idempotente: true },
    'pagos.show': { metodo: 'GET', ruta: '/api/v1/pagos/{pago}', permiso: 'pagos.pago.ver', idempotente: false },
    'pagos.simular': { metodo: 'POST', ruta: '/api/v1/pagos/simular', permiso: 'pagos.pago.simular', idempotente: false },
    'personas.bloqueos.index': { metodo: 'GET', ruta: '/api/v1/personas/{persona}/bloqueos', permiso: 'personas.bloqueo.ver', idempotente: false },
    'personas.bloqueos.levantar': { metodo: 'POST', ruta: '/api/v1/bloqueos/{bloqueo}/levantar', permiso: 'personas.bloqueo.levantar', idempotente: false },
    'personas.bloqueos.store': { metodo: 'POST', ruta: '/api/v1/personas/{persona}/bloqueos', permiso: 'personas.bloqueo.crear', idempotente: false },
    'personas.bloqueos.verificar': { metodo: 'GET', ruta: '/api/v1/personas/{persona}/bloqueos/verificacion', permiso: 'personas.bloqueo.ver', idempotente: false },
    'personas.clientes.estado': { metodo: 'POST', ruta: '/api/v1/clientes/{cliente}/estado', permiso: 'personas.cliente.cambiar_estado', idempotente: false },
    'personas.clientes.index': { metodo: 'GET', ruta: '/api/v1/clientes', permiso: 'personas.cliente.buscar', idempotente: false },
    'personas.clientes.show': { metodo: 'GET', ruta: '/api/v1/clientes/{cliente}', permiso: 'personas.cliente.ver', idempotente: false },
    'personas.clientes.store': { metodo: 'POST', ruta: '/api/v1/clientes', permiso: 'personas.cliente.crear', idempotente: false },
    'personas.clientes.update': { metodo: 'PATCH', ruta: '/api/v1/clientes/{cliente}', permiso: 'personas.cliente.editar', idempotente: false },
    'personas.clientes.vista_integral': { metodo: 'GET', ruta: '/api/v1/clientes/{cliente}/vista-integral', permiso: 'personas.cliente.vista_integral', idempotente: false },
    'personas.colaboradores.baja': { metodo: 'POST', ruta: '/api/v1/colaboradores/{colaborador}/baja', permiso: 'personas.colaborador.dar_baja', idempotente: false },
    'personas.colaboradores.index': { metodo: 'GET', ruta: '/api/v1/colaboradores', permiso: 'personas.colaborador.ver', idempotente: false },
    'personas.colaboradores.reactivar': { metodo: 'POST', ruta: '/api/v1/colaboradores/{colaborador}/reactivar', permiso: 'personas.colaborador.reactivar', idempotente: false },
    'personas.colaboradores.show': { metodo: 'GET', ruta: '/api/v1/colaboradores/{colaborador}', permiso: 'personas.colaborador.ver', idempotente: false },
    'personas.colaboradores.sincronizar_people': { metodo: 'POST', ruta: '/api/v1/colaboradores/sincronizacion-people', permiso: 'personas.colaborador.sincronizar_people', idempotente: false },
    'personas.colaboradores.store': { metodo: 'POST', ruta: '/api/v1/colaboradores', permiso: 'personas.colaborador.crear', idempotente: false },
    'personas.colaboradores.update': { metodo: 'PATCH', ruta: '/api/v1/colaboradores/{colaborador}', permiso: 'personas.colaborador.editar', idempotente: false },
    'personas.consentimientos.revocar': { metodo: 'POST', ruta: '/api/v1/consentimientos/{consentimiento}/revocar', permiso: 'personas.consentimiento.revocar', idempotente: false },
    'personas.consentimientos.store': { metodo: 'POST', ruta: '/api/v1/personas/{persona}/consentimientos', permiso: 'personas.consentimiento.registrar', idempotente: false },
    'personas.contactos.store': { metodo: 'POST', ruta: '/api/v1/personas/{persona}/contactos', permiso: 'personas.contacto.gestionar', idempotente: false },
    'personas.documentos.descargar': { metodo: 'GET', ruta: '/api/v1/documentos/{documento}/descarga', permiso: 'personas.documento.ver', idempotente: false },
    'personas.documentos.index': { metodo: 'GET', ruta: '/api/v1/personas/{persona}/documentos', permiso: 'personas.documento.ver', idempotente: false },
    'personas.documentos.store': { metodo: 'POST', ruta: '/api/v1/personas/{persona}/documentos', permiso: 'personas.documento.subir', idempotente: false },
    'personas.documentos.validar': { metodo: 'POST', ruta: '/api/v1/documentos/{documento}/validacion', permiso: 'personas.documento.validar', idempotente: false },
    'personas.domicilios.store': { metodo: 'POST', ruta: '/api/v1/personas/{persona}/domicilios', permiso: 'personas.domicilio.gestionar', idempotente: false },
    'personas.fusiones.aplicar': { metodo: 'POST', ruta: '/api/v1/fusiones/{solicitud}/aplicar', permiso: null, idempotente: false },
    'personas.identificaciones.store': { metodo: 'POST', ruta: '/api/v1/personas/{persona}/identificaciones', permiso: 'personas.identificacion.gestionar', idempotente: false },
    'personas.invitaciones.emitir': { metodo: 'POST', ruta: '/api/v1/clientes/{cliente}/invitaciones', permiso: 'personas.invitacion.emitir', idempotente: false },
    'personas.invitaciones.index': { metodo: 'GET', ruta: '/api/v1/clientes/{cliente}/invitaciones', permiso: 'personas.invitacion.ver', idempotente: false },
    'personas.invitaciones.revocar': { metodo: 'POST', ruta: '/api/v1/invitaciones/{invitacion}/revocar', permiso: 'personas.invitacion.revocar', idempotente: false },
    'personas.people.sucursales': { metodo: 'GET', ruta: '/api/v1/integraciones/people/sucursales', permiso: 'personas.colaborador.sincronizar_people', idempotente: false },
    'personas.people.sucursales.mapear': { metodo: 'PUT', ruta: '/api/v1/integraciones/people/sucursales/{peopleSucursal}', permiso: 'personas.colaborador.sincronizar_people', idempotente: false },
    'personas.people.webhook': { metodo: 'POST', ruta: '/api/v1/integraciones/people/webhook/{empresa}', permiso: null, idempotente: false },
    'personas.personas.datos.index': { metodo: 'GET', ruta: '/api/v1/personas/{persona}/{tipo}', permiso: 'personas.persona.ver_datos_sensibles', idempotente: false },
    'personas.personas.duplicados': { metodo: 'GET', ruta: '/api/v1/personas/{persona}/duplicados', permiso: 'personas.persona.buscar', idempotente: false },
    'personas.personas.fusiones.solicitar': { metodo: 'POST', ruta: '/api/v1/personas/{persona}/fusiones', permiso: 'personas.persona.fusionar', idempotente: false },
    'personas.personas.index': { metodo: 'GET', ruta: '/api/v1/personas', permiso: 'personas.persona.buscar', idempotente: false },
    'personas.personas.show': { metodo: 'GET', ruta: '/api/v1/personas/{persona}', permiso: 'personas.persona.ver', idempotente: false },
    'personas.personas.store': { metodo: 'POST', ruta: '/api/v1/personas', permiso: 'personas.persona.crear', idempotente: false },
    'personas.personas.update': { metodo: 'PATCH', ruta: '/api/v1/personas/{persona}', permiso: 'personas.persona.editar', idempotente: false },
    'personas.puestos.index': { metodo: 'GET', ruta: '/api/v1/puestos', permiso: 'personas.puesto.ver', idempotente: false },
    'personas.puestos.store': { metodo: 'POST', ruta: '/api/v1/puestos', permiso: 'personas.puesto.gestionar', idempotente: false },
    'personas.puestos.update': { metodo: 'PATCH', ruta: '/api/v1/puestos/{puesto}', permiso: 'personas.puesto.gestionar', idempotente: false },
    'personas.referencias.store': { metodo: 'POST', ruta: '/api/v1/personas/{persona}/referencias', permiso: 'personas.referencia.gestionar', idempotente: false },
    'personas.registro_cliente.completar': { metodo: 'POST', ruta: '/api/v1/registro-cliente/completar', permiso: null, idempotente: false },
    'personas.registro_cliente.validar': { metodo: 'POST', ruta: '/api/v1/registro-cliente/validar', permiso: null, idempotente: false },
    'personas.relaciones.cerrar': { metodo: 'POST', ruta: '/api/v1/relaciones/{relacion}/cerrar', permiso: 'personas.relacion.gestionar', idempotente: false },
    'personas.relaciones.store': { metodo: 'POST', ruta: '/api/v1/personas/{persona}/relaciones', permiso: 'personas.relacion.gestionar', idempotente: false },
    'productos.calendarios.index': { metodo: 'GET', ruta: '/api/v1/calendarios-operativos', permiso: 'productos.calendario.ver', idempotente: false },
    'productos.calendarios.show': { metodo: 'GET', ruta: '/api/v1/calendarios-operativos/{calendario}', permiso: 'productos.calendario.ver', idempotente: false },
    'productos.calendarios.store': { metodo: 'POST', ruta: '/api/v1/calendarios-operativos', permiso: null, idempotente: false },
    'productos.calendarios.update': { metodo: 'PATCH', ruta: '/api/v1/calendarios-operativos/{calendario}', permiso: null, idempotente: false },
    'productos.cargos.destroy': { metodo: 'DELETE', ruta: '/api/v1/cargos-producto/{cargo}', permiso: 'productos.version.editar_borrador', idempotente: false },
    'productos.cargos.index': { metodo: 'GET', ruta: '/api/v1/versiones-producto/{version}/cargos', permiso: 'productos.version.ver', idempotente: false },
    'productos.cargos.store': { metodo: 'POST', ruta: '/api/v1/versiones-producto/{version}/cargos', permiso: null, idempotente: false },
    'productos.cargos.update': { metodo: 'PATCH', ruta: '/api/v1/cargos-producto/{cargo}', permiso: null, idempotente: false },
    'productos.dias_inhabiles.destroy': { metodo: 'DELETE', ruta: '/api/v1/dias-inhabiles/{dia}', permiso: 'productos.calendario.gestionar', idempotente: false },
    'productos.dias_inhabiles.index': { metodo: 'GET', ruta: '/api/v1/calendarios-operativos/{calendario}/dias-inhabiles', permiso: 'productos.calendario.ver', idempotente: false },
    'productos.dias_inhabiles.store': { metodo: 'POST', ruta: '/api/v1/calendarios-operativos/{calendario}/dias-inhabiles', permiso: null, idempotente: false },
    'productos.index': { metodo: 'GET', ruta: '/api/v1/productos', permiso: 'productos.producto.ver', idempotente: false },
    'productos.reactivar': { metodo: 'POST', ruta: '/api/v1/productos/{producto}/reactivar', permiso: 'productos.producto.reactivar', idempotente: false },
    'productos.reglas_tasa.destroy': { metodo: 'DELETE', ruta: '/api/v1/reglas-tasa/{regla}', permiso: 'productos.version.editar_borrador', idempotente: false },
    'productos.reglas_tasa.index': { metodo: 'GET', ruta: '/api/v1/versiones-producto/{version}/reglas-tasa', permiso: 'productos.version.ver', idempotente: false },
    'productos.reglas_tasa.store': { metodo: 'POST', ruta: '/api/v1/versiones-producto/{version}/reglas-tasa', permiso: null, idempotente: false },
    'productos.reglas_tasa.update': { metodo: 'PATCH', ruta: '/api/v1/reglas-tasa/{regla}', permiso: null, idempotente: false },
    'productos.retirar': { metodo: 'POST', ruta: '/api/v1/productos/{producto}/retirar', permiso: 'productos.producto.retirar', idempotente: false },
    'productos.seguros.destroy': { metodo: 'DELETE', ruta: '/api/v1/seguros-producto/{seguro}', permiso: 'productos.version.editar_borrador', idempotente: false },
    'productos.seguros.index': { metodo: 'GET', ruta: '/api/v1/versiones-producto/{version}/seguros', permiso: 'productos.version.ver', idempotente: false },
    'productos.seguros.store': { metodo: 'POST', ruta: '/api/v1/versiones-producto/{version}/seguros', permiso: null, idempotente: false },
    'productos.seguros.update': { metodo: 'PATCH', ruta: '/api/v1/seguros-producto/{seguro}', permiso: null, idempotente: false },
    'productos.show': { metodo: 'GET', ruta: '/api/v1/productos/{producto}', permiso: 'productos.producto.ver', idempotente: false },
    'productos.simular': { metodo: 'POST', ruta: '/api/v1/productos/{producto}/simular', permiso: null, idempotente: false },
    'productos.store': { metodo: 'POST', ruta: '/api/v1/productos', permiso: null, idempotente: false },
    'productos.suspender': { metodo: 'POST', ruta: '/api/v1/productos/{producto}/suspender', permiso: 'productos.producto.suspender', idempotente: false },
    'productos.update': { metodo: 'PATCH', ruta: '/api/v1/productos/{producto}', permiso: null, idempotente: false },
    'productos.versiones.clonar': { metodo: 'POST', ruta: '/api/v1/versiones-producto/{version}/clonar', permiso: 'productos.version.clonar', idempotente: false },
    'productos.versiones.destroy': { metodo: 'DELETE', ruta: '/api/v1/versiones-producto/{version}', permiso: 'productos.version.eliminar_borrador', idempotente: false },
    'productos.versiones.exportar': { metodo: 'GET', ruta: '/api/v1/versiones-producto/{version}/exportar', permiso: 'productos.producto.exportar', idempotente: false },
    'productos.versiones.index': { metodo: 'GET', ruta: '/api/v1/productos/{producto}/versiones', permiso: 'productos.version.ver', idempotente: false },
    'productos.versiones.publicar': { metodo: 'POST', ruta: '/api/v1/versiones-producto/{version}/publicar', permiso: 'productos.version.publicar', idempotente: false },
    'productos.versiones.retirar': { metodo: 'POST', ruta: '/api/v1/versiones-producto/{version}/retirar', permiso: 'productos.version.retirar', idempotente: false },
    'productos.versiones.show': { metodo: 'GET', ruta: '/api/v1/versiones-producto/{version}', permiso: 'productos.version.ver', idempotente: false },
    'productos.versiones.solicitar_publicacion': { metodo: 'POST', ruta: '/api/v1/versiones-producto/{version}/solicitar-publicacion', permiso: 'productos.version.solicitar_publicacion', idempotente: false },
    'productos.versiones.store': { metodo: 'POST', ruta: '/api/v1/productos/{producto}/versiones', permiso: 'productos.version.crear_borrador', idempotente: false },
    'productos.versiones.update': { metodo: 'PATCH', ruta: '/api/v1/versiones-producto/{version}', permiso: null, idempotente: false },
    'productos.versiones.validar': { metodo: 'POST', ruta: '/api/v1/versiones-producto/{version}/validar', permiso: 'productos.version.validar', idempotente: false },
    'reestructuras.creditos.arbol': { metodo: 'GET', ruta: '/api/v1/reestructuras/creditos/{credito}/arbol', permiso: 'reestructuras.relacion.ver', idempotente: false },
    'reestructuras.creditos.registros': { metodo: 'GET', ruta: '/api/v1/reestructuras/creditos/{credito}/registros', permiso: 'reestructuras.registro.ver', idempotente: false },
    'reestructuras.politica.show': { metodo: 'GET', ruta: '/api/v1/reestructuras/politica', permiso: 'reestructuras.politica.ver', idempotente: false },
    'reestructuras.politica.update': { metodo: 'PUT', ruta: '/api/v1/reestructuras/politica', permiso: null, idempotente: false },
    'reestructuras.recuperacion': { metodo: 'GET', ruta: '/api/v1/reestructuras/recuperacion-castigada', permiso: 'reestructuras.recuperacion.ver', idempotente: false },
    'reestructuras.solicitudes.aplicar': { metodo: 'POST', ruta: '/api/v1/reestructuras/solicitudes/{solicitud}/aplicar', permiso: 'reestructuras.solicitud.aplicar', idempotente: true },
    'reestructuras.solicitudes.autorizar': { metodo: 'POST', ruta: '/api/v1/reestructuras/solicitudes/{solicitud}/autorizar', permiso: null, idempotente: false },
    'reestructuras.solicitudes.cancelar': { metodo: 'POST', ruta: '/api/v1/reestructuras/solicitudes/{solicitud}/cancelar', permiso: null, idempotente: false },
    'reestructuras.solicitudes.convenio': { metodo: 'POST', ruta: '/api/v1/reestructuras/solicitudes/{solicitud}/convenio', permiso: 'reestructuras.convenio.generar', idempotente: false },
    'reestructuras.solicitudes.enviar': { metodo: 'POST', ruta: '/api/v1/reestructuras/solicitudes/{solicitud}/enviar-autorizacion', permiso: null, idempotente: false },
    'reestructuras.solicitudes.index': { metodo: 'GET', ruta: '/api/v1/reestructuras/solicitudes', permiso: 'reestructuras.solicitud.ver', idempotente: false },
    'reestructuras.solicitudes.liquidacion': { metodo: 'GET', ruta: '/api/v1/reestructuras/solicitudes/{solicitud}/liquidacion', permiso: 'reestructuras.liquidacion.cotizar', idempotente: false },
    'reestructuras.solicitudes.rechazar': { metodo: 'POST', ruta: '/api/v1/reestructuras/solicitudes/{solicitud}/rechazar', permiso: null, idempotente: false },
    'reestructuras.solicitudes.show': { metodo: 'GET', ruta: '/api/v1/reestructuras/solicitudes/{solicitud}', permiso: 'reestructuras.solicitud.ver', idempotente: false },
    'reestructuras.solicitudes.simulacion_pdf': { metodo: 'POST', ruta: '/api/v1/reestructuras/solicitudes/{solicitud}/simulaciones/{simulacion}/pdf', permiso: 'reestructuras.simulacion.imprimir', idempotente: false },
    'reestructuras.solicitudes.simulaciones': { metodo: 'GET', ruta: '/api/v1/reestructuras/solicitudes/{solicitud}/simulaciones', permiso: 'reestructuras.solicitud.ver', idempotente: false },
    'reestructuras.solicitudes.simular': { metodo: 'POST', ruta: '/api/v1/reestructuras/solicitudes/{solicitud}/simular', permiso: null, idempotente: false },
    'reestructuras.solicitudes.store': { metodo: 'POST', ruta: '/api/v1/reestructuras/solicitudes', permiso: null, idempotente: true },
    'reportes.calendarios.cerrar_periodo': { metodo: 'POST', ruta: '/api/v1/reportes/calendarios/{calendario}/periodos/{clave}/cerrar', permiso: 'reportes.periodo.cerrar', idempotente: false },
    'reportes.calendarios.generar': { metodo: 'POST', ruta: '/api/v1/reportes/calendarios/{calendario}/generar', permiso: 'reportes.calendario.gestionar', idempotente: false },
    'reportes.calendarios.index': { metodo: 'GET', ruta: '/api/v1/reportes/calendarios', permiso: 'reportes.calendario.ver', idempotente: false },
    'reportes.calendarios.periodos': { metodo: 'GET', ruta: '/api/v1/reportes/calendarios/{calendario}/periodos', permiso: 'reportes.calendario.ver', idempotente: false },
    'reportes.calendarios.store': { metodo: 'POST', ruta: '/api/v1/reportes/calendarios', permiso: 'reportes.calendario.gestionar', idempotente: false },
    'reportes.calendarios.update': { metodo: 'PATCH', ruta: '/api/v1/reportes/calendarios/{calendario}', permiso: 'reportes.calendario.gestionar', idempotente: false },
    'reportes.calendarios.vista_previa': { metodo: 'POST', ruta: '/api/v1/reportes/calendarios/vista-previa', permiso: 'reportes.calendario.ver', idempotente: false },
    'reportes.cortes.agregados': { metodo: 'GET', ruta: '/api/v1/reportes/cortes/{corte}/agregados', permiso: 'reportes.snapshot.ver', idempotente: false },
    'reportes.cortes.cerrar': { metodo: 'POST', ruta: '/api/v1/reportes/cortes/cerrar', permiso: 'reportes.corte.cerrar', idempotente: true },
    'reportes.cortes.index': { metodo: 'GET', ruta: '/api/v1/reportes/cortes', permiso: 'reportes.corte.ver', idempotente: false },
    'reportes.cortes.show': { metodo: 'GET', ruta: '/api/v1/reportes/cortes/{corte}', permiso: 'reportes.corte.ver', idempotente: false },
    'reportes.descargas.archivo': { metodo: 'GET', ruta: '/api/v1/reportes/descargas/{solicitud}', permiso: 'reportes.solicitud.descargar', idempotente: false },
    'reportes.equivalencias.index': { metodo: 'GET', ruta: '/api/v1/reportes/equivalencias', permiso: 'reportes.equivalencia.ver', idempotente: false },
    'reportes.equivalencias.store': { metodo: 'POST', ruta: '/api/v1/reportes/equivalencias', permiso: 'reportes.equivalencia.gestionar', idempotente: false },
    'reportes.equivalencias.update': { metodo: 'PATCH', ruta: '/api/v1/reportes/equivalencias/{equivalencia}', permiso: 'reportes.equivalencia.gestionar', idempotente: false },
    'reportes.kpi.index': { metodo: 'GET', ruta: '/api/v1/reportes/kpi', permiso: 'reportes.kpi.ver', idempotente: false },
    'reportes.kpi.instalar_base': { metodo: 'POST', ruta: '/api/v1/reportes/kpi/instalar-base', permiso: 'reportes.kpi.publicar', idempotente: false },
    'reportes.kpi.publicar': { metodo: 'POST', ruta: '/api/v1/reportes/kpi/{kpi}/publicar', permiso: 'reportes.kpi.publicar', idempotente: false },
    'reportes.kpi.retirar': { metodo: 'POST', ruta: '/api/v1/reportes/kpi/{kpi}/retirar', permiso: 'reportes.kpi.publicar', idempotente: false },
    'reportes.kpi.show': { metodo: 'GET', ruta: '/api/v1/reportes/kpi/{kpi}', permiso: 'reportes.kpi.ver', idempotente: false },
    'reportes.kpi.store': { metodo: 'POST', ruta: '/api/v1/reportes/kpi', permiso: 'reportes.kpi.gestionar', idempotente: false },
    'reportes.kpi.update': { metodo: 'PATCH', ruta: '/api/v1/reportes/kpi/{kpi}', permiso: 'reportes.kpi.gestionar', idempotente: false },
    'reportes.solicitudes.cancelar': { metodo: 'POST', ruta: '/api/v1/reportes/solicitudes/{solicitud}/cancelar', permiso: 'reportes.solicitud.cancelar', idempotente: false },
    'reportes.solicitudes.enlace': { metodo: 'POST', ruta: '/api/v1/reportes/solicitudes/{solicitud}/enlace', permiso: 'reportes.solicitud.descargar', idempotente: false },
    'reportes.solicitudes.index': { metodo: 'GET', ruta: '/api/v1/reportes/solicitudes', permiso: 'reportes.solicitud.ver_propias', idempotente: false },
    'reportes.solicitudes.progreso': { metodo: 'GET', ruta: '/api/v1/reportes/solicitudes/{solicitud}/progreso', permiso: 'reportes.solicitud.ver_propias', idempotente: false },
    'reportes.solicitudes.show': { metodo: 'GET', ruta: '/api/v1/reportes/solicitudes/{solicitud}', permiso: 'reportes.solicitud.ver_propias', idempotente: false },
    'reportes.solicitudes.store': { metodo: 'POST', ruta: '/api/v1/reportes/solicitudes', permiso: null, idempotente: false },
    'reportes.tablero': { metodo: 'GET', ruta: '/api/v1/reportes/tablero', permiso: null, idempotente: false },
    'reportes.tipos.index': { metodo: 'GET', ruta: '/api/v1/reportes/tipos', permiso: null, idempotente: false },
    'reportes.tipos.show': { metodo: 'GET', ruta: '/api/v1/reportes/tipos/{tipo}', permiso: null, idempotente: false },
    'reportes.vistas.index': { metodo: 'GET', ruta: '/api/v1/reportes/vistas', permiso: 'reportes.vista.ver', idempotente: false },
    'reportes.vistas.show': { metodo: 'GET', ruta: '/api/v1/reportes/vistas/{vista}', permiso: 'reportes.vista.ver', idempotente: false },
    'reportes.vistas.store': { metodo: 'POST', ruta: '/api/v1/reportes/vistas', permiso: 'reportes.vista.gestionar_compartidas', idempotente: false },
    'reportes.vistas.update': { metodo: 'PATCH', ruta: '/api/v1/reportes/vistas/{vista}', permiso: 'reportes.vista.gestionar_compartidas', idempotente: false },
    'revisiones.casos.asignar': { metodo: 'POST', ruta: '/api/v1/revisiones/casos/{caso}/asignar', permiso: null, idempotente: false },
    'revisiones.casos.descartar': { metodo: 'POST', ruta: '/api/v1/revisiones/casos/{caso}/descartar', permiso: 'revisiones.caso.resolver', idempotente: true },
    'revisiones.casos.index': { metodo: 'GET', ruta: '/api/v1/revisiones/casos', permiso: null, idempotente: false },
    'revisiones.casos.resolver': { metodo: 'POST', ruta: '/api/v1/revisiones/casos/{caso}/resolver', permiso: 'revisiones.caso.resolver', idempotente: true },
    'revisiones.casos.show': { metodo: 'GET', ruta: '/api/v1/revisiones/casos/{caso}', permiso: null, idempotente: false },
    'revisiones.casos.tomar': { metodo: 'POST', ruta: '/api/v1/revisiones/casos/{caso}/tomar', permiso: 'revisiones.caso.tomar', idempotente: false },
    'revisiones.conciliar': { metodo: 'POST', ruta: '/api/v1/revisiones/conciliar', permiso: 'revisiones.indice.conciliar', idempotente: false },
    'revisiones.exportar': { metodo: 'GET', ruta: '/api/v1/revisiones/exportar', permiso: 'revisiones.bandeja.exportar', idempotente: false },
    'revisiones.metricas': { metodo: 'GET', ruta: '/api/v1/revisiones/metricas', permiso: 'revisiones.metricas.ver', idempotente: false },
    'revisiones.tipos.index': { metodo: 'GET', ruta: '/api/v1/revisiones/tipos', permiso: 'revisiones.sla.ver', idempotente: false },
    'revisiones.tipos.sla': { metodo: 'PUT', ruta: '/api/v1/revisiones/tipos/{tipo}/sla', permiso: 'revisiones.sla.editar', idempotente: false },
    'riesgos.alertas.atender': { metodo: 'POST', ruta: '/api/v1/riesgos/alertas/{alerta}/atender', permiso: 'riesgos.alerta.atender', idempotente: false },
    'riesgos.alertas.index': { metodo: 'GET', ruta: '/api/v1/riesgos/alertas', permiso: 'riesgos.alerta.ver', idempotente: false },
    'riesgos.coincidencias.index': { metodo: 'GET', ruta: '/api/v1/riesgos/coincidencias', permiso: 'riesgos.coincidencia.ver', idempotente: false },
    'riesgos.coincidencias.revisar': { metodo: 'POST', ruta: '/api/v1/riesgos/coincidencias/{coincidencia}/revisar', permiso: 'riesgos.coincidencia.revisar', idempotente: false },
    'riesgos.coincidencias.show': { metodo: 'GET', ruta: '/api/v1/riesgos/coincidencias/{coincidencia}', permiso: 'riesgos.coincidencia.ver', idempotente: false },
    'riesgos.configuraciones.index': { metodo: 'GET', ruta: '/api/v1/riesgos/configuraciones-buro', permiso: 'riesgos.proveedor.ver', idempotente: false },
    'riesgos.configuraciones.show': { metodo: 'GET', ruta: '/api/v1/riesgos/configuraciones-buro/{configuracion}', permiso: 'riesgos.proveedor.ver', idempotente: false },
    'riesgos.configuraciones.store': { metodo: 'POST', ruta: '/api/v1/riesgos/configuraciones-buro', permiso: 'riesgos.proveedor.configurar', idempotente: false },
    'riesgos.configuraciones.update': { metodo: 'PATCH', ruta: '/api/v1/riesgos/configuraciones-buro/{configuracion}', permiso: 'riesgos.proveedor.configurar', idempotente: false },
    'riesgos.consultas.index': { metodo: 'GET', ruta: '/api/v1/riesgos/consultas-buro', permiso: 'riesgos.consulta.ver', idempotente: false },
    'riesgos.consultas.reporte': { metodo: 'GET', ruta: '/api/v1/riesgos/consultas-buro/{consulta}/reporte', permiso: 'riesgos.consulta.descargar_reporte', idempotente: false },
    'riesgos.consultas.show': { metodo: 'GET', ruta: '/api/v1/riesgos/consultas-buro/{consulta}', permiso: 'riesgos.consulta.ver', idempotente: false },
    'riesgos.consultas.store': { metodo: 'POST', ruta: '/api/v1/riesgos/consultas-buro', permiso: 'riesgos.consulta.solicitar', idempotente: true },
    'riesgos.evaluaciones.show': { metodo: 'GET', ruta: '/api/v1/riesgos/evaluaciones/{evaluacion}', permiso: 'riesgos.evaluacion.ver', idempotente: false },
    'riesgos.evaluaciones.store': { metodo: 'POST', ruta: '/api/v1/riesgos/evaluaciones', permiso: 'riesgos.evaluacion.ejecutar', idempotente: false },
    'riesgos.listas.cribar_persona': { metodo: 'POST', ruta: '/api/v1/riesgos/personas/{persona}/cribado', permiso: 'riesgos.lista.cribar', idempotente: false },
    'riesgos.listas.index': { metodo: 'GET', ruta: '/api/v1/riesgos/listas-control', permiso: 'riesgos.lista.ver', idempotente: false },
    'riesgos.listas.show': { metodo: 'GET', ruta: '/api/v1/riesgos/listas-control/{lista}', permiso: 'riesgos.lista.ver', idempotente: false },
    'riesgos.listas.store': { metodo: 'POST', ruta: '/api/v1/riesgos/listas-control', permiso: 'riesgos.lista.importar', idempotente: false },
    'riesgos.politicas.index': { metodo: 'GET', ruta: '/api/v1/riesgos/politicas', permiso: 'riesgos.politica.ver', idempotente: false },
    'riesgos.politicas.nueva_version': { metodo: 'POST', ruta: '/api/v1/riesgos/politicas/{politica}/nueva-version', permiso: 'riesgos.politica.crear', idempotente: false },
    'riesgos.politicas.publicar': { metodo: 'POST', ruta: '/api/v1/riesgos/politicas/{politica}/publicar', permiso: 'riesgos.politica.publicar', idempotente: false },
    'riesgos.politicas.retirar': { metodo: 'POST', ruta: '/api/v1/riesgos/politicas/{politica}/retirar', permiso: 'riesgos.politica.retirar', idempotente: false },
    'riesgos.politicas.show': { metodo: 'GET', ruta: '/api/v1/riesgos/politicas/{politica}', permiso: 'riesgos.politica.ver', idempotente: false },
    'riesgos.politicas.store': { metodo: 'POST', ruta: '/api/v1/riesgos/politicas', permiso: 'riesgos.politica.crear', idempotente: false },
    'riesgos.politicas.update': { metodo: 'PATCH', ruta: '/api/v1/riesgos/politicas/{politica}', permiso: 'riesgos.politica.editar', idempotente: false },
    'riesgos.proveedores.index': { metodo: 'GET', ruta: '/api/v1/riesgos/proveedores-buro', permiso: 'riesgos.proveedor.ver', idempotente: false },
    'rutas.alertas.atender': { metodo: 'POST', ruta: '/api/v1/rutas/alertas/{alerta}/atender', permiso: 'rutas.alerta.gestionar', idempotente: false },
    'rutas.alertas.index': { metodo: 'GET', ruta: '/api/v1/rutas/alertas', permiso: 'rutas.alerta.ver', idempotente: false },
    'rutas.alertas.show': { metodo: 'GET', ruta: '/api/v1/rutas/alertas/{alerta}', permiso: 'rutas.jornada.ver_propia', idempotente: false },
    'rutas.cobertura': { metodo: 'GET', ruta: '/api/v1/rutas/{ruta}/cobertura', permiso: 'rutas.ruta.ver_cobertura', idempotente: false },
    'rutas.coberturas.autorizar': { metodo: 'POST', ruta: '/api/v1/rutas/coberturas/{cobertura}/autorizar', permiso: 'rutas.cobertura.autorizar', idempotente: false },
    'rutas.coberturas.finalizar': { metodo: 'POST', ruta: '/api/v1/rutas/coberturas/{cobertura}/finalizar', permiso: 'rutas.cobertura.finalizar', idempotente: false },
    'rutas.coberturas.index': { metodo: 'GET', ruta: '/api/v1/rutas/coberturas', permiso: 'rutas.cobertura.ver', idempotente: false },
    'rutas.coberturas.show': { metodo: 'GET', ruta: '/api/v1/rutas/coberturas/{cobertura}', permiso: 'rutas.cobertura.ver', idempotente: false },
    'rutas.coberturas.store': { metodo: 'POST', ruta: '/api/v1/rutas/coberturas', permiso: 'rutas.cobertura.crear', idempotente: false },
    'rutas.colaboradores.historial-rutas': { metodo: 'GET', ruta: '/api/v1/rutas/colaboradores/historial-rutas', permiso: 'rutas.ruta.ver_propia', idempotente: false },
    'rutas.evidencias.url': { metodo: 'GET', ruta: '/api/v1/rutas/evidencias/{evidencia}/url', permiso: 'rutas.evidencia.subir', idempotente: false },
    'rutas.gestor-vigente': { metodo: 'GET', ruta: '/api/v1/rutas/{ruta}/gestor-vigente', permiso: 'rutas.ruta.ver', idempotente: false },
    'rutas.gestores': { metodo: 'POST', ruta: '/api/v1/rutas/{ruta}/gestores', permiso: 'rutas.ruta.asignar', idempotente: false },
    'rutas.historial': { metodo: 'GET', ruta: '/api/v1/rutas/{ruta}/historial', permiso: 'rutas.ruta.ver', idempotente: false },
    'rutas.index': { metodo: 'GET', ruta: '/api/v1/rutas', permiso: 'rutas.ruta.ver', idempotente: false },
    'rutas.jornadas.actual': { metodo: 'GET', ruta: '/api/v1/rutas/jornadas/actual', permiso: 'rutas.jornada.ver_propia', idempotente: false },
    'rutas.jornadas.cerrar': { metodo: 'POST', ruta: '/api/v1/rutas/jornadas/{jornada}/cerrar', permiso: 'rutas.jornada.cerrar', idempotente: false },
    'rutas.jornadas.en-vivo': { metodo: 'GET', ruta: '/api/v1/rutas/jornadas/en-vivo', permiso: 'rutas.ubicacion.ver_equipo', idempotente: false },
    'rutas.jornadas.index': { metodo: 'GET', ruta: '/api/v1/rutas/jornadas', permiso: 'rutas.jornada.ver', idempotente: false },
    'rutas.jornadas.iniciar': { metodo: 'POST', ruta: '/api/v1/rutas/jornadas', permiso: 'rutas.jornada.iniciar', idempotente: false },
    'rutas.jornadas.puntos': { metodo: 'POST', ruta: '/api/v1/rutas/jornadas/{jornada}/puntos', permiso: 'rutas.rastreo.registrar', idempotente: true },
    'rutas.jornadas.recorrido': { metodo: 'GET', ruta: '/api/v1/rutas/jornadas/{jornada}/recorrido', permiso: 'rutas.jornada.ver_propia', idempotente: false },
    'rutas.jornadas.show': { metodo: 'GET', ruta: '/api/v1/rutas/jornadas/{jornada}', permiso: 'rutas.jornada.ver_propia', idempotente: false },
    'rutas.mias': { metodo: 'GET', ruta: '/api/v1/rutas/mias', permiso: 'rutas.ruta.ver_propia', idempotente: false },
    'rutas.puntos': { metodo: 'PUT', ruta: '/api/v1/rutas/{ruta}/puntos', permiso: 'rutas.ruta.editar', idempotente: false },
    'rutas.rastreo.aviso': { metodo: 'GET', ruta: '/api/v1/rutas/rastreo/aviso', permiso: 'rutas.rastreo.registrar', idempotente: false },
    'rutas.rastreo.aviso.aceptar': { metodo: 'POST', ruta: '/api/v1/rutas/rastreo/aviso/aceptar', permiso: 'rutas.rastreo.registrar', idempotente: false },
    'rutas.rastreo.avisos.publicar': { metodo: 'POST', ruta: '/api/v1/rutas/rastreo/avisos', permiso: 'rutas.aviso_rastreo.publicar', idempotente: false },
    'rutas.rastreo.estado': { metodo: 'GET', ruta: '/api/v1/rutas/rastreo/estado', permiso: 'rutas.rastreo.registrar', idempotente: false },
    'rutas.rotaciones.autorizar': { metodo: 'POST', ruta: '/api/v1/rutas/rotaciones/{plan}/autorizar', permiso: 'rutas.rotacion.autorizar', idempotente: false },
    'rutas.rotaciones.cancelar': { metodo: 'POST', ruta: '/api/v1/rutas/rotaciones/{plan}/cancelar', permiso: 'rutas.rotacion.crear', idempotente: false },
    'rutas.rotaciones.ejecutar': { metodo: 'POST', ruta: '/api/v1/rutas/rotaciones/{plan}/ejecutar', permiso: 'rutas.rotacion.ejecutar', idempotente: true },
    'rutas.rotaciones.index': { metodo: 'GET', ruta: '/api/v1/rutas/rotaciones', permiso: 'rutas.rotacion.ver', idempotente: false },
    'rutas.rotaciones.progreso': { metodo: 'GET', ruta: '/api/v1/rutas/rotaciones/{plan}/progreso', permiso: 'rutas.rotacion.ver', idempotente: false },
    'rutas.rotaciones.show': { metodo: 'GET', ruta: '/api/v1/rutas/rotaciones/{plan}', permiso: 'rutas.rotacion.ver', idempotente: false },
    'rutas.rotaciones.store': { metodo: 'POST', ruta: '/api/v1/rutas/rotaciones', permiso: 'rutas.rotacion.crear', idempotente: false },
    'rutas.rotaciones.validar': { metodo: 'POST', ruta: '/api/v1/rutas/rotaciones/{plan}/validar', permiso: 'rutas.rotacion.validar', idempotente: false },
    'rutas.show': { metodo: 'GET', ruta: '/api/v1/rutas/{ruta}', permiso: 'rutas.ruta.ver_propia', idempotente: false },
    'rutas.store': { metodo: 'POST', ruta: '/api/v1/rutas', permiso: 'rutas.ruta.crear', idempotente: false },
    'rutas.update': { metodo: 'PATCH', ruta: '/api/v1/rutas/{ruta}', permiso: 'rutas.ruta.desactivar', idempotente: false },
    'rutas.visitas.evidencias': { metodo: 'POST', ruta: '/api/v1/rutas/visitas/{visita}/evidencias', permiso: 'rutas.evidencia.subir', idempotente: false },
    'rutas.visitas.index': { metodo: 'GET', ruta: '/api/v1/rutas/visitas', permiso: 'rutas.visita.ver', idempotente: false },
    'rutas.visitas.planear': { metodo: 'POST', ruta: '/api/v1/rutas/visitas/planeadas', permiso: 'rutas.visita.planear', idempotente: false },
    'rutas.visitas.show': { metodo: 'GET', ruta: '/api/v1/rutas/visitas/{visita}', permiso: 'rutas.visita.registrar', idempotente: false },
    'rutas.visitas.store': { metodo: 'POST', ruta: '/api/v1/rutas/visitas', permiso: 'rutas.visita.registrar', idempotente: false },
    'salud': { metodo: 'GET', ruta: '/api/v1/salud', permiso: null, idempotente: false },
    'seguridad.asignaciones.crear': { metodo: 'POST', ruta: '/api/v1/seguridad/asignaciones', permiso: null, idempotente: false },
    'seguridad.asignaciones.editar': { metodo: 'PATCH', ruta: '/api/v1/seguridad/asignaciones/{asignacion}', permiso: 'seguridad.asignacion.editar', idempotente: false },
    'seguridad.asignaciones.listar': { metodo: 'GET', ruta: '/api/v1/seguridad/asignaciones', permiso: 'seguridad.asignacion.ver', idempotente: false },
    'seguridad.asignaciones.revocar': { metodo: 'DELETE', ruta: '/api/v1/seguridad/asignaciones/{asignacion}', permiso: 'seguridad.asignacion.revocar', idempotente: false },
    'seguridad.delegaciones.crear': { metodo: 'POST', ruta: '/api/v1/seguridad/delegaciones', permiso: null, idempotente: false },
    'seguridad.delegaciones.listar': { metodo: 'GET', ruta: '/api/v1/seguridad/delegaciones', permiso: 'seguridad.delegacion.ver', idempotente: false },
    'seguridad.delegaciones.revocar': { metodo: 'DELETE', ruta: '/api/v1/seguridad/delegaciones/{delegacion}', permiso: null, idempotente: false },
    'seguridad.limites.crear': { metodo: 'POST', ruta: '/api/v1/seguridad/limites', permiso: 'seguridad.limite.crear', idempotente: false },
    'seguridad.limites.editar': { metodo: 'PUT', ruta: '/api/v1/seguridad/limites/{limite}', permiso: 'seguridad.limite.editar', idempotente: false },
    'seguridad.limites.eliminar': { metodo: 'DELETE', ruta: '/api/v1/seguridad/limites/{limite}', permiso: 'seguridad.limite.eliminar', idempotente: false },
    'seguridad.limites.listar': { metodo: 'GET', ruta: '/api/v1/seguridad/limites', permiso: 'seguridad.limite.ver', idempotente: false },
    'seguridad.permisos.listar': { metodo: 'GET', ruta: '/api/v1/seguridad/permisos', permiso: 'seguridad.permiso.ver', idempotente: false },
    'seguridad.roles.crear': { metodo: 'POST', ruta: '/api/v1/seguridad/roles', permiso: null, idempotente: false },
    'seguridad.roles.editar': { metodo: 'PUT', ruta: '/api/v1/seguridad/roles/{rol}', permiso: null, idempotente: false },
    'seguridad.roles.eliminar': { metodo: 'DELETE', ruta: '/api/v1/seguridad/roles/{rol}', permiso: null, idempotente: false },
    'seguridad.roles.listar': { metodo: 'GET', ruta: '/api/v1/seguridad/roles', permiso: 'seguridad.rol.ver', idempotente: false },
    'seguridad.roles.mostrar': { metodo: 'GET', ruta: '/api/v1/seguridad/roles/{rol}', permiso: 'seguridad.rol.ver', idempotente: false },
    'seguridad.sesiones.cerrar': { metodo: 'POST', ruta: '/api/v1/seguridad/sesiones/{sesion}/cerrar', permiso: 'seguridad.sesion.cerrar_propias', idempotente: false },
    'seguridad.sesiones.cerrar_todas': { metodo: 'POST', ruta: '/api/v1/seguridad/sesiones/cerrar-todas', permiso: 'seguridad.sesion.cerrar_propias', idempotente: false },
    'seguridad.sesiones.eliminar': { metodo: 'DELETE', ruta: '/api/v1/seguridad/sesiones/{sesion}', permiso: 'seguridad.sesion.eliminar_propias', idempotente: false },
    'seguridad.sesiones.eliminar_cerradas': { metodo: 'DELETE', ruta: '/api/v1/seguridad/sesiones', permiso: 'seguridad.sesion.eliminar_propias', idempotente: false },
    'seguridad.sesiones.listar': { metodo: 'GET', ruta: '/api/v1/seguridad/sesiones', permiso: 'seguridad.sesion.ver_propias', idempotente: false },
    'seguridad.usuarios.baja': { metodo: 'POST', ruta: '/api/v1/seguridad/usuarios/{usuario}/baja', permiso: null, idempotente: false },
    'seguridad.usuarios.listar': { metodo: 'GET', ruta: '/api/v1/seguridad/usuarios', permiso: 'seguridad.usuario.ver', idempotente: false },
    'seguridad.usuarios.reactivar': { metodo: 'POST', ruta: '/api/v1/seguridad/usuarios/{usuario}/reactivar', permiso: null, idempotente: false },
    'seguridad.usuarios.roles.asignar': { metodo: 'POST', ruta: '/api/v1/seguridad/usuarios/{usuario}/roles', permiso: null, idempotente: false },
    'seguridad.usuarios.roles.listar': { metodo: 'GET', ruta: '/api/v1/seguridad/usuarios/{usuario}/roles', permiso: 'seguridad.rol.ver', idempotente: false },
    'seguridad.usuarios.roles.retirar': { metodo: 'DELETE', ruta: '/api/v1/seguridad/usuarios/{usuario}/roles/{rol}', permiso: null, idempotente: false },
    'seguridad.usuarios.sesiones.cerrar': { metodo: 'POST', ruta: '/api/v1/seguridad/usuarios/{usuario}/sesiones/{sesion}/cerrar', permiso: 'seguridad.sesion.cerrar_todas', idempotente: false },
    'seguridad.usuarios.sesiones.cerrar_todas': { metodo: 'POST', ruta: '/api/v1/seguridad/usuarios/{usuario}/sesiones/cerrar-todas', permiso: 'seguridad.sesion.cerrar_todas', idempotente: false },
    'seguridad.usuarios.sesiones.eliminar': { metodo: 'DELETE', ruta: '/api/v1/seguridad/usuarios/{usuario}/sesiones/{sesion}', permiso: 'seguridad.sesion.eliminar_todas', idempotente: false },
    'seguridad.usuarios.sesiones.eliminar_cerradas': { metodo: 'DELETE', ruta: '/api/v1/seguridad/usuarios/{usuario}/sesiones', permiso: 'seguridad.sesion.eliminar_todas', idempotente: false },
    'seguridad.usuarios.sesiones.listar': { metodo: 'GET', ruta: '/api/v1/seguridad/usuarios/{usuario}/sesiones', permiso: 'seguridad.sesion.ver_todas', idempotente: false },
    'sincronizacion.acuse': { metodo: 'POST', ruta: '/api/v1/sincronizacion/acuse', permiso: 'sincronizacion.dispositivo.sincronizar', idempotente: false },
    'sincronizacion.configuracion': { metodo: 'GET', ruta: '/api/v1/sincronizacion/configuracion', permiso: 'sincronizacion.configuracion.ver', idempotente: false },
    'sincronizacion.configuracion.editar': { metodo: 'PUT', ruta: '/api/v1/sincronizacion/configuracion', permiso: 'sincronizacion.configuracion.editar', idempotente: false },
    'sincronizacion.estadisticas': { metodo: 'GET', ruta: '/api/v1/sincronizacion/estadisticas', permiso: 'sincronizacion.estadistica.ver', idempotente: false },
    'sincronizacion.folios.bloques': { metodo: 'GET', ruta: '/api/v1/sincronizacion/folios/bloques', permiso: 'sincronizacion.folio.reservar', idempotente: false },
    'sincronizacion.folios.reportar': { metodo: 'POST', ruta: '/api/v1/sincronizacion/folios/reportar', permiso: 'sincronizacion.folio.reportar', idempotente: false },
    'sincronizacion.folios.reservar': { metodo: 'POST', ruta: '/api/v1/sincronizacion/folios/reservar', permiso: 'sincronizacion.folio.reservar', idempotente: true },
    'sincronizacion.impresiones': { metodo: 'POST', ruta: '/api/v1/sincronizacion/impresiones', permiso: 'sincronizacion.impresion.registrar', idempotente: false },
    'sincronizacion.inicio': { metodo: 'POST', ruta: '/api/v1/sincronizacion/inicio', permiso: 'sincronizacion.dispositivo.sincronizar', idempotente: false },
    'sincronizacion.operaciones.estado': { metodo: 'GET', ruta: '/api/v1/sincronizacion/operaciones/estado', permiso: 'sincronizacion.operacion.ver_propia', idempotente: false },
    'sincronizacion.operaciones.store': { metodo: 'POST', ruta: '/api/v1/sincronizacion/operaciones', permiso: 'sincronizacion.operacion.enviar', idempotente: false },
    'sincronizacion.paquete': { metodo: 'GET', ruta: '/api/v1/sincronizacion/paquete', permiso: 'sincronizacion.dispositivo.sincronizar', idempotente: false },
    'sincronizacion.revisiones.index': { metodo: 'GET', ruta: '/api/v1/sincronizacion/revisiones', permiso: 'sincronizacion.revision.ver', idempotente: false },
    'sincronizacion.revisiones.resolver': { metodo: 'POST', ruta: '/api/v1/sincronizacion/revisiones/{operacion}/resolver', permiso: 'sincronizacion.revision.resolver', idempotente: false },
    'sincronizacion.revisiones.show': { metodo: 'GET', ruta: '/api/v1/sincronizacion/revisiones/{operacion}', permiso: 'sincronizacion.revision.ver', idempotente: false },
    'tesoreria.bancos.index': { metodo: 'GET', ruta: '/api/v1/tesoreria/bancos', permiso: 'tesoreria.banco.ver', idempotente: false },
    'tesoreria.bancos.instalar_catalogo': { metodo: 'POST', ruta: '/api/v1/tesoreria/bancos/instalar-catalogo', permiso: 'tesoreria.banco.crear', idempotente: false },
    'tesoreria.bancos.store': { metodo: 'POST', ruta: '/api/v1/tesoreria/bancos', permiso: 'tesoreria.banco.crear', idempotente: false },
    'tesoreria.bancos.update': { metodo: 'PATCH', ruta: '/api/v1/tesoreria/bancos/{banco}', permiso: 'tesoreria.banco.editar', idempotente: false },
    'tesoreria.conciliaciones.automatica': { metodo: 'POST', ruta: '/api/v1/tesoreria/conciliaciones/automatica', permiso: 'tesoreria.conciliacion.ejecutar', idempotente: false },
    'tesoreria.conciliaciones.deshacer': { metodo: 'POST', ruta: '/api/v1/tesoreria/conciliaciones/{conciliacion}/deshacer', permiso: 'tesoreria.conciliacion.deshacer', idempotente: true },
    'tesoreria.conciliaciones.excepciones': { metodo: 'GET', ruta: '/api/v1/tesoreria/conciliaciones/excepciones', permiso: 'tesoreria.conciliacion.ver', idempotente: false },
    'tesoreria.conciliaciones.index': { metodo: 'GET', ruta: '/api/v1/tesoreria/conciliaciones', permiso: 'tesoreria.conciliacion.ver', idempotente: false },
    'tesoreria.conciliaciones.manual': { metodo: 'POST', ruta: '/api/v1/tesoreria/conciliaciones/manual', permiso: 'tesoreria.conciliacion.conciliar_manual', idempotente: true },
    'tesoreria.conciliaciones.pendientes': { metodo: 'GET', ruta: '/api/v1/tesoreria/conciliaciones/pendientes', permiso: 'tesoreria.conciliacion.ver', idempotente: false },
    'tesoreria.configuracion.show': { metodo: 'GET', ruta: '/api/v1/tesoreria/configuracion', permiso: 'tesoreria.configuracion.ver', idempotente: false },
    'tesoreria.configuracion.update': { metodo: 'PATCH', ruta: '/api/v1/tesoreria/configuracion', permiso: 'tesoreria.configuracion.editar', idempotente: false },
    'tesoreria.cuenta_deposito.resolver': { metodo: 'GET', ruta: '/api/v1/tesoreria/cuenta-deposito', permiso: 'tesoreria.cuenta_deposito.ver', idempotente: false },
    'tesoreria.cuentas.index': { metodo: 'GET', ruta: '/api/v1/tesoreria/cuentas-bancarias', permiso: 'tesoreria.cuenta_bancaria.ver', idempotente: false },
    'tesoreria.cuentas.integracion': { metodo: 'PUT', ruta: '/api/v1/tesoreria/cuentas-bancarias/{cuenta}/integracion', permiso: 'tesoreria.cuenta_bancaria.configurar_integracion', idempotente: false },
    'tesoreria.cuentas.saldo': { metodo: 'GET', ruta: '/api/v1/tesoreria/cuentas-bancarias/{cuenta}/saldo', permiso: 'tesoreria.posicion.ver', idempotente: false },
    'tesoreria.cuentas.show': { metodo: 'GET', ruta: '/api/v1/tesoreria/cuentas-bancarias/{cuenta}', permiso: 'tesoreria.cuenta_bancaria.ver', idempotente: false },
    'tesoreria.cuentas.store': { metodo: 'POST', ruta: '/api/v1/tesoreria/cuentas-bancarias', permiso: 'tesoreria.cuenta_bancaria.crear', idempotente: false },
    'tesoreria.cuentas.update': { metodo: 'PATCH', ruta: '/api/v1/tesoreria/cuentas-bancarias/{cuenta}', permiso: 'tesoreria.cuenta_bancaria.editar', idempotente: false },
    'tesoreria.cuentas_deposito.cerrar': { metodo: 'POST', ruta: '/api/v1/tesoreria/cuentas-deposito/{configuracion}/cerrar', permiso: 'tesoreria.cuenta_deposito.cerrar', idempotente: false },
    'tesoreria.cuentas_deposito.index': { metodo: 'GET', ruta: '/api/v1/tesoreria/cuentas-deposito', permiso: 'tesoreria.cuenta_deposito.ver', idempotente: false },
    'tesoreria.cuentas_deposito.store': { metodo: 'POST', ruta: '/api/v1/tesoreria/cuentas-deposito', permiso: 'tesoreria.cuenta_deposito.configurar', idempotente: false },
    'tesoreria.estados_cuenta.importar': { metodo: 'POST', ruta: '/api/v1/tesoreria/estados-cuenta', permiso: 'tesoreria.estado_cuenta.importar', idempotente: true },
    'tesoreria.estados_cuenta.index': { metodo: 'GET', ruta: '/api/v1/tesoreria/estados-cuenta', permiso: 'tesoreria.estado_cuenta.ver', idempotente: false },
    'tesoreria.estados_cuenta.show': { metodo: 'GET', ruta: '/api/v1/tesoreria/estados-cuenta/{estadoCuenta}', permiso: 'tesoreria.estado_cuenta.ver', idempotente: false },
    'tesoreria.flujo': { metodo: 'GET', ruta: '/api/v1/tesoreria/flujo', permiso: 'tesoreria.flujo.ver', idempotente: false },
    'tesoreria.fondeos.autorizar': { metodo: 'POST', ruta: '/api/v1/tesoreria/fondeos/{traslado}/autorizar', permiso: null, idempotente: true },
    'tesoreria.fondeos.cancelar': { metodo: 'POST', ruta: '/api/v1/tesoreria/fondeos/{traslado}/cancelar', permiso: null, idempotente: true },
    'tesoreria.fondeos.confirmar_recepcion': { metodo: 'POST', ruta: '/api/v1/tesoreria/fondeos/{traslado}/confirmar-recepcion', permiso: null, idempotente: true },
    'tesoreria.fondeos.enviar': { metodo: 'POST', ruta: '/api/v1/tesoreria/fondeos/{traslado}/enviar', permiso: null, idempotente: true },
    'tesoreria.fondeos.index': { metodo: 'GET', ruta: '/api/v1/tesoreria/fondeos', permiso: null, idempotente: false },
    'tesoreria.fondeos.rechazar': { metodo: 'POST', ruta: '/api/v1/tesoreria/fondeos/{traslado}/rechazar', permiso: null, idempotente: true },
    'tesoreria.fondeos.show': { metodo: 'GET', ruta: '/api/v1/tesoreria/fondeos/{traslado}', permiso: null, idempotente: false },
    'tesoreria.fondeos.store': { metodo: 'POST', ruta: '/api/v1/tesoreria/fondeos', permiso: 'tesoreria.fondeo.solicitar', idempotente: true },
    'tesoreria.layouts.index': { metodo: 'GET', ruta: '/api/v1/tesoreria/layouts', permiso: 'tesoreria.layout.ver', idempotente: false },
    'tesoreria.layouts.store': { metodo: 'POST', ruta: '/api/v1/tesoreria/layouts', permiso: 'tesoreria.layout.gestionar', idempotente: false },
    'tesoreria.layouts.update': { metodo: 'PATCH', ruta: '/api/v1/tesoreria/layouts/{layout}', permiso: 'tesoreria.layout.gestionar', idempotente: false },
    'tesoreria.movimientos.index': { metodo: 'GET', ruta: '/api/v1/tesoreria/movimientos', permiso: 'tesoreria.movimiento.ver', idempotente: false },
    'tesoreria.movimientos.reversar': { metodo: 'POST', ruta: '/api/v1/tesoreria/movimientos/{movimiento}/reversar', permiso: 'tesoreria.movimiento.reversar', idempotente: true },
    'tesoreria.movimientos.show': { metodo: 'GET', ruta: '/api/v1/tesoreria/movimientos/{movimiento}', permiso: 'tesoreria.movimiento.ver', idempotente: false },
    'tesoreria.movimientos.store': { metodo: 'POST', ruta: '/api/v1/tesoreria/movimientos', permiso: 'tesoreria.movimiento.registrar', idempotente: true },
    'tesoreria.posicion': { metodo: 'GET', ruta: '/api/v1/tesoreria/posicion', permiso: 'tesoreria.posicion.ver', idempotente: false },
    'tesoreria.referencias.validar': { metodo: 'POST', ruta: '/api/v1/tesoreria/referencias-pago/validar', permiso: 'tesoreria.referencia_pago.validar', idempotente: false },
    'tesoreria.remesas.autorizar': { metodo: 'POST', ruta: '/api/v1/tesoreria/remesas/{traslado}/autorizar', permiso: null, idempotente: true },
    'tesoreria.remesas.cancelar': { metodo: 'POST', ruta: '/api/v1/tesoreria/remesas/{traslado}/cancelar', permiso: null, idempotente: true },
    'tesoreria.remesas.confirmar_recepcion': { metodo: 'POST', ruta: '/api/v1/tesoreria/remesas/{traslado}/confirmar-recepcion', permiso: null, idempotente: true },
    'tesoreria.remesas.enviar': { metodo: 'POST', ruta: '/api/v1/tesoreria/remesas/{traslado}/enviar', permiso: null, idempotente: true },
    'tesoreria.remesas.index': { metodo: 'GET', ruta: '/api/v1/tesoreria/remesas', permiso: null, idempotente: false },
    'tesoreria.remesas.rechazar': { metodo: 'POST', ruta: '/api/v1/tesoreria/remesas/{traslado}/rechazar', permiso: null, idempotente: true },
    'tesoreria.remesas.show': { metodo: 'GET', ruta: '/api/v1/tesoreria/remesas/{traslado}', permiso: null, idempotente: false },
    'tesoreria.remesas.store': { metodo: 'POST', ruta: '/api/v1/tesoreria/remesas', permiso: 'tesoreria.remesa.solicitar', idempotente: true },
    'yo': { metodo: 'GET', ruta: '/api/v1/yo', permiso: null, idempotente: false },
} as const;

export type OperacionApi = keyof OperacionesApi;
