/**
 * Generador mínimo de códigos QR (ISO/IEC 18004): modo byte (UTF-8), versiones 1–10,
 * corrección de errores nivel M y selección de máscara por puntaje de penalización.
 * Determinista y sin dependencias (lo comparte la app móvil).
 *
 * Capacidad máxima: 213 bytes (versión 10-M). Más largo → ErrorTicket('qr_demasiado_largo').
 */

import { ErrorTicket } from './errores';

const VERSION_MAXIMA = 10;
/** Códigos de corrección por bloque, nivel M, versiones 1..10 (índice 0 sin uso). */
const ECC_POR_BLOQUE_M = [-1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26] as const;
/** Número de bloques de corrección, nivel M, versiones 1..10. */
const BLOQUES_M = [-1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5] as const;
/** Bits de formato del nivel M. */
const FORMATO_M = 0;

export interface MatrizQr {
    version: number;
    tamano: number;
    mascara: number;
    /** modulos[y][x] === true → módulo oscuro. */
    modulos: boolean[][];
}

function modulosDatosCrudos(version: number): number {
    let resultado = (16 * version + 128) * version + 64;
    if (version >= 2) {
        const alineaciones = Math.floor(version / 7) + 2;
        resultado -= (25 * alineaciones - 10) * alineaciones - 55;
        if (version >= 7) {
            resultado -= 36;
        }
    }

    return resultado;
}

function codigosDatos(version: number): number {
    return Math.floor(modulosDatosCrudos(version) / 8) - (ECC_POR_BLOQUE_M[version] ?? 0) * (BLOQUES_M[version] ?? 0);
}

function multiplicarGf(x: number, y: number): number {
    let z = 0;
    for (let i = 7; i >= 0; i--) {
        z = (z << 1) ^ ((z >>> 7) * 0x11d);
        z ^= ((y >>> i) & 1) * x;
    }

    return z & 0xff;
}

function divisorReedSolomon(grado: number): number[] {
    const resultado = Array.from({ length: grado }, () => 0);
    resultado[grado - 1] = 1;
    let raiz = 1;
    for (let i = 0; i < grado; i++) {
        for (let j = 0; j < resultado.length; j++) {
            resultado[j] = multiplicarGf(resultado[j] ?? 0, raiz);
            if (j + 1 < resultado.length) {
                resultado[j] = (resultado[j] ?? 0) ^ (resultado[j + 1] ?? 0);
            }
        }
        raiz = multiplicarGf(raiz, 0x02);
    }

    return resultado;
}

function residuoReedSolomon(datos: readonly number[], divisor: readonly number[]): number[] {
    const resultado = Array.from({ length: divisor.length }, () => 0);
    for (const b of datos) {
        const factor = b ^ (resultado.shift() ?? 0);
        resultado.push(0);
        divisor.forEach((coef, i) => {
            resultado[i] = (resultado[i] ?? 0) ^ multiplicarGf(coef, factor);
        });
    }

    return resultado;
}

function codificarUtf8(texto: string): number[] {
    const bytes: number[] = [];
    for (const ch of texto) {
        const cp = ch.codePointAt(0) ?? 0;
        if (cp < 0x80) {
            bytes.push(cp);
        } else if (cp < 0x800) {
            bytes.push(0xc0 | (cp >> 6), 0x80 | (cp & 0x3f));
        } else if (cp < 0x10000) {
            bytes.push(0xe0 | (cp >> 12), 0x80 | ((cp >> 6) & 0x3f), 0x80 | (cp & 0x3f));
        } else {
            bytes.push(0xf0 | (cp >> 18), 0x80 | ((cp >> 12) & 0x3f), 0x80 | ((cp >> 6) & 0x3f), 0x80 | (cp & 0x3f));
        }
    }

    return bytes;
}

function posicionesAlineacion(version: number, tamano: number): number[] {
    if (version === 1) {
        return [];
    }
    const cantidad = Math.floor(version / 7) + 2;
    const paso = Math.floor((version * 8 + cantidad * 3 + 5) / (cantidad * 4 - 4)) * 2;
    const resultado = [6];
    for (let pos = tamano - 7; resultado.length < cantidad; pos -= paso) {
        resultado.splice(1, 0, pos);
    }

    return resultado;
}

class ConstructorQr {
    readonly version: number;
    readonly tamano: number;
    readonly modulos: boolean[][];
    readonly funcion: boolean[][];

    constructor(version: number) {
        this.version = version;
        this.tamano = version * 4 + 17;
        this.modulos = Array.from({ length: this.tamano }, () => Array.from({ length: this.tamano }, () => false));
        this.funcion = Array.from({ length: this.tamano }, () => Array.from({ length: this.tamano }, () => false));
    }

    fijar(x: number, y: number, oscuro: boolean): void {
        const fila = this.modulos[y];
        const filaFuncion = this.funcion[y];
        if (fila === undefined || filaFuncion === undefined) {
            return;
        }
        fila[x] = oscuro;
        filaFuncion[x] = true;
    }

    patronesFuncion(): void {
        for (let i = 0; i < this.tamano; i++) {
            this.fijar(6, i, i % 2 === 0);
            this.fijar(i, 6, i % 2 === 0);
        }
        this.buscador(3, 3);
        this.buscador(this.tamano - 4, 3);
        this.buscador(3, this.tamano - 4);

        const pos = posicionesAlineacion(this.version, this.tamano);
        const n = pos.length;
        for (let i = 0; i < n; i++) {
            for (let j = 0; j < n; j++) {
                if ((i === 0 && j === 0) || (i === 0 && j === n - 1) || (i === n - 1 && j === 0)) {
                    continue;
                }
                this.alineacion(pos[i] ?? 0, pos[j] ?? 0);
            }
        }
        this.formato(0);
        this.versionInfo();
    }

    buscador(cx: number, cy: number): void {
        for (let dy = -4; dy <= 4; dy++) {
            for (let dx = -4; dx <= 4; dx++) {
                const dist = Math.max(Math.abs(dx), Math.abs(dy));
                const x = cx + dx;
                const y = cy + dy;
                if (x >= 0 && x < this.tamano && y >= 0 && y < this.tamano) {
                    this.fijar(x, y, dist !== 2 && dist !== 4);
                }
            }
        }
    }

    alineacion(cx: number, cy: number): void {
        for (let dy = -2; dy <= 2; dy++) {
            for (let dx = -2; dx <= 2; dx++) {
                this.fijar(cx + dx, cy + dy, Math.max(Math.abs(dx), Math.abs(dy)) !== 1);
            }
        }
    }

    formato(mascara: number): void {
        const datos = (FORMATO_M << 3) | mascara;
        let rem = datos;
        for (let i = 0; i < 10; i++) {
            rem = (rem << 1) ^ ((rem >>> 9) * 0x537);
        }
        const bits = ((datos << 10) | rem) ^ 0x5412;
        const bit = (i: number): boolean => ((bits >>> i) & 1) !== 0;

        for (let i = 0; i <= 5; i++) {
            this.fijar(8, i, bit(i));
        }
        this.fijar(8, 7, bit(6));
        this.fijar(8, 8, bit(7));
        this.fijar(7, 8, bit(8));
        for (let i = 9; i < 15; i++) {
            this.fijar(14 - i, 8, bit(i));
        }
        for (let i = 0; i < 8; i++) {
            this.fijar(this.tamano - 1 - i, 8, bit(i));
        }
        for (let i = 8; i < 15; i++) {
            this.fijar(8, this.tamano - 15 + i, bit(i));
        }
        this.fijar(8, this.tamano - 8, true);
    }

    versionInfo(): void {
        if (this.version < 7) {
            return;
        }
        let rem = this.version;
        for (let i = 0; i < 12; i++) {
            rem = (rem << 1) ^ ((rem >>> 11) * 0x1f25);
        }
        const bits = (this.version << 12) | rem;
        for (let i = 0; i < 18; i++) {
            const oscuro = ((bits >>> i) & 1) !== 0;
            const a = this.tamano - 11 + (i % 3);
            const b = Math.floor(i / 3);
            this.fijar(a, b, oscuro);
            this.fijar(b, a, oscuro);
        }
    }

    codigos(datos: readonly number[]): void {
        let i = 0;
        for (let derecha = this.tamano - 1; derecha >= 1; derecha -= 2) {
            if (derecha === 6) {
                derecha = 5;
            }
            for (let vert = 0; vert < this.tamano; vert++) {
                for (let j = 0; j < 2; j++) {
                    const x = derecha - j;
                    const haciaArriba = ((derecha + 1) & 2) === 0;
                    const y = haciaArriba ? this.tamano - 1 - vert : vert;
                    const fila = this.modulos[y];
                    if (fila !== undefined && !this.funcion[y]?.[x] && i < datos.length * 8) {
                        fila[x] = (((datos[i >>> 3] ?? 0) >>> (7 - (i & 7))) & 1) !== 0;
                        i++;
                    }
                }
            }
        }
    }

    aplicarMascara(mascara: number): void {
        for (let y = 0; y < this.tamano; y++) {
            const fila = this.modulos[y];
            if (fila === undefined) {
                continue;
            }
            for (let x = 0; x < this.tamano; x++) {
                let invertir: boolean;
                switch (mascara) {
                    case 0: invertir = (x + y) % 2 === 0; break;
                    case 1: invertir = y % 2 === 0; break;
                    case 2: invertir = x % 3 === 0; break;
                    case 3: invertir = (x + y) % 3 === 0; break;
                    case 4: invertir = (Math.floor(x / 3) + Math.floor(y / 2)) % 2 === 0; break;
                    case 5: invertir = ((x * y) % 2) + ((x * y) % 3) === 0; break;
                    case 6: invertir = (((x * y) % 2) + ((x * y) % 3)) % 2 === 0; break;
                    default: invertir = (((x + y) % 2) + ((x * y) % 3)) % 2 === 0; break;
                }
                if (!this.funcion[y]?.[x] && invertir) {
                    fila[x] = !fila[x];
                }
            }
        }
    }

    penalizacion(): number {
        const n = this.tamano;
        let resultado = 0;
        const celda = (x: number, y: number): boolean => this.modulos[y]?.[x] ?? false;

        const agregarHistorial = (largo: number, historial: number[]): void => {
            if (historial[0] === 0) {
                largo += n;
            }
            historial.pop();
            historial.unshift(largo);
        };
        const contarPatrones = (h: readonly number[]): number => {
            const m = h[1] ?? 0;
            const nucleo = m > 0 && h[2] === m && h[3] === m * 3 && h[4] === m && h[5] === m;

            return (nucleo && (h[0] ?? 0) >= m * 4 && (h[6] ?? 0) >= m ? 1 : 0) + (nucleo && (h[6] ?? 0) >= m * 4 && (h[0] ?? 0) >= m ? 1 : 0);
        };
        const terminar = (colorActual: boolean, largo: number, historial: number[]): number => {
            if (colorActual) {
                agregarHistorial(largo, historial);
                largo = 0;
            }
            largo += n;
            agregarHistorial(largo, historial);

            return contarPatrones(historial);
        };

        for (const vertical of [false, true]) {
            for (let a = 0; a < n; a++) {
                let color = false;
                let corrida = 0;
                const historial = [0, 0, 0, 0, 0, 0, 0];
                for (let b = 0; b < n; b++) {
                    const valor = vertical ? celda(a, b) : celda(b, a);
                    if (valor === color) {
                        corrida++;
                        if (corrida === 5) {
                            resultado += 3;
                        } else if (corrida > 5) {
                            resultado++;
                        }
                    } else {
                        agregarHistorial(corrida, historial);
                        if (!color) {
                            resultado += contarPatrones(historial) * 40;
                        }
                        color = valor;
                        corrida = 1;
                    }
                }
                resultado += terminar(color, corrida, historial) * 40;
            }
        }

        for (let y = 0; y < n - 1; y++) {
            for (let x = 0; x < n - 1; x++) {
                const c = celda(x, y);
                if (c === celda(x + 1, y) && c === celda(x, y + 1) && c === celda(x + 1, y + 1)) {
                    resultado += 3;
                }
            }
        }

        let oscuros = 0;
        for (const fila of this.modulos) {
            for (const m of fila) {
                if (m) {
                    oscuros++;
                }
            }
        }
        const total = n * n;
        const k = Math.ceil(Math.abs(oscuros * 20 - total * 10) / total) - 1;
        resultado += k * 10;

        return resultado;
    }
}

function intercalarConCorreccion(datos: readonly number[], version: number): number[] {
    const bloques = BLOQUES_M[version] ?? 1;
    const eccLargo = ECC_POR_BLOQUE_M[version] ?? 0;
    const crudos = Math.floor(modulosDatosCrudos(version) / 8);
    const cortos = bloques - (crudos % bloques);
    const largoCorto = Math.floor(crudos / bloques);
    const divisor = divisorReedSolomon(eccLargo);

    const lista: number[][] = [];
    for (let i = 0, k = 0; i < bloques; i++) {
        const fin = k + largoCorto - eccLargo + (i < cortos ? 0 : 1);
        const dat = datos.slice(k, fin);
        k = fin;
        const ecc = residuoReedSolomon(dat, divisor);
        if (i < cortos) {
            dat.push(0);
        }
        lista.push([...dat, ...ecc]);
    }

    const resultado: number[] = [];
    const largoBloque = lista[0]?.length ?? 0;
    for (let i = 0; i < largoBloque; i++) {
        lista.forEach((bloque, j) => {
            if (i !== largoCorto - eccLargo || j >= cortos) {
                resultado.push(bloque[i] ?? 0);
            }
        });
    }

    return resultado;
}

/**
 * Genera la matriz QR del texto (UTF-8, nivel M). `mascaraForzada` (0–7) solo para
 * pruebas cruzadas con otras implementaciones; por omisión se elige la de menor penalización.
 */
export function generarQr(texto: string, mascaraForzada?: number): MatrizQr {
    const bytes = codificarUtf8(texto);

    let version = 1;
    let bitsNecesarios = 0;
    for (; version <= VERSION_MAXIMA; version++) {
        const bitsConteo = version <= 9 ? 8 : 16;
        bitsNecesarios = 4 + bitsConteo + bytes.length * 8;
        if (bytes.length < 1 << bitsConteo && bitsNecesarios <= codigosDatos(version) * 8) {
            break;
        }
    }
    if (version > VERSION_MAXIMA) {
        throw new ErrorTicket('qr_demasiado_largo', `El contenido del QR excede ${codigosDatos(VERSION_MAXIMA) - 3} bytes.`);
    }

    const bits: number[] = [];
    const agregar = (valor: number, largo: number): void => {
        for (let i = largo - 1; i >= 0; i--) {
            bits.push((valor >>> i) & 1);
        }
    };
    agregar(0b0100, 4);
    agregar(bytes.length, version <= 9 ? 8 : 16);
    bytes.forEach((b) => agregar(b, 8));

    const capacidad = codigosDatos(version) * 8;
    agregar(0, Math.min(4, capacidad - bits.length));
    agregar(0, (8 - (bits.length % 8)) % 8);
    for (let relleno = 0xec; bits.length < capacidad; relleno ^= 0xec ^ 0x11) {
        agregar(relleno, 8);
    }

    const codigos: number[] = [];
    for (let i = 0; i < bits.length; i += 8) {
        let byte = 0;
        for (let j = 0; j < 8; j++) {
            byte = (byte << 1) | (bits[i + j] ?? 0);
        }
        codigos.push(byte);
    }

    const constructor = new ConstructorQr(version);
    constructor.patronesFuncion();
    constructor.codigos(intercalarConCorreccion(codigos, version));

    let mejorMascara = 0;
    let mejorPuntaje = Number.POSITIVE_INFINITY;
    for (let m = 0; m < 8; m++) {
        if (mascaraForzada !== undefined && m !== mascaraForzada) {
            continue;
        }
        constructor.aplicarMascara(m);
        constructor.formato(m);
        const puntaje = constructor.penalizacion();
        if (puntaje < mejorPuntaje) {
            mejorMascara = m;
            mejorPuntaje = puntaje;
        }
        constructor.aplicarMascara(m);
    }
    constructor.aplicarMascara(mejorMascara);
    constructor.formato(mejorMascara);

    return { version, tamano: constructor.tamano, mascara: mejorMascara, modulos: constructor.modulos };
}
