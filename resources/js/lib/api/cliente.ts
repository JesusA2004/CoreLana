/**
 * Cliente tipado de la API v1 (/api/v1) para la UI web.
 *
 * - Autenticación Sanctum SPA por cookie de sesión (mismo origen, `credentials: 'same-origin'`)
 *   + cabecera `X-XSRF-TOKEN` tomada de la cookie `XSRF-TOKEN` que emite Laravel.
 * - Operaciones financieras: cabecera `Idempotency-Key` (UUIDv7). La clave se genera al abrir
 *   el diálogo/acción y se REUTILIZA en reintentos para que el backend devuelva el resultado
 *   original en lugar de duplicar la operación.
 * - Errores: siempre `ErrorApi` (403/409/422/... con el sobre del backend).
 * - Lecturas con ETag: `obtenerConEtag()` envía `If-None-Match` y entiende 304.
 */

import { errorDeRed, errorDesdeRespuesta } from './errores';

export const BASE_API = '/api/v1';

export type Metodo = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';

export type ValorConsulta = string | number | boolean | null | undefined | (string | number)[];

export type OpcionesSolicitud = {
    consulta?: Record<string, ValorConsulta>;
    cuerpo?: unknown;
    /** `true` genera una clave nueva; una cadena usa esa clave (reintentos). */
    idempotencia?: boolean | string;
    cabeceras?: Record<string, string>;
    senal?: AbortSignal;
    etag?: string | null;
};

export type RespuestaCruda<T> = {
    estado: number;
    datos: T | null;
    etag: string | null;
    cabeceras: Headers;
};

type FuncionFetch = typeof fetch;

let fetchImpl: FuncionFetch | null = null;

/** Solo para pruebas: inyecta un `fetch` simulado. */
export function usarFetch(impl: FuncionFetch | null): void {
    fetchImpl = impl;
}

function obtenerFetch(): FuncionFetch {
    return fetchImpl ?? globalThis.fetch.bind(globalThis);
}

/** UUIDv7 (RFC 9562): 48 bits de milisegundos + aleatorio. */
export function uuidv7(ahora: number = Date.now()): string {
    const bytes = new Uint8Array(16);
    globalThis.crypto.getRandomValues(bytes);

    let ms = ahora;

    for (let i = 5; i >= 0; i--) {
        bytes[i] = ms % 256;
        ms = Math.floor(ms / 256);
    }

    bytes[6] = (bytes[6] & 0x0f) | 0x70;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;

    const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');

    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

export function leerCookie(nombre: string): string | null {
    if (typeof document === 'undefined') {
        return null;
    }

    const par = document.cookie
        .split('; ')
        .find((c) => c.startsWith(`${nombre}=`));

    return par ? decodeURIComponent(par.slice(nombre.length + 1)) : null;
}

export function construirUrl(ruta: string, consulta?: Record<string, ValorConsulta>): string {
    // Rutas relativas ("caja/mi-caja") van bajo /api/v1; las absolutas ("/seguridad/sesiones",
    // "/api/v1/...") se usan tal cual (rutas web JSON de la sesión de navegador).
    const base = ruta.startsWith('http') || ruta.startsWith('/') ? ruta : `${BASE_API}/${ruta}`;

    if (!consulta) {
        return base;
    }

    const params = new URLSearchParams();

    for (const [clave, valor] of Object.entries(consulta)) {
        if (valor === undefined || valor === null || valor === '') {
            continue;
        }

        if (Array.isArray(valor)) {
            for (const v of valor) {
                params.append(`${clave}[]`, String(v));
            }
        } else {
            params.append(clave, typeof valor === 'boolean' ? (valor ? '1' : '0') : String(valor));
        }
    }

    const texto = params.toString();

    return texto ? `${base}${base.includes('?') ? '&' : '?'}${texto}` : base;
}

export function cabecerasBase(metodo: Metodo, opciones: OpcionesSolicitud): Record<string, string> {
    const cabeceras: Record<string, string> = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...opciones.cabeceras,
    };

    if (opciones.cuerpo !== undefined && !(opciones.cuerpo instanceof FormData)) {
        cabeceras['Content-Type'] = 'application/json';
    }

    if (metodo !== 'GET') {
        const xsrf = leerCookie('XSRF-TOKEN');

        if (xsrf) {
            cabeceras['X-XSRF-TOKEN'] = xsrf;
        }
    }

    if (opciones.idempotencia) {
        cabeceras['Idempotency-Key'] =
            typeof opciones.idempotencia === 'string' ? opciones.idempotencia : uuidv7();
    }

    if (opciones.etag) {
        cabeceras['If-None-Match'] = opciones.etag;
    }

    return cabeceras;
}

async function leerCuerpo(respuesta: Response): Promise<unknown> {
    if (respuesta.status === 204 || respuesta.status === 304) {
        return null;
    }

    const tipo = respuesta.headers.get('Content-Type') ?? '';

    if (tipo.includes('application/json')) {
        try {
            return await respuesta.json();
        } catch {
            return null;
        }
    }

    return null;
}

export async function solicitarCrudo<T>(
    metodo: Metodo,
    ruta: string,
    opciones: OpcionesSolicitud = {},
): Promise<RespuestaCruda<T>> {
    let respuesta: Response;

    try {
        respuesta = await obtenerFetch()(construirUrl(ruta, opciones.consulta), {
            method: metodo,
            credentials: 'same-origin',
            headers: cabecerasBase(metodo, opciones),
            body:
                opciones.cuerpo === undefined
                    ? undefined
                    : opciones.cuerpo instanceof FormData
                      ? opciones.cuerpo
                      : JSON.stringify(opciones.cuerpo),
            signal: opciones.senal,
        });
    } catch (causa) {
        if (causa instanceof DOMException && causa.name === 'AbortError') {
            throw causa;
        }

        throw errorDeRed();
    }

    const cuerpo = await leerCuerpo(respuesta);

    if (!respuesta.ok && respuesta.status !== 304) {
        const error = errorDesdeRespuesta(respuesta.status, cuerpo, respuesta.headers.get('Retry-After'));
        notificarError(error.estado);
        throw error;
    }

    return {
        estado: respuesta.status,
        datos: cuerpo as T | null,
        etag: respuesta.headers.get('ETag'),
        cabeceras: respuesta.headers,
    };
}

export async function solicitar<T>(
    metodo: Metodo,
    ruta: string,
    opciones: OpcionesSolicitud = {},
): Promise<T> {
    const r = await solicitarCrudo<T>(metodo, ruta, opciones);

    return r.datos as T;
}

type EscuchaError = (estado: number) => void;
const escuchas = new Set<EscuchaError>();

/** Registra un manejador global (p. ej. 401/419 → redirigir a login). */
export function alErrorApi(escucha: EscuchaError): () => void {
    escuchas.add(escucha);

    return () => escuchas.delete(escucha);
}

function notificarError(estado: number): void {
    for (const e of escuchas) {
        e(estado);
    }
}

export const api = {
    get: <T>(ruta: string, consulta?: Record<string, ValorConsulta>, senal?: AbortSignal) =>
        solicitar<T>('GET', ruta, { consulta, senal }),
    post: <T>(ruta: string, cuerpo?: unknown, opciones: Omit<OpcionesSolicitud, 'cuerpo'> = {}) =>
        solicitar<T>('POST', ruta, { ...opciones, cuerpo }),
    put: <T>(ruta: string, cuerpo?: unknown, opciones: Omit<OpcionesSolicitud, 'cuerpo'> = {}) =>
        solicitar<T>('PUT', ruta, { ...opciones, cuerpo }),
    patch: <T>(ruta: string, cuerpo?: unknown, opciones: Omit<OpcionesSolicitud, 'cuerpo'> = {}) =>
        solicitar<T>('PATCH', ruta, { ...opciones, cuerpo }),
    delete: <T>(ruta: string, opciones: OpcionesSolicitud = {}) =>
        solicitar<T>('DELETE', ruta, opciones),
    /** POST financiero: exige clave de idempotencia (generada por la acción, reutilizable). */
    financiero: <T>(ruta: string, cuerpo: unknown, clave: string, cabeceras?: Record<string, string>) =>
        solicitar<T>('POST', ruta, { cuerpo, idempotencia: clave, cabeceras }),
};

/** GET condicional: devuelve `null` en `datos` si el servidor respondió 304. */
export async function obtenerConEtag<T>(
    ruta: string,
    etag: string | null,
    senal?: AbortSignal,
): Promise<{ modificado: boolean; datos: T | null; etag: string | null }> {
    const r = await solicitarCrudo<T>('GET', ruta, { etag, senal });

    return {
        modificado: r.estado !== 304,
        datos: r.datos,
        etag: r.etag ?? etag,
    };
}
