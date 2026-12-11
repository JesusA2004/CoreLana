// Pagos CONCURRENTES sobre el MISMO crédito + reintentos duplicados.
//
// Valida invariantes financieros bajo contención (lockForUpdate sobre el crédito):
//   1. N VUs pagan simultáneamente el mismo crédito con llaves DISTINTAS:
//      las aplicaciones se serializan; ninguna deja saldo negativo (sin sobrepago).
//   2. Reintento con la MISMA Idempotency-Key y mismo cuerpo -> mismo pago (uuid) o 409 si
//      el original sigue en curso. Nunca un segundo pago.
//   3. Dos solicitudes simultáneas con la MISMA llave (http.batch) -> a lo sumo un pago.
//   4. Misma llave con cuerpo DISTINTO -> rechazo (409/422), nunca un pago nuevo.
//   5. teardown: saldo_inicial - saldo_final == suma de pagos aplicados de esta corrida.
//
// Requisitos: crédito de staging dedicado (CREDITO_UUID) que ninguna otra prueba toque
// durante la corrida; usuarios cajero. NO usa los perfiles ESCENARIO: es una prueba de
// corrección bajo concurrencia. Ejemplo:
//   k6 run -e BASE_URL=https://staging.example -e CREDITO_UUID=... -e CONCURRENCIA=50 -e MONTO=100.00 k6/escenarios/pagos-concurrentes.js
//
// TODO(backend): confirmar política de sobrepago. Se asume que un pago mayor al saldo
// exigible se rechaza con 422; si el negocio decide "saldo a favor", ajustar la
// verificación 'sin saldo negativo' por la del saldo a favor.
import http from 'k6/http';
import { check, fail } from 'k6';
import { Counter } from 'k6/metrics';
import { NOMBRES, RUTAS } from '../lib/endpoints.js';
import { cerrarSesiones, iniciarSesionPool, usuarioDelVu } from '../lib/auth.js';
import { aCentavos, cabeceras, cargarDatos, leer, url, uuidv4, verificar } from '../lib/utilidades.js';

const creditos = cargarDatos('creditos');
const CONCURRENCIA = parseInt(__ENV.CONCURRENCIA || '20', 10);
const MONTO = __ENV.MONTO || '100.00';
const MONTO_C = aCentavos(MONTO);

export const duplicadosDetectados = new Counter('duplicados_detectados');
export const inconsistencias = new Counter('inconsistencias');
export const pagosAplicados = new Counter('pagos_aplicados');
export const pagosRechazados = new Counter('pagos_rechazados_negocio');

// 409 (en curso / llave reutilizada) y 422 (regla de negocio) son respuestas esperadas.
http.setResponseCallback(http.expectedStatuses({ min: 200, max: 299 }, 409, 422));

export const options = {
    scenarios: {
        contencion: {
            executor: 'per-vu-iterations',
            vus: CONCURRENCIA,
            iterations: 1,
            maxDuration: '5m',
        },
    },
    thresholds: {
        inconsistencias: ['count==0'],
        http_req_failed: ['rate<0.01'],
        'http_req_duration{tipo:financiera}': ['p(99)<5000'],
        checks: ['rate>0.99'],
    },
    summaryTrendStats: ['avg', 'med', 'p(95)', 'p(99)', 'max'],
    tags: { escenario: 'pagos-concurrentes' },
};

function saldoExigible(token, creditoUuid) {
    const res = http.get(url(RUTAS.creditoSaldos(creditoUuid)), cabeceras(token, { tipo: 'lectura', nombre: NOMBRES.creditoSaldos }));
    if (res.status !== 200) return null;
    return aCentavos(leer(res, 'data.saldo_exigible'));
}

export function setup() {
    const datos = iniciarSesionPool(['cajero']);
    datos.credito = __ENV.CREDITO_UUID || creditos[0].uuid;
    datos.corrida = `k6-conc-${uuidv4().slice(0, 8)}`;
    datos.saldoInicial = saldoExigible(datos.usuarios[0].token, datos.credito);
    if (datos.saldoInicial === null) fail(`No se pudo leer el saldo inicial del crédito ${datos.credito}`);
    console.log(`Corrida ${datos.corrida}: saldo inicial ${datos.saldoInicial} centavos, ${CONCURRENCIA} VUs x ${MONTO}`);
    return datos;
}

function cuerpo(datos, montoTexto) {
    return JSON.stringify({ credito_uuid: datos.credito, monto: montoTexto, medio_pago: 'efectivo', referencia: datos.corrida, canal: 'caja' });
}

function postPago(token, llave, body) {
    return http.post(url(RUTAS.pagos), body, cabeceras(token, { tipo: 'financiera', nombre: 'POST /pagos', idempotencia: llave }));
}

function exito(r) {
    return r.status === 200 || r.status === 201;
}

export default function (datos) {
    const u = usuarioDelVu(datos);
    const body = cuerpo(datos, MONTO);

    // 1) Pago con llave propia; todos los VUs arrancan a la vez.
    const llave = uuidv4();
    const res = postPago(u.token, llave, body);
    verificar(res, 'pago concurrente', [200, 201, 409, 422]);
    if (res.status === 422) pagosRechazados.add(1);
    if (exito(res)) {
        pagosAplicados.add(1);
        const pagoUuid = leer(res, 'data.uuid');

        // 2) Reintento con la MISMA llave y mismo cuerpo.
        const rep = postPago(u.token, llave, body);
        verificar(rep, 'reintento misma llave', [200, 201, 409]);
        if (exito(rep)) {
            if (leer(rep, 'data.uuid') === pagoUuid) {
                duplicadosDetectados.add(1);
            } else {
                inconsistencias.add(1);
                console.error(`Reintento con llave ${llave} creó otro pago: ${leer(rep, 'data.uuid')} != ${pagoUuid}`);
            }
        }

        // 4) Misma llave, cuerpo distinto: debe rechazarse.
        const alterado = postPago(u.token, llave, cuerpo(datos, '1.00'));
        check(alterado, { 'llave reutilizada con otro cuerpo -> 409/422': (r) => r.status === 409 || r.status === 422 });
        if (exito(alterado) && leer(alterado, 'data.uuid') !== pagoUuid) {
            inconsistencias.add(1);
            console.error(`Llave ${llave} con cuerpo distinto generó un pago nuevo`);
        }
    }

    // 3) Dos solicitudes simultáneas con una misma llave nueva.
    const llaveDoble = uuidv4();
    const p = cabeceras(u.token, { tipo: 'financiera', nombre: 'POST /pagos', idempotencia: llaveDoble });
    const par = http.batch([
        ['POST', url(RUTAS.pagos), body, p],
        ['POST', url(RUTAS.pagos), body, p],
    ]);
    const exitosos = par.filter(exito);
    const uuids = {};
    exitosos.forEach((r) => (uuids[leer(r, 'data.uuid')] = true));
    const distintos = Object.keys(uuids).length;
    if (distintos > 1) {
        inconsistencias.add(1);
        console.error(`Llave ${llaveDoble} enviada en paralelo creó ${distintos} pagos`);
    }
    if (exitosos.length === 2 && distintos === 1) duplicadosDetectados.add(1);
    if (distintos >= 1) pagosAplicados.add(1);
    par.filter((r) => r.status === 422).forEach(() => pagosRechazados.add(1));
}

export function teardown(datos) {
    const token = datos.usuarios[0].token;
    const saldoFinal = saldoExigible(token, datos.credito);

    // Suma de pagos APLICADOS de esta corrida (referencia = corrida), paginando por cursor.
    let suma = 0;
    let n = 0;
    let cursor = null;
    for (let i = 0; i < 100; i++) {
        const q = `?referencia=${encodeURIComponent(datos.corrida)}&por_pagina=100${cursor ? `&cursor=${encodeURIComponent(cursor)}` : ''}`;
        const res = http.get(url(RUTAS.creditoPagos(datos.credito) + q), cabeceras(token, { tipo: 'lectura', nombre: NOMBRES.creditoPagos }));
        if (res.status !== 200) {
            inconsistencias.add(1);
            console.error(`No se pudo listar pagos de la corrida (HTTP ${res.status})`);
            break;
        }
        const filas = leer(res, 'data') || [];
        for (const f of filas) {
            if (f.estado === 'aplicado') {
                suma += aCentavos(f.monto) || 0;
                n++;
            }
        }
        cursor = leer(res, 'meta.next_cursor');
        if (!cursor) break;
    }

    const ok = check(null, {
        'saldo final legible': () => saldoFinal !== null,
        'sin saldo negativo (sin sobrepago)': () => saldoFinal !== null && saldoFinal >= 0,
        'saldo_inicial - saldo_final == suma de pagos aplicados': () => saldoFinal !== null && datos.saldoInicial - saldoFinal === suma,
        'cada pago aplicado por el monto exacto': () => suma === n * MONTO_C,
        'pagos aplicados <= saldo inicial / monto': () => n <= Math.floor(datos.saldoInicial / MONTO_C),
    });
    if (!ok) inconsistencias.add(1);
    console.log(`Corrida ${datos.corrida}: ${n} pagos aplicados, suma ${suma}, saldo ${datos.saldoInicial} -> ${saldoFinal} (centavos)`);
    cerrarSesiones(datos);
}
