import { describe, expect, it } from 'vitest';
import { normalizarPagina } from '@/components/nucleo/tabla/tipos';
import { validarConfirmacion, validarContrasena, validarCorreo } from '@/lib/acceso';
import { comparar, esMontoValido, multiplicarEntero, normalizarCaptura, restar, sumar } from '@/lib/decimalVista';
import { formatearMonto, formatearMontoCompacto, formatearTasa, MENOS, redondearCadena } from '@/lib/formato';

describe('formato de montos (cadenas, nunca float)', () => {
    it('redondea mitad hacia arriba sobre la cadena', () => {
        expect(redondearCadena('0.125', 2)).toBe('0.13');
        expect(redondearCadena('999.995', 2)).toBe('1000.00');
        expect(redondearCadena('-1.005', 2)).toBe('-1.01');
        expect(redondearCadena('12345678901234567890.10', 2)).toBe('12345678901234567890.10');
    });

    it('formatea con separadores y signo menos tipográfico', () => {
        expect(formatearMonto('1234.5')).toBe('$1,234.50');
        expect(formatearMonto('-50')).toBe(`${MENOS}$50.00`);
        expect(formatearMonto('-0.001')).toBe('$0.00');
        expect(formatearMonto('10', 'MXN', { signo: true, conMoneda: true })).toBe('+$10.00 MXN');
        expect(formatearMontoCompacto('1250000.00')).toBe('$1.2 M');
    });

    it('tasas como fracción', () => {
        expect(formatearTasa('0.6')).toContain('60');
    });
});

describe('aritmética de vista previa en centavos', () => {
    it('suma exacta donde float falla', () => {
        expect(sumar('0.10', '0.20')).toBe('0.30');
        expect(restar('100.00', '0.01')).toBe('99.99');
        expect(multiplicarEntero('500.00', 37)).toBe('18500.00');
        expect(comparar('10.00', '9.99')).toBe(1);
    });

    it('captura de montos', () => {
        expect(normalizarCaptura('$1,234.5')).toBe('1234.50');
        expect(normalizarCaptura('abc')).toBeNull();
        expect(esMontoValido('0.00')).toBe(false);
        expect(esMontoValido('10.5')).toBe(true);
    });
});

describe('paginación por cursor normalizada', () => {
    it.each([
        [{ data: [1], siguiente: 'a' }, 'a', null],
        [{ data: [1], meta: { siguiente: 'b', anterior: 'c' } }, 'b', 'c'],
        [{ data: [1], meta: { siguiente_cursor: 'd' } }, 'd', null],
        [{ data: [1], meta: { next_cursor: 'e', prev_cursor: 'f' } }, 'e', 'f'],
    ])('%o', (r, sig, ant) => {
        const p = normalizarPagina<number>(r);
        expect(p.filas).toEqual([1]);
        expect(p.siguiente).toBe(sig);
        expect(p.anterior).toBe(ant);
    });
});

describe('validación del acceso (mismas reglas que el servidor)', () => {
    it('correo', () => {
        expect(validarCorreo('')).toBe('Escribe tu correo electrónico.');
        expect(validarCorreo('hola')).toBe('Ese correo no parece válido.');
        expect(validarCorreo(`${'a'.repeat(250)}@x.mx`)).toContain('254');
        expect(validarCorreo('ana@empresa.mx')).toBeNull();
    });

    it('contraseña', () => {
        expect(validarContrasena('')).toBe('Escribe tu contraseña.');
        expect(validarContrasena('corta')).toBe('La contraseña debe tener al menos 8 caracteres.');
        expect(validarContrasena('x'.repeat(129))).toContain('128');
        expect(validarContrasena('suficiente')).toBeNull();
        expect(validarConfirmacion('abcdefgh', 'abcdefgx')).toBe('Las contraseñas no coinciden.');
    });
});
