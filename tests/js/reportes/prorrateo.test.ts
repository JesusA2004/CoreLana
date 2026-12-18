import { describe, expect, it } from 'vitest';
import { aCuerpo, evaluar, montoEmpresaEstimado, repartirIgual } from '@/components/gastos/prorrateo';
import type { RenglonProrrateo } from '@/components/gastos/prorrateo';

const r = (id: string, destino: string, valor: string, tipo: RenglonProrrateo['destino_tipo'] = 'sucursal'): RenglonProrrateo => ({
    id,
    destino_tipo: tipo,
    destino,
    valor,
});

describe('prorrateo de gastos (aritmética exacta)', () => {
    it('cuadra porcentajes con decimales sin errores de flotante (33.333333 × 2 + 33.333334)', () => {
        const e = evaluar('porcentaje', [r('1', 'a', '33.333333'), r('2', 'b', '33.333333'), r('3', 'c', '33.333334')], '0');

        expect(e.cuadra).toBe(true);
        expect(e.suma).toBe('100');
        expect(e.diferencia).toBe('0');
    });

    it('informa cuánto falta o sobra', () => {
        expect(evaluar('porcentaje', [r('1', 'a', '60'), r('2', 'b', '30')], '0')).toMatchObject({ cuadra: false, diferencia: '10' });
        expect(evaluar('monto', [r('1', 'a', '700.10'), r('2', 'b', '300.00')], '1000.00')).toMatchObject({
            cuadra: false,
            suma: '1000.10',
            diferencia: '-0.10',
        });
        // 0.1 + 0.2 = 0.30 exacto
        expect(evaluar('monto', [r('1', 'a', '0.1'), r('2', 'b', '0.2')], '0.30').cuadra).toBe(true);
    });

    it('marca destinos repetidos, vacíos y valores inválidos', () => {
        const e = evaluar('porcentaje', [r('1', 'a', '50'), r('2', 'a', '50'), r('3', '', '10'), r('4', 'b', '0')], '0');

        expect(e.errores).toEqual({
            '2': 'Este destino ya está en otro renglón.',
            '3': 'Elige a quién se le carga esta parte.',
            '4': 'Escribe un porcentaje mayor a cero y hasta 100.',
        });
        expect(e.cuadra).toBe(false);
    });

    it('reparte en partes iguales con el residuo en el último renglón', () => {
        expect(repartirIgual('porcentaje', 3, '0')).toEqual(['33.33', '33.33', '33.34']);
        expect(repartirIgual('monto', 3, '100.00')).toEqual(['33.33', '33.33', '33.34']);
        expect(repartirIgual('monto', 0, '100.00')).toEqual([]);
    });

    it('normaliza el cuerpo para la API', () => {
        expect(aCuerpo('porcentaje', [r('1', 'u1', '25.50', 'usuario')])).toEqual([{ destino_tipo: 'usuario', destino: 'u1', porcentaje: '25.5' }]);
        expect(aCuerpo('monto', [r('1', 'r1', '25.5', 'ruta')])).toEqual([{ destino_tipo: 'ruta', destino: 'r1', monto: '25.50' }]);
    });

    it('estima el monto a cargo de la empresa (1000 + 160 − 200 = 960)', () => {
        expect(montoEmpresaEstimado('1000.00', '160.00', '200.00')).toBe('960.00');
        expect(montoEmpresaEstimado('100', '', '')).toBe('100.00');
        expect(montoEmpresaEstimado('10', '0', '20')).toBeNull();
        expect(montoEmpresaEstimado('abc', '0', '0')).toBeNull();
    });
});
