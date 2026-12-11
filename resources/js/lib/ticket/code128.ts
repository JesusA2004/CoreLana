/**
 * Código de barras Code 128 (ISO/IEC 15417). Juego C para cadenas solo de dígitos con
 * longitud par ≥ 4; juego B (ASCII 32–126) en otro caso. Devuelve los módulos
 * (true = barra) incluido el patrón de paro, sin zona silenciosa.
 */

import { ErrorTicket } from './errores';

/** Anchos barra/espacio de los símbolos 0–106 (106 = paro, 7 elementos). */
export const PATRONES_CODE128: readonly string[] = [
    '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
    '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
    '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
    '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
    '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
    '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
    '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
    '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
    '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
    '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
    '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
];

const INICIO_B = 104;
const INICIO_C = 105;
const PARO = 106;

/** Valores de símbolo (inicio, datos, verificador, paro). */
export function simbolosCode128(contenido: string): number[] {
    if (contenido.length === 0 || contenido.length > 80) {
        throw new ErrorTicket('codigo_barras_invalido', 'El código de barras debe tener entre 1 y 80 caracteres.');
    }

    const simbolos: number[] = [];
    if (/^[0-9]+$/.test(contenido) && contenido.length >= 4 && contenido.length % 2 === 0) {
        simbolos.push(INICIO_C);
        for (let i = 0; i < contenido.length; i += 2) {
            simbolos.push(Number(contenido.slice(i, i + 2)));
        }
    } else {
        simbolos.push(INICIO_B);
        for (const ch of contenido) {
            const cp = ch.codePointAt(0) ?? 0;
            if (cp < 32 || cp > 126) {
                throw new ErrorTicket('codigo_barras_invalido', 'El código de barras solo admite caracteres ASCII imprimibles.');
            }
            simbolos.push(cp - 32);
        }
    }

    let suma = simbolos[0] ?? 0;
    for (let i = 1; i < simbolos.length; i++) {
        suma += i * (simbolos[i] ?? 0);
    }
    simbolos.push(suma % 103, PARO);

    return simbolos;
}

/** Módulos del código (true = barra). */
export function modulosCode128(contenido: string): boolean[] {
    const modulos: boolean[] = [];
    for (const simbolo of simbolosCode128(contenido)) {
        const patron = PATRONES_CODE128[simbolo] ?? '';
        Array.from(patron).forEach((ancho, i) => {
            for (let k = 0; k < Number(ancho); k++) {
                modulos.push(i % 2 === 0);
            }
        });
    }

    return modulos;
}
