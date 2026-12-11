/**
 * Adaptador web (único archivo con DOM): dibuja el mapa de bits en un <canvas> para la
 * vista previa del estudio. El núcleo del motor no depende de este archivo.
 */

import type { MapaBits } from './tipos';

export interface OpcionesCanvas {
    /** Píxeles de pantalla por punto de impresora (zoom). Por omisión 1. */
    escala?: number;
    /** Color de la tinta y del papel. */
    tinta?: string;
    papel?: string;
}

export function dibujarEnCanvas(canvas: HTMLCanvasElement, mapa: MapaBits, opciones: OpcionesCanvas = {}): void {
    const escala = Math.max(1, Math.floor(opciones.escala ?? 1));
    canvas.width = mapa.ancho * escala;
    canvas.height = Math.max(1, mapa.alto) * escala;
    const contexto = canvas.getContext('2d');
    if (contexto === null) {
        return;
    }
    contexto.imageSmoothingEnabled = false;
    contexto.fillStyle = opciones.papel ?? '#ffffff';
    contexto.fillRect(0, 0, canvas.width, canvas.height);
    contexto.fillStyle = opciones.tinta ?? '#111111';
    const bytesFila = Math.ceil(mapa.ancho / 8);
    for (let y = 0; y < mapa.alto; y++) {
        for (let x = 0; x < mapa.ancho; x++) {
            if (((mapa.datos[y * bytesFila + (x >> 3)] ?? 0) >> (7 - (x & 7))) & 1) {
                contexto.fillRect(x * escala, y * escala, escala, escala);
            }
        }
    }
}
