import type { RolEstado } from '@/lib/estados';
import type { EstadoSolicitud } from '@/lib/api/originacion';

/**
 * Flujo de la solicitud en la UI. Las transiciones replican EstadoSolicitud::siguientes() del
 * backend (app/Dominios/Originacion/Enums/EstadoSolicitud.php); el backend vuelve a validar
 * cada movimiento. Aquí solo decidimos qué arrastres ofrecer y qué endpoint llama cada uno.
 */

type Definicion = { etiqueta: string; rol: RolEstado };

/** Punto de color por rol (clases estáticas para que Tailwind las detecte). */
export const PUNTO_ROL: Record<RolEstado, string> = {
    positivo: 'bg-positivo',
    negativo: 'bg-negativo',
    vencido: 'bg-vencido',
    pendiente: 'bg-pendiente',
    revertido: 'bg-revertido',
    info: 'bg-info',
    neutro: 'bg-muted-foreground/60',
};

export const ESTADOS_SOLICITUD: Record<EstadoSolicitud, Definicion> = {
    captura: { etiqueta: 'En captura', rol: 'neutro' },
    en_mesa_control: { etiqueta: 'Mesa de control', rol: 'pendiente' },
    en_investigacion: { etiqueta: 'Investigación', rol: 'info' },
    en_analisis: { etiqueta: 'Análisis', rol: 'info' },
    dictaminada: { etiqueta: 'Dictaminada', rol: 'info' },
    en_comite: { etiqueta: 'En comité', rol: 'pendiente' },
    aprobada: { etiqueta: 'Aprobada', rol: 'positivo' },
    rechazada: { etiqueta: 'Rechazada', rol: 'negativo' },
    contrapropuesta: { etiqueta: 'Contrapropuesta', rol: 'pendiente' },
    aceptada_por_cliente: {
        etiqueta: 'Aceptada por el cliente',
        rol: 'positivo',
    },
    rechazada_por_cliente: {
        etiqueta: 'Rechazada por el cliente',
        rol: 'negativo',
    },
    contrato_generado: { etiqueta: 'Contrato generado', rol: 'info' },
    contrato_firmado: { etiqueta: 'Contrato firmado', rol: 'positivo' },
    lista_para_desembolso: {
        etiqueta: 'Lista para desembolso',
        rol: 'positivo',
    },
    cancelada: { etiqueta: 'Cancelada', rol: 'revertido' },
    expirada: { etiqueta: 'Expirada', rol: 'revertido' },
    devuelta_a_promotor: { etiqueta: 'Devuelta al promotor', rol: 'vencido' },
};

const FINALES: EstadoSolicitud[] = [
    'rechazada',
    'rechazada_por_cliente',
    'cancelada',
    'expirada',
    'lista_para_desembolso',
];

const PROPIOS: Partial<Record<EstadoSolicitud, EstadoSolicitud[]>> = {
    captura: ['en_mesa_control'],
    en_mesa_control: ['en_investigacion', 'rechazada', 'devuelta_a_promotor'],
    en_investigacion: ['en_analisis', 'rechazada', 'devuelta_a_promotor'],
    en_analisis: ['dictaminada', 'rechazada', 'devuelta_a_promotor'],
    dictaminada: [
        'en_comite',
        'aprobada',
        'rechazada',
        'contrapropuesta',
        'devuelta_a_promotor',
    ],
    devuelta_a_promotor: ['en_mesa_control'],
    en_comite: ['aprobada', 'rechazada', 'contrapropuesta'],
    contrapropuesta: ['aceptada_por_cliente', 'rechazada_por_cliente'],
    aceptada_por_cliente: ['aprobada'],
    aprobada: ['contrato_generado'],
    contrato_generado: ['contrato_firmado'],
    contrato_firmado: ['lista_para_desembolso'],
};

export function esFinal(estado: EstadoSolicitud): boolean {
    return FINALES.includes(estado);
}

export function siguientes(estado: EstadoSolicitud): EstadoSolicitud[] {
    return esFinal(estado)
        ? []
        : [...(PROPIOS[estado] ?? []), 'cancelada', 'expirada'];
}

export function puedeTransitar(
    desde: EstadoSolicitud,
    hacia: EstadoSolicitud,
): boolean {
    return siguientes(desde).includes(hacia);
}

/** Qué pide cada movimiento: endpoint, permiso y si necesita un formulario. */
export type Movimiento = {
    accion: string;
    permiso: string;
    etiqueta: string;
    /** 'ninguno' = se ejecuta directo; los demás abren el diálogo correspondiente. */
    formulario:
        | 'ninguno'
        | 'motivo'
        | 'rechazo'
        | 'devolucion'
        | 'dictamen'
        | 'comite';
};

const MOVIMIENTOS: Partial<Record<EstadoSolicitud, Movimiento>> = {
    en_mesa_control: {
        accion: 'enviar_a_revision',
        permiso: 'originacion.solicitud.enviar_a_revision',
        etiqueta: 'Enviar a mesa de control',
        formulario: 'ninguno',
    },
    en_investigacion: {
        accion: 'validar_mesa',
        permiso: 'originacion.solicitud.validar_mesa',
        etiqueta: 'Validar en mesa de control',
        formulario: 'ninguno',
    },
    en_analisis: {
        accion: 'registrar_investigacion',
        permiso: 'originacion.solicitud.registrar_investigacion',
        etiqueta: 'Concluir investigación',
        formulario: 'ninguno',
    },
    dictaminada: {
        accion: 'dictaminar',
        permiso: 'originacion.solicitud.dictaminar',
        etiqueta: 'Dictaminar',
        formulario: 'dictamen',
    },
    en_comite: {
        accion: 'enviar_a_comite',
        permiso: 'originacion.solicitud.enviar_a_comite',
        etiqueta: 'Enviar a comité',
        formulario: 'comite',
    },
    aprobada: {
        accion: 'aprobar',
        permiso: 'originacion.solicitud.aprobar',
        etiqueta: 'Aprobar',
        formulario: 'ninguno',
    },
    contrato_generado: {
        accion: 'generar_contrato',
        permiso: 'originacion.contrato.generar',
        etiqueta: 'Generar contrato',
        formulario: 'ninguno',
    },
    lista_para_desembolso: {
        accion: 'marcar_lista',
        permiso: 'originacion.solicitud.marcar_lista',
        etiqueta: 'Marcar lista para desembolso',
        formulario: 'ninguno',
    },
    devuelta_a_promotor: {
        accion: 'devolver',
        permiso: 'originacion.solicitud.devolver',
        etiqueta: 'Devolver al promotor',
        formulario: 'devolucion',
    },
    rechazada: {
        accion: 'rechazar',
        permiso: 'originacion.solicitud.rechazar',
        etiqueta: 'Rechazar',
        formulario: 'rechazo',
    },
    cancelada: {
        accion: 'cancelar',
        permiso: 'originacion.solicitud.cancelar',
        etiqueta: 'Cancelar',
        formulario: 'motivo',
    },
};

/**
 * Movimiento que la UI ofrece para llevar una solicitud de `desde` a `hacia`, o `null` si la
 * transición no existe o no hay endpoint directo (p. ej. firmas o respuesta del cliente, que se
 * registran en el detalle con sus datos).
 */
export function movimiento(
    desde: EstadoSolicitud,
    hacia: EstadoSolicitud,
    puede: (permiso: string) => boolean,
): Movimiento | null {
    if (!puedeTransitar(desde, hacia)) {
        return null;
    }

    const m = MOVIMIENTOS[hacia];

    if (!m || !puede(m.permiso)) {
        return null;
    }

    // Aprobar solo desde dictamen, comité o aceptación del cliente (no hay otro camino).
    return m;
}

export function movimientosDisponibles(
    desde: EstadoSolicitud,
    puede: (permiso: string) => boolean,
): (Movimiento & { hacia: EstadoSolicitud })[] {
    return siguientes(desde)
        .map((hacia) => {
            const m = movimiento(desde, hacia, puede);

            return m ? { ...m, hacia } : null;
        })
        .filter(
            (m): m is Movimiento & { hacia: EstadoSolicitud } => m !== null,
        );
}

/** Columnas del tablero (el resto de estados finales viven en la lista). */
export const COLUMNAS_TABLERO: {
    estado: EstadoSolicitud;
    agrupa?: EstadoSolicitud[];
}[] = [
    { estado: 'captura' },
    { estado: 'devuelta_a_promotor' },
    { estado: 'en_mesa_control' },
    { estado: 'en_investigacion' },
    { estado: 'en_analisis' },
    { estado: 'dictaminada' },
    { estado: 'en_comite' },
    { estado: 'contrapropuesta', agrupa: ['aceptada_por_cliente'] },
    { estado: 'aprobada' },
    { estado: 'contrato_generado' },
    { estado: 'contrato_firmado' },
];

export const FRECUENCIAS = [
    'diaria',
    'semanal',
    'catorcenal',
    'quincenal',
    'mensual',
    'bimestral',
    'trimestral',
    'semestral',
    'anual',
];
export const DESTINOS = [
    'capital_trabajo',
    'activo_fijo',
    'consumo',
    'vivienda',
    'educacion',
    'salud',
    'pago_deudas',
    'otro',
];
export const CANALES = ['sucursal', 'campo', 'app', 'web', 'telefono'];
export const ORIGENES_PROSPECTO = [
    'referido',
    'campana',
    'visita_campo',
    'sucursal',
    'web',
    'app',
    'telefono',
    'otro',
];

const ETIQUETAS: Record<string, string> = {
    capital_trabajo: 'Capital de trabajo',
    activo_fijo: 'Activo fijo',
    pago_deudas: 'Pago de deudas',
    educacion: 'Educación',
    telefono: 'Teléfono',
    campana: 'Campaña',
    visita_campo: 'Visita en campo',
    a_favor: 'A favor',
    en_contra: 'En contra',
    abstencion: 'Abstención',
};

export function etiquetaCatalogo(valor: string | null | undefined): string {
    if (!valor) {
        return '—';
    }

    return (
        ETIQUETAS[valor] ??
        valor.charAt(0).toUpperCase() + valor.slice(1).replace(/_/g, ' ')
    );
}
