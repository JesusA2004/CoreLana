/**
 * Llamadas tipadas a la API v1 por dominio. Las URLs viven solo aquí (la API no está en
 * Wayfinder porque sus rutas usan otro grupo de middleware; ver informe de pendientes).
 */
import { api, obtenerConEtag, solicitar } from './cliente';
import type { ValorConsulta } from './cliente';
import type {
    Caja,
    CalendarioCredito,
    CorteReporte,
    CreditoDetalle,
    Credito,
    Denominacion,
    Diferencia,
    Entrega,
    EstrategiaExcedente,
    FilaEfectividad,
    GrupoAgregado,
    MedioPago,
    MovimientoCaja,
    MovimientoCredito,
    Notificacion,
    PagoRegistrado,
    Pago,
    PeriodoCobranza,
    ProgresoTrabajo,
    RenglonConteo,
    Sesion,
    SesionUsuario,
    SimulacionPago,
    Sobre,
} from './tipos';

type Consulta = Record<string, ValorConsulta>;
type Paginada<T> = { data: T[]; siguiente?: string | null; meta?: Record<string, unknown> };

export const cajaApi = {
    miCaja: (senal?: AbortSignal) => api.get<Sobre<Caja | null>>('caja/mi-caja', undefined, senal),
    cajas: (consulta?: Consulta, senal?: AbortSignal) => api.get<Sobre<Caja[]>>('caja/cajas', consulta, senal),
    sesion: (uuid: string, senal?: AbortSignal) => api.get<Sobre<Sesion>>(`caja/sesiones/${uuid}`, undefined, senal),
    sesiones: (consulta: Consulta, senal?: AbortSignal) => api.get<Paginada<Sesion>>('caja/sesiones', consulta, senal),
    movimientos: (sesion: string, consulta: Consulta, senal?: AbortSignal) =>
        api.get<Paginada<MovimientoCaja>>(`caja/sesiones/${sesion}/movimientos`, consulta, senal),
    denominaciones: (moneda = 'MXN', cajaUuid?: string, senal?: AbortSignal) =>
        api.get<Sobre<Denominacion[]>>('caja/denominaciones', { moneda, caja_uuid: cajaUuid }, senal),
    abrir: (caja: string, cuerpo: { conteo: RenglonConteo[]; observaciones?: string }, clave: string) =>
        api.financiero<Sobre<Sesion>>(`caja/cajas/${caja}/sesiones`, cuerpo, clave),
    arqueo: (sesion: string, cuerpo: { conteo: RenglonConteo[]; observaciones?: string }, clave: string) =>
        api.financiero<Sobre<unknown>>(`caja/sesiones/${sesion}/arqueos`, cuerpo, clave),
    iniciarCorte: (sesion: string) => api.post<Sobre<Sesion>>(`caja/sesiones/${sesion}/iniciar-corte`),
    reanudar: (sesion: string) => api.post<Sobre<Sesion>>(`caja/sesiones/${sesion}/reanudar`),
    cerrar: (
        sesion: string,
        cuerpo: { conteo: RenglonConteo[]; coordinadora_uuid?: string; observaciones?: string },
        clave: string,
    ) => api.financiero<Sobre<Sesion>>(`caja/sesiones/${sesion}/cerrar`, cuerpo, clave),
    entregar: (sesion: string, cuerpo: { coordinadora_uuid: string; conteo?: RenglonConteo[] }, clave: string) =>
        api.financiero<Sobre<Entrega>>(`caja/sesiones/${sesion}/entregas`, cuerpo, clave),
    entregas: (consulta: Consulta, senal?: AbortSignal) =>
        api.get<{ data: Entrega[]; siguiente: string | null }>('caja/entregas', consulta, senal),
    recibir: (entrega: string, cuerpo: { conteo: RenglonConteo[]; caja_resguardo_uuid?: string }, clave: string) =>
        api.financiero<Sobre<Entrega>>(`caja/entregas/${entrega}/recibir`, cuerpo, clave),
    rechazar: (entrega: string, motivo: string, clave: string) =>
        api.financiero<Sobre<Entrega>>(`caja/entregas/${entrega}/rechazar`, { motivo }, clave),
    bovedas: (senal?: AbortSignal) => api.get<Sobre<Caja[]>>('caja/bovedas', undefined, senal),
    diferencias: (consulta: Consulta, senal?: AbortSignal) =>
        api.get<Sobre<Diferencia[]>>('caja/diferencias', consulta, senal),
    urlPdfEntrega: (entrega: string) => `/api/v1/caja/entregas/${entrega}/pdf`,
};

export const pagosApi = {
    medios: (senal?: AbortSignal) => api.get<Sobre<MedioPago[]>>('pagos/medios', undefined, senal),
    simular: (cuerpo: { credito_uuid: string; monto: string; estrategia_excedente?: EstrategiaExcedente }, senal?: AbortSignal) =>
        solicitar<Sobre<SimulacionPago>>('POST', 'pagos/simular', { cuerpo, senal }),
    registrarCaja: (
        cuerpo: {
            credito_uuid: string;
            monto: string;
            medio?: string;
            caja_uuid?: string;
            referencia_externa?: string;
            estrategia_excedente?: EstrategiaExcedente;
        },
        clave: string,
    ) => api.financiero<Sobre<PagoRegistrado>>('pagos/caja', cuerpo, clave),
    pagos: (consulta: Consulta, senal?: AbortSignal) => api.get<Paginada<Pago>>('pagos', consulta, senal),
    urlPdfRecibo: (recibo: string) => `/api/v1/pagos/recibos/${recibo}/pdf`,
    urlEstadoCuentaPdf: (credito: string) => `/api/v1/pagos/creditos/${credito}/estado-cuenta?formato=pdf`,
};

export const creditosApi = {
    listar: (consulta: Consulta, senal?: AbortSignal) => api.get<Paginada<Credito>>('creditos', consulta, senal),
    mostrar: (uuid: string, senal?: AbortSignal) => api.get<Sobre<CreditoDetalle>>(`creditos/${uuid}`, undefined, senal),
    calendario: (uuid: string, historial = true, senal?: AbortSignal) =>
        api.get<Sobre<CalendarioCredito>>(`creditos/${uuid}/calendario`, { historial }, senal),
    movimientos: (uuid: string, consulta: Consulta, senal?: AbortSignal) =>
        api.get<Paginada<MovimientoCredito>>(`creditos/${uuid}/movimientos`, consulta, senal),
    cotizacion: (uuid: string, senal?: AbortSignal) =>
        api.get<Sobre<Record<string, string | null>>>(`creditos/${uuid}/cotizacion-liquidacion`, undefined, senal),
};

export const comunicacionesApi = {
    notificaciones: (consulta: Consulta, senal?: AbortSignal) =>
        api.get<Paginada<Notificacion>>('comunicaciones/notificaciones', consulta, senal),
    noLeidas: (senal?: AbortSignal) =>
        api.get<Sobre<{ no_leidas: number }>>('comunicaciones/notificaciones/no-leidas', undefined, senal),
    marcarLeida: (uuid: string) => api.post<Sobre<Notificacion>>(`comunicaciones/notificaciones/${uuid}/leida`),
    marcarTodas: () => api.post<Sobre<{ marcadas: number }>>('comunicaciones/notificaciones/leidas'),
};

/** "Mis sesiones": rutas web JSON de la sesión de navegador (routes/dominios/seguridad.php). */
export const sesionesApi = {
    listar: (consulta: Consulta, senal?: AbortSignal) =>
        api.get<{ data: SesionUsuario[]; meta: Record<string, unknown> }>('/seguridad/sesiones', consulta, senal),
    cerrar: (uuid: string) => api.post<unknown>(`/seguridad/sesiones/${uuid}/cerrar`),
    cerrarTodas: () => api.post<unknown>('/seguridad/sesiones/cerrar-todas'),
    eliminar: (uuid: string) => api.delete<unknown>(`/seguridad/sesiones/${uuid}`),
    eliminarCerradas: () => api.delete<unknown>('/seguridad/sesiones'),
};

export const tableroApi = {
    periodos: (senal?: AbortSignal) => api.get<Sobre<PeriodoCobranza[]>>('cobranza/periodos', undefined, senal),
    efectividad: (periodo: string, alcance: 'gestor' | 'ruta' | 'sucursal', senal?: AbortSignal) =>
        api.get<{ data: FilaEfectividad[] }>(`cobranza/periodos/${periodo}/efectividad`, { alcance }, senal),
    miEfectividad: (periodo: string, senal?: AbortSignal) =>
        api.get<Sobre<FilaEfectividad | null>>(`cobranza/periodos/${periodo}/mi-efectividad`, undefined, senal),
    cortes: (consulta: Consulta, senal?: AbortSignal) =>
        api.get<Paginada<CorteReporte>>('reportes/cortes', consulta, senal),
    agregados: (corte: string, por: 'bucket', senal?: AbortSignal) =>
        api.get<Sobre<{ por: string; grupos: GrupoAgregado[] }>>(`reportes/cortes/${corte}/agregados`, { por }, senal),
};

export const reportesApi = {
    progreso: (uuid: string, etag: string | null, senal?: AbortSignal) =>
        obtenerConEtag<Sobre<ProgresoTrabajo>>(`reportes/solicitudes/${uuid}/progreso`, etag, senal),
};
