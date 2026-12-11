// Búsqueda de clientes (pg_trgm / hash de búsqueda) + ficha + paginación por cursor.
import http from 'k6/http';
import { sleep } from 'k6';
import { opciones, pensar } from '../lib/config.js';
import { NOMBRES, RUTAS } from '../lib/endpoints.js';
import { cerrarSesiones, iniciarSesionPool, usuarioDelVu } from '../lib/auth.js';
import { alAzar, cabeceras, cargarDatos, leer, url, verificar } from '../lib/utilidades.js';

const clientes = cargarDatos('clientes');

export const options = opciones({ tipos: ['lectura'] });

export function setup() {
    return iniciarSesionPool(['ejecutivo', 'cajero', 'gerente_sucursal']);
}

export function flujoBusquedaClientes(datos) {
    const u = usuarioDelVu(datos);
    const c = alAzar(clientes);
    const q = encodeURIComponent(c.termino_busqueda);
    const res = http.get(url(`${RUTAS.clientes}?q=${q}&por_pagina=20`), cabeceras(u.token, { tipo: 'lectura', nombre: 'GET /clientes?q' }));
    verificar(res, 'buscar clientes');

    // Segunda página si hay cursor (paginación por cursor, nunca OFFSET).
    const cursor = leer(res, 'meta.next_cursor');
    if (cursor) {
        verificar(
            http.get(url(`${RUTAS.clientes}?q=${q}&por_pagina=20&cursor=${encodeURIComponent(cursor)}`), cabeceras(u.token, { tipo: 'lectura', nombre: 'GET /clientes?q&cursor' })),
            'buscar clientes pág. 2',
        );
    }
    verificar(http.get(url(RUTAS.cliente(c.uuid)), cabeceras(u.token, { tipo: 'lectura', nombre: NOMBRES.cliente })), 'ficha cliente', [200, 403, 404]);
}

export default function (datos) {
    flujoBusquedaClientes(datos);
    sleep(pensar(1, 4));
}

export function teardown(datos) {
    cerrarSesiones(datos);
}
