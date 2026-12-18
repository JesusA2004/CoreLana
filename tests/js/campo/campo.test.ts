import { describe, expect, it } from 'vitest';
import { armarDirectorio, nombreGestor } from '@/components/rutas/directorio';
import { limites, proyectar } from '@/components/rutas/proyeccion';
import { armarCadenas, mensajeHallazgoServidor, revisarPlan } from '@/components/rutas/rotacion';
import type { MovimientoBorrador } from '@/components/rutas/rotacion';
import { etiquetaMotivoCola } from '@/lib/api/cobranza';
import type { PosicionEnVivo, Ruta } from '@/lib/api/rutas';
import { siguientePasoTraspaso } from '@/lib/api/traspasos';

const nombre = (g: string | null) => (g ? g.toUpperCase() : 'Sin asignar');

describe('rotación de rutas', () => {
    it('reconoce un ciclo A→B→C→A', () => {
        // A toma la ruta de B, B la de C y C la de A.
        const movs: MovimientoBorrador[] = [
            { rutaUuid: 'rB', saliente: 'b', entrante: 'a' },
            { rutaUuid: 'rC', saliente: 'c', entrante: 'b' },
            { rutaUuid: 'rA', saliente: 'a', entrante: 'c' },
        ];
        const cadenas = armarCadenas(movs);

        expect(cadenas).toHaveLength(1);
        expect(cadenas[0]!.ciclo).toBe(true);
        expect(cadenas[0]!.eslabones.map((e) => e.gestor)).toEqual(['a', 'b', 'c']);
        expect(revisarPlan(movs, false, nombre)).toEqual([]);
    });

    it('cadena abierta: el último gestor se queda sin ruta (aviso)', () => {
        const movs: MovimientoBorrador[] = [
            { rutaUuid: 'r1', saliente: 'b', entrante: 'a' },
            { rutaUuid: 'r2', saliente: 'c', entrante: 'b' },
        ];
        const cadenas = armarCadenas(movs);

        expect(cadenas).toHaveLength(1);
        expect(cadenas[0]!.ciclo).toBe(false);
        expect(cadenas[0]!.eslabones.map((e) => e.rutaUuid)).toEqual(['r1', 'r2']);

        const hallazgos = revisarPlan(movs, false, nombre);
        expect(hallazgos).toEqual([expect.objectContaining({ nivel: 'aviso', codigo: 'gestor_sin_ruta', gestor: 'c', mensaje: 'C se queda sin ruta.' })]);
    });

    it('marca errores: gestor en dos rutas, ruta repetida y ruta sin gestor no permitida', () => {
        const movs: MovimientoBorrador[] = [
            { rutaUuid: 'r1', saliente: 'b', entrante: 'a' },
            { rutaUuid: 'r1', saliente: 'b', entrante: 'a' },
            { rutaUuid: 'r3', saliente: 'c', entrante: null },
        ];
        const codigos = revisarPlan(movs, false, nombre).filter((h) => h.nivel === 'error').map((h) => h.codigo);

        expect(codigos).toContain('ruta_repetida');
        expect(codigos).toContain('gestor_en_varias_rutas');
        expect(codigos).toContain('ruta_sin_asignar');
        expect(revisarPlan([{ rutaUuid: 'r3', saliente: 'c', entrante: null }], true, nombre)[0]!.nivel).toBe('aviso');
    });

    it('traduce los hallazgos del backend a lenguaje claro', () => {
        expect(mensajeHallazgoServidor('caja_abierta')).toMatch(/caja abierta/);
        expect(mensajeHallazgoServidor('codigo_nuevo')).toBe('Revisa este movimiento.');
    });
});

describe('directorio de gestores', () => {
    const ruta = (uuid: string, clave: string, titular: string | null, suplente: string | null = null): Ruta => ({
        uuid,
        clave,
        nombre: `Ruta ${clave}`,
        descripcion: null,
        estado: 'activa',
        sucursal_uuid: null,
        nodo_uuid: null,
        gestor_titular_uuid: titular,
        gestor_suplente_uuid: suplente,
        dias_operacion: [],
        caja_uuid: null,
        advertencias: [],
    });

    it('usa el nombre conocido y si no, la ruta que lleva', () => {
        const vivo = [{ gestor: { uuid: 'g1', nombre: 'Ana López' } }] as PosicionEnVivo[];
        const d = armarDirectorio([ruta('r1', 'R01', 'g1'), ruta('r2', 'R02', 'g2', 'g1')], vivo);

        expect(nombreGestor(d, 'g1')).toBe('Ana López');
        expect(d.find((o) => o.uuid === 'g1')!.detalle).toBe('Titular de R01 · Suplente de R02');
        expect(nombreGestor(d, 'g2')).toBe('Titular de R02 · Ruta R02');
        expect(nombreGestor(d, null)).toBe('Sin asignar');
    });
});

describe('proyección del esquema de campo', () => {
    it('encaja los puntos dentro del margen y conserva orientación', () => {
        const p = proyectar([
            { latitud: 19.4, longitud: -99.2 },
            { latitud: 19.5, longitud: -99.1 },
        ]);

        for (const q of p) {
            expect(q.x).toBeGreaterThanOrEqual(0.1);
            expect(q.x).toBeLessThanOrEqual(0.9);
        }

        // Más al norte = más arriba (y menor).
        expect(p[1]!.y).toBeLessThan(p[0]!.y);
        expect(limites([{ latitud: 1, longitud: 2 }, { latitud: 3, longitud: -4 }])).toEqual([
            [-4, 1],
            [2, 3],
        ]);
        expect(proyectar([])).toEqual([]);
    });
});

describe('textos y pasos', () => {
    it('siguiente paso del traspaso', () => {
        expect(siguientePasoTraspaso('borrador')).toBe('validar');
        expect(siguientePasoTraspaso('validado')).toBe('autorizar');
        expect(siguientePasoTraspaso('autorizado')).toBe('ejecutar');
        expect(siguientePasoTraspaso('ejecutado')).toBeNull();
    });

    it('motivos de la cola en español', () => {
        expect(etiquetaMotivoCola('promesa_vence_hoy')).toBe('Promesa vence hoy');
        expect(etiquetaMotivoCola('algo_nuevo')).toBe('Algo nuevo');
    });
});
