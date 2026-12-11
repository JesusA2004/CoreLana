/**
 * Motor de tickets compartido (estudio web + app móvil). Núcleo sin DOM.
 * Ver docs/impresion.md y docs/adr/0007-tickets-e-impresion-en-campo.md.
 */

export { ajustarLineas, ANCHO_PX, renderizarTicket } from './render';
export { generarEscpos, comandoRaster, codificarPc850, INICIALIZAR } from './escpos';
export { generarQr } from './qr';
export type { MatrizQr } from './qr';
export { modulosCode128, simbolosCode128 } from './code128';
export { ErrorTicket } from './errores';
export { ALTO_CELDA, ANCHO_CELDA, normalizarTexto } from './fuente';
export { decodificarBase64, leerPbm, mapaBitsDesdePbmBase64 } from './mapaBits';
export {
    compararDecimales,
    datosEjemplo,
    esReimpresion,
    esVariablePermitida,
    evaluarCondicion,
    formatearDinero,
    formatearValor,
    interpolar,
    variablesEn,
} from './variables';
export type * from './tipos';
