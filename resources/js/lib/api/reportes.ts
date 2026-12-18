/**
 * API v1 de Cortes y reportes (/api/v1/reportes) para las pantallas de Reportes.
 * Los reportes se generan en cola: POST solicitudes → 202 y se sigue el progreso por sondeo (ETag).
 */
import { api } from './cliente';
import type { ValorConsulta } from './cliente';
import type { Decimal, Sobre, Uuid } from './tipos';

type Consulta = Record<string, ValorConsulta>;

export type FormatoReporte = 'xlsx' | 'csv' | 'pdf';

export type EstadoSolicitud = 'en_cola' | 'procesando' | 'completado' | 'fallido' | 'cancelado' | 'expirado';

export type TipoReporte = {
    clave: string;
    nombre: string;
    descripcion: string | null;
    layout_fijo: boolean;
    formatos: FormatoReporte[];
};

export type ColumnaReporte = { clave: string; encabezado?: string; etiqueta?: string; tipo?: string };

export type DetalleTipoReporte = TipoReporte & {
    columnas: ColumnaReporte[];
    ordenables: string[];
    /** Reglas de validación de Laravel por parámetro (cadenas; objetos llegan como nombre de clase). */
    parametros: Record<string, string[] | string>;
};

export type SolicitudReporte = {
    uuid: Uuid;
    tipo_reporte: string;
    formato: FormatoReporte;
    estado: EstadoSolicitud;
    parametros: Record<string, unknown> | null;
    procesados: number | null;
    total: number | null;
    porcentaje: number | string | null;
    nombre_archivo: string | null;
    tamano_bytes: number | null;
    error: string | null;
    solicitado_en: string;
    iniciado_en: string | null;
    completado_en: string | null;
    expira_en: string | null;
    cancelacion_solicitada: boolean;
    posicion_en_cola?: number | null;
};

export type TipoCorte = 'cartera' | 'cobranza' | 'caja' | 'contable';

export type Corte = {
    uuid: Uuid;
    tipo: TipoCorte;
    secuencia: number;
    fecha_corte: string;
    desde: string | null;
    estado: 'abierto' | 'cerrando' | 'cerrado';
    abierto_en: string;
    cerrado_en: string | null;
    finalizado_en: string | null;
    resumen: Record<string, unknown> | null;
    observaciones: string | null;
};

export type DetalleCorte = Corte & {
    historial: { estado_anterior: string | null; estado_nuevo: string; datos: Record<string, unknown> | null; en: string }[];
    snapshots: { proveedor: string; filas: number; sumas_control: Record<string, string | number> | null; generado_en: string }[];
};

export type AgrupacionCorte = 'bucket' | 'sucursal' | 'gestor' | 'producto';

export type GrupoCorte = {
    grupo: string | null;
    nombre: string | null;
    contratos: number;
    saldo_capital: Decimal;
    saldo_actual: Decimal;
    cartera_vencida: Decimal;
    total_atrasado: Decimal;
};

export type SucursalResumen = { uuid: Uuid; codigo: string; nombre: string };
export type CalendarioReporte = { uuid: Uuid; nombre: string; es_principal?: boolean };
export type PeriodoReporte = { clave: string; nombre?: string; desde: string; hasta: string; estado?: string };

export const reportesApi = {
    tipos: (senal?: AbortSignal) => api.get<Sobre<TipoReporte[]>>('reportes/tipos', undefined, senal),
    tipo: (clave: string, senal?: AbortSignal) =>
        api.get<Sobre<DetalleTipoReporte>>(`reportes/tipos/${encodeURIComponent(clave)}`, undefined, senal),
    solicitar: (cuerpo: { tipo: string; formato: FormatoReporte; parametros: Record<string, unknown> }) =>
        api.post<Sobre<SolicitudReporte>>('reportes/solicitudes', cuerpo),
    solicitudes: (consulta: Consulta, senal?: AbortSignal) =>
        api.get<{ data: SolicitudReporte[]; siguiente: string | null }>('reportes/solicitudes', consulta, senal),
    solicitud: (uuid: string, senal?: AbortSignal) =>
        api.get<Sobre<SolicitudReporte>>(`reportes/solicitudes/${uuid}`, undefined, senal),
    urlProgreso: (uuid: string) => `/api/v1/reportes/solicitudes/${uuid}/progreso`,
    cancelar: (uuid: string) => api.post<Sobre<SolicitudReporte>>(`reportes/solicitudes/${uuid}/cancelar`),
    enlace: (uuid: string) => api.post<Sobre<{ url: string; expira_en: string }>>(`reportes/solicitudes/${uuid}/enlace`),

    cortes: (consulta: Consulta, senal?: AbortSignal) =>
        api.get<{ data: Corte[]; siguiente: string | null }>('reportes/cortes', consulta, senal),
    corte: (uuid: string, senal?: AbortSignal) => api.get<Sobre<DetalleCorte>>(`reportes/cortes/${uuid}`, undefined, senal),
    agregados: (uuid: string, por: AgrupacionCorte, senal?: AbortSignal) =>
        api.get<Sobre<{ por: string; grupos: GrupoCorte[] }>>(`reportes/cortes/${uuid}/agregados`, { por }, senal),
    cerrarCorte: (cuerpo: { tipo: TipoCorte; fecha_corte: string; observaciones?: string }, clave: string) =>
        api.financiero<Sobre<Corte>>('reportes/cortes/cerrar', cuerpo, clave),

    calendarios: (senal?: AbortSignal) => api.get<Sobre<CalendarioReporte[]>>('reportes/calendarios', undefined, senal),
    periodos: (calendario: string, senal?: AbortSignal) =>
        api.get<Sobre<PeriodoReporte[]>>(`reportes/calendarios/${calendario}/periodos`, undefined, senal),
};

export const organizacionApi = {
    sucursales: (senal?: AbortSignal) =>
        api.get<{ data: SucursalResumen[] }>('organizacion/sucursales', { por_pagina: 100, estado: 'activa' }, senal),
};

/** Descarga: pide un enlace temporal firmado y abre la descarga en la misma pestaña. */
export async function descargarSolicitud(uuid: string): Promise<void> {
    const { data } = await reportesApi.enlace(uuid);
    window.location.assign(data.url);
}
