// Desembolsos SIMULADOS: solo contra el adaptador sandbox del proveedor de dispersión.
// Solicita un desembolso idempotente y consulta su estado (la dispersión real es
// asíncrona: cola "integraciones"). Requiere DESEMBOLSOS_SANDBOX=1 como confirmación.
import http from 'k6/http';
import { fail, sleep } from 'k6';
import { opciones, pensar } from '../lib/config.js';
import { NOMBRES, RUTAS } from '../lib/endpoints.js';
import { cerrarSesiones, iniciarSesionPool, usuarioDelVu } from '../lib/auth.js';
import { alAzar, cabeceras, cargarDatos, leer, url, uuidv4, verificar } from '../lib/utilidades.js';

const creditos = cargarDatos('creditos');
const SONDEOS = parseInt(__ENV.SONDEOS || '5', 10);

http.setResponseCallback(http.expectedStatuses({ min: 200, max: 299 }, 409, 422));

export const options = opciones({ modo: 'tasa', tasa: parseFloat(__ENV.TASA || '1'), tipos: ['financiera', 'lectura'] });

export function setup() {
    if (__ENV.DESEMBOLSOS_SANDBOX !== '1') {
        fail('Defina DESEMBOLSOS_SANDBOX=1 para confirmar que el entorno usa el proveedor de dispersión simulado.');
    }
    return iniciarSesionPool(['tesorero']);
}

export function flujoDesembolso(datos) {
    const u = usuarioDelVu(datos);
    const cr = alAzar(creditos);
    const llave = uuidv4();
    const res = http.post(
        url(RUTAS.desembolsos),
        // TODO(backend): confirmar contrato (normalmente se desembolsa un crédito aprobado, no uno vigente).
        JSON.stringify({ credito_uuid: cr.uuid, medio: 'transferencia', simulado: true, referencia: `k6-${llave.slice(0, 8)}` }),
        cabeceras(u.token, { tipo: 'financiera', nombre: 'POST /desembolsos', idempotencia: llave }),
    );
    if (!verificar(res, 'solicitar desembolso', [200, 201, 202, 409, 422])) return;
    const uuid = leer(res, 'data.uuid');
    if (!uuid) return;

    for (let i = 0; i < SONDEOS; i++) {
        sleep(1 + i);
        const est = http.get(url(RUTAS.desembolso(uuid)), cabeceras(u.token, { tipo: 'lectura', nombre: NOMBRES.desembolso }));
        verificar(est, 'estado desembolso');
        const estado = leer(est, 'data.estado');
        if (estado && ['dispersado', 'rechazado', 'fallido', 'conciliado'].indexOf(estado) !== -1) break; // TODO(backend): confirmar estados finales
    }
}

export default function (datos) {
    flujoDesembolso(datos);
    sleep(pensar(0, 1));
}

export function teardown(datos) {
    cerrarSesiones(datos);
}
