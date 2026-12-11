// Autenticación: setup() obtiene tokens Sanctum para un pool de usuarios de prueba.
//
// Fuentes (en orden):
//   TOKENS_JSON    '[{"usuario":"...","rol":"cajero","token":"..."}]'  (tokens ya emitidos; no hace login)
//   USUARIOS_JSON  '[{"usuario":"...","password":"...","rol":"..."}]'  (hace login)
//   k6/datos/usuarios(.example).json
// USUARIOS_MAX limita cuántos logins se hacen en setup (por defecto 50).
import http from 'k6/http';
import { fail } from 'k6';
import exec from 'k6/execution';
import { RUTAS } from './endpoints.js';
import { cabeceras, cargarDatos, leer, url, verificar } from './utilidades.js';

const usuariosArchivo = __ENV.USUARIOS_JSON || __ENV.TOKENS_JSON ? null : cargarDatos('usuarios');

/** Hace login y devuelve el token (o null). Etiqueta tipo=auth. */
export function iniciarSesion(usuario, password, dispositivo = 'k6') {
    const res = http.post(
        url(RUTAS.authToken),
        JSON.stringify({ usuario, password, nombre_dispositivo: `${dispositivo}-${usuario}` }),
        cabeceras(null, { tipo: 'auth', nombre: 'POST /auth/token' }),
    );
    if (!verificar(res, 'login', [200, 201])) return null;
    return leer(res, 'data.token') || leer(res, 'token');
}

/**
 * Para usar en setup(): devuelve { usuarios: [{usuario, rol, empresa_uuid, token, ...extra}] }.
 * @param {string[]} [roles] filtra por rol (p. ej. ['cajero'])
 */
export function iniciarSesionPool(roles = null) {
    if (__ENV.TOKENS_JSON) {
        const lista = JSON.parse(__ENV.TOKENS_JSON).filter((u) => !roles || roles.indexOf(u.rol) !== -1);
        if (lista.length === 0) fail('TOKENS_JSON no contiene usuarios con los roles requeridos');
        return { usuarios: lista };
    }

    const fuente = __ENV.USUARIOS_JSON ? JSON.parse(__ENV.USUARIOS_JSON) : usuariosArchivo;
    const max = parseInt(__ENV.USUARIOS_MAX || '50', 10);
    const usuarios = [];
    for (let i = 0; i < fuente.length && usuarios.length < max; i++) {
        const u = fuente[i];
        if (roles && roles.indexOf(u.rol) === -1) continue;
        const token = iniciarSesion(u.usuario, u.password);
        if (token) {
            const copia = Object.assign({}, u, { token });
            delete copia.password;
            usuarios.push(copia);
        }
    }
    if (usuarios.length === 0) {
        fail(`No se obtuvo ningún token (roles: ${roles ? roles.join(',') : 'todos'}). ¿Existe ${RUTAS.authToken} y los usuarios de prueba?`);
    }
    return { usuarios };
}

/** Usuario asignado al VU actual (estable durante la prueba). */
export function usuarioDelVu(datos) {
    const lista = datos.usuarios;
    return lista[(exec.vu.idInTest - 1) % lista.length];
}

/** Revoca los tokens emitidos (teardown). No aplica si vinieron en TOKENS_JSON. */
export function cerrarSesiones(datos) {
    if (__ENV.TOKENS_JSON || !datos || !datos.usuarios) return;
    for (const u of datos.usuarios) {
        http.del(url(RUTAS.authCerrar), null, cabeceras(u.token, { tipo: 'auth', nombre: 'DELETE /auth/token' }));
    }
}
