import { describe, expect, it } from 'vitest';
import {
    BLOQUES,
    cambiarOperador,
    disenoInicial,
    duplicarBloque,
    erroresPorBloque,
    Historial,
    idUnico,
    insertarDespues,
    leerErroresDiseno,
    moverA,
    nuevoBloque,
    recursosCitados,
    trocear,
} from '@/components/impresion/estudio';
import { enProceso, indicePaso, porcentaje } from '@/lib/api/migracion';
import { datosEjemplo, renderizarTicket } from '@/lib/ticket';
import type { TipoBloque } from '@/lib/ticket';

describe('estudio de tickets', () => {
    it('genera ids únicos y válidos', () => {
        expect(idUnico('texto', [])).toBe('texto');
        expect(idUnico('texto', ['texto', 'texto_2'])).toBe('texto_3');
        expect(idUnico('código barras', [])).toMatch(/^[A-Za-z0-9_-]{1,40}$/);
    });

    it('cada bloque nuevo se dibuja con el motor compartido', () => {
        const diseno = disenoInicial(58);
        const tipos = BLOQUES.map((b) => b.tipo).filter((t): t is TipoBloque => t !== 'imagen');

        for (const tipo of tipos) {
            diseno.bloques.push(nuevoBloque(tipo, diseno.bloques.map((b) => b.id)));
        }

        const r = renderizarTicket(diseno, datosEjemplo('pago_en_linea'));
        expect(r.mapaBits.ancho).toBe(384);
        expect(new Set(diseno.bloques.map((b) => b.id)).size).toBe(diseno.bloques.length);
        expect(r.escpos.length).toBeGreaterThan(0);
    });

    it('mueve, duplica e inserta sin perder bloques', () => {
        expect(moverA(['a', 'b', 'c'], 0, 2)).toEqual(['b', 'c', 'a']);
        expect(moverA(['a', 'b', 'c'], 2, -5)).toEqual(['c', 'a', 'b']);

        const bloques = disenoInicial(80).bloques;
        const dup = duplicarBloque(bloques, 0);
        expect(dup).toHaveLength(bloques.length + 1);
        expect(dup[1]?.id).toBe('empresa_2');

        const nuevo = nuevoBloque('espacio', []);
        expect(insertarDespues(bloques, 1, nuevo)[2]).toBe(nuevo);
        expect(insertarDespues(bloques, null, nuevo).at(-1)).toBe(nuevo);
    });

    it('ubica los errores del backend en su bloque', () => {
        const diseno = disenoInicial(58);
        const errores = leerErroresDiseno({
            errores: [
                { ruta: 'bloques[3].valor', mensaje: 'Variable no permitida.' },
                { ruta: 'bloques.0.contenido', mensaje: 'Muy largo.' },
                { ruta: 'margen.izquierdo', mensaje: 'Fuera de rango.' },
                { basura: true },
            ],
        });
        expect(errores).toHaveLength(3);
        expect(erroresPorBloque(errores, diseno)).toEqual({
            contrato: ['Variable no permitida.'],
            empresa: ['Muy largo.'],
            diseno: ['Fuera de rango.'],
        });
    });

    it('deshace y rehace por instantáneas', () => {
        const h = new Historial();
        const a = disenoInicial(58);
        const b = { ...a, bloques: a.bloques.slice(1) };
        h.reiniciar(a);
        h.registrar(b);
        expect(h.deshacer()?.bloques).toHaveLength(a.bloques.length);
        expect(h.puedeDeshacer).toBe(false);
        expect(h.rehacer()?.bloques).toHaveLength(b.bloques.length);
        expect(h.puedeRehacer).toBe(false);
    });

    it('lista recursos citados, trocea a 512 bytes y conserva datos al cambiar operador', () => {
        const d = disenoInicial(58);
        d.bloques.push(nuevoBloque('imagen', [], 'logo-1'));
        d.fondo = { recurso: 'fondo-1' };
        expect(recursosCitados(d)).toEqual(['logo-1', 'fondo-1']);

        const partes = trocear(new Uint8Array(1300));
        expect(partes.map((p) => p.length)).toEqual([512, 512, 276]);

        expect(cambiarOperador({ op: 'igual', var: 'pago.excedente', valor: '5' }, 'mayor_que', 'x')).toEqual({
            op: 'mayor_que',
            var: 'pago.excedente',
            valor: '5',
        });
        expect(cambiarOperador({ op: 'existe', var: 'folio' }, 'no', 'x')).toEqual({ op: 'no', condicion: { op: 'existe', var: 'folio' } });
    });
});

describe('migración', () => {
    it('ubica el paso y el progreso del lote', () => {
        expect(indicePaso('cargado')).toBe(0);
        expect(indicePaso('con_errores')).toBe(1);
        expect(indicePaso('autorizado')).toBe(3);
        expect(indicePaso('revertido')).toBe(5);
        expect(porcentaje({ progreso: { procesadas: 25, total: 200 } })).toBe(13);
        expect(porcentaje({ progreso: { procesadas: null, total: null } })).toBe(0);
        expect(enProceso({ estado: 'simulado', etapa_en_curso: 'simulacion' })).toBe(true);
        expect(enProceso({ estado: 'simulado', etapa_en_curso: null })).toBe(false);
    });
});
