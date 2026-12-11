/**
 * Salida ESC/POS para impresoras térmicas.
 *
 * - Modo 'raster' (por omisión): todo el ticket como imagen con GS v 0 en bandas.
 *   Lo impreso es idéntico píxel a píxel a la vista previa.
 * - Modo 'texto': las líneas de texto se envían como texto (Font A 12×24, página de
 *   códigos PC850) y los gráficos como bandas raster. Más rápido en impresoras lentas,
 *   pero depende de la fuente de la impresora y no imprime el fondo.
 */

import type { MapaBits, OperacionTicket, OpcionesRender, Tamano } from './tipos';

export const ESC = 0x1b;
export const GS = 0x1d;

/** ESC @ (inicializar). */
export const INICIALIZAR = [ESC, 0x40] as const;

/** Página de códigos PC850 para el modo texto (los acentos del español). */
const PC850: Readonly<Record<string, number>> = {
    á: 0xa0, é: 0x82, í: 0xa1, ó: 0xa2, ú: 0xa3, ñ: 0xa4, Ñ: 0xa5, ü: 0x81, Ü: 0x9a,
    Á: 0xb5, É: 0x90, Í: 0xd6, Ó: 0xe0, Ú: 0xe9, '¿': 0xa8, '¡': 0xad, '°': 0xf8,
};

export function codificarPc850(texto: string): number[] {
    const bytes: number[] = [];
    for (const ch of texto) {
        const cp = ch.codePointAt(0) ?? 0x3f;
        bytes.push(cp >= 32 && cp <= 126 ? cp : (PC850[ch] ?? 0x3f));
    }

    return bytes;
}

/** GS v 0 para las filas [desde, hasta) del mapa. */
export function comandoRaster(mapa: MapaBits, desde: number, hasta: number): number[] {
    const bytesFila = Math.ceil(mapa.ancho / 8);
    const filas = hasta - desde;
    const salida = [GS, 0x76, 0x30, 0x00, bytesFila & 0xff, (bytesFila >> 8) & 0xff, filas & 0xff, (filas >> 8) & 0xff];
    for (let i = desde * bytesFila; i < hasta * bytesFila; i++) {
        salida.push(mapa.datos[i] ?? 0);
    }

    return salida;
}

function raster(mapa: MapaBits, desde: number, hasta: number, altoBanda: number, salida: number[]): void {
    for (let y = desde; y < hasta; y += altoBanda) {
        // Sin spread: una banda puede superar el límite de argumentos de push().
        for (const byte of comandoRaster(mapa, y, Math.min(hasta, y + altoBanda))) {
            salida.push(byte);
        }
    }
}

function avanzarPuntos(puntos: number, salida: number[]): void {
    while (puntos > 0) {
        const n = Math.min(255, puntos);
        salida.push(ESC, 0x4a, n);
        puntos -= n;
    }
}

function multiplicadorTamano(tamano: Tamano): number {
    const ancho = tamano === 'doble_ancho' || tamano === 'doble' ? 1 : 0;
    const alto = tamano === 'doble_alto' || tamano === 'doble' ? 1 : 0;

    return (ancho << 4) | alto;
}

function pie(opciones: OpcionesRender, salida: number[]): void {
    salida.push(ESC, 0x64, Math.max(0, Math.min(255, opciones.avanceFinal ?? 4)));
    if (opciones.cortar ?? false) {
        salida.push(GS, 0x56, 0x42, 0x00);
    }
}

export function generarEscpos(mapa: MapaBits, operaciones: readonly OperacionTicket[], opciones: OpcionesRender = {}): Uint8Array {
    const altoBanda = Math.max(1, Math.min(2047, opciones.altoBanda ?? 128));
    const salida: number[] = [...INICIALIZAR];

    if ((opciones.modoEscpos ?? 'raster') === 'raster') {
        raster(mapa, 0, mapa.alto, altoBanda, salida);
        pie(opciones, salida);

        return Uint8Array.from(salida);
    }

    // Modo texto: ESC t 2 (PC850), ESC J para posicionar verticalmente al punto exacto.
    salida.push(ESC, 0x74, 0x02);
    let yActual = 0;
    for (const op of operaciones) {
        if (op.alto === 0) {
            continue;
        }
        avanzarPuntos(op.y - yActual, salida);
        yActual = op.y;
        if (op.grafico || op.lineas.length === 0) {
            raster(mapa, op.y, op.y + op.alto, altoBanda, salida);
            yActual = op.y + op.alto;
            continue;
        }
        for (const linea of op.lineas) {
            avanzarPuntos(linea.y - yActual, salida);
            const alineacion = linea.alineacion === 'centro' ? 1 : linea.alineacion === 'derecha' ? 2 : 0;
            salida.push(ESC, 0x61, alineacion, ESC, 0x45, linea.negrita ? 1 : 0, GS, 0x21, multiplicadorTamano(linea.tamano), GS, 0x42, linea.invertido ? 1 : 0);
            salida.push(...codificarPc850(linea.texto));
            const alto = linea.tamano === 'doble_alto' || linea.tamano === 'doble' ? 48 : 24;
            salida.push(ESC, 0x4a, alto);
            yActual = linea.y + alto;
        }
        yActual = Math.max(yActual, op.y + op.alto);
    }
    avanzarPuntos(mapa.alto - yActual, salida);
    salida.push(ESC, 0x61, 0, ESC, 0x45, 0, GS, 0x21, 0, GS, 0x42, 0);
    pie(opciones, salida);

    return Uint8Array.from(salida);
}
