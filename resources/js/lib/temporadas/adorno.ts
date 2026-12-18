/**
 * Dibuja el adorno de temporada en un <svg> del ancho real (docs/temporadas.md).
 * Sin three ni gsap: el balanceo y el titilar son animaciones CSS (ver
 * AdornoTemporada.vue), que el navegador congela con «reducir movimiento».
 *
 * - panel: cordón en combas que cuelga del borde superior del panel de marca,
 *   con colgantes que se mecen.
 * - encabezado: hilo fino bajo el encabezado de la app (≈ 18 px), sin
 *   colgantes largos: nunca tapa cifras ni controles.
 */
import type {
    ColganteAdorno,
    ConfigAdorno,
    CordonAdorno,
} from '@/lib/temporadas/tipos';

const NS = 'http://www.w3.org/2000/svg';

type Atributos = Record<string, string | number>;

function el<K extends keyof SVGElementTagNameMap>(
    etiqueta: K,
    atributos: Atributos,
    padre?: Element,
): SVGElementTagNameMap[K] {
    const nodo = document.createElementNS(NS, etiqueta);

    for (const [k, v] of Object.entries(atributos)) {
        nodo.setAttribute(k, String(v));
    }

    padre?.appendChild(nodo);

    return nodo;
}

const tok = (nombre: string): string => `var(--festivo-${nombre})`;

/** Pseudoaleatorio estable por índice: el adorno no «baila» distinto en cada render. */
function pr(i: number): number {
    const x = Math.sin(i * 12.9898 + 78.233) * 43758.5453;

    return x - Math.floor(x);
}

interface Arco {
    x0: number;
    x1: number;
    y0: number;
    comba: number;
}

function yEnArco(a: Arco, t: number): number {
    return a.y0 + 4 * a.comba * t * (1 - t);
}

function puntoEn(arcos: Arco[], x: number): number {
    const a = arcos.find((arco) => x >= arco.x0 && x <= arco.x1) ?? arcos[arcos.length - 1];

    return yEnArco(a, (x - a.x0) / Math.max(1, a.x1 - a.x0));
}

export type PosicionAdorno = 'panel' | 'encabezado';

export interface ResultadoAdorno {
    alto: number;
}

export function dibujarAdorno(
    svg: SVGSVGElement,
    cfg: ConfigAdorno,
    ancho: number,
    posicion: PosicionAdorno,
    prefijo: string,
): ResultadoAdorno {
    svg.replaceChildren();
    const movil = ancho < 640;
    const enc = posicion === 'encabezado';
    const defs = el('defs', {}, svg);
    const cordon = cfg.cordon;

    const numArcos = enc
        ? Math.max(3, Math.round(ancho / 240))
        : movil
          ? Math.max(1, Math.ceil((cordon.arcos ?? 3) / 2))
          : (cordon.arcos ?? 3);
    const comba = enc ? 4 : (cordon.comba ?? 28) * (movil ? 0.6 : 1);
    const y0 = enc ? 1 : 2;
    const tramo = ancho / numArcos;
    const arcos: Arco[] = Array.from({ length: numArcos }, (_, i) => ({
        x0: i * tramo,
        x1: (i + 1) * tramo,
        y0,
        comba,
    }));

    const capaCordon = el('g', { class: 'adorno-cordon' }, svg);
    const ruta = arcos
        .map((a) => `M ${a.x0} ${a.y0} Q ${(a.x0 + a.x1) / 2} ${a.y0 + 2 * a.comba} ${a.x1} ${a.y0}`)
        .join(' ');
    el('path', {
        d: ruta,
        fill: 'none',
        stroke: tok(cordon.colores[0] ?? 'plata'),
        'stroke-width': enc ? 1 : cordon.estilo === 'hilo' ? 1.2 : 1.6,
        'stroke-linecap': 'round',
        opacity: 0.85,
    }, capaCordon);

    let alto = y0 + comba + 4;
    alto = Math.max(alto, elementosCordon(capaCordon, defs, cordon, arcos, enc, movil, prefijo));

    const colgantes = enc
        ? cfg.colgantes.filter((c) => c.x <= 16 || c.x >= 84).map((c) => ({ ...c, hilo: Math.min(8, c.hilo * 0.25), tam: Math.max(9, c.tam * 0.55) }))
        : movil
          ? cfg.colgantes.filter((_, i) => i % 2 === 0)
          : cfg.colgantes;

    colgantes.forEach((c, i) => {
        const ax = (c.x / 100) * ancho;
        const ay = puntoEn(arcos, ax);
        const tam = movil && !enc ? c.tam * 0.8 : c.tam;
        alto = Math.max(alto, ay + c.hilo + tam + 6);
        dibujarColgante(svg, defs, c, ax, ay, tam, i, prefijo);
    });

    const altoFinal = Math.ceil(alto + 4);
    svg.setAttribute('width', String(ancho));
    svg.setAttribute('height', String(altoFinal));
    svg.setAttribute('viewBox', `0 0 ${ancho} ${altoFinal}`);

    return { alto: altoFinal };
}

/* ───────────── Elementos del cordón ───────────── */

function elementosCordon(
    capa: SVGGElement,
    defs: SVGDefsElement,
    cordon: CordonAdorno,
    arcos: Arco[],
    enc: boolean,
    movil: boolean,
    prefijo: string,
): number {
    const colores = cordon.colores.length > 1 ? cordon.colores.slice(1) : cordon.colores;
    const porArco = enc ? Math.max(4, Math.round((arcos[0].x1 - arcos[0].x0) / 34)) : (cordon.porArco ?? 8);
    let alto = 0;
    let n = 0;

    if (cordon.estilo === 'hilo') {
        return 0;
    }

    if (cordon.estilo === 'papel_picado') {
        const segmento = (arcos[0].x1 - arcos[0].x0) / porArco;
        const w = Math.min(enc ? 13 : movil ? 30 : 44, segmento * 0.84);
        const h = w * 1.18;
        mascaraPapel(defs, `${prefijo}-papel`, w, h, enc);

        for (const a of arcos) {
            for (let k = 0; k < porArco; k++) {
                const t = (k + 0.5) / porArco;
                const x = a.x0 + (a.x1 - a.x0) * t;
                const y = yEnArco(a, t);
                const g = el('g', {
                    class: 'adorno-bandera',
                    transform: `translate(${x} ${y - 0.5})`,
                    style: `--retraso:${(-pr(n) * 4).toFixed(2)}s;--dur:${(3.4 + pr(n + 9) * 2).toFixed(2)}s`,
                }, capa);
                const g2 = el('g', { class: 'adorno-bandera__tela' }, g);
                el('path', {
                    d: formaPapel(w, h),
                    fill: tok(colores[n % colores.length]),
                    mask: `url(#${prefijo}-papel)`,
                    opacity: 0.92,
                }, g2);
                alto = Math.max(alto, y + h);
                n++;
            }
        }

        return alto;
    }

    for (const a of arcos) {
        for (let k = 0; k < porArco; k++) {
            const t = (k + 0.5) / porArco;
            const x = a.x0 + (a.x1 - a.x0) * t;
            const y = yEnArco(a, t);
            const color = tok(colores[n % colores.length]);

            if (cordon.estilo === 'cuentas') {
                const r = enc ? 1.8 : 3 + (n % 3 === 0 ? 1 : 0);
                el('circle', { cx: x, cy: y + 0.5, r, fill: color }, capa);
                el('circle', { cx: x - r * 0.35, cy: y - r * 0.2, r: r * 0.35, fill: '#fff', opacity: 0.55 }, capa);
                alto = Math.max(alto, y + r);
            } else if (cordon.estilo === 'focos') {
                const r = enc ? 2.2 : 4.2;
                const g = el('g', {
                    class: 'adorno-foco',
                    style: `--retraso:${(-pr(n) * 3).toFixed(2)}s;--dur:${(1.8 + pr(n + 3) * 1.6).toFixed(2)}s`,
                }, capa);
                el('circle', { cx: x, cy: y + r * 1.75, r: r * 1.65, fill: color, opacity: 0.22, class: 'adorno-foco__halo' }, g);
                el('rect', { x: x - r * 0.45, y: y - 0.5, width: r * 0.9, height: r * 0.8, rx: 0.6, fill: tok('pino-oscuro') }, capa);
                el('ellipse', { cx: x, cy: y + r * 1.75, rx: r * 0.72, ry: r, fill: color }, g);
                alto = Math.max(alto, y + r * 4.5);
            } else if (cordon.estilo === 'banderines') {
                const segmento = (a.x1 - a.x0) / porArco;
                const w = Math.min(enc ? 9 : 22, segmento * 0.78);
                const h = w * 1.15;
                const g = el('g', {
                    class: 'adorno-bandera',
                    transform: `translate(${x} ${y - 0.5})`,
                    style: `--retraso:${(-pr(n) * 4).toFixed(2)}s;--dur:${(3 + pr(n + 5) * 2).toFixed(2)}s`,
                }, capa);
                const g2 = el('g', { class: 'adorno-bandera__tela' }, g);
                el('path', { d: `M ${-w / 2} 0 L ${w / 2} 0 L 0 ${h} Z`, fill: color, opacity: 0.9 }, g2);
                el('path', { d: `M ${-w / 2} 0 L 0 ${h} L 0 0 Z`, fill: '#000', opacity: 0.08 }, g2);
                alto = Math.max(alto, y + h);
            }

            n++;
        }
    }

    return alto;
}

/** Bandera de papel picado: rectángulo con borde inferior en picos. */
function formaPapel(w: number, h: number): string {
    const picos = 6;
    const base = h * 0.88;
    let d = `M ${-w / 2} 0 H ${w / 2} V ${base}`;

    for (let i = picos - 1; i >= 0; i--) {
        const xa = -w / 2 + (w / picos) * (i + 0.5);
        const xb = -w / 2 + (w / picos) * i;
        d += ` L ${xa} ${h} L ${xb} ${base}`;
    }

    return `${d} Z`;
}

/** Calado del papel picado: flor central, rombos y fila de puntos (huecos reales). */
function mascaraPapel(defs: SVGDefsElement, id: string, w: number, h: number, enc: boolean): void {
    const m = el('mask', { id, maskUnits: 'userSpaceOnUse', x: -w, y: -2, width: w * 2, height: h * 2 }, defs);
    el('rect', { x: -w, y: -2, width: w * 2, height: h * 2, fill: '#fff' }, m);
    const hueco = { fill: '#000' };
    const cy = h * 0.42;

    if (enc) {
        el('circle', { cx: 0, cy, r: w * 0.16, ...hueco }, m);

        return;
    }

    // Flor central de seis pétalos.
    for (let i = 0; i < 6; i++) {
        const ang = (i * Math.PI) / 3;
        el('ellipse', {
            cx: Math.cos(ang) * w * 0.13,
            cy: cy + Math.sin(ang) * w * 0.13,
            rx: w * 0.075,
            ry: w * 0.04,
            transform: `rotate(${(ang * 180) / Math.PI} ${Math.cos(ang) * w * 0.13} ${cy + Math.sin(ang) * w * 0.13})`,
            ...hueco,
        }, m);
    }

    el('circle', { cx: 0, cy, r: w * 0.045, ...hueco }, m);

    // Rombos en las esquinas.
    for (const [sx, sy] of [[-1, -1], [1, -1], [-1, 1], [1, 1]]) {
        const x = sx * w * 0.32;
        const y = cy + sy * h * 0.26;
        const r = w * 0.065;
        el('path', { d: `M ${x} ${y - r} L ${x + r} ${y} L ${x} ${y + r} L ${x - r} ${y} Z`, ...hueco }, m);
    }

    // Fila de puntos arriba y marco interior calado.
    for (let i = -2; i <= 2; i++) {
        el('circle', { cx: i * w * 0.16, cy: h * 0.1, r: w * 0.03, ...hueco }, m);
    }

    for (let i = -3; i <= 3; i++) {
        el('circle', { cx: i * w * 0.12, cy: h * 0.76, r: w * 0.025, ...hueco }, m);
    }
}

/* ───────────── Colgantes ───────────── */

function dibujarColgante(
    svg: SVGSVGElement,
    defs: SVGDefsElement,
    c: ColganteAdorno,
    ax: number,
    ay: number,
    tam: number,
    i: number,
    prefijo: string,
): void {
    const g = el('g', {
        class: 'adorno-colgante',
        style: [
            `transform-origin:${ax}px ${ay}px`,
            `--balanceo:${c.balanceo ?? 5}deg`,
            `--retraso:${(-pr(i + 20) * 5).toFixed(2)}s`,
            `--dur:${(3.6 + pr(i + 40) * 2.4).toFixed(2)}s`,
        ].join(';'),
    }, svg);
    el('line', {
        x1: ax,
        y1: ay,
        x2: ax,
        y2: ay + c.hilo,
        stroke: tok('plata'),
        'stroke-width': 0.8,
        opacity: 0.7,
    }, g);

    const forma = el('g', { transform: `translate(${ax} ${ay + c.hilo + tam / 2})` }, g);
    const r = tam / 2;
    const color = tok(c.color);
    const color2 = tok(c.color2 ?? c.color);

    switch (c.forma) {
        case 'esfera': {
            const id = `${prefijo}-esf-${i}`;
            const grad = el('radialGradient', { id, cx: '35%', cy: '32%', r: '75%' }, defs);
            el('stop', { offset: '0%', 'stop-color': color2 }, grad);
            el('stop', { offset: '100%', 'stop-color': color }, grad);
            el('rect', { x: -r * 0.26, y: -r - 3, width: r * 0.52, height: 4, rx: 1, fill: tok('plata') }, forma);
            el('circle', { cx: 0, cy: 0, r, fill: `url(#${id})` }, forma);
            el('ellipse', { cx: -r * 0.36, cy: -r * 0.38, rx: r * 0.26, ry: r * 0.16, fill: '#fff', opacity: 0.55, transform: `rotate(-30 ${-r * 0.36} ${-r * 0.38})` }, forma);
            break;
        }

        case 'estrella': {
            const puntos: string[] = [];

            for (let k = 0; k < 10; k++) {
                const radio = k % 2 === 0 ? r : r * 0.42;
                const ang = -Math.PI / 2 + (k * Math.PI) / 5;
                puntos.push(`${(Math.cos(ang) * radio).toFixed(2)},${(Math.sin(ang) * radio).toFixed(2)}`);
            }

            el('polygon', { points: puntos.join(' '), fill: color, stroke: color2, 'stroke-width': 0.8, 'stroke-linejoin': 'round', class: 'adorno-destello' }, forma);
            el('circle', { cx: -r * 0.12, cy: -r * 0.18, r: r * 0.14, fill: '#fff', opacity: 0.5 }, forma);
            break;
        }

        case 'copo': {
            const trazo = { stroke: color, 'stroke-width': Math.max(1, tam / 14), 'stroke-linecap': 'round' };

            for (let k = 0; k < 6; k++) {
                const ang = (k * Math.PI) / 3;
                const cx = Math.cos(ang);
                const sy = Math.sin(ang);
                el('line', { x1: 0, y1: 0, x2: cx * r, y2: sy * r, ...trazo }, forma);
                const bx = cx * r * 0.58;
                const by = sy * r * 0.58;

                for (const lado of [-1, 1]) {
                    const a2 = ang + lado * 0.7;
                    el('line', { x1: bx, y1: by, x2: bx + Math.cos(a2) * r * 0.3, y2: by + Math.sin(a2) * r * 0.3, ...trazo }, forma);
                }
            }

            el('circle', { cx: 0, cy: 0, r: tam / 12, fill: color2 }, forma);
            break;
        }

        case 'flor': {
            for (let k = 0; k < 12; k++) {
                const ang = (k * 360) / 12;
                el('ellipse', { cx: 0, cy: -r * 0.55, rx: r * 0.24, ry: r * 0.48, fill: color, transform: `rotate(${ang})`, opacity: 0.95 }, forma);
            }

            for (let k = 0; k < 8; k++) {
                const ang = (k * 360) / 8 + 22.5;
                el('ellipse', { cx: 0, cy: -r * 0.3, rx: r * 0.18, ry: r * 0.3, fill: color2, transform: `rotate(${ang})` }, forma);
            }

            el('circle', { cx: 0, cy: 0, r: r * 0.2, fill: color2 }, forma);
            el('circle', { cx: 0, cy: 0, r: r * 0.1, fill: '#000', opacity: 0.15 }, forma);
            break;
        }

        case 'corazon': {
            const s = r / 10;
            el('path', {
                d: `M 0 ${-3 * s} C ${-2 * s} ${-9 * s} ${-11 * s} ${-7 * s} ${-10 * s} ${-1 * s} C ${-9 * s} ${4 * s} ${-3 * s} ${7 * s} 0 ${10 * s} C ${3 * s} ${7 * s} ${9 * s} ${4 * s} ${10 * s} ${-1 * s} C ${11 * s} ${-7 * s} ${2 * s} ${-9 * s} 0 ${-3 * s} Z`,
                fill: color,
            }, forma);
            el('ellipse', { cx: -4.5 * s, cy: -3.5 * s, rx: 2.2 * s, ry: 1.3 * s, fill: '#fff', opacity: 0.45, transform: `rotate(-35 ${-4.5 * s} ${-3.5 * s})` }, forma);
            break;
        }

        case 'campana': {
            el('path', {
                d: `M ${-r * 0.15} ${-r} Q ${-r * 0.75} ${-r * 0.9} ${-r * 0.72} ${r * 0.1} Q ${-r * 0.8} ${r * 0.6} ${-r} ${r * 0.72} L ${r} ${r * 0.72} Q ${r * 0.8} ${r * 0.6} ${r * 0.72} ${r * 0.1} Q ${r * 0.75} ${-r * 0.9} ${r * 0.15} ${-r} Z`,
                fill: color,
                stroke: color2,
                'stroke-width': 0.8,
            }, forma);
            el('circle', { cx: 0, cy: r * 0.86, r: r * 0.18, fill: color2 }, forma);
            el('path', { d: `M ${-r * 0.4} ${-r * 0.5} Q ${-r * 0.5} 0 ${-r * 0.6} ${r * 0.5}`, stroke: '#fff', 'stroke-width': 1.2, fill: 'none', opacity: 0.45 }, forma);
            break;
        }

        case 'rombo': {
            el('path', { d: `M 0 ${-r} L ${r * 0.62} 0 L 0 ${r} L ${-r * 0.62} 0 Z`, fill: color }, forma);
            el('path', { d: `M 0 ${-r} L ${r * 0.62} 0 L 0 0 Z`, fill: color2, opacity: 0.55 }, forma);
            el('path', { d: `M 0 0 L ${-r * 0.62} 0 L 0 ${r} Z`, fill: '#000', opacity: 0.12 }, forma);
            break;
        }

        case 'luna': {
            el('path', {
                d: `M ${r * 0.3} ${-r} A ${r} ${r} 0 1 0 ${r * 0.3} ${r} A ${r * 0.78} ${r * 0.78} 0 1 1 ${r * 0.3} ${-r} Z`,
                fill: color,
                stroke: color2,
                'stroke-width': 0.6,
            }, forma);
            break;
        }
    }
}
