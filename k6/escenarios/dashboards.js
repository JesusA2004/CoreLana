// Tableros (dashboards) de cartera, cobranza y caja para gerentes/directores.
// Deben servirse desde snapshots/agregados precalculados o caché por empresa+ámbito,
// nunca agregando la cartera completa en línea. Este script detecta regresiones de eso.
import http from 'k6/http';
import { sleep } from 'k6';
import { opciones, pensar } from '../lib/config.js';
import { RUTAS } from '../lib/endpoints.js';
import { cerrarSesiones, iniciarSesionPool, usuarioDelVu } from '../lib/auth.js';
import { cabeceras, url, verificar } from '../lib/utilidades.js';

export const options = opciones({ tipos: ['tablero'] });

export function setup() {
    return iniciarSesionPool(['gerente_sucursal', 'director', 'supervisor']);
}

export function flujoTableros(datos) {
    const u = usuarioDelVu(datos);
    const p = (nombre) => cabeceras(u.token, { tipo: 'tablero', nombre });
    // Un tablero real dispara varias consultas en paralelo al cargar.
    const r = http.batch([
        ['GET', url(`${RUTAS.tableroCartera}?periodo=mes_actual`), null, p('GET /tableros/cartera')],
        ['GET', url(`${RUTAS.tableroCobranza}?periodo=hoy`), null, p('GET /tableros/cobranza')],
        ['GET', url(`${RUTAS.tableroCaja}?periodo=hoy`), null, p('GET /tableros/caja')],
    ]);
    verificar(r[0], 'tablero cartera', [200, 403]);
    verificar(r[1], 'tablero cobranza', [200, 403]);
    verificar(r[2], 'tablero caja', [200, 403]);
}

export default function (datos) {
    flujoTableros(datos);
    sleep(pensar(10, 30)); // refresco típico del usuario
}

export function teardown(datos) {
    cerrarSesiones(datos);
}
