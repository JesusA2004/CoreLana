import { afterEach, describe, expect, it } from 'vitest';
import { api, construirUrl, ErrorApi, obtenerConEtag, usarFetch, uuidv7 } from '@/lib/api';

type Llamada = { url: string; init: RequestInit };

function simular(estado: number, cuerpo: unknown, cabeceras: Record<string, string> = {}): Llamada[] {
    const llamadas: Llamada[] = [];
    usarFetch((async (url: RequestInfo | URL, init?: RequestInit) => {
        llamadas.push({ url: url instanceof Request ? url.url : url.toString(), init: init ?? {} });

        return new Response(estado === 304 || estado === 204 ? null : JSON.stringify(cuerpo), {
            status: estado,
            headers: { 'Content-Type': 'application/json', ...cabeceras },
        });
    }) as typeof fetch);

    return llamadas;
}

const cabecera = (l: Llamada, nombre: string) => (l.init.headers as Record<string, string>)[nombre];

afterEach(() => usarFetch(null));

describe('cliente API', () => {
    it('rutas relativas van bajo /api/v1 y los arreglos como clave[]', () => {
        expect(construirUrl('creditos', { 'estado': ['vigente', 'vencido'], vacio: '', por_pagina: 50 })).toBe(
            '/api/v1/creditos?estado%5B%5D=vigente&estado%5B%5D=vencido&por_pagina=50',
        );
        expect(construirUrl('/login')).toBe('/login');
    });

    it('las operaciones financieras mandan Idempotency-Key y la reutilizan', async () => {
        const llamadas = simular(201, { data: { uuid: 'x' } });
        const clave = uuidv7();
        await api.financiero('pagos/caja', { monto: '100.00' }, clave);
        await api.financiero('pagos/caja', { monto: '100.00' }, clave);
        expect(cabecera(llamadas[0], 'Idempotency-Key')).toBe(clave);
        expect(cabecera(llamadas[1], 'Idempotency-Key')).toBe(clave);
        expect(llamadas[0].init.method).toBe('POST');
        expect(llamadas[0].init.body).toBe('{"monto":"100.00"}');
    });

    it('uuidv7 tiene versión 7 y variante RFC', () => {
        expect(uuidv7()).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
    });

    it.each([
        [403, 'prohibido'],
        [404, 'no_encontrado'],
        [409, 'conflicto'],
        [422, 'validacion'],
        [429, 'limite'],
        [500, 'servidor'],
    ])('%i se convierte en ErrorApi tipo %s', async (estado, tipo) => {
        simular(estado, { error: { codigo: 'x', mensaje: 'Esta caja ya está abierta.', detalles: { monto: ['Escribe el monto.'] } } }, { 'Retry-After': '30' });
        const e = await api.get('caja/mi-caja').catch((x: unknown) => x);
        expect(e).toBeInstanceOf(ErrorApi);
        expect((e as ErrorApi).tipo).toBe(tipo);

        if (estado === 422) {
            expect((e as ErrorApi).campos).toEqual({ monto: 'Escribe el monto.' });
        }

        if (estado === 429) {
            expect((e as ErrorApi).reintentarEn).toBe(30);
        }
    });

    it('sin red lanza ErrorApi tipo red', async () => {
        usarFetch((async () => {
            throw new TypeError('Failed to fetch');
        }) as typeof fetch);
        const e = (await api.get('caja/mi-caja').catch((x: unknown) => x)) as ErrorApi;
        expect(e.tipo).toBe('red');
    });

    it('ETag: manda If-None-Match y entiende 304', async () => {
        const llamadas = simular(304, null, { ETag: '"v1"' });
        const r = await obtenerConEtag('reportes/progreso/x', '"v1"');
        expect(cabecera(llamadas[0], 'If-None-Match')).toBe('"v1"');
        expect(r.modificado).toBe(false);
        expect(r.etag).toBe('"v1"');
    });
});
