/**
 * API v1 de Rutas y campo (/api/v1/rutas). Paginación por cursor (`meta.siguiente_cursor`).
 * Coordenadas con nombre explícito (latitud/longitud).
 */
import { api } from './cliente';
import type { ValorConsulta } from './cliente';
import type { Sobre, Uuid } from './tipos';

type Consulta = Record<string, ValorConsulta>;
export type PaginaCursorRutas<T> = { data: T[]; meta: { siguiente_cursor: string | null } };

export type Ruta = {
    uuid: Uuid;
    clave: string;
    nombre: string;
    descripcion: string | null;
    estado: string;
    sucursal_uuid: Uuid | null;
    nodo_uuid: Uuid | null;
    gestor_titular_uuid: Uuid | null;
    gestor_suplente_uuid: Uuid | null;
    dias_operacion: number[];
    caja_uuid: Uuid | null;
    advertencias: unknown[];
};

export type MotivoCobertura = 'incapacidad' | 'enfermedad' | 'vacaciones' | 'baja' | 'permiso' | 'otro';

export type Cobertura = {
    uuid: Uuid;
    ruta_uuid: Uuid | null;
    gestor_titular_uuid: Uuid | null;
    gestor_volante_uuid: Uuid | null;
    motivo: MotivoCobertura;
    suspende_gestor_fijo: boolean;
    sucursal_volante_uuid: Uuid | null;
    entre_sucursales: boolean;
    detalle: string | null;
    desde: string | null;
    hasta: string | null;
    estado: string;
    estado_efectivo: string;
    solicitada_por_uuid: Uuid | null;
    autorizada_por_uuid: Uuid | null;
    autorizada_en: string | null;
    finalizada_en: string | null;
};

export type EstadoPlan = 'borrador' | 'validado' | 'ejecutando' | 'ejecutado' | 'fallido' | 'cancelado';

export type HallazgoRotacion = {
    codigo: string;
    ruta_uuid?: Uuid;
    gestor_uuid?: Uuid | null;
    esperado_uuid?: Uuid | null;
    actual_uuid?: Uuid | null;
    rutas?: unknown;
};

export type ValidacionRotacion = { valido: boolean; errores: HallazgoRotacion[]; advertencias: HallazgoRotacion[] } & Record<string, unknown>;

export type MovimientoPlan = {
    ruta_uuid: Uuid;
    gestor_saliente_uuid: Uuid | null;
    gestor_entrante_uuid: Uuid | null;
    orden: number | null;
    ejecutado_en: string | null;
};

export type PlanRotacion = {
    uuid: Uuid;
    folio: string;
    estado: EstadoPlan;
    fecha_efectiva: string;
    motivo: string;
    permite_sin_asignar: boolean;
    total: number;
    procesados: number;
    error: string | null;
    creado_por_uuid: Uuid | null;
    autorizado_por_uuid: Uuid | null;
    autorizado_en: string | null;
    ejecutado_en: string | null;
    validacion?: ValidacionRotacion | null;
    movimientos?: MovimientoPlan[];
};

export type PosicionEnVivo = {
    jornada_uuid: Uuid;
    gestor: { uuid: Uuid; nombre: string };
    ruta: { uuid: Uuid | null; clave: string | null };
    latitud: number;
    longitud: number;
    precision_metros: number | null;
    capturado_en: string;
    estado_geocerca: string;
    estado_app: string | null;
    frescura: string;
    ultima_comunicacion_en: string | null;
    inicio_en: string;
};

export type AlertaCampo = {
    uuid: Uuid;
    tipo: 'fuera_de_ruta' | 'velocidad_imposible' | 'ubicacion_simulada' | 'inactividad';
    estado: 'abierta' | 'cerrada' | 'descartada';
    jornada_uuid: Uuid | null;
    ruta_uuid: Uuid | null;
    gestor_uuid: Uuid | null;
    abierta_en: string | null;
    cerrada_en: string | null;
    latitud: number | null;
    longitud: number | null;
    distancia_metros: number | string | null;
    ocurrencias: number;
    nota_atencion: string | null;
};

export const rutasApi = {
    rutas: (consulta: Consulta = {}, senal?: AbortSignal) => api.get<PaginaCursorRutas<Ruta>>('rutas', consulta, senal),

    coberturas: (consulta: Consulta, senal?: AbortSignal) => api.get<PaginaCursorRutas<Cobertura>>('rutas/coberturas', consulta, senal),
    crearCobertura: (cuerpo: {
        ruta_uuid: string;
        gestor_volante_uuid: string;
        motivo: MotivoCobertura;
        detalle?: string;
        desde: string;
        hasta?: string;
    }) => api.post<Sobre<Cobertura>>('rutas/coberturas', cuerpo),
    autorizarCobertura: (uuid: string) => api.post<Sobre<Cobertura>>(`rutas/coberturas/${uuid}/autorizar`),
    finalizarCobertura: (uuid: string, motivo?: string) => api.post<Sobre<Cobertura>>(`rutas/coberturas/${uuid}/finalizar`, { motivo }),

    rotaciones: (consulta: Consulta, senal?: AbortSignal) => api.get<PaginaCursorRutas<PlanRotacion>>('rutas/rotaciones', consulta, senal),
    rotacion: (uuid: string, senal?: AbortSignal) => api.get<Sobre<PlanRotacion>>(`rutas/rotaciones/${uuid}`, undefined, senal),
    crearRotacion: (cuerpo: {
        fecha_efectiva: string;
        motivo: string;
        permite_sin_asignar: boolean;
        movimientos: { ruta_uuid: string; gestor_entrante_uuid: string | null }[];
    }) => api.post<Sobre<PlanRotacion>>('rutas/rotaciones', cuerpo),
    validarRotacion: (uuid: string) => api.post<{ data: PlanRotacion; validacion: ValidacionRotacion }>(`rutas/rotaciones/${uuid}/validar`),
    autorizarRotacion: (uuid: string) => api.post<Sobre<PlanRotacion>>(`rutas/rotaciones/${uuid}/autorizar`),
    cancelarRotacion: (uuid: string, motivo?: string) => api.post<Sobre<PlanRotacion>>(`rutas/rotaciones/${uuid}/cancelar`, { motivo }),
    ejecutarRotacion: (uuid: string, clave: string) => api.financiero<Sobre<PlanRotacion>>(`rutas/rotaciones/${uuid}/ejecutar`, {}, clave),
    urlProgresoRotacion: (uuid: string) => `rutas/rotaciones/${uuid}/progreso`,

    enVivo: (consulta: Consulta = {}, senal?: AbortSignal) => api.get<{ data: PosicionEnVivo[] }>('rutas/jornadas/en-vivo', consulta, senal),
    alertas: (consulta: Consulta, senal?: AbortSignal) => api.get<PaginaCursorRutas<AlertaCampo>>('rutas/alertas', consulta, senal),
    atenderAlerta: (uuid: string, accion: 'atender' | 'descartar', nota?: string) =>
        api.post<Sobre<AlertaCampo>>(`rutas/alertas/${uuid}/atender`, { accion, nota }),
};

export const ETIQUETAS_MOTIVO_COBERTURA: Record<MotivoCobertura, string> = {
    incapacidad: 'Incapacidad',
    enfermedad: 'Enfermedad',
    vacaciones: 'Vacaciones',
    baja: 'Baja',
    permiso: 'Permiso',
    otro: 'Otro',
};

export const ETIQUETAS_ALERTA: Record<AlertaCampo['tipo'], string> = {
    fuera_de_ruta: 'Fuera de su ruta',
    velocidad_imposible: 'Desplazamiento imposible',
    ubicacion_simulada: 'Ubicación simulada',
    inactividad: 'Sin movimiento',
};
