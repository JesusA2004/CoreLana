import { describe, expect, it } from 'vitest';
import { camposDeParametros, faltantes, familiaReporte, limpiarParametros, valoresIniciales } from '@/components/reportes/parametros';

// Reglas tal como las publica GET /reportes/tipos/{tipo} (RangoReporte::reglas + extras).
const RANGO = {
    desde: ['required_without:periodo', 'nullable', 'date_format:Y-m-d'],
    hasta: ['required_without:periodo', 'nullable', 'date_format:Y-m-d', 'after_or_equal:desde'],
    periodo: ['nullable', 'string', 'max:20', 'regex:/^[A-Z]\\d{2}-\\d{4}$/'],
    calendario: ['nullable', 'uuid'],
    sucursales: ['nullable', 'array', 'max:500'],
    'sucursales.*': ['uuid'],
    solo_opex: ['nullable', 'boolean'],
};

describe('parámetros de reporte desde reglas del backend', () => {
    it('arma campos tipados en orden y omite reglas de elementos (x.*)', () => {
        const campos = camposDeParametros(RANGO);

        expect(campos.map((c) => [c.clave, c.tipo])).toEqual([
            ['periodo', 'periodo'],
            ['calendario', 'calendario'],
            ['desde', 'fecha'],
            ['hasta', 'fecha'],
            ['sucursales', 'sucursales'],
            ['solo_opex', 'booleano'],
        ]);
        expect(campos.find((c) => c.clave === 'desde')?.salvoSi).toBe('periodo');
    });

    it('detecta corte obligatorio y año con rango', () => {
        const campos = camposDeParametros({ corte: ['required', 'uuid'], anio: ['required', 'integer', 'between:2000,2100'] });

        expect(campos[0]).toMatchObject({ clave: 'corte', tipo: 'corte', obligatorio: true });
        expect(campos[1]).toMatchObject({ clave: 'anio', tipo: 'entero', minimo: 2000, maximo: 2100 });
        expect(faltantes(campos, { corte: '', anio: '1999' })).toEqual({
            corte: 'Falta el corte.',
            anio: 'El año debe estar entre 2000 y 2100.',
        });
    });

    it('exige fechas solo si no hay periodo y valida su orden', () => {
        const campos = camposDeParametros(RANGO);

        expect(Object.keys(faltantes(campos, { desde: '', hasta: '', periodo: '' }))).toEqual(['desde', 'hasta']);
        expect(faltantes(campos, { desde: '', hasta: '', periodo: 'P03-2026' })).toEqual({});
        expect(faltantes(campos, { desde: '2026-03-10', hasta: '2026-03-01', periodo: '' })).toEqual({
            hasta: 'La fecha "hasta" no puede ser anterior a "desde".',
        });
    });

    it('limpia vacíos, conserva booleanos verdaderos y convierte enteros', () => {
        const campos = camposDeParametros({ ...RANGO, anio: ['nullable', 'integer'] });
        const cuerpo = limpiarParametros(campos, {
            desde: '2026-01-01',
            hasta: '2026-01-31',
            periodo: '',
            calendario: '',
            sucursales: [],
            solo_opex: false,
            anio: '2026',
        });

        expect(cuerpo).toEqual({ desde: '2026-01-01', hasta: '2026-01-31', anio: 2026 });
    });

    it('propone el mes en curso y respeta valores previos', () => {
        const campos = camposDeParametros(RANGO);
        const v = valoresIniciales(campos, new Date(2026, 11, 18), { sucursales: ['x'] });

        expect(v.desde).toBe('2026-12-01');
        expect(v.hasta).toBe('2026-12-18');
        expect(v.sucursales).toEqual(['x']);
        expect(v.solo_opex).toBe(false);
    });

    it('agrupa el catálogo por familia', () => {
        expect(familiaReporte('saldos_lendus')).toBe('lendus');
        expect(familiaReporte('gastos_lendus')).toBe('lendus');
        expect(familiaReporte('costo_por_colaborador')).toBe('gastos');
        expect(familiaReporte('cartera_corte')).toBe('cartera');
        expect(familiaReporte('bitacora_reportes')).toBe('otros');
    });
});
