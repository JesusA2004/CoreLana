// Autenticación: login -> /auth/yo -> logout. Mide el costo del hash de contraseña
// y la emisión/revocación de tokens Sanctum. No usa setup (cada iteración hace login).
import http from 'k6/http';
import { sleep } from 'k6';
import { opciones, pensar } from '../lib/config.js';
import { RUTAS } from '../lib/endpoints.js';
import { iniciarSesion } from '../lib/auth.js';
import { cabeceras, cargarDatos, porVu, url, verificar } from '../lib/utilidades.js';

const usuarios = cargarDatos('usuarios');

export const options = opciones({ tipos: ['auth', 'lectura'] });

export function flujoAuth() {
    const u = porVu(usuarios);
    const token = iniciarSesion(u.usuario, u.password, 'k6-auth');
    if (!token) return;
    verificar(http.get(url(RUTAS.authYo), cabeceras(token, { tipo: 'lectura', nombre: 'GET /auth/yo' })), 'yo');
    verificar(http.del(url(RUTAS.authCerrar), null, cabeceras(token, { tipo: 'auth', nombre: 'DELETE /auth/token' })), 'logout', [200, 204]);
}

export default function () {
    flujoAuth();
    sleep(pensar(1, 3));
}
