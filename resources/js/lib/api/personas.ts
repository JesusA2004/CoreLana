/**
 * API v1 de Personas (modelo party): personas, clientes, colaboradores, bloqueos y documentos.
 * La PII llega ENMASCARADA salvo permiso `personas.persona.ver_datos_sensibles` (el backend decide).
 */
import { api } from './cliente';
import type { ValorConsulta } from './cliente';
import type { Sobre, Uuid } from './tipos';

type Consulta = Record<string, ValorConsulta>;
export type PaginaPersonas<T> = {
    data: T[];
    meta?: Record<string, unknown>;
    links?: Record<string, unknown>;
};

export type TipoPersona = 'fisica' | 'moral';

export type Persona = {
    uuid: Uuid;
    tipo: TipoPersona;
    nombre_completo: string;
    estado: string;
    fusionada_en: string | null;
    persona_destino_uuid: Uuid | null;
    datos_sensibles_visibles: boolean;
    fisica: {
        nombres: string;
        primer_apellido: string;
        segundo_apellido: string | null;
        fecha_nacimiento: string | null;
        sexo: 'H' | 'M' | 'X' | null;
        curp: string | null;
        rfc: string | null;
        nacionalidad: string | null;
        estado_civil: string | null;
        ocupacion: string | null;
        actividad_economica: string | null;
        ingresos_mensuales: string | null;
        egresos_mensuales: string | null;
    } | null;
    moral: {
        razon_social: string;
        nombre_comercial: string | null;
        rfc: string | null;
        fecha_constitucion: string | null;
    } | null;
    roles: {
        cliente: { uuid: Uuid; numero_cliente: string; estado: string } | null;
        colaborador: {
            uuid: Uuid;
            numero_empleado: string;
            estado: string;
        } | null;
    };
    creado_en: string | null;
};

/** Cuerpo de alta/edición (GuardarPersonaSolicitud). Montos como cadena decimal. */
export type DatosPersona = {
    tipo?: TipoPersona;
    nombres?: string;
    primer_apellido?: string;
    segundo_apellido?: string | null;
    fecha_nacimiento?: string | null;
    sexo?: 'H' | 'M' | 'X' | null;
    curp?: string | null;
    rfc?: string | null;
    nacionalidad?: string | null;
    estado_civil?: string | null;
    ocupacion?: string | null;
    actividad_economica?: string | null;
    ingresos_mensuales?: string | null;
    egresos_mensuales?: string | null;
    razon_social?: string;
    nombre_comercial?: string | null;
    fecha_constitucion?: string | null;
};

export type Colaborador = {
    uuid: Uuid;
    persona_uuid: Uuid;
    nombre_completo: string;
    numero_empleado: string;
    puesto: { uuid: Uuid; nombre: string } | null;
    fecha_alta: string;
    fecha_baja: string | null;
    estado: 'activo' | 'suspendido' | 'baja';
    origen: string;
    sincronizado_en: string | null;
    tiene_usuario: boolean;
};

export type Puesto = {
    uuid: Uuid;
    clave: string;
    nombre: string;
    activo: boolean;
    de_people: boolean;
};

export type Cliente = {
    uuid: Uuid;
    persona_uuid: Uuid;
    nombre_completo: string;
    numero_cliente: string;
    segmento: string | null;
    clasificacion: string | null;
    ciclo: number | null;
    estado: string;
    alta_en: string | null;
};

export type TipoBloqueo =
    | 'impago'
    | 'castigo'
    | 'fraude'
    | 'pld'
    | 'decision_comite'
    | 'otro';
export type OperacionBloqueo =
    | 'originacion'
    | 'renovacion'
    | 'desembolso'
    | 'reestructura'
    | 'registro_app';

export type Bloqueo = {
    uuid: Uuid;
    tipo: TipoBloqueo;
    motivo: string;
    alcance: 'empresa' | 'corporativo';
    operaciones: OperacionBloqueo[] | null;
    vigente_desde: string;
    vigente_hasta: string | null;
    origen: string | null;
    referencia: { tipo: string; uuid: Uuid } | null;
    levantado_en: string | null;
    motivo_levantamiento: string | null;
};

export type Documento = {
    uuid: Uuid;
    tipo: string;
    nombre_original: string;
    mime: string;
    tamano_bytes: number;
    hash_sha256: string;
    estado: string;
    validado_en: string | null;
};

export type Domicilio = {
    uuid: Uuid;
    tipo: string;
    calle: string | null;
    numero_exterior: string | null;
    numero_interior: string | null;
    colonia: string | null;
    codigo_postal: string | null;
    municipio: string | null;
    estado: string | null;
    pais: string | null;
    vigente: boolean;
};

export type Contacto = {
    uuid: Uuid;
    tipo: string;
    valor: string;
    etiqueta: string | null;
    principal: boolean;
    verificado: boolean;
    vigente: boolean;
};

export type RechazoOriginacion = {
    rechazo_uuid: Uuid;
    solicitud_uuid: Uuid | null;
    folio: string | null;
    categoria: string | null;
    motivo: string | null;
    comentario: string | null;
    instancia: string | null;
    estado_al_rechazar: string | null;
    rechazado_por: Uuid | null;
    rechazado_en: string;
};

export type VistaIntegral = {
    cliente: Cliente;
    persona: Persona;
    domicilios: Domicilio[];
    contactos: Contacto[];
    documentos: Documento[];
    bloqueos: Bloqueo[];
    conflictos_interes: { tipo: string; colaborador_uuid: Uuid }[];
    secciones: Record<string, unknown>;
};

export type ResumenSincronizacionPeople = {
    altas: number;
    cambios: number;
    bajas: number;
    reactivaciones: number;
    sin_cambios: number;
    omitidos: number;
    errores: number;
};

export const personasApi = {
    buscar: (consulta: Consulta, senal?: AbortSignal) =>
        api.get<PaginaPersonas<Persona>>('personas', consulta, senal),
    mostrar: (uuid: string, senal?: AbortSignal) =>
        api.get<Sobre<Persona>>(`personas/${uuid}`, undefined, senal),
    crear: (datos: DatosPersona) => api.post<Sobre<Persona>>('personas', datos),
    editar: (uuid: string, datos: DatosPersona) =>
        api.patch<Sobre<Persona>>(`personas/${uuid}`, datos),
    domicilios: (uuid: string, senal?: AbortSignal) =>
        api.get<PaginaPersonas<Domicilio>>(
            `personas/${uuid}/domicilios`,
            undefined,
            senal,
        ),
    contactos: (uuid: string, senal?: AbortSignal) =>
        api.get<PaginaPersonas<Contacto>>(
            `personas/${uuid}/contactos`,
            undefined,
            senal,
        ),
    documentos: (uuid: string, senal?: AbortSignal) =>
        api.get<PaginaPersonas<Documento>>(
            `personas/${uuid}/documentos`,
            undefined,
            senal,
        ),
    urlDescargaDocumento: (documento: string) =>
        `/api/v1/documentos/${documento}/descarga`,
    bloqueos: (uuid: string, senal?: AbortSignal) =>
        api.get<PaginaPersonas<Bloqueo>>(
            `personas/${uuid}/bloqueos`,
            undefined,
            senal,
        ),
    bloquear: (
        uuid: string,
        cuerpo: {
            tipo: TipoBloqueo;
            motivo: string;
            alcance?: 'empresa' | 'corporativo';
            vigente_desde?: string | null;
            vigente_hasta?: string | null;
            operaciones?: OperacionBloqueo[] | null;
        },
    ) => api.post<Sobre<Bloqueo>>(`personas/${uuid}/bloqueos`, cuerpo),
    levantarBloqueo: (bloqueo: string, motivo: string) =>
        api.post<Sobre<Bloqueo>>(`bloqueos/${bloqueo}/levantar`, { motivo }),
    rechazos: (uuid: string, senal?: AbortSignal) =>
        api.get<Sobre<RechazoOriginacion[]>>(
            `originacion/personas/${uuid}/rechazos`,
            undefined,
            senal,
        ),
};

export const clientesApi = {
    vistaIntegral: (cliente: string, senal?: AbortSignal) =>
        api.get<Sobre<VistaIntegral>>(
            `clientes/${cliente}/vista-integral`,
            undefined,
            senal,
        ),
};

export const colaboradoresApi = {
    listar: (consulta: Consulta, senal?: AbortSignal) =>
        api.get<PaginaPersonas<Colaborador>>('colaboradores', consulta, senal),
    crear: (cuerpo: {
        persona_uuid: string;
        numero_empleado: string;
        puesto_uuid?: string | null;
        fecha_alta?: string | null;
    }) => api.post<Sobre<Colaborador>>('colaboradores', cuerpo),
    editar: (
        uuid: string,
        cuerpo: { numero_empleado?: string; puesto_uuid?: string | null },
    ) => api.patch<Sobre<Colaborador>>(`colaboradores/${uuid}`, cuerpo),
    baja: (uuid: string, cuerpo: { fecha_baja: string; motivo: string }) =>
        api.post<Sobre<Colaborador>>(`colaboradores/${uuid}/baja`, cuerpo),
    reactivar: (uuid: string) =>
        api.post<Sobre<Colaborador>>(`colaboradores/${uuid}/reactivar`),
    sincronizarPeople: () =>
        api.post<Sobre<ResumenSincronizacionPeople>>(
            'colaboradores/sincronizacion-people',
        ),
    puestos: (senal?: AbortSignal) =>
        api.get<PaginaPersonas<Puesto>>('puestos', undefined, senal),
};

/** Nombres legibles de los catálogos del dominio. */
export const TIPOS_BLOQUEO: Record<TipoBloqueo, string> = {
    impago: 'Impago',
    castigo: 'Castigo de cartera',
    fraude: 'Fraude',
    pld: 'Prevención de lavado (PLD)',
    decision_comite: 'Decisión de comité',
    otro: 'Otro',
};

export const OPERACIONES_BLOQUEO: Record<OperacionBloqueo, string> = {
    originacion: 'Nuevos créditos',
    renovacion: 'Renovaciones',
    desembolso: 'Desembolsos',
    reestructura: 'Reestructuras',
    registro_app: 'Registro en la app',
};

/** ¿El bloqueo sigue vigente en `ahora`? (no levantado, ya empezó y no ha vencido). */
export function bloqueoVigente(
    b: Pick<Bloqueo, 'levantado_en' | 'vigente_desde' | 'vigente_hasta'>,
    ahora: Date = new Date(),
): boolean {
    if (b.levantado_en) {
        return false;
    }

    if (new Date(b.vigente_desde).getTime() > ahora.getTime()) {
        return false;
    }

    return (
        b.vigente_hasta === null ||
        new Date(b.vigente_hasta).getTime() > ahora.getTime()
    );
}
