// Operación de caja: abrir sesión -> movimientos (ingreso/egreso) -> arqueo -> cierre.
// Cada operación financiera lleva su Idempotency-Key. Cada VU usa SU caja (porVu) porque
// una caja admite una sola sesión abierta: dos VUs sobre la misma caja producirían 409
// esperados y falsearían la latencia.
import http from 'k6/http';
import { group, sleep } from 'k6';
import { Counter } from 'k6/metrics';
import { opciones, pensar } from '../lib/config.js';
import { NOMBRES, RUTAS } from '../lib/endpoints.js';
import { cerrarSesiones, iniciarSesionPool, usuarioDelVu } from '../lib/auth.js';
import { aCentavos, cabeceras, cargarDatos, leer, monto, porVu, url, uuidv4, verificar } from '../lib/utilidades.js';

const cajas = cargarDatos('cajas');
const MOVIMIENTOS = parseInt(__ENV.MOVIMIENTOS_POR_SESION || '10', 10);

export const diferenciasArqueo = new Counter('caja_diferencias_arqueo');

http.setResponseCallback(http.expectedStatuses({ min: 200, max: 299 }, 409, 422));

// VUS no debe superar el número de cajas del dataset.
export const options = opciones({ tipos: ['financiera'], vus: Math.min(parseInt(__ENV.VUS || '10', 10), cajas.length) });

export function setup() {
    return iniciarSesionPool(['cajero']);
}

export function flujoCaja(datos) {
    const u = usuarioDelVu(datos);
    const caja = porVu(cajas);
    const fin = (nombre, llave) => cabeceras(u.token, { tipo: 'financiera', nombre, idempotencia: llave || uuidv4() });

    let sesion = null;
    group('abrir sesión', () => {
        const res = http.post(url(RUTAS.cajaSesiones), JSON.stringify({ caja_uuid: caja.uuid, fondo_inicial: caja.fondo_inicial }), fin('POST /caja/sesiones'));
        // 409: la caja ya tiene sesión abierta (corrida previa interrumpida).
        if (verificar(res, 'abrir sesión', [200, 201, 409])) sesion = leer(res, 'data.uuid');
    });
    if (!sesion) return;

    let neto = 0;
    group('movimientos', () => {
        for (let i = 0; i < MOVIMIENTOS; i++) {
            const centavos = 1000 + Math.floor(Math.random() * 50000);
            const tipo = i % 4 === 3 ? 'egreso' : 'ingreso'; // TODO(backend): confirmar tipos de movimiento de caja
            const res = http.post(
                url(RUTAS.cajaSesionMovimientos(sesion)),
                JSON.stringify({ tipo, concepto: 'k6-prueba', monto: monto(centavos), referencia: `k6-${__ENV.K6_CORRIDA || 'local'}` }),
                fin(NOMBRES.cajaSesionMovimientos),
            );
            if (verificar(res, 'movimiento caja', [200, 201, 422])) {
                if (res.status !== 422) neto += tipo === 'ingreso' ? centavos : -centavos;
            }
            sleep(pensar(0.5, 2));
        }
    });

    group('arqueo y cierre', () => {
        // Arqueo con el efectivo esperado (fondo + neto). El backend calcula la diferencia.
        const esperado = aCentavos(caja.fondo_inicial) + neto;
        const arqueo = http.post(
            url(RUTAS.cajaSesionArqueos(sesion)),
            JSON.stringify({ efectivo_contado: monto(esperado), denominaciones: [] }), // TODO(backend): confirmar desglose de denominaciones
            fin(NOMBRES.cajaSesionArqueos),
        );
        verificar(arqueo, 'arqueo', [200, 201]);
        const diferencia = leer(arqueo, 'data.diferencia');
        if (diferencia !== null && diferencia !== '0.00') diferenciasArqueo.add(1);

        const cierre = http.post(url(RUTAS.cajaSesionCerrar(sesion)), JSON.stringify({ efectivo_contado: monto(esperado) }), fin(NOMBRES.cajaSesionCerrar));
        verificar(cierre, 'cerrar sesión', [200, 201]);
    });
}

export default function (datos) {
    flujoCaja(datos);
    sleep(pensar(2, 5));
}

export function teardown(datos) {
    cerrarSesiones(datos);
}
