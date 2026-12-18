/**
 * Aritmética decimal EXACTA (BigInt en centavos) solo para vistas previas no autoritativas,
 * p. ej. el total estimado de un conteo de denominaciones antes de enviarlo o el cambio a
 * entregar. Se etiqueta siempre como "estimado": el total oficial lo devuelve el backend.
 * Nunca usa `number` para dinero.
 */

const PATRON = /^([+-])?(\d+)(?:\.(\d{1,2}))?$/;

export function aCentavos(valor: string): bigint {
    const m = PATRON.exec(valor.trim());

    if (!m) {
        throw new Error(`Monto inválido: "${valor}"`);
    }

    const centavos = BigInt(m[2]) * 100n + BigInt((m[3] ?? '').padEnd(2, '0') || '0');

    return m[1] === '-' ? -centavos : centavos;
}

export function deCentavos(centavos: bigint): string {
    const negativo = centavos < 0n;
    const abs = negativo ? -centavos : centavos;
    const ent = abs / 100n;
    const frac = (abs % 100n).toString().padStart(2, '0');

    return `${negativo ? '-' : ''}${ent.toString()}.${frac}`;
}

export function sumar(...valores: string[]): string {
    return deCentavos(valores.reduce((acc, v) => acc + aCentavos(v), 0n));
}

export function restar(a: string, b: string): string {
    return deCentavos(aCentavos(a) - aCentavos(b));
}

export function multiplicarEntero(valor: string, cantidad: number): string {
    if (!Number.isInteger(cantidad)) {
        throw new Error('La cantidad debe ser entera.');
    }

    return deCentavos(aCentavos(valor) * BigInt(cantidad));
}

export function comparar(a: string, b: string): -1 | 0 | 1 {
    const d = aCentavos(a) - aCentavos(b);

    return d === 0n ? 0 : d > 0n ? 1 : -1;
}

/** ¿Es un monto válido para la API? (`^\d{1,22}(\.\d{1,2})?$`, distinto de cero). */
export function esMontoValido(valor: string): boolean {
    return /^\d{1,22}(\.\d{1,2})?$/.test(valor) && aCentavos(valor) > 0n;
}

/** Normaliza lo capturado ("1,234.5" → "1234.50"); devuelve null si no es un monto. */
export function normalizarCaptura(texto: string): string | null {
    const limpio = texto.replace(/[\s,$]/g, '');

    if (!/^\d+(\.\d{0,2})?$/.test(limpio)) {
        return null;
    }

    const [ent, frac = ''] = limpio.split('.');

    return `${ent.replace(/^0+(?=\d)/, '')}.${frac.padEnd(2, '0')}`;
}
