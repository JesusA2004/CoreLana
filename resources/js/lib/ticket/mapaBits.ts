/**
 * Lienzo monocromo creciente, empaquetado a 1 bit y lectura de recursos PBM (P4) en
 * base64 tal como los entrega el backend. Sin DOM (atob/Buffer no se usan).
 */

import { ErrorTicket } from './errores';
import type { MapaBits } from './tipos';

/** Lienzo de 1 byte por píxel (1 = negro) con alto variable. */
export class Lienzo {
    readonly ancho: number;
    private pixeles: Uint8Array;
    private altoReservado: number;
    alto = 0;

    constructor(ancho: number) {
        this.ancho = ancho;
        this.altoReservado = 256;
        this.pixeles = new Uint8Array(ancho * this.altoReservado);
    }

    asegurarAlto(alto: number): void {
        if (alto > this.alto) {
            this.alto = alto;
        }
        if (alto <= this.altoReservado) {
            return;
        }
        let nuevo = this.altoReservado;
        while (nuevo < alto) {
            nuevo *= 2;
        }
        const pixeles = new Uint8Array(this.ancho * nuevo);
        pixeles.set(this.pixeles);
        this.pixeles = pixeles;
        this.altoReservado = nuevo;
    }

    obtener(x: number, y: number): number {
        if (x < 0 || y < 0 || x >= this.ancho || y >= this.alto) {
            return 0;
        }

        return this.pixeles[y * this.ancho + x] ?? 0;
    }

    fijar(x: number, y: number, valor: number): void {
        if (x < 0 || y < 0 || x >= this.ancho) {
            return;
        }
        this.asegurarAlto(y + 1);
        this.pixeles[y * this.ancho + x] = valor;
    }

    rectangulo(x: number, y: number, ancho: number, alto: number, valor = 1): void {
        for (let dy = 0; dy < alto; dy++) {
            for (let dx = 0; dx < ancho; dx++) {
                this.fijar(x + dx, y + dy, valor);
            }
        }
    }

    /** Copia un mapa de bits (solo píxeles negros, modo OR). */
    dibujarMapa(mapa: MapaBits, x: number, y: number): void {
        const bytesFila = Math.ceil(mapa.ancho / 8);
        for (let fy = 0; fy < mapa.alto; fy++) {
            for (let fx = 0; fx < mapa.ancho; fx++) {
                const byte = mapa.datos[fy * bytesFila + (fx >> 3)] ?? 0;
                if ((byte >> (7 - (fx & 7))) & 1) {
                    this.fijar(x + fx, y + fy, 1);
                }
            }
        }
    }

    /** Empaqueta a 1 bit por píxel (bit 7 = izquierda). */
    empaquetar(): MapaBits {
        const bytesFila = Math.ceil(this.ancho / 8);
        const datos = new Uint8Array(bytesFila * this.alto);
        for (let y = 0; y < this.alto; y++) {
            for (let x = 0; x < this.ancho; x++) {
                if (this.pixeles[y * this.ancho + x]) {
                    const i = y * bytesFila + (x >> 3);
                    datos[i] = (datos[i] ?? 0) | (0x80 >> (x & 7));
                }
            }
        }

        return { ancho: this.ancho, alto: this.alto, datos };
    }
}

const ALFABETO = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';

export function decodificarBase64(texto: string): Uint8Array {
    const limpio = texto.replace(/[\s=]/g, '');
    const salida = new Uint8Array(Math.floor((limpio.length * 3) / 4));
    let bits = 0;
    let acumulado = 0;
    let j = 0;
    for (const ch of limpio) {
        const valor = ALFABETO.indexOf(ch);
        if (valor < 0) {
            throw new ErrorTicket('recurso_invalido', 'Base64 inválido en el recurso.');
        }
        acumulado = (acumulado << 6) | valor;
        bits += 6;
        if (bits >= 8) {
            bits -= 8;
            salida[j++] = (acumulado >> bits) & 0xff;
        }
    }

    return salida.subarray(0, j);
}

/** Lee un PBM binario (P4): "P4\n<ancho> <alto>\n" + filas empaquetadas. */
export function leerPbm(bytes: Uint8Array): MapaBits {
    const campos: string[] = [];
    let i = 0;
    while (campos.length < 3 && i < bytes.length) {
        const c = bytes[i] ?? 0;
        if (c === 0x23) {
            while (i < bytes.length && bytes[i] !== 0x0a) {
                i++;
            }
        } else if (c === 0x20 || c === 0x0a || c === 0x0d || c === 0x09) {
            i++;
        } else {
            let campo = '';
            while (i < bytes.length && ![0x20, 0x0a, 0x0d, 0x09].includes(bytes[i] ?? 0)) {
                campo += String.fromCharCode(bytes[i] ?? 0);
                i++;
            }
            campos.push(campo);
        }
    }
    i++; // un solo espacio en blanco antes de los datos
    const [magico, anchoTexto, altoTexto] = campos;
    const ancho = Number(anchoTexto);
    const alto = Number(altoTexto);
    if (magico !== 'P4' || !Number.isInteger(ancho) || !Number.isInteger(alto) || ancho <= 0 || alto <= 0) {
        throw new ErrorTicket('recurso_invalido', 'El recurso no es un PBM (P4) válido.');
    }
    const largo = Math.ceil(ancho / 8) * alto;
    if (bytes.length - i < largo) {
        throw new ErrorTicket('recurso_invalido', 'PBM truncado.');
    }

    return { ancho, alto, datos: bytes.slice(i, i + largo) };
}

/** Recurso del paquete offline / vista previa: PBM en base64. */
export function mapaBitsDesdePbmBase64(base64: string): MapaBits {
    return leerPbm(decodificarBase64(base64));
}
