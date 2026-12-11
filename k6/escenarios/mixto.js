// Mezcla realista ponderada de todos los flujos (la prueba de referencia para capacity
// planning). TASA = iteraciones/seg TOTALES del sistema; cada flujo recibe TASA * peso.
// La ubicación se dimensiona aparte con EVENTOS_POR_SEG (ver ubicacion.js).
// Caja corre por VUs (una sesión por caja). Desembolsos solo si DESEMBOLSOS_SANDBOX=1.
//
//   k6 run -e BASE_URL=https://staging.example -e ESCENARIO=load -e TASA=50 -e EVENTOS_POR_SEG=100 k6/escenarios/mixto.js
//
// Pesos por defecto (sobrescribibles con PESOS_JSON='{"pagos":0.2,...}'):
import http from 'k6/http';
import { ESCENARIO, TASA, escenario, umbrales } from '../lib/config.js';
import { cerrarSesiones, iniciarSesion } from '../lib/auth.js';
import { cargarDatos } from '../lib/utilidades.js';
import { flujoAuth } from './auth.js';
import { flujoBusquedaClientes } from './busqueda-clientes.js';
import { flujoConsultaCreditos } from './consulta-creditos.js';
import { flujoCartera } from './cartera.js';
import { flujoPago } from './pagos.js';
import { flujoCaja } from './caja.js';
import { flujoDesembolso } from './desembolsos.js';
import { flujoSincronizacion } from './sincronizacion-movil.js';
import { flujoVisita } from './visitas.js';
import { flujoUbicacion } from './ubicacion.js';
import { flujoTableros } from './dashboards.js';
import { flujoExportacion } from './exportaciones.js';

const PESOS = Object.assign(
    {
        consulta_creditos: 0.3,
        busqueda_clientes: 0.18,
        pagos: 0.18,
        visitas: 0.12,
        cartera: 0.05,
        tableros: 0.06,
        sincronizacion: 0.04,
        auth: 0.04,
        exportaciones: 0.01,
        desembolsos: 0.02,
    },
    __ENV.PESOS_JSON ? JSON.parse(__ENV.PESOS_JSON) : {},
);
const EVENTOS_POR_SEG = parseFloat(__ENV.EVENTOS_POR_SEG || '50');
const LOTE = parseInt(__ENV.LOTE_PUNTOS || '10', 10);
const CON_DESEMBOLSOS = __ENV.DESEMBOLSOS_SANDBOX === '1';
const cajas = cargarDatos('cajas');
const usuarios = __ENV.TOKENS_JSON ? null : cargarDatos('usuarios');

http.setResponseCallback(http.expectedStatuses({ min: 200, max: 299 }, 409, 422, 429));

function porTasa(exec, peso) {
    return escenario({ modo: 'tasa', tasa: Math.max(0.1, TASA * peso), exec });
}

const scenarios = {
    consulta_creditos: porTasa('consultaCreditos', PESOS.consulta_creditos),
    busqueda_clientes: porTasa('busquedaClientes', PESOS.busqueda_clientes),
    pagos: porTasa('pagos', PESOS.pagos),
    visitas: porTasa('visitas', PESOS.visitas),
    cartera: porTasa('cartera', PESOS.cartera),
    tableros: porTasa('tableros', PESOS.tableros),
    sincronizacion: porTasa('sincronizacion', PESOS.sincronizacion),
    auth: porTasa('auth', PESOS.auth),
    exportaciones: porTasa('exportaciones', PESOS.exportaciones),
    ubicacion: escenario({ modo: 'tasa', tasa: Math.max(1, EVENTOS_POR_SEG / LOTE), exec: 'ubicacion' }),
    caja: escenario({ modo: 'vus', vus: Math.min(parseInt(__ENV.VUS_CAJA || '5', 10), cajas.length), exec: 'caja' }),
};
if (CON_DESEMBOLSOS) scenarios.desembolsos = porTasa('desembolsos', PESOS.desembolsos);

export const options = {
    scenarios,
    thresholds: umbrales(['lectura', 'escritura', 'financiera', 'ubicacion', 'sincronizacion', 'tablero', 'exportacion', 'auth'], {
        pagos_idempotencia_rota: ['count==0'],
        sync_operaciones_duplicadas: ['count==0'],
        reportes_fallidos: ['count==0'],
    }),
    summaryTrendStats: ['avg', 'min', 'med', 'p(90)', 'p(95)', 'p(99)', 'max'],
    userAgent: 'corelana-k6/1.0',
    tags: { escenario: ESCENARIO, mezcla: 'mixto' },
};

/** Login de todos los usuarios agrupados por rol. */
export function setup() {
    const max = parseInt(__ENV.USUARIOS_MAX || '200', 10);
    const lista = [];
    if (__ENV.TOKENS_JSON) {
        JSON.parse(__ENV.TOKENS_JSON).forEach((u) => lista.push(u));
    } else {
        const fuente = __ENV.USUARIOS_JSON ? JSON.parse(__ENV.USUARIOS_JSON) : usuarios;
        for (let i = 0; i < fuente.length && lista.length < max; i++) {
            const token = iniciarSesion(fuente[i].usuario, fuente[i].password);
            if (token) lista.push({ usuario: fuente[i].usuario, rol: fuente[i].rol, token });
        }
    }
    const porRol = {};
    lista.forEach((u) => {
        (porRol[u.rol] = porRol[u.rol] || []).push(u);
    });
    return { usuarios: lista, porRol };
}

function pool(datos, roles) {
    let r = [];
    roles.forEach((rol) => (r = r.concat(datos.porRol[rol] || [])));
    if (r.length === 0) throw new Error(`Sin usuarios con roles ${roles.join(',')} para la mezcla`);
    return { usuarios: r };
}

export const consultaCreditos = (d) => flujoConsultaCreditos(pool(d, ['ejecutivo', 'cajero', 'gestor', 'gerente_sucursal']));
export const busquedaClientes = (d) => flujoBusquedaClientes(pool(d, ['ejecutivo', 'cajero', 'gerente_sucursal']));
export const pagos = (d) => flujoPago(pool(d, ['cajero', 'gestor']));
export const visitas = (d) => flujoVisita(pool(d, ['gestor']));
export const cartera = (d) => flujoCartera(pool(d, ['gestor', 'gerente_sucursal', 'supervisor']));
export const tableros = (d) => flujoTableros(pool(d, ['gerente_sucursal', 'director', 'supervisor']));
export const sincronizacion = (d) => flujoSincronizacion(pool(d, ['gestor']));
export const auth = () => flujoAuth();
export const exportaciones = (d) => flujoExportacion(pool(d, ['gerente_sucursal', 'director', 'contador']));
export const ubicacion = (d) => flujoUbicacion(pool(d, ['gestor']));
export const caja = (d) => flujoCaja(pool(d, ['cajero']));
export const desembolsos = (d) => flujoDesembolso(pool(d, ['tesorero']));

export default function () {
    // Sin escenario por defecto: todo se ejecuta vía `exec` de cada escenario.
}

export function teardown(datos) {
    cerrarSesiones(datos);
}
