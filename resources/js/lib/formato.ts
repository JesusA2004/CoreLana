/**
 * Formato de presentación (es-MX). Regla dura: el frontend NUNCA calcula montos
 * autoritativos ni convierte dinero a `number`. Los montos llegan del backend como
 * cadena decimal ("1234.50") y aquí solo se les da formato operando sobre la cadena.
 */

const PATRON_DECIMAL = /^([+-])?(\d+)(?:\.(\d+))?$/;

/** Signo menos tipográfico (U+2212), docs/diseno-ui.md §2.2. */
export const MENOS = '\u2212';

const SIMBOLOS: Record<string, string> = {
    MXN: '$',
    USD: 'US$',
    EUR: '€',
};

export type PartesMonto = {
    negativo: boolean;
    cero: boolean;
    simbolo: string;
    enteros: string;
    centavos: string;
    moneda: string;
};

/** Redondea una cadena decimal a `escala` dígitos (mitad hacia arriba) sin usar float. */
export function redondearCadena(valor: string, escala: number): string {
    const m = PATRON_DECIMAL.exec(valor.trim());

    if (!m) {
        throw new Error(`Monto inválido: "${valor}"`);
    }

    const signo = m[1] === '-' ? '-' : '';
    const enteros = m[2].replace(/^0+(?=\d)/, '');
    const fraccion = m[3] ?? '';

    if (fraccion.length <= escala) {
        const relleno = fraccion.padEnd(escala, '0');

        return `${signo}${enteros}${escala > 0 ? `.${relleno}` : ''}`;
    }

    const digitos = (enteros + fraccion.slice(0, escala)).split('').map(Number);
    const siguiente = Number(fraccion[escala]);

    if (siguiente >= 5) {
        let i = digitos.length - 1;

        while (i >= 0) {
            if (digitos[i] === 9) {
                digitos[i] = 0;
                i--;
            } else {
                digitos[i]++;
                break;
            }
        }

        if (i < 0) {
            digitos.unshift(1);
        }
    }

    const texto = digitos.join('');
    const corte = texto.length - escala;
    const ent = texto.slice(0, corte) || '0';
    const frac = texto.slice(corte);

    return `${signo}${ent}${escala > 0 ? `.${frac}` : ''}`;
}

function agrupar(enteros: string): string {
    return enteros.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
}

/** Descompone un monto en partes para el componente <Monto>. */
export function partesMonto(
    valor: string | null | undefined,
    moneda = 'MXN',
    escala = 2,
): PartesMonto {
    const normal = redondearCadena(valor ?? '0', escala);
    const negativo = normal.startsWith('-');
    const sinSigno = negativo ? normal.slice(1) : normal;
    const [ent, frac = ''] = sinSigno.split('.');
    const cero = /^[0.]+$/.test(sinSigno);

    return {
        negativo: negativo && !cero,
        cero,
        simbolo: SIMBOLOS[moneda] ?? `${moneda} `,
        enteros: agrupar(ent),
        centavos: frac,
        moneda,
    };
}

/** "$1,234.50" / "−$1,234.50". `conMoneda` agrega el código ISO al final. */
export function formatearMonto(
    valor: string | null | undefined,
    moneda = 'MXN',
    opciones: { conMoneda?: boolean; signo?: boolean } = {},
): string {
    const p = partesMonto(valor, moneda);
    const signo = p.negativo ? MENOS : opciones.signo && !p.cero ? '+' : '';
    const cuerpo = `${p.simbolo}${p.enteros}${p.centavos ? `.${p.centavos}` : ''}`;

    return `${signo}${cuerpo}${opciones.conMoneda ? ` ${p.moneda}` : ''}`;
}

/** Versión compacta ($1.2 M) para KPIs; el valor exacto va en el tooltip. */
export function formatearMontoCompacto(
    valor: string | null | undefined,
    moneda = 'MXN',
): string {
    const normal = redondearCadena(valor ?? '0', 2);
    const negativo = normal.startsWith('-');
    const ent = (negativo ? normal.slice(1) : normal).split('.')[0];
    const unidades: [number, string][] = [
        [12, 'B'],
        [9, 'MM'],
        [6, 'M'],
        [3, 'k'],
    ];

    for (const [digitos, sufijo] of unidades) {
        if (ent.length > digitos) {
            const cabeza = ent.slice(0, ent.length - digitos);
            const decimal = ent[ent.length - digitos];
            const simbolo = SIMBOLOS[moneda] ?? `${moneda} `;

            return `${negativo ? MENOS : ''}${simbolo}${cabeza}${decimal !== '0' ? `.${decimal}` : ''} ${sufijo}`;
        }
    }

    return formatearMonto(valor, moneda);
}

/** Tasa como fracción ("0.6" = 60 %) → "60.00 %". Solo presentación. */
export function formatearTasa(fraccion: string | null | undefined, decimales = 2): string {
    if (fraccion === null || fraccion === undefined || fraccion === '') {
        return '—';
    }

    const m = PATRON_DECIMAL.exec(fraccion.trim());

    if (!m) {
        return fraccion;
    }

    // Multiplicar por 100 = mover el punto dos lugares (sin float).
    const signo = m[1] === '-' ? '-' : '';
    const frac = (m[3] ?? '').padEnd(2, '0');
    const porcentaje = `${signo}${m[2]}${frac.slice(0, 2)}.${frac.slice(2) || '0'}`;
    const r = redondearCadena(porcentaje, decimales);
    const [ent, dec] = r.replace('-', '').split('.');

    return `${r.startsWith('-') ? MENOS : ''}${agrupar(ent.replace(/^0+(?=\d)/, ''))}${dec ? `.${dec}` : ''} %`;
}

/** Porcentaje ya expresado en 0–100 (p. ej. "87.5"). */
export function formatearPorcentaje(valor: string | number | null | undefined, decimales = 1): string {
    if (valor === null || valor === undefined || valor === '') {
        return '—';
    }

    const r = redondearCadena(String(valor), decimales);

    return `${r.replace('-', MENOS)} %`;
}

export function formatearEntero(valor: number | string | null | undefined): string {
    if (valor === null || valor === undefined || valor === '') {
        return '—';
    }

    const texto = String(valor);
    const negativo = texto.startsWith('-');

    return `${negativo ? MENOS : ''}${agrupar(texto.replace('-', '').split('.')[0])}`;
}

const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

/** Fecha de negocio "2026-03-07" → "07/mar/2026" (sin zona horaria: es un día, no un instante). */
export function formatearFecha(valor: string | null | undefined): string {
    if (!valor) {
        return '—';
    }

    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(valor);

    if (!m) {
        return valor;
    }

    return `${m[3]}/${MESES[Number(m[2]) - 1]}/${m[1]}`;
}

/** Instante ISO 8601 → "07/mar/2026 14:05" en la zona del navegador. */
export function formatearFechaHora(valor: string | null | undefined): string {
    if (!valor) {
        return '—';
    }

    const fecha = new Date(valor);

    if (Number.isNaN(fecha.getTime())) {
        return valor;
    }

    const dd = String(fecha.getDate()).padStart(2, '0');
    const hh = String(fecha.getHours()).padStart(2, '0');
    const mi = String(fecha.getMinutes()).padStart(2, '0');

    return `${dd}/${MESES[fecha.getMonth()]}/${fecha.getFullYear()} ${hh}:${mi}`;
}

/** "hace 5 min" / "en 2 días" (tooltip con el valor absoluto). */
export function formatearRelativo(valor: string | null | undefined, ahora: Date = new Date()): string {
    if (!valor) {
        return '—';
    }

    const fecha = new Date(valor);

    if (Number.isNaN(fecha.getTime())) {
        return valor;
    }

    const segundos = Math.round((fecha.getTime() - ahora.getTime()) / 1000);
    const rtf = new Intl.RelativeTimeFormat('es-MX', { numeric: 'auto' });
    const tramos: [number, Intl.RelativeTimeFormatUnit][] = [
        [60, 'second'],
        [3600, 'minute'],
        [86400, 'hour'],
        [2592000, 'day'],
        [31536000, 'month'],
    ];
    let divisor = 1;

    for (const [limite, unidad] of tramos) {
        if (Math.abs(segundos) < limite) {
            return rtf.format(Math.round(segundos / divisor), unidad);
        }

        divisor = limite;
    }

    return rtf.format(Math.round(segundos / 31536000), 'year');
}

/** Hoy en formato ISO de fecha (zona del navegador) para filtros de fecha. */
export function hoyIso(ahora: Date = new Date()): string {
    const mm = String(ahora.getMonth() + 1).padStart(2, '0');
    const dd = String(ahora.getDate()).padStart(2, '0');

    return `${ahora.getFullYear()}-${mm}-${dd}`;
}

export function iniciales(nombre: string | null | undefined): string {
    if (!nombre) {
        return '?';
    }

    return nombre
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((p) => p[0]?.toUpperCase() ?? '')
        .join('');
}
