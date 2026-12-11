// Registro de pagos en caja/campo con Idempotency-Key. Incluye un reintento con la
// MISMA llave (simula timeout del cliente) que debe devolver el mismo pago.
// Escenario por tasa: TASA = pagos/seg objetivo.
import http from 'k6/http';
import { sleep } from 'k6';
import { Counter } from 'k6/metrics';
import { opciones } from '../lib/config.js';
import { RUTAS } from '../lib/endpoints.js';
import { cerrarSesiones, iniciarSesionPool, usuarioDelVu } from '../lib/auth.js';
import { aCentavos, alAzar, cabeceras, cargarDatos, leer, monto, url, uuidv4, verificar } from '../lib/utilidades.js';

const creditos = cargarDatos('creditos');
const PROB_REINTENTO = parseFloat(__ENV.PROB_REINTENTO || '0.1');

export const pagosRegistrados = new Counter('pagos_registrados');
export const reintentosIdempotentes = new Counter('pagos_reintentos_idempotentes');
export const idempotenciaRota = new Counter('pagos_idempotencia_rota');

// 409/422 son respuestas de negocio esperadas, no errores de infraestructura.
http.setResponseCallback(http.expectedStatuses({ min: 200, max: 299 }, 409, 422));

export const options = opciones({
    modo: 'tasa',
    tipos: ['financiera'],
    extra: { pagos_idempotencia_rota: ['count==0'] },
});

export function setup() {
    return iniciarSesionPool(['cajero', 'gestor']);
}

export function cuerpoPago(cr, centavos, medio = 'efectivo') {
    return JSON.stringify({
        credito_uuid: cr.uuid,
        monto: monto(centavos),
        medio_pago: medio, // TODO(backend): confirmar catálogo de medios_pago
        referencia: `k6-${__ENV.K6_CORRIDA || 'local'}`,
        canal: 'caja',
    });
}

export function flujoPago(datos) {
    const u = usuarioDelVu(datos);
    const cr = alAzar(creditos);
    // Pagos pequeños (1 % – 5 % del pago sugerido) para no agotar saldos del dataset.
    const base = aCentavos(cr.pago_sugerido) || 10000;
    const centavos = Math.max(100, Math.round(base * (0.01 + Math.random() * 0.04)));
    const llave = uuidv4();
    const cuerpo = cuerpoPago(cr, centavos);
    const params = () => cabeceras(u.token, { tipo: 'financiera', nombre: 'POST /pagos', idempotencia: llave });

    const res = http.post(url(RUTAS.pagos), cuerpo, params());
    // 201 aplicado; 422 regla de negocio (crédito liquidado, sobrepago); 409 bloqueo/duplicado en curso.
    if (!verificar(res, 'registrar pago', [200, 201, 409, 422])) return;
    if (res.status !== 201 && res.status !== 200) return;
    pagosRegistrados.add(1);

    if (Math.random() < PROB_REINTENTO) {
        const rep = http.post(url(RUTAS.pagos), cuerpo, params());
        verificar(rep, 'reintento idempotente', [200, 201, 409]);
        if (rep.status === 200 || rep.status === 201) {
            if (leer(rep, 'data.uuid') === leer(res, 'data.uuid')) {
                reintentosIdempotentes.add(1);
            } else {
                idempotenciaRota.add(1);
                console.error(`Idempotencia rota: llave ${llave} devolvió pagos distintos`);
            }
        }
    }
}

export default function (datos) {
    flujoPago(datos);
    sleep(0.1);
}

export function teardown(datos) {
    cerrarSesiones(datos);
}
