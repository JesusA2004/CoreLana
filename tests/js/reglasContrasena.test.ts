import { describe, expect, it } from 'vitest';
import { evaluarContrasena, leerReglas, nivelContrasena } from '@/lib/reglasContrasena';

describe('reglas de contraseña', () => {
    it('lee la cadena passwordrules de Laravel', () => {
        expect(leerReglas('minlength: 12; required: lower; required: upper; required: digit; required: special;')).toEqual({
            minimo: 12,
            requeridos: ['lower', 'upper', 'digit', 'special'],
        });
    });

    it('usa 8 caracteres si no hay reglas', () => {
        expect(leerReglas('')).toEqual({ minimo: 8, requeridos: [] });
    });

    it('evalúa cada requisito con acentos y ñ', () => {
        const r = evaluarContrasena('Ñandú2026!', 'minlength: 10; required: lower; required: upper; required: digit; required: special;');

        expect(r.every((x) => x.cumple)).toBe(true);
        expect(evaluarContrasena('corto', 'minlength: 8;')[0]!.cumple).toBe(false);
    });

    it('calcula el nivel del medidor', () => {
        const reglas = 'minlength: 8; required: digit;';

        expect(nivelContrasena(evaluarContrasena('', reglas), '')).toBe(0);
        expect(nivelContrasena(evaluarContrasena('abc', reglas), 'abc')).toBe(1);
        expect(nivelContrasena(evaluarContrasena('abcdefgh1', reglas), 'abcdefgh1')).toBe(4);
    });
});
