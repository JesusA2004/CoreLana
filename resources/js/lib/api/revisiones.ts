/**
 * API v1 de la bandeja de revisiones (routes/api/v1/revisiones.php). Formas copiadas de
 * PresentadorCaso, AccionCaso y MetricasRevision. Resolver y descartar exigen Idempotency-Key.
 */
import { api, solicitar } from './cliente';
import type { ValorConsulta } from './cliente';
import type { Decimal, Sobre, Uuid } from './tipos';

type Consulta = Record<string, ValorConsulta>;

export type EstadoCaso = 'abierto' | 'asignado' | 'resuelto' | 'descartado';

export type CasoRevision = {
    uuid: Uuid;
    tipo: string;
    fuente_uuid: Uuid;
    estado: EstadoCaso;
    prioridad: number;
    motivo: string | null;
    resumen: string | null;
    monto: Decimal | null;
    sucursal_uuid: Uuid | null;
    sucursal: string | null;
    ruta_uuid: Uuid | null;
    generado_por_uuid: Uuid | null;
    asignado_a_uuid: Uuid | null;
    asignado_en: string | null;
    ocurrido_en: string;
    antiguedad_minutos: number;
    vence_en: string;
    vencido: boolean;
    nivel_escalamiento: number;
    resuelto_por_uuid: Uuid | null;
    resuelto_en: string | null;
    accion_resolucion: string | null;
    motivo_descarte: string | null;
    referencias: Record<string, unknown>;
};

export type AccionCaso = {
    clave: string;
    etiqueta: string;
    campos: string[];
    cierra_caso: boolean;
    permiso_dueno: string | null;
};

export type HistorialCaso = {
    evento: string;
    estado_anterior: string | null;
    estado_nuevo: string | null;
    usuario_uuid: Uuid | null;
    datos: Record<string, unknown>;
    ocurrido_en: string;
};

export type DetalleCaso = CasoRevision & {
    detalle: Record<string, unknown>;
    acciones: AccionCaso[];
    historial: HistorialCaso[];
};

export type TipoRevision = {
    tipo: string;
    descripcion: string;
    sla_horas_por_omision: number;
    horas_atencion?: number;
    horas_escalamiento?: number;
    prioridad?: number;
    activa?: boolean;
};

export type MetricasRevision = {
    calculado_en: string;
    periodo: { desde: string; hasta: string };
    abiertos_por_tipo: {
        tipo: string;
        abiertos: number;
        vencidos: number;
        asignados: number;
        monto: Decimal;
    }[];
    antiguedad: {
        menos_4h: number;
        de_4_a_24h: number;
        de_1_a_3d: number;
        mas_3d: number;
        horas_mas_antiguo: number;
    };
    resolucion_por_persona: {
        usuario_uuid: Uuid;
        resueltos: number;
        minutos_promedio_resolucion: number;
        fuera_de_sla: number;
    }[];
    resolucion_por_tipo: {
        tipo: string;
        resueltos: number;
        minutos_promedio_resolucion: number;
    }[];
    descartados: unknown;
};

export const revisionesApi = {
    casos: (consulta: Consulta, senal?: AbortSignal) =>
        api.get<{
            data: CasoRevision[];
            meta: { siguiente_cursor: string | null };
        }>('revisiones/casos', consulta, senal),
    caso: (uuid: string, senal?: AbortSignal) =>
        api.get<Sobre<DetalleCaso>>(
            `revisiones/casos/${uuid}`,
            undefined,
            senal,
        ),
    tomar: (uuid: string) =>
        api.post<Sobre<CasoRevision>>(`revisiones/casos/${uuid}/tomar`),
    asignar: (uuid: string, usuarioUuid: string) =>
        api.post<Sobre<CasoRevision>>(`revisiones/casos/${uuid}/asignar`, {
            usuario_uuid: usuarioUuid,
        }),
    resolver: (
        uuid: string,
        accion: string,
        datos: Record<string, unknown>,
        clave: string,
    ) =>
        solicitar<Sobre<CasoRevision & { resuelto: boolean }>>(
            'POST',
            `revisiones/casos/${uuid}/resolver`,
            {
                cuerpo: { accion, datos },
                idempotencia: clave,
            },
        ),
    descartar: (uuid: string, motivo: string, clave: string) =>
        solicitar<Sobre<CasoRevision>>(
            'POST',
            `revisiones/casos/${uuid}/descartar`,
            { cuerpo: { motivo }, idempotencia: clave },
        ),
    metricas: (consulta: Consulta, senal?: AbortSignal) =>
        api.get<Sobre<MetricasRevision>>(
            'revisiones/metricas',
            consulta,
            senal,
        ),
    tipos: (senal?: AbortSignal) =>
        api.get<Sobre<TipoRevision[]>>('revisiones/tipos', undefined, senal),
    urlExportar: (consulta: Record<string, string>) => {
        const p = new URLSearchParams(
            Object.entries(consulta).filter(([, v]) => v !== ''),
        );

        return `/api/v1/revisiones/exportar${p.toString() ? `?${p}` : ''}`;
    },
};
