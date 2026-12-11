// Visitas de cobranza en campo: registro de visita/gestión con resultado y ubicación,
// opcionalmente con promesa de pago. La evidencia (foto) NO se sube aquí: se mide aparte
// porque va a almacenamiento S3 y distorsiona latencias de API.
import http from 'k6/http';
import { sleep } from 'k6';
import { opciones, pensar } from '../lib/config.js';
import { RUTAS } from '../lib/endpoints.js';
import { cerrarSesiones, iniciarSesionPool, usuarioDelVu } from '../lib/auth.js';
import { ahoraIso, alAzar, cabeceras, cargarDatos, monto, porVu, url, uuidv4, verificar } from '../lib/utilidades.js';

const gestores = cargarDatos('gestores');
const creditos = cargarDatos('creditos');
const RESULTADOS = ['promesa_pago', 'no_localizado', 'pago_parcial', 'se_niega', 'domicilio_incorrecto']; // TODO(backend): confirmar catálogo

http.setResponseCallback(http.expectedStatuses({ min: 200, max: 299 }, 409, 422));

export const options = opciones({ tipos: ['escritura'] });

export function setup() {
    return iniciarSesionPool(['gestor']);
}

export function flujoVisita(datos) {
    const u = usuarioDelVu(datos);
    const g = porVu(gestores);
    const cr = alAzar(creditos);
    const resultado = alAzar(RESULTADOS);
    const cuerpo = {
        uuid: uuidv4(),
        credito_uuid: cr.uuid,
        jornada_uuid: g.jornada_uuid,
        resultado,
        comentario: 'k6 visita',
        realizada_en: ahoraIso(),
        ubicacion: { lat: g.centro.lat + (Math.random() - 0.5) * 0.01, lon: g.centro.lon + (Math.random() - 0.5) * 0.01, precision_m: 8 + Math.random() * 20 },
    };
    if (resultado === 'promesa_pago') {
        cuerpo.promesa = { monto: monto(10000 + Math.floor(Math.random() * 40000)), fecha: ahoraIso(3 * 86400 * 1000).slice(0, 10) };
    }
    const res = http.post(url(RUTAS.visitas), JSON.stringify(cuerpo), cabeceras(u.token, { tipo: 'escritura', nombre: 'POST /cobranza/visitas', idempotencia: cuerpo.uuid }));
    verificar(res, 'registrar visita', [200, 201, 422]);
}

export default function (datos) {
    flujoVisita(datos);
    sleep(pensar(5, 20));
}

export function teardown(datos) {
    cerrarSesiones(datos);
}
