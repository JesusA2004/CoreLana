/**
 * API v1 de Cobranza (/api/v1/cobranza). Montos como cadena decimal; solo uuid públicos.
 * Paginación por página (`pagina`, `por_pagina`) en promesas, convenios y tareas.
 */
import { api } from './cliente';
import type { ValorConsulta } from './cliente';
import type { Decimal, FilaEfectividad, PeriodoCobranza, Sobre, Uuid } from './tipos';

type Consulta = Record<string, ValorConsulta>;
export type MetaPagina = { total: number; pagina: number; por_pagina: number };
export type PaginaNumerada<T> = { data: T[]; meta: MetaPagina };

export type OrigenCartera = 'titular' | 'cobertura' | 'tarea';

export type ElementoCola = {
    credito_uuid: Uuid;
    numero_contrato: string;
    cliente: string;
    ruta_uuid: Uuid | null;
    origen: OrigenCartera;
    dias_atraso: number;
    monto_vencido: Decimal;
    monto_hoy: Decimal;
    monto_exigible: Decimal;
    promesa: { uuid: Uuid; monto: Decimal; fecha_compromiso: string } | null;
    ultima_gestion_en: string | null;
    siguiente_accion: string | null;
    siguiente_accion_fecha: string | null;
    orden_ruta: number | null;
    puntaje: Decimal;
    motivos: string[];
};

export type EstadoPromesa = 'pendiente' | 'cumplida' | 'parcial' | 'incumplida' | 'cancelada';

export type Promesa = {
    uuid: Uuid;
    credito_uuid: Uuid | null;
    gestion_uuid: Uuid | null;
    monto: Decimal;
    monto_pagado: Decimal;
    fecha_registro: string;
    fecha_compromiso: string;
    dias_tolerancia: number;
    fecha_limite: string;
    estado: EstadoPromesa;
    canal: string | null;
    comentario: string | null;
    registrada_por_uuid: Uuid | null;
    offline: boolean;
    evaluada_en: string | null;
    motivo_cancelacion: string | null;
};

export type EstadoConvenio = 'pendiente_autorizacion' | 'vigente' | 'cumplido' | 'roto' | 'cancelado' | 'escalado';

export type PagoConvenio = { numero: number; fecha: string; monto: Decimal; estado: string; monto_cubierto: Decimal };

export type Convenio = {
    uuid: Uuid;
    folio: string;
    credito_uuid: Uuid | null;
    monto_total: Decimal;
    numero_pagos: number;
    fecha_inicio: string;
    dias_tolerancia: number;
    estado: EstadoConvenio;
    motivo: string | null;
    creado_por_uuid: Uuid | null;
    autorizado_por_uuid: Uuid | null;
    autorizado_en: string | null;
    documento_uuid: Uuid | null;
    cumplido_en: string | null;
    roto_en: string | null;
    cancelado_en: string | null;
    motivo_cancelacion: string | null;
    pagos: PagoConvenio[];
};

export type TareaVolante = {
    uuid: Uuid;
    credito_uuid: Uuid | null;
    volante_uuid: Uuid | null;
    cobertura_uuid: Uuid | null;
    desde: string;
    hasta: string;
    estado: 'vigente' | 'revocada' | 'vencida';
    motivo: string;
    asignada_por_uuid: Uuid | null;
    revocada_en: string | null;
};

export type AlcanceEfectividad = 'gestor' | 'ruta' | 'sucursal';

export const cobranzaApi = {
    colaPropia: (senal?: AbortSignal) => api.get<{ data: ElementoCola[]; meta: { total: number } }>('cobranza/cola', undefined, senal),
    colaGestor: (gestor: string, senal?: AbortSignal) =>
        api.get<{ data: ElementoCola[]; meta: { total: number } }>(`cobranza/cola/gestores/${gestor}`, undefined, senal),

    promesas: (consulta: Consulta, senal?: AbortSignal) => api.get<PaginaNumerada<Promesa>>('cobranza/promesas', consulta, senal),
    cancelarPromesa: (uuid: string, motivo: string) => api.post<Sobre<Promesa>>(`cobranza/promesas/${uuid}/cancelar`, { motivo }),

    convenios: (consulta: Consulta, senal?: AbortSignal) => api.get<PaginaNumerada<Convenio>>('cobranza/convenios', consulta, senal),
    convenio: (uuid: string, senal?: AbortSignal) => api.get<Sobre<Convenio>>(`cobranza/convenios/${uuid}`, undefined, senal),
    autorizarConvenio: (uuid: string) => api.post<Sobre<Convenio>>(`cobranza/convenios/${uuid}/autorizar`),
    cancelarConvenio: (uuid: string, motivo: string) => api.post<Sobre<Convenio>>(`cobranza/convenios/${uuid}/cancelar`, { motivo }),
    urlPdfConvenio: (uuid: string) => `/api/v1/cobranza/convenios/${uuid}/pdf`,

    tareas: (consulta: Consulta, senal?: AbortSignal) => api.get<PaginaNumerada<TareaVolante>>('cobranza/tareas-volante', consulta, senal),
    asignarTareas: (cuerpo: {
        volante_uuid: string;
        creditos: string[];
        hasta: string;
        desde?: string;
        cobertura_uuid?: string;
        motivo: string;
    }) => api.post<{ data: TareaVolante[] }>('cobranza/tareas-volante', cuerpo),
    revocarTarea: (uuid: string, motivo: string) => api.post<Sobre<TareaVolante>>(`cobranza/tareas-volante/${uuid}/revocar`, { motivo }),

    periodos: (senal?: AbortSignal) => api.get<Sobre<PeriodoCobranza[]>>('cobranza/periodos', undefined, senal),
    efectividad: (periodo: string, alcance: AlcanceEfectividad, senal?: AbortSignal) =>
        api.get<{ data: FilaEfectividad[]; periodo: PeriodoCobranza }>(`cobranza/periodos/${periodo}/efectividad`, { alcance }, senal),
};

/** Etiquetas legibles de los motivos de priorización que devuelve la cola. */
export function etiquetaMotivoCola(motivo: string): string {
    const m: Record<string, string> = {
        dias_atraso: 'Días de atraso',
        monto_exigible: 'Monto exigible',
        promesa_vence_hoy: 'Promesa vence hoy',
        cuota_vence_hoy: 'Cuota vence hoy',
        sin_gestion_reciente: 'Sin gestión reciente',
        siguiente_accion: 'Acción agendada',
    };

    return m[motivo] ?? motivo.replace(/_/g, ' ').replace(/^\w/, (c) => c.toUpperCase());
}

export const ETIQUETAS_ORIGEN: Record<OrigenCartera, string> = {
    titular: 'Su ruta',
    cobertura: 'Cobertura',
    tarea: 'Asignada',
};
