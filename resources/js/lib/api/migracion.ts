/**
 * API v1 de Migración desde el sistema anterior (docs/migracion.md §6).
 * Aplicar y revertir exigen Idempotency-Key (clave generada al abrir el diálogo, reutilizable).
 */
import { api, construirUrl } from './cliente';
import type { Sobre } from './tipos';

export type TipoFuente = 'empleados' | 'cartera' | 'colocacion' | 'cobranza';
export type EstadoLote =
    | 'cargando'
    | 'cargado'
    | 'validado'
    | 'con_errores'
    | 'simulado'
    | 'autorizado'
    | 'aplicando'
    | 'aplicado'
    | 'revertido';
export type EstadoFila =
    | 'pendiente'
    | 'valida'
    | 'con_error'
    | 'omitida'
    | 'aplicada'
    | 'revertida';
export type EtapaConciliacion = 'simulacion' | 'aplicacion' | 'revision';

export const FUENTES: { valor: TipoFuente; etiqueta: string }[] = [
    { valor: 'cartera', etiqueta: 'Cartera (saldos y calendario)' },
    { valor: 'colocacion', etiqueta: 'Colocación' },
    { valor: 'cobranza', etiqueta: 'Ingresos de cobranza' },
    { valor: 'empleados', etiqueta: 'Empleados' },
];

export function etiquetaFuente(f: string): string {
    return FUENTES.find((x) => x.valor === f)?.etiqueta ?? f;
}

export type LoteMigracion = {
    uuid: string;
    tipo_fuente: TipoFuente;
    sistema_origen: string | null;
    nombre_archivo: string | null;
    archivo_sha256: string | null;
    fecha_corte: string | null;
    estado: EstadoLote;
    etapa_en_curso: string | null;
    progreso: { procesadas: number | null; total: number | null };
    filas: {
        total: number;
        validas: number;
        con_error: number;
        con_advertencia: number;
        aplicadas: number;
    };
    omitir_errores: boolean;
    error: string | null;
    poliza_uuid: string | null;
    iniciado_por: string | null;
    autorizado_por: string | null;
    autorizado_en: string | null;
    simulado_en: string | null;
    aplicado_en: string | null;
    revertido_en: string | null;
    creado_en: string | null;
    resumen?: Record<string, unknown> | null;
    archivos?: { archivo: string; nombre: string; sha256: string }[];
    errores_por_codigo?: { codigo: string; filas: number }[];
    historial?: {
        estado_anterior: string | null;
        estado_nuevo: string;
        motivo: string | null;
        ocurrido_en: string;
    }[];
};

export type ProblemaFila = {
    campo?: string;
    codigo?: string;
    mensaje?: string;
};

export type FilaMigracion = {
    uuid: string;
    tipo_registro: string;
    numero_fila: number;
    clave: string | null;
    estado: EstadoFila;
    errores: ProblemaFila[] | null;
    advertencias: ProblemaFila[] | null;
    entidad: { tipo: string; uuid: string } | null;
};

export type RenglonConciliacion = {
    numero_contrato: string | null;
    concepto: string;
    saldo_origen: string;
    saldo_corelana: string;
    diferencia: string;
    estado: string;
};

export type PlantillaMigracion = {
    tipo_fuente: TipoFuente;
    archivos: {
        archivo: string;
        tipo_registro: string;
        columnas: { columna: string; campo: string; obligatoria: boolean }[];
    }[];
};

type MetaPagina = { total: number; pagina: number; por_pagina: number };

export const migracionApi = {
    plantillas: (senal?: AbortSignal) =>
        api.get<Sobre<PlantillaMigracion[]>>(
            'migracion/plantillas',
            undefined,
            senal,
        ),
    lotes: (
        consulta: {
            tipo_fuente?: string;
            estado?: string;
            page?: number;
            por_pagina?: number;
        },
        senal?: AbortSignal,
    ) =>
        api.get<{ data: LoteMigracion[]; meta: MetaPagina }>(
            'migracion/lotes',
            consulta,
            senal,
        ),
    lote: (uuid: string, senal?: AbortSignal) =>
        api.get<Sobre<LoteMigracion>>(
            `migracion/lotes/${uuid}`,
            undefined,
            senal,
        ),
    cargar: (datos: {
        tipo_fuente: TipoFuente;
        fecha_corte?: string;
        crear_usuarios?: boolean;
        archivos: Record<string, File>;
    }) => {
        const f = new FormData();
        f.append('tipo_fuente', datos.tipo_fuente);

        if (datos.fecha_corte) {
            f.append('fecha_corte', datos.fecha_corte);
        }

        if (datos.crear_usuarios) {
            f.append('crear_usuarios', '1');
        }

        for (const [rol, archivo] of Object.entries(datos.archivos)) {
            f.append(`archivos[${rol}]`, archivo);
        }

        return api.post<Sobre<LoteMigracion>>('migracion/lotes', f);
    },
    filas: (
        uuid: string,
        consulta: {
            estado?: string;
            tipo_registro?: string;
            con_advertencias?: boolean;
            clave?: string;
            page?: number;
            por_pagina?: number;
        },
        senal?: AbortSignal,
    ) =>
        api.get<{ data: FilaMigracion[]; meta: MetaPagina }>(
            `migracion/lotes/${uuid}/filas`,
            consulta,
            senal,
        ),
    validar: (uuid: string) =>
        api.post<Sobre<LoteMigracion>>(`migracion/lotes/${uuid}/validar`),
    simular: (uuid: string, omitirErrores: boolean) =>
        api.post<Sobre<LoteMigracion>>(`migracion/lotes/${uuid}/simular`, {
            omitir_errores: omitirErrores,
        }),
    autorizar: (uuid: string) =>
        api.post<Sobre<LoteMigracion>>(`migracion/lotes/${uuid}/autorizar`),
    aplicar: (uuid: string, clave: string) =>
        api.post<Sobre<LoteMigracion>>(
            `migracion/lotes/${uuid}/aplicar`,
            {},
            { idempotencia: clave },
        ),
    revertir: (uuid: string, motivo: string, clave: string) =>
        api.post<Sobre<LoteMigracion>>(
            `migracion/lotes/${uuid}/revertir`,
            { motivo },
            { idempotencia: clave },
        ),
    conciliar: (uuid: string) =>
        api.post<Sobre<unknown>>(`migracion/lotes/${uuid}/conciliar`),
    conciliacion: (
        uuid: string,
        consulta: {
            etapa?: EtapaConciliacion;
            solo_diferencias?: boolean;
            numero_contrato?: string;
            page?: number;
            por_pagina?: number;
        },
        senal?: AbortSignal,
    ) =>
        api.get<{
            data: RenglonConciliacion[];
            totales: RenglonConciliacion[];
            meta: MetaPagina & { etapa: EtapaConciliacion };
        }>(`migracion/lotes/${uuid}/conciliacion`, consulta, senal),
    urlExportarConciliacion: (uuid: string, etapa?: EtapaConciliacion) =>
        construirUrl(`migracion/lotes/${uuid}/conciliacion/exportar`, {
            etapa,
        }),
};

/** Etapas visibles del flujo (stepper). */
export const PASOS: {
    clave: string;
    etiqueta: string;
    estados: EstadoLote[];
}[] = [
    { clave: 'carga', etiqueta: 'Carga', estados: ['cargando', 'cargado'] },
    {
        clave: 'validacion',
        etiqueta: 'Validación',
        estados: ['validado', 'con_errores'],
    },
    { clave: 'simulacion', etiqueta: 'Simulación', estados: ['simulado'] },
    {
        clave: 'autorizacion',
        etiqueta: 'Autorización',
        estados: ['autorizado'],
    },
    {
        clave: 'aplicacion',
        etiqueta: 'Aplicación',
        estados: ['aplicando', 'aplicado'],
    },
];

export function indicePaso(estado: EstadoLote): number {
    if (estado === 'revertido') {
        return PASOS.length;
    }

    return Math.max(
        0,
        PASOS.findIndex((p) => p.estados.includes(estado)),
    );
}

export const ESTADOS_LOTE: Record<
    EstadoLote,
    {
        rol:
            | 'positivo'
            | 'negativo'
            | 'pendiente'
            | 'info'
            | 'neutro'
            | 'revertido';
        etiqueta: string;
    }
> = {
    cargando: { rol: 'info', etiqueta: 'Cargando' },
    cargado: { rol: 'neutro', etiqueta: 'Cargado' },
    validado: { rol: 'info', etiqueta: 'Validado' },
    con_errores: { rol: 'negativo', etiqueta: 'Con errores' },
    simulado: { rol: 'pendiente', etiqueta: 'Simulado' },
    autorizado: { rol: 'positivo', etiqueta: 'Autorizado' },
    aplicando: { rol: 'info', etiqueta: 'Aplicando' },
    aplicado: { rol: 'positivo', etiqueta: 'Aplicado' },
    revertido: { rol: 'revertido', etiqueta: 'Revertido' },
};

/** ¿Hay un trabajo en cola corriendo (validar, simular, aplicar, revertir)? */
export function enProceso(
    l: Pick<LoteMigracion, 'estado' | 'etapa_en_curso'>,
): boolean {
    return (
        l.estado === 'cargando' ||
        l.estado === 'aplicando' ||
        Boolean(l.etapa_en_curso)
    );
}

export function porcentaje(l: Pick<LoteMigracion, 'progreso'>): number {
    const { procesadas, total } = l.progreso;

    return total
        ? Math.min(100, Math.round(((procesadas ?? 0) / total) * 100))
        : 0;
}
