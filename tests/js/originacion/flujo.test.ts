import { describe, expect, it } from 'vitest';
import {
    movimiento,
    movimientosDisponibles,
    puedeTransitar,
    siguientes,
} from '@/components/originacion/flujo';
import {
    antiguedad,
    enlaceFuente,
    estadoSla,
} from '@/components/revisiones/sla';

const todos = () => true;

describe('flujo de la solicitud', () => {
    it('replica las transiciones del backend', () => {
        expect(siguientes('captura')).toEqual([
            'en_mesa_control',
            'cancelada',
            'expirada',
        ]);
        expect(puedeTransitar('en_mesa_control', 'en_investigacion')).toBe(
            true,
        );
        expect(puedeTransitar('captura', 'aprobada')).toBe(false);
        expect(siguientes('rechazada')).toEqual([]);
        expect(siguientes('lista_para_desembolso')).toEqual([]);
    });

    it('solo ofrece movimientos con endpoint y permiso', () => {
        expect(
            movimiento('en_analisis', 'dictaminada', todos)?.formulario,
        ).toBe('dictamen');
        expect(
            movimiento('en_mesa_control', 'rechazada', todos)?.formulario,
        ).toBe('rechazo');
        // contrato firmado se registra con sus datos en el detalle, no arrastrando
        expect(
            movimiento('contrato_generado', 'contrato_firmado', todos),
        ).toBeNull();
        expect(
            movimiento('en_mesa_control', 'en_investigacion', () => false),
        ).toBeNull();
        const sinExpirar = movimientosDisponibles('dictaminada', todos).map(
            (m) => m.hacia,
        );
        expect(sinExpirar).toContain('en_comite');
        expect(sinExpirar).not.toContain('expirada');
    });
});

describe('SLA de la bandeja', () => {
    const inicio = '2026-12-18T10:00:00Z';
    const vence = '2026-12-18T14:00:00Z';

    it('cuenta el tiempo restante y cambia de color al acercarse', () => {
        const temprano = estadoSla(
            inicio,
            vence,
            Date.parse('2026-12-18T11:00:00Z'),
        );
        expect(temprano.texto).toBe('Vence en 3 h');
        expect(temprano.rol).toBe('neutro');

        const tarde = estadoSla(
            inicio,
            vence,
            Date.parse('2026-12-18T13:30:00Z'),
        );
        expect(tarde.texto).toBe('Vence en 30 min');
        expect(tarde.rol).toBe('pendiente');
        expect(tarde.refrescarEn).toBe(1000);
    });

    it('marca vencido con el tiempo transcurrido', () => {
        const v = estadoSla(inicio, vence, Date.parse('2026-12-19T16:00:00Z'));
        expect(v.vencido).toBe(true);
        expect(v.texto).toBe('Venció hace 1 d 2 h');
        expect(v.consumido).toBe(1);
    });

    it('formatea antigüedad y enlaza a la fuente', () => {
        expect(antiguedad(45)).toBe('45 min');
        expect(antiguedad(60 * 26)).toBe('1 d 2 h');
        expect(enlaceFuente({ credito_uuid: 'abc' }, {})).toEqual({
            href: '/creditos/abc',
            etiqueta: 'Ver crédito',
        });
        expect(enlaceFuente({}, {})).toBeNull();
    });
});
