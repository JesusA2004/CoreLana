import { describe, expect, it } from 'vitest';
import {
    ErrorApi,
    errorDeRed,
    errorDesdeRespuesta,
    esMensajeHumano,
    MENSAJES,
    mensajeDeError,
    resumenValidacion,
} from '@/lib/api/errores';

describe('mensajes para personas', () => {
    it('sin red: dice qué pasó y qué hacer', () => {
        expect(mensajeDeError(errorDeRed())).toBe('No hay internet o la señal es débil. Revisa tu conexión e intenta de nuevo.');
        expect(mensajeDeError(new TypeError('Failed to fetch'))).toBe(MENSAJES.red);
    });

    it('401 y 419: sesión terminada', () => {
        expect(mensajeDeError(errorDesdeRespuesta(401, { message: 'Unauthenticated.' }))).toBe(
            'Tu sesión terminó por seguridad. Vuelve a iniciar sesión.',
        );
        expect(mensajeDeError(errorDesdeRespuesta(419, { message: 'CSRF token mismatch.' }))).toBe(MENSAJES.no_autenticado);
    });

    it('403 y 404 con texto fijo aunque el servidor mande otra cosa en inglés', () => {
        expect(mensajeDeError(errorDesdeRespuesta(403, { message: 'This action is unauthorized.' }))).toBe(
            'No tienes permiso para hacer esto. Si lo necesitas, pídeselo a tu gerente.',
        );
        expect(mensajeDeError(errorDesdeRespuesta(404, {}))).toBe(
            'No encontramos lo que buscas. Puede que se haya eliminado o que el enlace esté mal.',
        );
    });

    it('409 usa el mensaje de negocio del servidor', () => {
        const e = errorDesdeRespuesta(409, { error: { codigo: 'caja_abierta', mensaje: 'Esta caja ya está abierta.' } });
        expect(mensajeDeError(e)).toBe('Esta caja ya está abierta.');
        expect(mensajeDeError(errorDesdeRespuesta(409, { error: { mensaje: 'validation.conflict' } }))).toBe(MENSAJES.conflicto);
    });

    it('422 marca cada campo y resume', () => {
        const e = errorDesdeRespuesta(422, {
            message: 'The given data was invalid.',
            errors: { email: ['validation.required'], password: ['La contraseña debe tener al menos 8 caracteres.'] },
        });
        expect(e.campos).toEqual({ email: 'Revisa este dato.', password: 'La contraseña debe tener al menos 8 caracteres.' });
        expect(mensajeDeError(e, { email: 'correo electrónico', password: 'contraseña' })).toBe(
            'Revisa 2 campos: correo electrónico y contraseña.',
        );
    });

    it('422 de un solo campo muestra su mensaje', () => {
        expect(resumenValidacion({ monto: 'Escribe el monto recibido.' })).toBe('Escribe el monto recibido.');
        expect(resumenValidacion({ 'datos.monto_recibido': 'Revisa este dato.' })).toBe('Revisa el campo monto recibido.');
        expect(resumenValidacion({ a: 'x', b: 'y', c: 'z' }, { a: 'nombre', b: 'CURP', c: 'teléfono' })).toBe(
            'Revisa 3 campos: nombre, CURP y teléfono.',
        );
    });

    it('429 con la espera de Retry-After', () => {
        const e = errorDesdeRespuesta(429, { message: 'Too Many Attempts.' }, '42');
        expect(e.reintentarEn).toBe(42);
        expect(mensajeDeError(e)).toBe('Hiciste muchos intentos. Espera 42 segundos para volver a intentar.');
        expect(mensajeDeError(errorDesdeRespuesta(429, {}, '1'))).toBe('Hiciste muchos intentos. Espera 1 segundo para volver a intentar.');
    });

    it('5xx sin detalles técnicos y con folio', () => {
        const e = errorDesdeRespuesta(500, { error: { mensaje: 'SQLSTATE[23505]: Unique violation', id_correlacion: 'abc-123' } });
        expect(mensajeDeError(e)).toBe(
            'Algo no salió bien de nuestro lado. Ya quedó registrado; intenta de nuevo en un momento. Folio: abc-123',
        );
        expect(e.message).not.toContain('SQLSTATE');
    });

    it('nunca deja pasar claves sin traducir, inglés ni palabras técnicas', () => {
        expect(esMensajeHumano('validation.required')).toBe(false);
        expect(esMensajeHumano('auth.failed')).toBe(false);
        expect(esMensajeHumano('These credentials do not match our records.')).toBe(false);
        expect(esMensajeHumano('Error al guardar')).toBe(false);
        expect(esMensajeHumano('Falló la conexión con el servidor')).toBe(false);
        expect(esMensajeHumano('Esta caja ya está abierta.')).toBe(true);
    });

    it('ErrorApi expone el tipo', () => {
        const e = new ErrorApi({ estado: 422, codigo: 'validacion' });
        expect(e.esValidacion).toBe(true);
        expect(e.message).toBe(MENSAJES.validacion);
    });
});
