// Consulta de crédito: detalle, saldos, calendario y movimientos (lecturas del primario
// para saldos; el resto puede ir a réplica con sticky).
import http from 'k6/http';
import { check, group, sleep } from 'k6';
import { opciones, pensar } from '../lib/config.js';
import { NOMBRES, RUTAS } from '../lib/endpoints.js';
import { cerrarSesiones, iniciarSesionPool, usuarioDelVu } from '../lib/auth.js';
import { alAzar, cabeceras, cargarDatos, leer, url, verificar } from '../lib/utilidades.js';

const creditos = cargarDatos('creditos');

export const options = opciones({ tipos: ['lectura'] });

export function setup() {
    return iniciarSesionPool(['ejecutivo', 'cajero', 'gestor', 'gerente_sucursal']);
}

export function flujoConsultaCreditos(datos) {
    const u = usuarioDelVu(datos);
    const cr = alAzar(creditos);
    const p = (nombre) => cabeceras(u.token, { tipo: 'lectura', nombre });
    group('consulta crédito', () => {
        verificar(http.get(url(RUTAS.credito(cr.uuid)), p(NOMBRES.credito)), 'crédito', [200, 403]);
        const saldos = http.get(url(RUTAS.creditoSaldos(cr.uuid)), p(NOMBRES.creditoSaldos));
        verificar(saldos, 'saldos', [200, 403]);
        // Contrato: montos como cadena decimal, nunca número.
        const exigible = leer(saldos, 'data.saldo_exigible');
        if (saldos.status === 200) {
            check(exigible, { 'saldo_exigible es cadena decimal': (v) => typeof v === 'string' && /^-?\d+\.\d{2}$/.test(v) });
        }
        const respuestas = http.batch([
            ['GET', url(RUTAS.creditoCalendario(cr.uuid)), null, p(NOMBRES.creditoCalendario)],
            ['GET', url(`${RUTAS.creditoMovimientos(cr.uuid)}?por_pagina=50`), null, p(NOMBRES.creditoMovimientos)],
        ]);
        verificar(respuestas[0], 'calendario', [200, 403]);
        verificar(respuestas[1], 'movimientos', [200, 403]);
    });
}

export default function (datos) {
    flujoConsultaCreditos(datos);
    sleep(pensar(2, 5));
}

export function teardown(datos) {
    cerrarSesiones(datos);
}
