import { describe, expect, it } from 'vitest';
import { cuerpoPersona, formularioDesdePersona, formularioVacio, validarPersona } from '@/components/personas/validacionPersona';
import { bloqueoVigente } from '@/lib/api/personas';
import type { Persona } from '@/lib/api/personas';
import { agruparPermisos, claveRol, etiquetaRol, usuariosDeAsignaciones } from '@/lib/api/seguridad';
import type { Asignacion, PermisoCatalogo } from '@/lib/api/seguridad';

const HOY = '2026-12-18';

describe('validación de persona', () => {
    it('dice exactamente qué falta en una persona física', () => {
        const e = validarPersona(formularioVacio('fisica'), HOY);

        expect(e).toEqual({ nombres: 'Falta el nombre.', primer_apellido: 'Falta el primer apellido.' });
    });

    it('pide la razón social en una persona moral', () => {
        expect(validarPersona(formularioVacio('moral'), HOY)).toEqual({ razon_social: 'Falta la razón social.' });
    });

    it('rechaza CURP y RFC mal formados y nacimiento futuro', () => {
        const f = { ...formularioVacio('fisica'), nombres: 'Ana', primer_apellido: 'López', curp: 'ABC', rfc: '123', fecha_nacimiento: '2030-01-01' };
        const e = validarPersona(f, HOY);

        expect(Object.keys(e).sort()).toEqual(['curp', 'fecha_nacimiento', 'rfc']);
        expect(e.curp).toContain('18 caracteres');
    });

    it('acepta CURP y RFC válidos', () => {
        const f = { ...formularioVacio('fisica'), nombres: 'Ana', primer_apellido: 'López', curp: 'GODE561231HDFRRN09', rfc: 'GODE561231GR8' };

        expect(validarPersona(f, HOY)).toEqual({});
    });

    it('arma el cuerpo: mayúsculas, sin vacíos y sin tipo al editar', () => {
        const f = { ...formularioVacio('fisica'), nombres: ' Ana ', primer_apellido: 'López', curp: 'gode561231hdfrrn09', ingresos_mensuales: '15000.50' };
        const alta = cuerpoPersona(f, true);

        expect(alta.tipo).toBe('fisica');
        expect(alta.nombres).toBe('Ana');
        expect(alta.curp).toBe('GODE561231HDFRRN09');
        expect(alta.ingresos_mensuales).toBe('15000.50');
        expect('rfc' in alta).toBe(false);
        expect('tipo' in cuerpoPersona(f, false)).toBe(false);
    });

    it('al editar no precarga CURP/RFC enmascarados', () => {
        const p = {
            uuid: 'u',
            tipo: 'fisica',
            nombre_completo: 'Ana López',
            estado: 'activa',
            fusionada_en: null,
            persona_destino_uuid: null,
            datos_sensibles_visibles: false,
            fisica: {
                nombres: 'Ana',
                primer_apellido: 'López',
                segundo_apellido: null,
                fecha_nacimiento: '1990-05-01',
                sexo: 'M',
                curp: 'GODE**********09',
                rfc: 'GODE*****GR8',
                nacionalidad: 'MX',
                estado_civil: null,
                ocupacion: null,
                actividad_economica: null,
                ingresos_mensuales: '1000.00',
                egresos_mensuales: null,
            },
            moral: null,
            roles: { cliente: null, colaborador: null },
            creado_en: null,
        } satisfies Persona;
        const f = formularioDesdePersona(p);

        expect(f.curp).toBe('');
        expect(f.rfc).toBe('');
        expect(f.nombres).toBe('Ana');
        expect(f.ingresos_mensuales).toBe('1000.00');
    });
});

describe('vigencia de bloqueos', () => {
    const ahora = new Date('2026-12-18T12:00:00Z');

    it('vigente si no se levantó, ya empezó y no ha vencido', () => {
        expect(bloqueoVigente({ levantado_en: null, vigente_desde: '2026-01-01T00:00:00Z', vigente_hasta: null }, ahora)).toBe(true);
        expect(bloqueoVigente({ levantado_en: null, vigente_desde: '2026-01-01T00:00:00Z', vigente_hasta: '2027-01-01T00:00:00Z' }, ahora)).toBe(true);
    });

    it('no vigente si se levantó, venció o aún no empieza', () => {
        expect(bloqueoVigente({ levantado_en: '2026-06-01T00:00:00Z', vigente_desde: '2026-01-01T00:00:00Z', vigente_hasta: null }, ahora)).toBe(false);
        expect(bloqueoVigente({ levantado_en: null, vigente_desde: '2026-01-01T00:00:00Z', vigente_hasta: '2026-12-01T00:00:00Z' }, ahora)).toBe(false);
        expect(bloqueoVigente({ levantado_en: null, vigente_desde: '2027-01-01T00:00:00Z', vigente_hasta: null }, ahora)).toBe(false);
    });
});

describe('matriz de permisos', () => {
    const permisos: PermisoCatalogo[] = [
        { nombre: 'pagos.pago.aplicar', dominio: 'pagos', descripcion: 'Aplicar pagos', sensible: false, por_monto: true, dual: false },
        { nombre: 'caja.sesion.abrir', dominio: 'caja', descripcion: 'Abrir sesión de caja', sensible: false, por_monto: false, dual: false },
        { nombre: 'caja.caja.ver', dominio: 'caja', descripcion: 'Consultar cajas', sensible: false, por_monto: false, dual: false },
    ];

    it('agrupa por dominio en orden y ordena los permisos', () => {
        const g = agruparPermisos(permisos);

        expect(g.map((x) => x.dominio)).toEqual(['caja', 'pagos']);
        expect(g[0]!.permisos.map((p) => p.nombre)).toEqual(['caja.caja.ver', 'caja.sesion.abrir']);
    });

    it('busca sin importar acentos ni mayúsculas', () => {
        expect(agruparPermisos(permisos, 'SESIÓN').flatMap((g) => g.permisos.map((p) => p.nombre))).toEqual(['caja.sesion.abrir']);
        expect(agruparPermisos(permisos, 'nada que ver')).toEqual([]);
    });

    it('convierte el nombre del rol a clave y de vuelta a etiqueta', () => {
        expect(claveRol('Jefa de Cobranza Región Sur')).toBe('jefa_de_cobranza_region_sur');
        expect(claveRol('  ¡Cajero!  ')).toBe('cajero');
        expect(etiquetaRol('gerente_sucursal')).toBe('Gerente sucursal');
    });
});

describe('usuarios desde asignaciones', () => {
    const base = {
        nivel: 'sucursal',
        activa: true,
        rol: null,
        region_uuid: null,
        zona_uuid: null,
        sucursal_uuid: 's',
        nodo_uuid: null,
        caja_uuid: null,
        vigente_desde: null,
        vigente_hasta: null,
        revocada_en: null,
    } as const;

    it('deduplica, cuenta ámbitos y ordena por nombre', () => {
        const a: Asignacion[] = [
            { ...base, uuid: '1', usuario: { uuid: 'b', nombre: 'Beatriz' } },
            { ...base, uuid: '2', usuario: { uuid: 'a', nombre: 'Álvaro' } },
            { ...base, uuid: '3', usuario: { uuid: 'b', nombre: 'Beatriz' } },
        ];

        expect(usuariosDeAsignaciones(a)).toEqual([
            { uuid: 'a', nombre: 'Álvaro', asignaciones: 1 },
            { uuid: 'b', nombre: 'Beatriz', asignaciones: 2 },
        ]);
    });
});
