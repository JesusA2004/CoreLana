/**
 * Errores de la API v1. El backend responde con el sobre
 * `{ error: { codigo, mensaje, detalles, id_correlacion } }` (ErroresApi).
 *
 * Regla "Mensajes para personas, no para técnicos" (CLAUDE.md): todo lo que ve el usuario
 * dice QUÉ pasó y QUÉ hacer, en español llano. Nunca "Error", "Falló", códigos HTTP,
 * nombres técnicos, claves de traducción sin resolver ni textos en inglés del framework.
 */

export type SobreError = {
    error?: {
        codigo?: string;
        mensaje?: string;
        detalles?: unknown;
        id_correlacion?: string;
    };
    message?: string;
    errors?: Record<string, string[]>;
};

export type TipoError = 'red' | 'no_autenticado' | 'prohibido' | 'no_encontrado' | 'conflicto' | 'validacion' | 'limite' | 'servidor' | 'desconocido';

export const MENSAJES: Record<TipoError, string> = {
    red: 'No hay internet o la señal es débil. Revisa tu conexión e intenta de nuevo.',
    no_autenticado: 'Tu sesión terminó por seguridad. Vuelve a iniciar sesión.',
    prohibido: 'No tienes permiso para hacer esto. Si lo necesitas, pídeselo a tu gerente.',
    no_encontrado: 'No encontramos lo que buscas. Puede que se haya eliminado o que el enlace esté mal.',
    conflicto: 'Alguien más cambió esta información mientras trabajabas. Recarga la página e intenta de nuevo.',
    validacion: 'Revisa los datos marcados en rojo.',
    limite: 'Hiciste muchos intentos. Espera un momento para volver a intentar.',
    servidor: 'Algo no salió bien de nuestro lado. Ya quedó registrado; intenta de nuevo en un momento.',
    desconocido: 'Algo no salió bien. Intenta de nuevo en un momento.',
};

/** Para operaciones financieras que se guardan en el dispositivo y se envían al volver la señal. */
export const MENSAJE_GUARDADO_SIN_SENAL = 'Tu información está guardada y se enviará sola cuando vuelva la señal.';

const MENSAJE_CAMPO_GENERICO = 'Revisa este dato.';

/** Clave de traducción sin resolver ("validation.required", "auth.failed"). */
export function esClaveSinTraducir(mensaje: string): boolean {
    return /^[a-z_]+(\.[a-z_]+)+$/i.test(mensaje.trim());
}

const PATRON_TECNICO =
    /(SQLSTATE|Exception|Stack trace|undefined|Internal Server Error|Server Error|HTTP \d{3}|\bstatus code\b|\bError\b|(?:^|\s)fall[oó](?=[\s.,:;]|$))/iu;
const PATRON_INGLES = /^(The |These credentials|Too many|We have|We can't|This |Unauthenticated|Unauthorized|Forbidden|Not Found|Page Expired|CSRF|Whoops)/;

/** ¿Se puede mostrar tal cual a una persona? */
export function esMensajeHumano(mensaje: string | null | undefined): mensaje is string {
    if (!mensaje) {
        return false;
    }

    const m = mensaje.trim();

    return m.length > 0 && m.length <= 300 && !esClaveSinTraducir(m) && !PATRON_TECNICO.test(m) && !PATRON_INGLES.test(m);
}

export class ErrorApi extends Error {
    readonly estado: number;
    readonly codigo: string;
    readonly tipo: TipoError;
    readonly detalles: unknown;
    readonly idCorrelacion: string | null;
    /** Errores por campo (422), ya en lenguaje humano, listos para mostrar junto al control. */
    readonly campos: Record<string, string>;
    /** Segundos de la cabecera Retry-After (429), si vino. */
    readonly reintentarEn: number | null;
    /** Mensaje original del servidor (solo si es apto para personas). */
    readonly mensajeServidor: string | null;

    constructor(opciones: {
        estado: number;
        codigo: string;
        mensaje?: string | null;
        detalles?: unknown;
        idCorrelacion?: string | null;
        campos?: Record<string, string>;
        reintentarEn?: number | null;
    }) {
        const tipo = tipoPorEstado(opciones.estado);
        const servidor = esMensajeHumano(opciones.mensaje) ? opciones.mensaje.trim() : null;
        super(servidor ?? MENSAJES[tipo]);
        this.name = 'ErrorApi';
        this.estado = opciones.estado;
        this.codigo = opciones.codigo;
        this.tipo = tipo;
        this.detalles = opciones.detalles ?? null;
        this.idCorrelacion = opciones.idCorrelacion ?? null;
        this.campos = opciones.campos ?? {};
        this.reintentarEn = opciones.reintentarEn ?? null;
        this.mensajeServidor = servidor;
    }

    get esConflicto(): boolean {
        return this.tipo === 'conflicto';
    }

    get esProhibido(): boolean {
        return this.tipo === 'prohibido';
    }

    get esValidacion(): boolean {
        return this.tipo === 'validacion';
    }

    get esRed(): boolean {
        return this.tipo === 'red';
    }
}

export function tipoPorEstado(estado: number): TipoError {
    if (estado === 0) {
        return 'red';
    }

    switch (estado) {
        case 401:
        case 419:
            return 'no_autenticado';
        case 403:
            return 'prohibido';
        case 404:
            return 'no_encontrado';
        case 409:
            return 'conflicto';
        case 422:
            return 'validacion';
        case 429:
            return 'limite';
    }

    return estado >= 500 ? 'servidor' : 'desconocido';
}

/** Normaliza `detalles` (Laravel `{campo: [msg]}`) a `{campo: msg}` con mensajes aptos para personas. */
export function camposDeDetalles(detalles: unknown): Record<string, string> {
    const campos: Record<string, string> = {};

    if (detalles && typeof detalles === 'object' && !Array.isArray(detalles)) {
        for (const [campo, valor] of Object.entries(detalles as Record<string, unknown>)) {
            const texto = Array.isArray(valor) ? valor.find((v) => typeof v === 'string') : valor;

            if (typeof texto === 'string') {
                campos[campo] = esMensajeHumano(texto) ? texto : MENSAJE_CAMPO_GENERICO;
            }
        }
    }

    return campos;
}

export function segundosRetryAfter(valor: string | null | undefined): number | null {
    if (!valor) {
        return null;
    }

    if (/^\d+$/.test(valor.trim())) {
        const n = Number.parseInt(valor, 10);

        return n > 0 ? n : null;
    }

    const fecha = Date.parse(valor);

    return Number.isFinite(fecha) ? Math.max(1, Math.ceil((fecha - Date.now()) / 1000)) : null;
}

export function errorDesdeRespuesta(estado: number, cuerpo: unknown, retryAfter: string | null = null): ErrorApi {
    const sobre = (cuerpo && typeof cuerpo === 'object' ? cuerpo : {}) as SobreError;
    const detalles = sobre.error?.detalles ?? sobre.errors ?? null;

    return new ErrorApi({
        estado,
        codigo: sobre.error?.codigo ?? tipoPorEstado(estado),
        mensaje: sobre.error?.mensaje ?? sobre.message ?? null,
        detalles,
        idCorrelacion: sobre.error?.id_correlacion ?? null,
        campos: camposDeDetalles(detalles),
        reintentarEn: segundosRetryAfter(retryAfter),
    });
}

export function errorDeRed(): ErrorApi {
    return new ErrorApi({ estado: 0, codigo: 'red' });
}

/** "datos.monto_recibido" → "monto recibido" cuando no hay etiqueta declarada. */
function etiquetaDeCampo(campo: string, etiquetas?: Record<string, string>): string {
    return etiquetas?.[campo] ?? (campo.split('.').pop() ?? campo).replace(/_/g, ' ');
}

/** Un campo: su mensaje. Varios: "Revisa 2 campos: correo electrónico y contraseña." */
export function resumenValidacion(campos: Record<string, string>, etiquetas?: Record<string, string>): string {
    const claves = Object.keys(campos);

    if (claves.length === 0) {
        return MENSAJES.validacion;
    }

    if (claves.length === 1) {
        const mensaje = campos[claves[0]];

        return mensaje === MENSAJE_CAMPO_GENERICO ? `Revisa el campo ${etiquetaDeCampo(claves[0], etiquetas)}.` : mensaje;
    }

    const nombres = claves.map((c) => etiquetaDeCampo(c, etiquetas));
    const lista = `${nombres.slice(0, -1).join(', ')} y ${nombres[nombres.length - 1]}`;

    return `Revisa ${claves.length} campos: ${lista}.`;
}

export function mensajeEspera(segundos: number | null): string {
    if (!segundos) {
        return MENSAJES.limite;
    }

    return `Hiciste muchos intentos. Espera ${segundos} ${segundos === 1 ? 'segundo' : 'segundos'} para volver a intentar.`;
}

/** Mensaje humano para EstadoError, toasts y avisos. */
export function mensajeDeError(error: unknown, etiquetas?: Record<string, string>): string {
    if (!(error instanceof ErrorApi)) {
        if (error instanceof TypeError || (error instanceof DOMException && error.name === 'TimeoutError')) {
            return MENSAJES.red;
        }

        return MENSAJES.desconocido;
    }

    switch (error.tipo) {
        case 'conflicto':
            return error.mensajeServidor ?? MENSAJES.conflicto;
        case 'validacion':
            return Object.keys(error.campos).length > 0 ? resumenValidacion(error.campos, etiquetas) : (error.mensajeServidor ?? MENSAJES.validacion);
        case 'limite':
            return mensajeEspera(error.reintentarEn);
        case 'servidor':
            return error.idCorrelacion ? `${MENSAJES.servidor} Folio: ${error.idCorrelacion}` : MENSAJES.servidor;
        case 'desconocido':
            return error.mensajeServidor ?? MENSAJES.desconocido;
        default:
            return MENSAJES[error.tipo];
    }
}
