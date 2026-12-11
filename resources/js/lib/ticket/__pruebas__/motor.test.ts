/// <reference types="node" />
/**
 * Pruebas del motor de tickets. Ejecutar (sin instalar nada; vitest ya está en node_modules):
 *   npx vitest run --root resources/js/lib/ticket
 *
 * Los valores esperados se calculan a mano (formato de dinero, checksums Code 128) o con
 * una implementación independiente (QR: bacon/bacon-qr-code). Las "imágenes doradas" se
 * fijan por SHA-256 del mapa de bits: si cambian, revisar la vista previa y actualizar
 * aquí y en docs/impresion.md (cambio de render = nueva huella documentada).
 */

import { createHash } from 'node:crypto';
import { readFileSync, writeFileSync } from 'node:fs';
import { afterAll, describe, expect, it } from 'vitest';
import { PATRONES_CODE128, simbolosCode128 } from '../code128';
import { ESC, GS } from '../escpos';
import {
    ajustarLineas,
    datosEjemplo,
    ErrorTicket,
    evaluarCondicion,
    formatearDinero,
    generarQr,
    interpolar,
    mapaBitsDesdePbmBase64,
    renderizarTicket,
} from '../index';
import type { Condicion, DisenoTicket, MapaBits } from '../tipos';

function huella(m: MapaBits): string {
    return createHash('sha256').update(`${m.ancho}x${m.alto}:`).update(m.datos).digest('hex');
}

function pixel(m: MapaBits, x: number, y: number): number {
    return ((m.datos[y * Math.ceil(m.ancho / 8) + (x >> 3)] ?? 0) >> (7 - (x & 7))) & 1;
}

/** Logo sintético 64×32: marco de 2 px con diagonal, como PBM P4 en base64. */
function logoPbmBase64(): string {
    const ancho = 64;
    const alto = 32;
    const datos = new Uint8Array((ancho / 8) * alto);
    for (let y = 0; y < alto; y++) {
        for (let x = 0; x < ancho; x++) {
            const negro = x < 2 || y < 2 || x >= ancho - 2 || y >= alto - 2 || x === y * 2;
            if (negro) {
                datos[y * (ancho / 8) + (x >> 3)] |= 0x80 >> (x & 7);
            }
        }
    }

    return Buffer.concat([Buffer.from(`P4\n${ancho} ${alto}\n`, 'ascii'), Buffer.from(datos)]).toString('base64');
}

const LOGO = 'b1f1a2c4-0000-7000-8000-000000000001';
const FONDO = 'b1f1a2c4-0000-7000-8000-000000000002';

function disenoPago(ancho: 58 | 80): DisenoTicket {
    return {
        version: 1,
        ancho_papel: ancho,
        margen: { izquierdo: 8, derecho: 8 },
        bloques: [
            { id: 'logo', tipo: 'imagen', recurso: LOGO },
            { id: 'empresa', tipo: 'texto', contenido: '{{empresa.nombre}}', estilo: { alineacion: 'centro', negrita: true, tamano: 'doble_alto' } },
            { id: 'rfc', tipo: 'texto', contenido: 'RFC {{empresa.rfc}}', estilo: { alineacion: 'centro' } },
            { id: 'reimp', tipo: 'texto', contenido: 'REIMPRESIÓN {{reimpresion.numero}}', estilo: { alineacion: 'centro', invertido: true }, visible_si: { op: 'es_reimpresion' } },
            { id: 'sep1', tipo: 'separador', linea: 'doble' },
            { id: 'folio', tipo: 'campo', etiqueta: 'Folio', valor: '{{folio}}' },
            { id: 'fecha', tipo: 'campo', etiqueta: 'Fecha', valor: '{{fecha_hora}}' },
            { id: 'cliente', tipo: 'campo', etiqueta: 'Cliente', valor: '{{cliente.nombre_corto}}' },
            { id: 'contrato', tipo: 'campo', etiqueta: 'Contrato', valor: '{{credito.numero_contrato}}' },
            { id: 'sep2', tipo: 'separador', linea: 'guiones' },
            { id: 'antes', tipo: 'campo', etiqueta: 'Saldo anterior', valor: '{{saldo.antes}}' },
            { id: 'monto', tipo: 'campo', etiqueta: 'Recibido', valor: '{{pago.monto}}', valor_negrita: true, estilo: { tamano: 'doble_alto' } },
            { id: 'despues', tipo: 'campo', etiqueta: 'Saldo después', valor: '{{saldo.despues}}' },
            { id: 'excedente', tipo: 'campo', etiqueta: 'Excedente', valor: '{{pago.excedente}}', visible_si: { op: 'mayor_que', var: 'pago.excedente', valor: '0' } },
            {
                id: 'desglose',
                tipo: 'tabla',
                origen: 'desglose',
                columnas: [
                    { campo: 'concepto', titulo: 'Concepto', peso: 3 },
                    { campo: 'monto', titulo: 'Monto', peso: 2 },
                ],
                visible_si: { op: 'existe', var: 'desglose' },
            },
            { id: 'provisional', tipo: 'legal', contenido: 'Comprobante provisional, sujeto a aplicación.', visible_si: { op: 'verdadero', var: 'saldo.provisional' }, estilo: { margen_superior: 8 } },
            { id: 'proximo', tipo: 'texto', contenido: 'Próximo pago: {{proximo_pago.fecha}} por {{proximo_pago.monto}}', estilo: { alineacion: 'centro', margen_superior: 8 } },
            { id: 'qr', tipo: 'qr', contenido: '{{qr.url_validacion}}', modulo: 3 },
            { id: 'barras', tipo: 'codigo_barras', contenido: '{{referencia_pago}}', alto: 48 },
            { id: 'firma', tipo: 'firma', leyenda: 'Firma del gestor {{gestor.nombre}}' },
            { id: 'espacio', tipo: 'espacio', alto: 16 },
        ],
    };
}

const recursos = { [LOGO]: mapaBitsDesdePbmBase64(logoPbmBase64()) };

describe('ajuste de líneas', () => {
    it('respeta el ancho exacto, parte palabras largas y conserva saltos y párrafos vacíos', () => {
        expect(ajustarLineas('uno dos tres', 7)).toEqual(['uno dos', 'tres']);
        expect(ajustarLineas('1234567', 7)).toEqual(['1234567']);
        expect(ajustarLineas('ABCDEFGHIJ', 4)).toEqual(['ABCD', 'EFGH', 'IJ']);
        expect(ajustarLineas('a  b   c', 10)).toEqual(['a b c']);
        expect(ajustarLineas('uno\n\ndos', 10)).toEqual(['uno', '', 'dos']);
        expect(ajustarLineas('ab ABCDEFGHIJ', 4)).toEqual(['ab', 'ABCD', 'EFGH', 'IJ']);
    });

    it('cuenta los acentos como una columna y sustituye lo que no tiene glifo', () => {
        expect(ajustarLineas('Ñandú ágil', 5)).toEqual(['Ñandú', 'ágil']);
        expect(ajustarLineas('à€', 5)).toEqual(['a?']);
    });

    it('rechaza anchos sin columnas', () => {
        expect(() => ajustarLineas('x', 0)).toThrow(ErrorTicket);
    });
});

describe('formato de dinero (sin float)', () => {
    it.each([
        ['1250.5', '$1,250.50'],
        ['0', '$0.00'],
        ['0.005', '$0.01'],
        ['999.995', '$1,000.00'],
        ['-1234567.891', '-$1,234,567.89'],
        ['-0.001', '$0.00'],
        ['12345678901234567890.12', '$12,345,678,901,234,567,890.12'],
        ['abc', 'abc'],
    ])('%s → %s', (entrada, esperado) => {
        expect(formatearDinero(entrada)).toBe(esperado);
    });
});

describe('variables y condiciones', () => {
    const datos = { pago: { monto: '1250.00', excedente: '0.00' }, saldo: { provisional: true }, desglose: [], reimpresion: { numero: 2 } };

    it('interpola con formato por tipo del catálogo', () => {
        expect(interpolar('Recibido {{ pago.monto }} el {{proximo_pago.fecha}}', { ...datos, proximo_pago: { fecha: '2026-12-18' } })).toBe('Recibido $1,250.00 el 18/12/2026');
        expect(interpolar('{{fecha_hora}}', { fecha_hora: '2026-12-11T10:42:00-06:00' })).toBe('11/12/2026 10:42');
        expect(interpolar('{{saldo.provisional}}', datos)).toBe('Sí');
        expect(interpolar('[{{gestor.nombre}}]', {})).toBe('[]');
        // Los datos pueden contener llaves sin que se reinterpreten.
        expect(interpolar('{{gestor.nombre}}', { gestor: { nombre: '{{folio}}' } })).toBe('{{folio}}');
    });

    it('rechaza variables fuera de la lista blanca y marcadores mal formados', () => {
        expect(() => interpolar('{{cliente.curp}}', {})).toThrow(/no permitida/);
        expect(() => interpolar('{{ pago.monto', {})).toThrow(/mal formado/);
        expect(() => interpolar('{{constructor}}', {})).toThrow(ErrorTicket);
    });

    it.each<[Condicion, boolean]>([
        [{ op: 'existe', var: 'pago.monto' }, true],
        [{ op: 'existe', var: 'desglose' }, false],
        [{ op: 'existe', var: 'gestor.nombre' }, false],
        [{ op: 'igual', var: 'pago.excedente', valor: 0 }, true],
        [{ op: 'igual', var: 'pago.monto', valor: '1250' }, true],
        [{ op: 'distinto', var: 'pago.monto', valor: '1250.01' }, true],
        [{ op: 'mayor_que', var: 'pago.excedente', valor: '0' }, false],
        [{ op: 'mayor_que', var: 'pago.monto', valor: '999.99' }, true],
        [{ op: 'verdadero', var: 'saldo.provisional' }, true],
        [{ op: 'es_reimpresion' }, true],
        [{ op: 'no', condicion: { op: 'es_reimpresion' } }, false],
        [{ op: 'y', condiciones: [{ op: 'es_reimpresion' }, { op: 'existe', var: 'pago.monto' }] }, true],
        [{ op: 'o', condiciones: [{ op: 'existe', var: 'desglose' }, { op: 'existe', var: 'gestor.nombre' }] }, false],
    ])('evalúa %j → %s', (condicion, esperado) => {
        expect(evaluarCondicion(condicion, datos)).toBe(esperado);
    });

    it('rechaza variables desconocidas, operadores desconocidos y anidamiento excesivo', () => {
        expect(() => evaluarCondicion({ op: 'existe', var: 'cliente.rfc' }, datos)).toThrow(/no permitida/);
        expect(() => evaluarCondicion({ op: 'eval', var: 'x' } as unknown as Condicion, datos)).toThrow(/no permitido/);
        let c: Condicion = { op: 'es_reimpresion' };
        for (let i = 0; i < 6; i++) {
            c = { op: 'no', condicion: c };
        }
        expect(() => evaluarCondicion(c, datos)).toThrow(/anidada/);
    });
});

describe('render', () => {
    it('es determinista y produce el ancho exacto del papel', () => {
        const a = renderizarTicket(disenoPago(58), datosEjemplo('pago'), { recursos });
        const b = renderizarTicket(disenoPago(58), datosEjemplo('pago'), { recursos });
        expect(a.mapaBits.ancho).toBe(384);
        expect(huella(a.mapaBits)).toBe(huella(b.mapaBits));
        expect(a.escpos).toEqual(b.escpos);
        expect(renderizarTicket(disenoPago(80), datosEjemplo('pago'), { recursos }).mapaBits.ancho).toBe(576);
    });

    it('aplica condiciones de visibilidad por escenario', () => {
        const ids = (escenario: string): string[] => renderizarTicket(disenoPago(58), datosEjemplo(escenario), { recursos }).operaciones.map((o) => o.bloque);
        expect(ids('pago')).not.toContain('reimp');
        expect(ids('pago')).not.toContain('excedente');
        expect(ids('pago')).toContain('provisional');
        expect(ids('reimpresion')).toContain('reimp');
        expect(ids('pago_con_excedente')).toContain('excedente');
        expect(ids('pago_en_linea')).not.toContain('provisional');
        expect(ids('pago')).not.toContain('desglose');
        expect(ids('pago_en_linea')).toContain('desglose');
    });

    it('maqueta campos en dos columnas y los parte cuando no caben', () => {
        const r = renderizarTicket(disenoPago(58), datosEjemplo('nombre_largo'), { recursos });
        const folio = r.operaciones.find((o) => o.bloque === 'folio');
        // 384 − 16 de margen = 368 px → 30 columnas de 12 px.
        expect(folio?.lineas.map((l) => l.texto)).toEqual(['Folio        T-ORI-0042-000123']);
        const cliente = r.operaciones.find((o) => o.bloque === 'cliente');
        expect(cliente?.lineas.map((l) => [l.texto, l.alineacion])).toEqual([
            ['Cliente', 'izquierda'],
            ['María de los Ángeles Hernández', 'derecha'],
        ]);
    });

    it('dibuja el texto invertido en blanco sobre negro a todo el ancho del contenido', () => {
        const r = renderizarTicket(disenoPago(58), datosEjemplo('reimpresion'), { recursos });
        const op = r.operaciones.find((o) => o.bloque === 'reimp');
        expect(op?.lineas[0]?.texto).toBe('REIMPRESIÓN 2');
        const y = (op?.y ?? 0) + 1;
        expect(pixel(r.mapaBits, 8, y)).toBe(1);
        expect(pixel(r.mapaBits, 375, y)).toBe(1);
        expect(pixel(r.mapaBits, 7, y)).toBe(0);
        expect(pixel(r.mapaBits, 376, y)).toBe(0);
    });

    it('rechaza bloques desconocidos, variables no permitidas y recursos faltantes', () => {
        const base: DisenoTicket = { version: 1, ancho_papel: 58, bloques: [] };
        expect(() => renderizarTicket({ ...base, bloques: [{ id: 'x', tipo: 'html', contenido: '<b>' } as never] }, {})).toThrow(/no permitido/);
        expect(() => renderizarTicket({ ...base, bloques: [{ id: 'x', tipo: 'campo', etiqueta: 'CURP', valor: '{{cliente.curp}}' }] }, {})).toThrow(/no permitida/);
        expect(() => renderizarTicket({ ...base, bloques: [{ id: 'x', tipo: 'imagen', recurso: 'nope' }] }, {})).toThrow(/Falta el recurso/);
        expect(() => renderizarTicket({ ...base, version: 2 } as unknown as DisenoTicket, {})).toThrow(/Versión/);
    });

    it('rechaza contenido de QR que excede la versión 10-M', () => {
        const largo = 'x'.repeat(214);
        expect(() => renderizarTicket({ version: 1, ancho_papel: 80, bloques: [{ id: 'q', tipo: 'qr', contenido: largo }] }, {})).toThrow(/excede/);
        expect(() => generarQr('x'.repeat(213))).not.toThrow();
    });

    it('dibuja el fondo detrás del contenido', () => {
        const fondo = mapaBitsDesdePbmBase64(Buffer.concat([Buffer.from('P4\n8 8\n'), Buffer.alloc(8, 0xff)]).toString('base64'));
        const r = renderizarTicket(
            { version: 1, ancho_papel: 58, fondo: { recurso: FONDO, posicion: 'mosaico' }, bloques: [{ id: 'e', tipo: 'espacio', alto: 40 }] },
            {},
            { recursos: { [FONDO]: fondo } },
        );
        expect(r.mapaBits.alto).toBe(40);
        expect(pixel(r.mapaBits, 188, 0)).toBe(1);
        expect(pixel(r.mapaBits, 188, 39)).toBe(1);
        expect(pixel(r.mapaBits, 10, 10)).toBe(0);
    });
});

describe('imágenes doradas (SHA-256 del mapa de bits)', () => {
    // Huellas fijadas tras revisar visualmente la vista previa. Ver docs/impresion.md §Pruebas.
    // Regenerar (solo tras revisar el cambio visual): ACTUALIZAR_DORADAS=1 npx vitest run --root resources/js/lib/ticket
    const archivo = new URL('./fixtures/doradas.json', import.meta.url);
    const DORADAS: Record<string, string> = JSON.parse(readFileSync(archivo, 'utf8')) as Record<string, string>;
    const actualizar = process.env.ACTUALIZAR_DORADAS === '1';
    const nuevas: Record<string, string> = {};
    afterAll(() => {
        if (actualizar) {
            writeFileSync(archivo, JSON.stringify(nuevas, null, 4) + '\n');
        }
    });

    it.each([
        ['pago_58', 58, 'pago'],
        ['pago_80', 80, 'pago'],
        ['reimpresion_58', 58, 'reimpresion'],
        ['en_linea_80', 80, 'pago_en_linea'],
        ['nombre_largo_58', 58, 'nombre_largo'],
    ] as const)('%s', (nombre, ancho, escenario) => {
        const r = renderizarTicket(disenoPago(ancho), datosEjemplo(escenario), { recursos });
        const obtenida = `${r.mapaBits.ancho}x${r.mapaBits.alto} ${huella(r.mapaBits)}`;
        nuevas[nombre] = obtenida;
        if (!actualizar) {
            expect(obtenida).toBe(DORADAS[nombre]);
        }
    });
});

describe('ESC/POS', () => {
    const r = renderizarTicket(disenoPago(58), datosEjemplo('pago'), { recursos, altoBanda: 100, cortar: true, avanceFinal: 3 });
    const bytes = [...r.escpos];

    it('inicializa y envía el ticket como raster GS v 0 en bandas', () => {
        expect(bytes.slice(0, 2)).toEqual([ESC, 0x40]);
        expect(bytes.slice(2, 10)).toEqual([GS, 0x76, 0x30, 0x00, 48, 0, 100, 0]);
        // Bandas: ⌈alto/100⌉ comandos, el último con el resto de filas.
        const bandas = Math.ceil(r.mapaBits.alto / 100);
        expect(bytes.length).toBe(2 + bandas * 8 + r.mapaBits.datos.length + 3 + 4);
        // Los datos raster son exactamente el mapa de bits.
        expect(bytes.slice(10, 10 + 48 * 100)).toEqual(Array.from(r.mapaBits.datos.slice(0, 48 * 100)));
    });

    it('termina con avance de papel y corte', () => {
        expect(bytes.slice(-7)).toEqual([ESC, 0x64, 3, GS, 0x56, 0x42, 0x00]);
        const sinCorte = renderizarTicket(disenoPago(58), datosEjemplo('pago'), { recursos });
        expect(Array.from(sinCorte.escpos.slice(-3))).toEqual([ESC, 0x64, 4]);
    });

    it('modo texto usa PC850 y raster solo para gráficos', () => {
        const t = renderizarTicket(
            { version: 1, ancho_papel: 58, bloques: [{ id: 'a', tipo: 'texto', contenido: 'Año', estilo: { negrita: true, alineacion: 'centro' } }, { id: 's', tipo: 'separador' }] },
            {},
            { modoEscpos: 'texto' },
        );
        const b = [...t.escpos];
        expect(b.slice(0, 5)).toEqual([ESC, 0x40, ESC, 0x74, 0x02]);
        expect(b.slice(5, 17)).toEqual([ESC, 0x61, 1, ESC, 0x45, 1, GS, 0x21, 0, GS, 0x42, 0]);
        expect(b.slice(17, 20)).toEqual([0x41, 0xa4, 0x6f]);
        expect(b.slice(20, 23)).toEqual([ESC, 0x4a, 24]);
        expect(b.slice(23, 31)).toEqual([GS, 0x76, 0x30, 0x00, 48, 0, 24, 0]);
    });
});

describe('QR', () => {
    const fixture = JSON.parse(readFileSync(new URL('./fixtures/qr-bacon.json', import.meta.url), 'utf8')) as {
        casos: { texto: string; version: number; mascara: number; filas: string[] }[];
    };

    it.each(fixture.casos.map((c) => [c.version, c]))('coincide módulo a módulo con bacon-qr-code (versión %i)', (_v, caso) => {
        const qr = generarQr(caso.texto, caso.mascara);
        expect(qr.version).toBe(caso.version);
        expect(qr.modulos.map((f) => f.map((m) => (m ? '1' : '0')).join(''))).toEqual(caso.filas);
    });

    it('elige la máscara de forma determinista', () => {
        expect(generarQr('https://valida.corelana.mx/t/1').mascara).toBe(generarQr('https://valida.corelana.mx/t/1').mascara);
    });
});

describe('Code 128', () => {
    it('los patrones suman 11 módulos (paro 13) y son únicos', () => {
        expect(PATRONES_CODE128).toHaveLength(107);
        PATRONES_CODE128.forEach((p, i) => expect(Array.from(p).reduce((s, d) => s + Number(d), 0)).toBe(i === 106 ? 13 : 11));
        expect(new Set(PATRONES_CODE128).size).toBe(107);
    });

    it('calcula el dígito verificador (cálculo a mano)', () => {
        // Inicio B (104) + Σ i·valor: W55 i73 k75 i73 p80 e69 d68 i73 a65 → 3281 mod 103 = 88.
        expect(simbolosCode128('Wikipedia')).toEqual([104, 55, 73, 75, 73, 80, 69, 68, 73, 65, 88, 106]);
        // Inicio C (105) + 1·12 + 2·34 + 3·56 = 353 mod 103 = 44.
        expect(simbolosCode128('123456')).toEqual([105, 12, 34, 56, 44, 106]);
        expect(() => simbolosCode128('ñ')).toThrow(ErrorTicket);
    });
});
