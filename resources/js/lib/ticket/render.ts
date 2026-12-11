/**
 * Motor de render de tickets: especificación (DisenoTicket) + datos → operaciones
 * maquetadas, mapa de bits monocromo y ESC/POS. Determinista: mismo diseño, datos y
 * recursos producen exactamente los mismos bytes en el estudio web y en la app.
 */

import { modulosCode128 } from './code128';
import { ErrorTicket } from './errores';
import { generarEscpos } from './escpos';
import { ALTO_CELDA, ANCHO_CELDA, glifo, normalizarTexto } from './fuente';
import { Lienzo } from './mapaBits';
import { generarQr } from './qr';
import type {
    Alineacion,
    Bloque,
    BloqueCampo,
    BloqueCodigoBarras,
    BloqueFirma,
    BloqueImagen,
    BloqueQr,
    BloqueSeparador,
    BloqueTabla,
    DatosTicket,
    DisenoTicket,
    EstiloBloque,
    LineaTexto,
    MapaBits,
    OperacionTicket,
    OpcionesRender,
    ResultadoRender,
    Tamano,
} from './tipos';
import { esColeccionPermitida, evaluarCondicion, formatearValor, interpolar, tipoCampoColeccion } from './variables';

export const ANCHO_PX: Readonly<Record<58 | 80, number>> = { 58: 384, 80: 576 };

const TIPOS_BLOQUE = new Set(['texto', 'legal', 'campo', 'imagen', 'separador', 'tabla', 'qr', 'codigo_barras', 'espacio', 'firma']);

interface Contexto {
    lienzo: Lienzo;
    datos: DatosTicket;
    recursos: Readonly<Record<string, MapaBits>>;
    x0: number;
    anchoContenido: number;
}

interface Estilo {
    alineacion: Alineacion;
    negrita: boolean;
    tamano: Tamano;
    invertido: boolean;
    sx: number;
    sy: number;
}

function resolverEstilo(estilo: EstiloBloque | undefined, alineacionPorOmision: Alineacion): Estilo {
    const tamano = estilo?.tamano ?? 'normal';

    return {
        alineacion: estilo?.alineacion ?? alineacionPorOmision,
        negrita: estilo?.negrita ?? false,
        tamano,
        invertido: estilo?.invertido ?? false,
        sx: tamano === 'doble_ancho' || tamano === 'doble' ? 2 : 1,
        sy: tamano === 'doble_alto' || tamano === 'doble' ? 2 : 1,
    };
}

/** Ajuste de líneas por palabras a `columnas`; parte palabras más largas que la línea. */
export function ajustarLineas(texto: string, columnas: number): string[] {
    if (columnas < 1) {
        throw new ErrorTicket('ancho_insuficiente', 'No cabe ni un carácter en el ancho disponible.');
    }
    const lineas: string[] = [];
    for (const parrafo of normalizarTexto(texto).split('\n')) {
        const palabras = parrafo.split(' ').filter((p) => p !== '');
        let linea = '';
        for (let palabra of palabras) {
            while (palabra.length > columnas) {
                if (linea !== '') {
                    lineas.push(linea);
                    linea = '';
                }
                lineas.push(palabra.slice(0, columnas));
                palabra = palabra.slice(columnas);
            }
            if (palabra === '') {
                continue;
            }
            if (linea === '') {
                linea = palabra;
            } else if (linea.length + 1 + palabra.length <= columnas) {
                linea += ' ' + palabra;
            } else {
                lineas.push(linea);
                linea = palabra;
            }
        }
        lineas.push(linea);
    }

    return lineas;
}

function dibujarCadena(l: Lienzo, texto: string, x: number, y: number, estilo: Pick<Estilo, 'sx' | 'sy' | 'negrita'>, valor: number): void {
    let i = 0;
    for (const ch of texto) {
        const g = glifo(ch);
        const base = x + i * ANCHO_CELDA * estilo.sx;
        for (let gy = 0; gy < ALTO_CELDA; gy++) {
            for (let gx = 0; gx < ANCHO_CELDA; gx++) {
                if (!g[gy * ANCHO_CELDA + gx]) {
                    continue;
                }
                for (let a = 0; a < estilo.sy; a++) {
                    for (let b = 0; b < estilo.sx; b++) {
                        const px = base + gx * estilo.sx + b;
                        const py = y + gy * estilo.sy + a;
                        l.fijar(px, py, valor);
                        if (estilo.negrita) {
                            l.fijar(px + 1, py, valor);
                        }
                    }
                }
            }
        }
        i++;
    }
}

function largo(texto: string): number {
    return Array.from(texto).length;
}

function xAlineado(ctx: Contexto, anchoPx: number, alineacion: Alineacion): number {
    if (alineacion === 'centro') {
        return ctx.x0 + Math.floor((ctx.anchoContenido - anchoPx) / 2);
    }

    return alineacion === 'derecha' ? ctx.x0 + ctx.anchoContenido - anchoPx : ctx.x0;
}

/** Dibuja líneas ya ajustadas; devuelve las LineaTexto y la nueva y. */
function dibujarLineas(ctx: Contexto, lineas: string[], y: number, estilo: Estilo): [LineaTexto[], number] {
    const altoLinea = ALTO_CELDA * estilo.sy;
    const salida: LineaTexto[] = [];
    for (const texto of lineas) {
        const ancho = largo(texto) * ANCHO_CELDA * estilo.sx;
        const x = xAlineado(ctx, ancho, estilo.alineacion);
        if (estilo.invertido) {
            ctx.lienzo.rectangulo(ctx.x0, y, ctx.anchoContenido, altoLinea, 1);
        }
        ctx.lienzo.asegurarAlto(y + altoLinea);
        dibujarCadena(ctx.lienzo, texto, x, y, estilo, estilo.invertido ? 0 : 1);
        salida.push({ texto, x, y, alineacion: estilo.alineacion, negrita: estilo.negrita, tamano: estilo.tamano, invertido: estilo.invertido });
        y += altoLinea;
    }

    return [salida, y];
}

function columnasDisponibles(ctx: Contexto, estilo: Estilo): number {
    return Math.floor(ctx.anchoContenido / (ANCHO_CELDA * estilo.sx));
}

function bloqueTexto(ctx: Contexto, contenido: string, y: number, estilo: Estilo): [LineaTexto[], number] {
    const texto = interpolar(contenido, ctx.datos);
    if (texto.trim() === '') {
        return [[], y];
    }

    return dibujarLineas(ctx, ajustarLineas(texto, columnasDisponibles(ctx, estilo)), y, estilo);
}

function bloqueCampo(ctx: Contexto, b: BloqueCampo, y: number, estilo: Estilo): [LineaTexto[], number] {
    const columnas = columnasDisponibles(ctx, estilo);
    const etiqueta = normalizarTexto(interpolar(b.etiqueta, ctx.datos)).replace(/\n/g, ' ').trim();
    const valor = normalizarTexto(interpolar(b.valor, ctx.datos)).replace(/\n/g, ' ').trim();
    const altoLinea = ALTO_CELDA * estilo.sy;
    const anchoCelda = ANCHO_CELDA * estilo.sx;
    const estiloValor = { ...estilo, negrita: estilo.negrita || (b.valor_negrita ?? false) };
    const tinta = estilo.invertido ? 0 : 1;
    const lineas: LineaTexto[] = [];

    const fondo = (fila: number): void => {
        if (estilo.invertido) {
            ctx.lienzo.rectangulo(ctx.x0, fila, ctx.anchoContenido, altoLinea, 1);
        }
        ctx.lienzo.asegurarAlto(fila + altoLinea);
    };

    if (largo(etiqueta) + 1 + largo(valor) <= columnas) {
        fondo(y);
        const xValor = ctx.x0 + (columnas - largo(valor)) * anchoCelda;
        dibujarCadena(ctx.lienzo, etiqueta, ctx.x0, y, estilo, tinta);
        dibujarCadena(ctx.lienzo, valor, xValor, y, estiloValor, tinta);
        const texto = etiqueta + ' '.repeat(columnas - largo(etiqueta) - largo(valor)) + valor;
        lineas.push({ texto, x: ctx.x0, y, alineacion: 'izquierda', negrita: estilo.negrita, tamano: estilo.tamano, invertido: estilo.invertido });

        return [lineas, y + altoLinea];
    }

    for (const texto of etiqueta === '' ? [] : ajustarLineas(etiqueta, columnas)) {
        fondo(y);
        dibujarCadena(ctx.lienzo, texto, ctx.x0, y, estilo, tinta);
        lineas.push({ texto, x: ctx.x0, y, alineacion: 'izquierda', negrita: estilo.negrita, tamano: estilo.tamano, invertido: estilo.invertido });
        y += altoLinea;
    }
    for (const texto of valor === '' ? [] : ajustarLineas(valor, columnas)) {
        fondo(y);
        const x = ctx.x0 + (columnas - largo(texto)) * anchoCelda;
        dibujarCadena(ctx.lienzo, texto, x, y, estiloValor, tinta);
        lineas.push({ texto, x, y, alineacion: 'derecha', negrita: estiloValor.negrita, tamano: estilo.tamano, invertido: estilo.invertido });
        y += altoLinea;
    }

    return [lineas, y];
}

function bloqueTabla(ctx: Contexto, b: BloqueTabla, y: number, estilo: Estilo): [LineaTexto[], number] {
    if (!esColeccionPermitida(b.origen)) {
        throw new ErrorTicket('variable_desconocida', `Colección no permitida: ${b.origen}`);
    }
    const filas = ctx.datos[b.origen];
    if (!Array.isArray(filas) || filas.length === 0) {
        return [[], y];
    }
    const columnas = columnasDisponibles(ctx, estilo);
    const n = b.columnas.length;
    const disponibles = columnas - (n - 1);
    const sumaPesos = b.columnas.reduce((s, c) => s + c.peso, 0);
    const anchos = b.columnas.map((c) => Math.floor((disponibles * c.peso) / sumaPesos));
    anchos[0] = (anchos[0] ?? 0) + disponibles - anchos.reduce((s, a) => s + a, 0);
    if (anchos.some((a) => a < 1)) {
        throw new ErrorTicket('tabla_demasiado_angosta', 'Las columnas de la tabla no caben en el ancho del papel.');
    }
    const alineaciones = b.columnas.map((c) => c.alineacion ?? (c.campo === 'monto' ? 'derecha' : 'izquierda'));
    const celda = (texto: string, i: number): string => {
        const ancho = anchos[i] ?? 1;
        const t = Array.from(texto).slice(0, ancho).join('');

        return alineaciones[i] === 'derecha' ? t.padStart(ancho) : alineaciones[i] === 'centro' ? t.padStart(Math.floor((ancho + largo(t)) / 2)).padEnd(ancho) : t.padEnd(ancho);
    };

    const textos: { texto: string; negrita: boolean }[] = [];
    if (b.encabezado ?? true) {
        textos.push({ texto: b.columnas.map((c, i) => celda(normalizarTexto(c.titulo), i)).join(' '), negrita: true });
        textos.push({ texto: '-'.repeat(columnas), negrita: false });
    }
    for (const fila of filas) {
        const registro = (fila !== null && typeof fila === 'object' ? fila : {}) as Record<string, unknown>;
        const celdas = b.columnas.map((c, i) => ajustarLineas(formatearValor(tipoCampoColeccion(b.origen, c.campo), registro[c.campo]), anchos[i] ?? 1));
        const altoFila = Math.max(...celdas.map((c) => c.length));
        for (let k = 0; k < altoFila; k++) {
            textos.push({ texto: celdas.map((c, i) => celda(c[k] ?? '', i)).join(' '), negrita: estilo.negrita });
        }
    }

    const lineas: LineaTexto[] = [];
    for (const { texto, negrita } of textos) {
        const [salida, nuevaY] = dibujarLineas(ctx, [texto.replace(/\s+$/, '')], y, { ...estilo, alineacion: 'izquierda', negrita });
        lineas.push(...salida);
        y = nuevaY;
    }

    return [lineas, y];
}

function lineaHorizontal(ctx: Contexto, x: number, y: number, ancho: number, grosor: number, patron: readonly [number, number] | null): void {
    for (let dx = 0; dx < ancho; dx++) {
        if (patron !== null && dx % (patron[0] + patron[1]) >= patron[0]) {
            continue;
        }
        for (let g = 0; g < grosor; g++) {
            ctx.lienzo.fijar(x + dx, y + g, 1);
        }
    }
}

function bloqueSeparador(ctx: Contexto, b: BloqueSeparador, y: number): number {
    const alto = ALTO_CELDA;
    ctx.lienzo.asegurarAlto(y + alto);
    switch (b.linea ?? 'solida') {
        case 'punteada':
            lineaHorizontal(ctx, ctx.x0, y + 11, ctx.anchoContenido, 2, [2, 4]);
            break;
        case 'guiones':
            lineaHorizontal(ctx, ctx.x0, y + 11, ctx.anchoContenido, 2, [8, 4]);
            break;
        case 'doble':
            lineaHorizontal(ctx, ctx.x0, y + 8, ctx.anchoContenido, 2, null);
            lineaHorizontal(ctx, ctx.x0, y + 14, ctx.anchoContenido, 2, null);
            break;
        default:
            lineaHorizontal(ctx, ctx.x0, y + 11, ctx.anchoContenido, 2, null);
    }

    return y + alto;
}

function bloqueImagen(ctx: Contexto, b: BloqueImagen, y: number, estilo: Estilo): number {
    const mapa = ctx.recursos[b.recurso];
    if (mapa === undefined) {
        throw new ErrorTicket('recurso_faltante', `Falta el recurso ${b.recurso} (descárguelo con el paquete).`);
    }
    const x = mapa.ancho > ctx.anchoContenido ? xAlineado(ctx, mapa.ancho, 'centro') : xAlineado(ctx, mapa.ancho, estilo.alineacion);
    ctx.lienzo.asegurarAlto(y + mapa.alto);
    ctx.lienzo.dibujarMapa(mapa, x, y);

    return y + mapa.alto;
}

function bloqueQr(ctx: Contexto, b: BloqueQr, y: number, estilo: Estilo): number {
    const contenido = interpolar(b.contenido, ctx.datos);
    if (contenido === '') {
        return y;
    }
    const qr = generarQr(contenido);
    let modulo = b.modulo ?? 4;
    while (modulo > 1 && qr.tamano * modulo > ctx.anchoContenido) {
        modulo--;
    }
    if (qr.tamano * modulo > ctx.anchoContenido) {
        throw new ErrorTicket('qr_demasiado_ancho', 'El QR no cabe en el ancho del papel.');
    }
    const lado = qr.tamano * modulo;
    const margen = 2 * modulo;
    const x = xAlineado(ctx, lado, estilo.alineacion);
    ctx.lienzo.asegurarAlto(y + lado + 2 * margen);
    qr.modulos.forEach((fila, my) => {
        fila.forEach((oscuro, mx) => {
            if (oscuro) {
                ctx.lienzo.rectangulo(x + mx * modulo, y + margen + my * modulo, modulo, modulo, 1);
            }
        });
    });

    return y + lado + 2 * margen;
}

function bloqueBarras(ctx: Contexto, b: BloqueCodigoBarras, y: number, estilo: Estilo): [LineaTexto[], number] {
    const contenido = normalizarTexto(interpolar(b.contenido, ctx.datos)).trim();
    if (contenido === '') {
        return [[], y];
    }
    const modulos = modulosCode128(contenido);
    let modulo = b.modulo ?? 2;
    // Preferir conservar la zona silenciosa de 10 módulos por lado.
    while (modulo > 1 && (modulos.length + 20) * modulo > ctx.anchoContenido) {
        modulo--;
    }
    if (modulos.length * modulo > ctx.anchoContenido) {
        throw new ErrorTicket('codigo_barras_demasiado_ancho', 'El código de barras no cabe en el ancho del papel.');
    }
    const alto = b.alto ?? 64;
    const x = xAlineado(ctx, modulos.length * modulo, estilo.alineacion);
    ctx.lienzo.asegurarAlto(y + alto);
    modulos.forEach((barra, i) => {
        if (barra) {
            ctx.lienzo.rectangulo(x + i * modulo, y, modulo, alto, 1);
        }
    });
    y += alto;
    if (b.mostrar_texto ?? true) {
        return dibujarLineas(ctx, ajustarLineas(contenido, columnasDisponibles(ctx, estilo)), y + 4, { ...estilo, sx: 1, sy: 1, tamano: 'normal', invertido: false });
    }

    return [[], y];
}

function bloqueFirma(ctx: Contexto, b: BloqueFirma, y: number, estilo: Estilo): [LineaTexto[], number] {
    y += 56;
    const ancho = Math.floor((ctx.anchoContenido * 7) / 10);
    lineaHorizontal(ctx, xAlineado(ctx, ancho, 'centro'), y, ancho, 2, null);
    y += 6;
    ctx.lienzo.asegurarAlto(y);

    return bloqueTexto(ctx, b.leyenda ?? 'Firma', y, { ...estilo, alineacion: 'centro' });
}

function renderBloque(ctx: Contexto, bloque: Bloque, y: number): [LineaTexto[], number, boolean] {
    switch (bloque.tipo) {
        case 'texto': {
            const [l, ny] = bloqueTexto(ctx, bloque.contenido, y, resolverEstilo(bloque.estilo, 'izquierda'));

            return [l, ny, false];
        }
        case 'legal': {
            const [l, ny] = bloqueTexto(ctx, bloque.contenido, y, resolverEstilo(bloque.estilo, 'izquierda'));

            return [l, ny, false];
        }
        case 'campo': {
            const [l, ny] = bloqueCampo(ctx, bloque, y, resolverEstilo(bloque.estilo, 'izquierda'));

            return [l, ny, false];
        }
        case 'tabla': {
            const [l, ny] = bloqueTabla(ctx, bloque, y, resolverEstilo({ ...bloque.estilo, tamano: 'normal' }, 'izquierda'));

            return [l, ny, false];
        }
        case 'separador':
            return [[], bloqueSeparador(ctx, bloque, y), true];
        case 'imagen':
            return [[], bloqueImagen(ctx, bloque, y, resolverEstilo(bloque.estilo, 'centro')), true];
        case 'qr':
            return [[], bloqueQr(ctx, bloque, y, resolverEstilo(bloque.estilo, 'centro')), true];
        case 'codigo_barras': {
            const [l, ny] = bloqueBarras(ctx, bloque, y, resolverEstilo(bloque.estilo, 'centro'));

            return [l, ny, true];
        }
        case 'espacio':
            ctx.lienzo.asegurarAlto(y + bloque.alto);

            return [[], y + bloque.alto, false];
        case 'firma': {
            const [l, ny] = bloqueFirma(ctx, bloque, y, resolverEstilo(bloque.estilo, 'centro'));

            return [l, ny, true];
        }
    }
}

function dibujarFondo(ctx: Contexto, diseno: DisenoTicket): void {
    if (diseno.fondo === undefined) {
        return;
    }
    const mapa = ctx.recursos[diseno.fondo.recurso];
    if (mapa === undefined) {
        throw new ErrorTicket('recurso_faltante', `Falta el recurso de fondo ${diseno.fondo.recurso}.`);
    }
    const alto = ctx.lienzo.alto;
    const x = Math.floor((ctx.lienzo.ancho - mapa.ancho) / 2);
    const posicion = diseno.fondo.posicion ?? 'centro';
    const dibujar = (y: number): void => {
        const bytesFila = Math.ceil(mapa.ancho / 8);
        for (let fy = 0; fy < mapa.alto && y + fy < alto; fy++) {
            if (y + fy < 0) {
                continue;
            }
            for (let fx = 0; fx < mapa.ancho; fx++) {
                if (((mapa.datos[fy * bytesFila + (fx >> 3)] ?? 0) >> (7 - (fx & 7))) & 1) {
                    ctx.lienzo.fijar(x + fx, y + fy, 1);
                }
            }
        }
    };
    if (posicion === 'mosaico') {
        for (let y = 0; y < alto; y += mapa.alto) {
            dibujar(y);
        }
    } else {
        dibujar(posicion === 'arriba' ? 0 : Math.floor((alto - mapa.alto) / 2));
    }
}

/**
 * Renderiza el ticket. Lanza ErrorTicket ante bloques o variables fuera de la lista
 * blanca, recursos faltantes o contenido que no cabe.
 */
export function renderizarTicket(diseno: DisenoTicket, datos: DatosTicket, opciones: OpcionesRender = {}): ResultadoRender {
    if (diseno.version !== 1) {
        throw new ErrorTicket('version_no_soportada', `Versión de diseño no soportada: ${String(diseno.version)}`);
    }
    if (diseno.ancho_papel !== 58 && diseno.ancho_papel !== 80) {
        throw new ErrorTicket('ancho_invalido', 'El ancho de papel debe ser 58 u 80 mm.');
    }
    const anchoPx = opciones.anchoPx ?? ANCHO_PX[diseno.ancho_papel];
    const izquierdo = diseno.margen?.izquierdo ?? 0;
    const derecho = diseno.margen?.derecho ?? 0;
    const anchoContenido = anchoPx - izquierdo - derecho;
    if (anchoPx % 8 !== 0 || anchoContenido < 96) {
        throw new ErrorTicket('ancho_invalido', 'Ancho de lienzo inválido.');
    }

    const ctx: Contexto = { lienzo: new Lienzo(anchoPx), datos, recursos: opciones.recursos ?? {}, x0: izquierdo, anchoContenido };
    const operaciones: OperacionTicket[] = [];
    let y = 0;
    for (const bloque of diseno.bloques) {
        if (!TIPOS_BLOQUE.has((bloque as { tipo: string }).tipo)) {
            throw new ErrorTicket('bloque_desconocido', `Tipo de bloque no permitido: ${String((bloque as { tipo: unknown }).tipo)}`);
        }
        if (!evaluarCondicion(bloque.visible_si, datos)) {
            continue;
        }
        y += bloque.estilo?.margen_superior ?? 0;
        ctx.lienzo.asegurarAlto(y);
        const inicio = y;
        const [lineas, fin, grafico] = renderBloque(ctx, bloque, y);
        operaciones.push({ bloque: bloque.id, tipo: bloque.tipo, y: inicio, alto: fin - inicio, lineas, grafico });
        y = fin + (bloque.estilo?.margen_inferior ?? 0);
        ctx.lienzo.asegurarAlto(y);
    }

    dibujarFondo(ctx, diseno);
    const mapaBits = ctx.lienzo.empaquetar();

    return { operaciones, mapaBits, escpos: generarEscpos(mapaBits, operaciones, opciones) };
}
