import type { RolEstado } from '@/lib/estados';

/** Estado del SLA de un caso: tiempo restante legible, color y avance consumido (0–1). */
export type EstadoSla = {
    texto: string;
    rol: RolEstado;
    vencido: boolean;
    /** Fracción del plazo ya consumida (0 = recién llegado, 1 = vencido). */
    consumido: number;
    /** Milisegundos para el siguiente cambio visible (para refrescar con mesura). */
    refrescarEn: number;
};

function partes(ms: number): string {
    const minutos = Math.floor(ms / 60_000);

    if (minutos < 1) {
        return `${Math.max(0, Math.floor(ms / 1000))} s`;
    }

    if (minutos < 60) {
        return `${minutos} min`;
    }

    const horas = Math.floor(minutos / 60);

    if (horas < 24) {
        const resto = minutos % 60;

        return resto ? `${horas} h ${resto} min` : `${horas} h`;
    }

    const dias = Math.floor(horas / 24);
    const restoHoras = horas % 24;

    return restoHoras ? `${dias} d ${restoHoras} h` : `${dias} d`;
}

export function estadoSla(
    ocurridoEn: string,
    venceEn: string,
    ahora: number = Date.now(),
): EstadoSla {
    const inicio = Date.parse(ocurridoEn);
    const fin = Date.parse(venceEn);
    const restante = fin - ahora;
    const total = Math.max(1, fin - inicio);
    const consumido = Math.min(1, Math.max(0, (ahora - inicio) / total));

    if (restante <= 0) {
        return {
            texto: `Venció hace ${partes(-restante)}`,
            rol: 'vencido',
            vencido: true,
            consumido: 1,
            refrescarEn: 60_000,
        };
    }

    const rol: RolEstado = consumido >= 0.75 ? 'pendiente' : 'neutro';

    return {
        texto: `Vence en ${partes(restante)}`,
        rol,
        vencido: false,
        consumido,
        refrescarEn: restante < 3_600_000 ? 1000 : 30_000,
    };
}

/** Antigüedad en minutos → texto corto ("35 min", "3 h", "2 d"). */
export function antiguedad(minutos: number): string {
    return partes(minutos * 60_000);
}

export const TRAMOS_ANTIGUEDAD: {
    clave: 'menos_4h' | 'de_4_a_24h' | 'de_1_a_3d' | 'mas_3d';
    etiqueta: string;
}[] = [
    { clave: 'menos_4h', etiqueta: 'Menos de 4 h' },
    { clave: 'de_4_a_24h', etiqueta: '4 a 24 h' },
    { clave: 'de_1_a_3d', etiqueta: '1 a 3 días' },
    { clave: 'mas_3d', etiqueta: 'Más de 3 días' },
];

const TIPOS: Record<string, string> = {
    'caja.diferencia_caja': 'Diferencia de caja',
    'caja.efectivo_por_aplicar': 'Efectivo por aplicar',
    'desembolsos.dispersion_fallida': 'Dispersión no realizada',
    'desembolsos.entrega_campo_en_revision': 'Entrega en campo',
    'gastos.gasto_por_autorizar': 'Gasto por autorizar',
    'pagos.pago_en_revision': 'Pago por aplicar',
    'sincronizacion.operacion_offline': 'Operación sin conexión',
};

export function etiquetaTipo(tipo: string): string {
    if (TIPOS[tipo]) {
        return TIPOS[tipo];
    }

    const base = tipo.split('.').pop() ?? tipo;

    return base.charAt(0).toUpperCase() + base.slice(1).replace(/_/g, ' ');
}

/** Ruta web de la pantalla dueña del caso, si existe (las demás se ven en el panel). */
export function enlaceFuente(
    detalle: Record<string, unknown>,
    referencias: Record<string, unknown>,
): { href: string; etiqueta: string } | null {
    const valor = (k: string): string | null => {
        const v = detalle[k] ?? referencias[k];

        return typeof v === 'string' && v !== '' ? v : null;
    };

    const credito = valor('credito_uuid');

    if (credito) {
        return { href: `/creditos/${credito}`, etiqueta: 'Ver crédito' };
    }

    const solicitud =
        valor('solicitud_credito_uuid') ?? valor('solicitud_uuid');

    if (solicitud) {
        return {
            href: `/originacion/solicitudes/${solicitud}`,
            etiqueta: 'Ver solicitud',
        };
    }

    if (valor('caja_uuid')) {
        return { href: '/caja/recepcion', etiqueta: 'Ir a caja' };
    }

    return null;
}
