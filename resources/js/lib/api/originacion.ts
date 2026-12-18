/**
 * API v1 de Originación (routes/api/v1/originacion.php). Formas copiadas de
 * SolicitudRecurso, ProspectoRecurso, ContratoRecurso y Presentador del backend.
 * Montos: cadena decimal. Usuarios: solo uuid (el backend no expone nombres aquí).
 */
import { api, solicitar } from './cliente';
import type { ValorConsulta } from './cliente';
import type { Decimal, Sobre, Uuid } from './tipos';

type Consulta = Record<string, ValorConsulta>;
export type PaginaCursor<T> = {
    data: T[];
    meta?: Record<string, unknown>;
    links?: Record<string, unknown>;
};

export type EstadoSolicitud =
    | 'captura'
    | 'en_mesa_control'
    | 'en_investigacion'
    | 'en_analisis'
    | 'dictaminada'
    | 'en_comite'
    | 'aprobada'
    | 'rechazada'
    | 'contrapropuesta'
    | 'aceptada_por_cliente'
    | 'rechazada_por_cliente'
    | 'contrato_generado'
    | 'contrato_firmado'
    | 'lista_para_desembolso'
    | 'cancelada'
    | 'expirada'
    | 'devuelta_a_promotor';

export type EstadoProspecto =
    | 'nuevo'
    | 'contactado'
    | 'calificado'
    | 'convertido'
    | 'descartado';

export type Prospecto = {
    uuid: Uuid;
    nombre_completo: string;
    telefono: string | null;
    correo: string | null;
    curp: string | null;
    origen: string;
    estado: EstadoProspecto;
    asignado_a: Uuid | null;
    monto_interes: Decimal | null;
    notas: string | null;
    persona: Uuid | null;
    cliente: Uuid | null;
    convertido_en: string | null;
    motivo_descarte: string | null;
    creado_en: string | null;
};

export type MotivoRiesgo = {
    clave: string;
    variable: string;
    operador: string;
    umbral: string;
    observado: string | null;
    resultado: string;
    explicacion: string;
};

export type Riesgo = {
    evaluacion_riesgo: Uuid | null;
    politica: {
        uuid: Uuid | null;
        clave: string | null;
        version: number | string | null;
    };
    resultado: string;
    motivos: MotivoRiesgo[] | null;
    score_buro: number | null;
    consulta_buro: Uuid | null;
};

export type Evaluacion = {
    uuid: Uuid;
    numero: number;
    evaluado_por: Uuid | null;
    ingreso_total_mensual: Decimal | null;
    egreso_total_mensual: Decimal | null;
    ingreso_disponible_mensual: Decimal | null;
    frecuencia: string;
    cuota_periodica: Decimal | null;
    cuota_mensual_equivalente: Decimal | null;
    ratio_maximo_cuota_ingreso: Decimal | null;
    capacidad_pago_mensual: Decimal | null;
    ratio_cuota_ingreso: Decimal | null;
    cumple_capacidad: boolean;
    puntaje_total: number | null;
    puntaje_minimo_sugerir_aprobar: number | null;
    decision_reglas: string;
    decision_sugerida: string;
    riesgo: Riesgo;
    evaluado_en: string;
    reglas:
        | {
              clave: string;
              version: number;
              valor_observado: Decimal | null;
              cumplida: boolean;
              puntaje_aplicado: number | null;
              decision_sugerida: string | null;
          }[]
        | null;
};

export type Dictamen = {
    uuid: Uuid;
    analista: Uuid | null;
    recomendacion: 'aprobar' | 'rechazar' | 'contraproponer';
    monto_propuesto: Decimal | null;
    plazo_propuesto: number | null;
    frecuencia_propuesta: string | null;
    condiciones_propuestas: string | null;
    justificacion: string;
    dictaminado_en: string;
    evaluacion: Pick<
        Evaluacion,
        | 'uuid'
        | 'numero'
        | 'cumple_capacidad'
        | 'decision_reglas'
        | 'decision_sugerida'
        | 'riesgo'
        | 'evaluado_en'
    > | null;
};

export type Contrapropuesta = {
    uuid: Uuid;
    monto: Decimal;
    plazo: number;
    frecuencia: string;
    tasa_anual: Decimal | null;
    cuota_periodica: Decimal | null;
    total_pagos: Decimal | null;
    cat_porcentaje: Decimal | null;
    motivo: string;
    estado: string;
    respondida_en: string | null;
};

export type Contrato = {
    uuid: Uuid;
    numero_contrato: string;
    estado: 'generado' | 'firmado' | 'cancelado';
    version_plantilla: string | null;
    plantilla_ejemplo: boolean;
    numero_reca: string | null;
    hash_sha256: string;
    generado_en: string;
    firmado_en: string | null;
    firmas: { uuid: Uuid; rol: string; metodo: string; firmado_en: string }[];
};

export type Rechazo = {
    rechazo_uuid: Uuid;
    solicitud_uuid: Uuid | null;
    folio: string | null;
    categoria: string;
    motivo: string;
    comentario: string | null;
    instancia: string | null;
    estado_al_rechazar: string | null;
    rechazado_por: string | null;
    rechazado_en: string;
};

export type Devolucion = {
    uuid: Uuid;
    estado_origen: string;
    observaciones: string;
    devuelto_por: Uuid | null;
    devuelto_en: string;
};

export type Solicitud = {
    uuid: Uuid;
    folio: string;
    estado: EstadoSolicitud;
    estado_cambiado_en: string;
    subestatus: string | null;
    etiquetas?: string[];
    cliente?: { uuid: Uuid; numero_cliente: string | null };
    solicitante?: { uuid: Uuid; nombre: string };
    producto?: { uuid: Uuid; clave: string; nombre: string };
    sucursal?: { uuid: Uuid; nombre: string };
    origen_credito: string;
    monto_solicitado: Decimal;
    plazo: number;
    frecuencia: string;
    periodos_gracia: number;
    destino: string;
    destino_detalle: string | null;
    canal: string;
    fecha_solicitud: string;
    fecha_desembolso_estimada: string;
    fecha_primer_pago_estimada: string | null;
    instancia_aprobacion: string | null;
    aprobaciones_requeridas: number | null;
    ronda_aprobacion: number | null;
    avales?: {
        uuid: Uuid;
        persona: Uuid;
        nombre: string;
        tipo: string;
        vigente: boolean;
    }[];
    garantias?: {
        uuid: Uuid;
        tipo: string;
        descripcion: string | null;
        valor_estimado: Decimal | null;
        moneda: string;
        vigente: boolean;
    }[];
    visitas?: {
        uuid: Uuid;
        tipo: string;
        estado: string;
        programada_para: string;
        resultado: string | null;
        observaciones: string | null;
    }[];
    evaluaciones?: Evaluacion[];
    dictamen?: Dictamen | null;
    contrapropuestas?: Contrapropuesta[];
    contrato?: Contrato | null;
    rechazo?: Rechazo | null;
    rechazos_previos?: Rechazo[];
    devoluciones?: Devolucion[];
    creado_en: string | null;
};

export type HistorialSolicitud = {
    estado_anterior: string | null;
    estado_nuevo: string;
    usuario: Uuid | null;
    motivo: string | null;
    ocurrido_en: string;
};

export type Verificacion = {
    tipo: string;
    momento: string;
    resultado: string;
    detalle: unknown;
    verificado_en: string;
};
export type MotivoRechazo = {
    uuid: Uuid;
    clave: string;
    nombre: string;
    categoria: string;
    activo: boolean;
};
export type Comite = {
    uuid: Uuid;
    nombre: string;
    quorum: number;
    activo: boolean;
};
export type SesionComite = {
    uuid: Uuid;
    comite: Uuid;
    fecha_sesion: string;
    estado: string;
};
export type TiempoEstado = {
    estado: string;
    estancias: number;
    horas_promedio: string;
    horas_p50: string;
    horas_p90: string;
};

export type ClienteBusqueda = {
    uuid: Uuid;
    persona_uuid: Uuid;
    nombre_completo: string;
    numero_cliente: string | null;
    estado: string;
};
export type ProductoResumen = {
    uuid: Uuid;
    clave: string;
    nombre: string;
    estado: string;
};
export type SucursalResumen = {
    uuid: Uuid;
    nombre: string;
    prefijo_contrato?: string | null;
};

export type NuevaSolicitud = {
    cliente: Uuid;
    producto: Uuid;
    sucursal: Uuid;
    prospecto?: Uuid | null;
    monto: Decimal;
    plazo: number;
    frecuencia: string;
    destino: string;
    canal: string;
    fecha_desembolso_estimada: string;
    destino_detalle?: string | null;
};

export type NuevoProspecto = {
    nombre_completo: string;
    origen: string;
    telefono?: string | null;
    correo?: string | null;
    monto_interes?: Decimal | null;
    notas?: string | null;
};

const S = 'originacion/solicitudes';

export const originacionApi = {
    // Prospectos
    prospectos: (consulta: Consulta, senal?: AbortSignal) =>
        api.get<PaginaCursor<Prospecto>>(
            'originacion/prospectos',
            consulta,
            senal,
        ),
    crearProspecto: (cuerpo: NuevoProspecto, clave: string) =>
        solicitar<Sobre<Prospecto>>('POST', 'originacion/prospectos', {
            cuerpo,
            idempotencia: clave,
        }),
    actualizarProspecto: (
        uuid: string,
        cuerpo: Partial<NuevoProspecto> & {
            estado?: 'contactado' | 'calificado';
        },
    ) => api.patch<Sobre<Prospecto>>(`originacion/prospectos/${uuid}`, cuerpo),
    descartarProspecto: (uuid: string, motivo: string) =>
        api.post<Sobre<Prospecto>>(`originacion/prospectos/${uuid}/descartar`, {
            motivo,
        }),

    // Solicitudes
    solicitudes: (consulta: Consulta, senal?: AbortSignal) =>
        api.get<PaginaCursor<Solicitud>>(S, consulta, senal),
    solicitud: (uuid: string, senal?: AbortSignal) =>
        api.get<Sobre<Solicitud>>(`${S}/${uuid}`, undefined, senal),
    crearSolicitud: (cuerpo: NuevaSolicitud, clave: string) =>
        solicitar<Sobre<Solicitud>>('POST', S, { cuerpo, idempotencia: clave }),
    historial: (uuid: string, senal?: AbortSignal) =>
        api.get<Sobre<HistorialSolicitud[]>>(
            `${S}/${uuid}/historial`,
            undefined,
            senal,
        ),
    verificaciones: (uuid: string, senal?: AbortSignal) =>
        api.get<Sobre<Verificacion[]>>(
            `${S}/${uuid}/verificaciones`,
            undefined,
            senal,
        ),
    /** Transiciones simples con motivo opcional (enviar_a_revision, validar_mesa, registrar_investigacion, marcar_lista…). */
    transitar: (
        uuid: string,
        accion: string,
        cuerpo: Record<string, unknown> = {},
    ) => api.post<Sobre<Solicitud>>(`${S}/${uuid}/${accion}`, cuerpo),
    evaluar: (uuid: string) =>
        api.post<Sobre<Evaluacion>>(`${S}/${uuid}/evaluar`, {}),
    dictaminar: (
        uuid: string,
        cuerpo: {
            recomendacion: string;
            justificacion: string;
            monto_propuesto?: string | null;
            plazo_propuesto?: number | null;
        },
    ) => api.post<Sobre<Solicitud>>(`${S}/${uuid}/dictaminar`, cuerpo),
    rechazar: (
        uuid: string,
        cuerpo: { motivo_rechazo: string; comentario: string },
    ) => api.post<Sobre<Solicitud>>(`${S}/${uuid}/rechazar`, cuerpo),
    devolver: (uuid: string, observaciones: string) =>
        api.post<Sobre<Solicitud>>(`${S}/${uuid}/devolver`, { observaciones }),
    cancelar: (uuid: string, motivo: string) =>
        api.post<Sobre<Solicitud>>(`${S}/${uuid}/cancelar`, { motivo }),
    aprobar: (uuid: string, comentario?: string) =>
        api.post<Sobre<Solicitud>>(`${S}/${uuid}/aprobar`, { comentario }),
    enviarAComite: (uuid: string, sesion: string, motivo?: string) =>
        api.post<Sobre<Solicitud>>(`${S}/${uuid}/enviar_a_comite`, {
            sesion,
            motivo,
        }),
    votar: (
        uuid: string,
        voto: 'a_favor' | 'en_contra' | 'abstencion',
        comentario?: string,
    ) => api.post<Sobre<unknown>>(`${S}/${uuid}/votar`, { voto, comentario }),
    generarContrato: (uuid: string) =>
        api.post<Sobre<Solicitud>>(`${S}/${uuid}/generar_contrato`, {}),
    descargarContrato: (contrato: string) =>
        api.get<Sobre<{ url: string; expira_en: string; hash_sha256: string }>>(
            `originacion/contratos/${contrato}/descargar`,
        ),

    // Catálogos
    motivosRechazo: (senal?: AbortSignal) =>
        api.get<Sobre<MotivoRechazo[]>>(
            'originacion/motivos-rechazo',
            undefined,
            senal,
        ),
    comites: (senal?: AbortSignal) =>
        api.get<PaginaCursor<Comite>>(
            'originacion/comites',
            { por_pagina: 100 },
            senal,
        ),
    abrirSesion: (comite: string) =>
        api.post<Sobre<SesionComite>>(
            `originacion/comites/${comite}/sesiones`,
            {},
        ),
    tiempos: (consulta: Consulta, senal?: AbortSignal) =>
        api.get<Sobre<TiempoEstado[]>>(
            'originacion/metricas/tiempos-por-estado',
            consulta,
            senal,
        ),
    rechazosPersona: (persona: string, senal?: AbortSignal) =>
        api.get<Sobre<Rechazo[]>>(
            `originacion/personas/${persona}/rechazos`,
            undefined,
            senal,
        ),

    // Catálogos de otros dominios usados en la captura
    buscarClientes: (q: string, senal?: AbortSignal) =>
        api.get<PaginaCursor<ClienteBusqueda>>(
            'clientes',
            { q, por_pagina: 8 },
            senal,
        ),
    productos: (senal?: AbortSignal) =>
        api.get<PaginaCursor<ProductoResumen>>(
            'productos',
            { estado: 'activo', por_pagina: 100 },
            senal,
        ),
    sucursales: (senal?: AbortSignal) =>
        api.get<PaginaCursor<SucursalResumen>>(
            'organizacion/sucursales',
            { por_pagina: 100 },
            senal,
        ),
};
