/**
 * API v1 de traspasos de cartera (dominio Créditos: /api/v1/creditos/traspasos).
 */
import { api } from './cliente';
import type { ValorConsulta } from './cliente';
import type { Sobre, Uuid } from './tipos';

export type CriterioTraspaso = 'seleccion' | 'todos' | 'filtro';
export type EstadoTraspaso = 'borrador' | 'validado' | 'autorizado' | 'ejecutando' | 'ejecutado' | 'fallido' | 'cancelado';
export type TipoMotivoTraspaso = 'operativo' | 'baja_colaborador' | 'rotacion' | 'ausencia' | 'otro';

export type FiltroTraspaso = {
    nombre?: string;
    numero_contrato?: string;
    estado?: string[];
    dias_atraso_min?: number;
    dias_atraso_max?: number;
};

export type Traspaso = {
    uuid: Uuid;
    folio: string;
    estado: EstadoTraspaso;
    criterio: CriterioTraspaso;
    filtro: FiltroTraspaso | null;
    tipo_motivo: TipoMotivoTraspaso;
    motivo: string;
    origen_usuario_uuid: Uuid | null;
    origen_ruta_uuid: Uuid | null;
    destino_usuario_uuid: Uuid | null;
    destino_ruta_uuid: Uuid | null;
    creado_por_uuid: Uuid | null;
    autorizado_por_uuid: Uuid | null;
    progreso: { total: number; procesados: number; omitidos: number; porcentaje: number };
    validado_en: string | null;
    autorizado_en: string | null;
    ejecutado_en: string | null;
    error: string | null;
};

export type NuevoTraspaso = {
    criterio: CriterioTraspaso;
    origen_usuario?: string;
    origen_ruta?: string;
    destino_usuario: string;
    destino_ruta?: string;
    creditos?: string[];
    filtro?: FiltroTraspaso;
    tipo_motivo: TipoMotivoTraspaso;
    motivo: string;
};

export const traspasosApi = {
    listar: (consulta: Record<string, ValorConsulta>, senal?: AbortSignal) =>
        api.get<{ data: Traspaso[]; meta: { siguiente: string | null } }>('creditos/traspasos', consulta, senal),
    mostrar: (uuid: string, senal?: AbortSignal) => api.get<Sobre<Traspaso>>(`creditos/traspasos/${uuid}`, undefined, senal),
    crear: (cuerpo: NuevoTraspaso) => api.post<Sobre<Traspaso>>('creditos/traspasos', cuerpo),
    validar: (uuid: string) => api.post<Sobre<Traspaso>>(`creditos/traspasos/${uuid}/validar`),
    autorizar: (uuid: string) => api.post<Sobre<Traspaso>>(`creditos/traspasos/${uuid}/autorizar`),
    ejecutar: (uuid: string, clave: string) => api.financiero<Sobre<Traspaso>>(`creditos/traspasos/${uuid}/ejecutar`, {}, clave),
    cancelar: (uuid: string) => api.post<Sobre<Traspaso>>(`creditos/traspasos/${uuid}/cancelar`),
};

export const ETIQUETAS_TIPO_MOTIVO: Record<TipoMotivoTraspaso, string> = {
    operativo: 'Operativo',
    baja_colaborador: 'Baja de colaborador',
    rotacion: 'Rotación',
    ausencia: 'Ausencia',
    otro: 'Otro',
};

/** Siguiente paso permitido del traspaso según su estado (la API vuelve a autorizar). */
export function siguientePasoTraspaso(estado: EstadoTraspaso): 'validar' | 'autorizar' | 'ejecutar' | null {
    switch (estado) {
        case 'borrador':
        case 'fallido':
            return 'validar';
        case 'validado':
            return 'autorizar';
        case 'autorizado':
            return 'ejecutar';
        default:
            return null;
    }
}
