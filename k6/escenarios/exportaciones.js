// Exportaciones/reportes masivos: SIEMPRE asíncronos.
//   1. POST de la solicitud -> 202 + uuid (debe ser rápido: solo encola en "reportes").
//   2. Sondeo del estado/progreso hasta terminar o agotar MAX_ESPERA_S.
//   3. Verifica que exista url_descarga (firmada, S3). NUNCA descarga el archivo aquí:
//      eso mediría el ancho de banda del almacenamiento, no la aplicación.
// Métrica clave: reporte_tiempo_total (encolado -> terminado), que revela saturación de
// la cola "reportes" (concurrencia limitada a propósito).
import http from 'k6/http';
import { check, sleep } from 'k6';
import { Counter, Trend } from 'k6/metrics';
import { opciones } from '../lib/config.js';
import { NOMBRES, RUTAS } from '../lib/endpoints.js';
import { cerrarSesiones, iniciarSesionPool, usuarioDelVu } from '../lib/auth.js';
import { alAzar, cabeceras, leer, url, uuidv4, verificar } from '../lib/utilidades.js';

const MAX_ESPERA_S = parseInt(__ENV.MAX_ESPERA_S || '600', 10);
const INTERVALO_S = parseInt(__ENV.INTERVALO_SONDEO_S || '5', 10);
// TODO(backend): confirmar claves de tipos de reporte.
const TIPOS = ['cartera_por_sucursal', 'cobranza_diaria', 'mora', 'intereses_devengados', 'cargos_y_seguros'];
const FORMATOS = ['xlsx', 'csv', 'pdf'];

export const tiempoTotal = new Trend('reporte_tiempo_total', true);
export const reportesFallidos = new Counter('reportes_fallidos');
export const reportesSinTerminar = new Counter('reportes_sin_terminar');

http.setResponseCallback(http.expectedStatuses({ min: 200, max: 299 }, 429));

export const options = opciones({
    modo: 'tasa',
    tasa: parseFloat(__ENV.TASA || '0.2'),
    tipos: ['exportacion', 'lectura'],
    extra: {
        reportes_fallidos: ['count==0'],
        reporte_tiempo_total: [`p(95)<${parseInt(__ENV.UMBRAL_REPORTE_MS || '300000', 10)}`],
    },
});

export function setup() {
    return iniciarSesionPool(['gerente_sucursal', 'director', 'contador']);
}

export function flujoExportacion(datos) {
    const u = usuarioDelVu(datos);
    const inicio = Date.now();
    const solicitud = http.post(
        url(RUTAS.reportesSolicitudes),
        JSON.stringify({ tipo: alAzar(TIPOS), formato: alAzar(FORMATOS), parametros: { fecha_corte: new Date().toISOString().slice(0, 10) } }),
        cabeceras(u.token, { tipo: 'exportacion', nombre: 'POST /reportes/solicitudes', idempotencia: uuidv4() }),
    );
    // 429: límite de reportes simultáneos por usuario/empresa (respuesta correcta bajo carga).
    if (!verificar(solicitud, 'solicitar reporte', [201, 202, 429])) return;
    if (solicitud.status === 429) return;
    const uuid = leer(solicitud, 'data.uuid');
    if (!uuid) return;

    let estado = null;
    let r = null;
    while ((Date.now() - inicio) / 1000 < MAX_ESPERA_S) {
        sleep(INTERVALO_S);
        r = http.get(url(RUTAS.reporteSolicitud(uuid)), cabeceras(u.token, { tipo: 'lectura', nombre: NOMBRES.reporteSolicitud }));
        verificar(r, 'estado reporte');
        estado = leer(r, 'data.estado'); // TODO(backend): confirmar estados (pendiente, procesando, completado, fallido)
        if (estado === 'completado' || estado === 'fallido') break;
    }

    if (estado === 'completado') {
        tiempoTotal.add(Date.now() - inicio);
        check(r, { 'reporte con url_descarga firmada': (x) => typeof leer(x, 'data.url_descarga') === 'string' });
    } else if (estado === 'fallido') {
        reportesFallidos.add(1);
    } else {
        reportesSinTerminar.add(1);
    }
}

export default function (datos) {
    flujoExportacion(datos);
}

export function teardown(datos) {
    cerrarSesiones(datos);
}
