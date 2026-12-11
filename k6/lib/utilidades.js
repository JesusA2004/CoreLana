// Utilidades comunes: UUID, cabeceras, verificaciones, datos de prueba.
import { check } from 'k6';
import { SharedArray } from 'k6/data';
import exec from 'k6/execution';
import { BASE_URL } from './config.js';

/** UUIDv4 para Idempotency-Key (no criptográficamente relevante para la prueba). */
export function uuidv4() {
    const b = new Uint8Array(16);
    if (typeof crypto !== 'undefined' && crypto.getRandomValues) {
        crypto.getRandomValues(b);
    } else {
        for (let i = 0; i < 16; i++) b[i] = Math.floor(Math.random() * 256);
    }
    b[6] = (b[6] & 0x0f) | 0x40;
    b[8] = (b[8] & 0x3f) | 0x80;
    const h = Array.from(b, (x) => x.toString(16).padStart(2, '0')).join('');
    return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
}

export function url(ruta) {
    return `${BASE_URL}${ruta}`;
}

/**
 * Parámetros de solicitud con cabeceras estándar.
 * @param {string|null} token  Bearer de Sanctum
 * @param {object} o
 * @param {string} o.tipo         etiqueta para umbrales (lectura, financiera, ...)
 * @param {string} [o.nombre]     etiqueta `name` (agrupa URLs con UUID)
 * @param {string} [o.idempotencia] valor de Idempotency-Key
 */
export function cabeceras(token, { tipo, nombre, idempotencia } = {}) {
    const headers = {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Correlation-Id': `k6-${uuidv4()}`,
    };
    if (token) headers.Authorization = `Bearer ${token}`;
    if (idempotencia) headers['Idempotency-Key'] = idempotencia;
    const tags = { tipo: tipo || 'lectura' };
    if (nombre) tags.name = nombre;
    return { headers, tags };
}

/** check() por estado HTTP permitido; devuelve true/false. */
export function verificar(res, etiqueta, estados = [200]) {
    return check(res, {
        [`${etiqueta}: estado ${estados.join('|')}`]: (r) => estados.indexOf(r.status) !== -1,
    });
}

/** Lee un valor del cuerpo JSON por ruta "data.uuid"; null si no existe o no es JSON. */
export function leer(res, ruta) {
    let cuerpo;
    try {
        cuerpo = res.json();
    } catch (_) {
        return null;
    }
    let v = cuerpo;
    for (const p of ruta.split('.')) {
        if (v === null || v === undefined) return null;
        v = v[p];
    }
    return v === undefined ? null : v;
}

/**
 * Carga un archivo de datos (k6/datos/<nombre>.example.json, o <nombre>.json si
 * DATOS_GENERADOS=1 — producidos por `php artisan corelana:datos-sinteticos`).
 * DATOS_DIR permite apuntar a otra carpeta. Debe llamarse en contexto init.
 */
export function cargarDatos(nombre) {
    const archivo = __ENV.DATOS_GENERADOS === '1' ? `${nombre}.json` : `${nombre}.example.json`;
    const ruta = __ENV.DATOS_DIR ? `${__ENV.DATOS_DIR.replace(/\/+$/, '')}/${archivo}` : import.meta.resolve(`../datos/${archivo}`);
    return new SharedArray(nombre, () => {
        const datos = JSON.parse(open(ruta));
        if (!Array.isArray(datos) || datos.length === 0) {
            throw new Error(`Datos vacíos o inválidos: ${ruta}`);
        }
        return datos;
    });
}

export function alAzar(lista) {
    return lista[Math.floor(Math.random() * lista.length)];
}

/** Elemento estable por VU (cada VU trabaja sobre "su" registro). */
export function porVu(lista) {
    return lista[(exec.vu.idInTest - 1) % lista.length];
}

/** Monto decimal como cadena con 2 decimales (nunca float en el contrato). */
export function monto(centavos) {
    const c = Math.max(0, Math.round(centavos));
    return `${Math.floor(c / 100)}.${String(c % 100).padStart(2, '0')}`;
}

/** Convierte "1250.50" a centavos enteros para comparar sin float. */
export function aCentavos(cadena) {
    if (cadena === null || cadena === undefined) return null;
    const m = String(cadena).match(/^(-?)(\d+)(?:\.(\d{1,2})\d*)?$/);
    if (!m) return null;
    const c = parseInt(m[2], 10) * 100 + parseInt((m[3] || '0').padEnd(2, '0'), 10);
    return m[1] === '-' ? -c : c;
}

/** Fecha ISO-8601 con zona (timestamptz). */
export function ahoraIso(desplazamientoMs = 0) {
    return new Date(Date.now() + desplazamientoMs).toISOString();
}
