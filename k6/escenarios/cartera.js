// Cartera asignada (gestor) y resumen por bucket de mora (gerente). Recorre todas las
// páginas por cursor para medir el costo completo de "descargar mi cartera".
import http from 'k6/http';
import { sleep } from 'k6';
import { opciones, pensar } from '../lib/config.js';
import { RUTAS } from '../lib/endpoints.js';
import { cerrarSesiones, iniciarSesionPool, usuarioDelVu } from '../lib/auth.js';
import { cabeceras, leer, url, verificar } from '../lib/utilidades.js';

const MAX_PAGINAS = parseInt(__ENV.MAX_PAGINAS || '20', 10);

export const options = opciones({ tipos: ['lectura'] });

export function setup() {
    return iniciarSesionPool(['gestor', 'gerente_sucursal', 'supervisor']);
}

export function flujoCartera(datos) {
    const u = usuarioDelVu(datos);
    let cursor = null;
    for (let i = 0; i < MAX_PAGINAS; i++) {
        const q = cursor ? `?por_pagina=100&cursor=${encodeURIComponent(cursor)}` : '?por_pagina=100';
        const res = http.get(url(RUTAS.cartera + q), cabeceras(u.token, { tipo: 'lectura', nombre: 'GET /cobranza/cartera' }));
        if (!verificar(res, 'cartera página')) break;
        cursor = leer(res, 'meta.next_cursor');
        if (!cursor) break;
    }
    verificar(http.get(url(RUTAS.carteraResumen), cabeceras(u.token, { tipo: 'lectura', nombre: 'GET /cobranza/cartera/resumen' })), 'resumen cartera', [200, 403]);
}

export default function (datos) {
    flujoCartera(datos);
    sleep(pensar(3, 8));
}

export function teardown(datos) {
    cerrarSesiones(datos);
}
