// Sincronización móvil del gestor:
//   1. Descarga del paquete incremental (?desde_version=) — inicio de jornada.
//   2. Subida de un lote de operaciones capturadas offline (cada una con uuid propio)
//      con Idempotency-Key del lote.
//   3. Reenvío del MISMO lote (red inestable): el servidor no debe duplicar nada; cada
//      operación vuelve como ya procesada.
import http from 'k6/http';
import { check, sleep } from 'k6';
import { Counter } from 'k6/metrics';
import { opciones, pensar } from '../lib/config.js';
import { RUTAS } from '../lib/endpoints.js';
import { cerrarSesiones, iniciarSesionPool, usuarioDelVu } from '../lib/auth.js';
import { ahoraIso, alAzar, cabeceras, cargarDatos, leer, monto, porVu, url, uuidv4, verificar } from '../lib/utilidades.js';

const gestores = cargarDatos('gestores');
const creditos = cargarDatos('creditos');
const OPERACIONES = parseInt(__ENV.OPERACIONES_POR_LOTE || '25', 10);

export const operacionesDuplicadas = new Counter('sync_operaciones_duplicadas');

http.setResponseCallback(http.expectedStatuses({ min: 200, max: 299 }, 409));

export const options = opciones({
    tipos: ['sincronizacion'],
    extra: { sync_operaciones_duplicadas: ['count==0'] },
});

export function setup() {
    return iniciarSesionPool(['gestor']);
}

function operacionOffline(g) {
    const cr = alAzar(creditos);
    const esPago = Math.random() < 0.6;
    return {
        uuid: uuidv4(), // idempotencia por operación
        tipo: esPago ? 'pago' : 'gestion_cobranza', // TODO(backend): confirmar tipos de operación offline
        capturada_en: ahoraIso(-Math.floor(Math.random() * 3600 * 1000)),
        dispositivo_uuid: g.dispositivo_uuid,
        datos: esPago
            ? { credito_uuid: cr.uuid, monto: monto(5000 + Math.floor(Math.random() * 20000)), medio_pago: 'efectivo' }
            : { credito_uuid: cr.uuid, resultado: 'promesa_pago', comentario: 'k6' },
        ubicacion: { lat: g.centro.lat, lon: g.centro.lon, precision_m: 12 },
    };
}

export function flujoSincronizacion(datos) {
    const u = usuarioDelVu(datos);
    const g = porVu(gestores);

    const paquete = http.get(
        url(`${RUTAS.sincronizacionPaquete}?desde_version=${g.version_paquete}&dispositivo=${g.dispositivo_uuid}`),
        cabeceras(u.token, { tipo: 'sincronizacion', nombre: 'GET /sincronizacion/paquete' }),
    );
    verificar(paquete, 'descargar paquete', [200, 304]);

    const lote = [];
    for (let i = 0; i < OPERACIONES; i++) lote.push(operacionOffline(g));
    const cuerpo = JSON.stringify({ dispositivo_uuid: g.dispositivo_uuid, operaciones: lote });
    const llave = uuidv4();
    const params = () => cabeceras(u.token, { tipo: 'sincronizacion', nombre: 'POST /sincronizacion/operaciones', idempotencia: llave });

    const subida = http.post(url(RUTAS.sincronizacionOperaciones), cuerpo, params());
    // 200/207: resultado por operación (aceptada/pendiente/rechazada). Nunca confirma saldos localmente.
    verificar(subida, 'subir operaciones', [200, 202, 207]);

    sleep(pensar(1, 3));
    const reenvio = http.post(url(RUTAS.sincronizacionOperaciones), cuerpo, params());
    verificar(reenvio, 'reenviar lote', [200, 202, 207, 409]);
    const resultados = leer(reenvio, 'data.resultados') || [];
    // TODO(backend): confirmar que el reenvío marca cada operación con estado 'duplicada' o devuelve la respuesta original.
    const primera = leer(subida, 'data.resultados') || [];
    if (reenvio.status !== 409 && primera.length > 0 && resultados.length > 0) {
        const nuevas = resultados.filter((r, i) => r.estado === 'aceptada' && primera[i] && primera[i].estado !== 'aceptada');
        check(nuevas, { 'reenvío no crea operaciones nuevas': (n) => n.length === 0 });
        if (nuevas.length > 0) operacionesDuplicadas.add(nuevas.length);
    }
}

export default function (datos) {
    flujoSincronizacion(datos);
    sleep(pensar(5, 15));
}

export function teardown(datos) {
    cerrarSesiones(datos);
}
