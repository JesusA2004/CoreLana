// Eventos de ubicación (rastreo en jornada): lotes de puntos GPS a tasa constante.
//
//   EVENTOS_POR_SEG  puntos GPS/seg objetivo en total (por defecto 50)
//   LOTE_PUNTOS      puntos por solicitud (la app acumula y envía en lote; por defecto 10)
//   => tasa de solicitudes = EVENTOS_POR_SEG / LOTE_PUNTOS
//
// Hipótesis de capacidad (docs/capacity-planning.md): 1 punto cada 30-60 s por gestor en
// jornada; 1 000 gestores activos ≈ 17-33 puntos/seg. Los puntos se insertan en
// puntos_rastreo (particionada) y la evaluación de geocerca va en cola "geolocalizacion".
import http from 'k6/http';
import { Counter } from 'k6/metrics';
import { opciones } from '../lib/config.js';
import { NOMBRES, RUTAS } from '../lib/endpoints.js';
import { cerrarSesiones, iniciarSesionPool, usuarioDelVu } from '../lib/auth.js';
import { cabeceras, cargarDatos, porVu, url, uuidv4, verificar } from '../lib/utilidades.js';

const gestores = cargarDatos('gestores');
const EVENTOS_POR_SEG = parseFloat(__ENV.EVENTOS_POR_SEG || '50');
const LOTE = parseInt(__ENV.LOTE_PUNTOS || '10', 10);

export const puntosEnviados = new Counter('puntos_gps_enviados');

// 409: jornada cerrada / fuera de jornada (no se rastrea fuera de jornada).
http.setResponseCallback(http.expectedStatuses({ min: 200, max: 299 }, 409));

export const options = opciones({ modo: 'tasa', tasa: Math.max(1, EVENTOS_POR_SEG / LOTE), tipos: ['ubicacion'] });

export function setup() {
    return iniciarSesionPool(['gestor']);
}

function lotePuntos(g) {
    const ahora = Date.now();
    const puntos = [];
    // Desplazamiento pequeño alrededor del centro de la ruta; ocasionalmente fuera del radio
    // para disparar alertas de geocerca (cola geolocalizacion).
    const fuera = Math.random() < 0.02;
    for (let i = 0; i < LOTE; i++) {
        const delta = fuera ? 0.08 : 0.01;
        puntos.push({
            uuid: uuidv4(),
            capturado_en: new Date(ahora - (LOTE - i) * 30000).toISOString(),
            lat: Number((g.centro.lat + (Math.random() - 0.5) * delta).toFixed(6)),
            lon: Number((g.centro.lon + (Math.random() - 0.5) * delta).toFixed(6)),
            precision_m: Math.round(5 + Math.random() * 40),
            origen: 'gps', // gps | red | fusionado — TODO(backend): confirmar enum
            velocidad_mps: Number((Math.random() * 12).toFixed(2)),
            bateria: Math.round(20 + Math.random() * 80),
        });
    }
    return puntos;
}

export function flujoUbicacion(datos) {
    const u = usuarioDelVu(datos);
    const g = porVu(gestores);
    const puntos = lotePuntos(g);
    const res = http.post(
        url(RUTAS.jornadaPuntos(g.jornada_uuid)),
        JSON.stringify({ dispositivo_uuid: g.dispositivo_uuid, puntos }),
        cabeceras(u.token, { tipo: 'ubicacion', nombre: NOMBRES.jornadaPuntos }),
    );
    if (verificar(res, 'enviar puntos', [200, 201, 202, 409])) puntosEnviados.add(puntos.length);
}

export default function (datos) {
    flujoUbicacion(datos);
}

export function teardown(datos) {
    cerrarSesiones(datos);
}
