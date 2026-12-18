/**
 * Editor de prorrateo de gastos (docs/gastos.md): todo en porcentajes (Σ = 100) o todo en montos
 * (Σ = monto a cargo de la empresa). Aritmética EXACTA con BigInt: porcentajes con 6 decimales,
 * montos en centavos. Es vista previa: el backend recalcula y redondea (residuo al último renglón).
 */
import { aCentavos, deCentavos } from '@/lib/decimalVista';

export type DestinoProrrateo = 'usuario' | 'ruta' | 'sucursal';
export type ModoProrrateo = 'porcentaje' | 'monto';

export type RenglonProrrateo = {
    id: string;
    destino_tipo: DestinoProrrateo;
    destino: string;
    valor: string;
};

const ESCALA_PCT = 1_000_000n;
const CIEN = 100n * ESCALA_PCT;

/** "12.5" → 12500000n (6 decimales). Lanza si no es un porcentaje válido. */
export function aMicros(valor: string): bigint {
    const m = /^(\d{1,3})(?:\.(\d{1,6}))?$/.exec(valor.trim());

    if (!m) {
        throw new Error(`Porcentaje inválido: "${valor}"`);
    }

    return BigInt(m[1]!) * ESCALA_PCT + BigInt((m[2] ?? '').padEnd(6, '0') || '0');
}

export function deMicros(v: bigint): string {
    const ent = v / ESCALA_PCT;
    const frac = (v % ESCALA_PCT).toString().padStart(6, '0').replace(/0+$/, '');

    return frac ? `${ent}.${frac}` : `${ent}`;
}

export function esPorcentajeValido(v: string): boolean {
    try {
        const n = aMicros(v);

        return n > 0n && n <= CIEN;
    } catch {
        return false;
    }
}

export function esMontoProrrateoValido(v: string): boolean {
    return /^\d{1,22}(\.\d{1,2})?$/.test(v.trim()) && aCentavos(v) > 0n;
}

export type EstadoProrrateo = {
    /** Suma capturada (texto listo para mostrar: "100" o "1500.00"). */
    suma: string;
    /** Lo que falta (positivo) o sobra (negativo) para cuadrar. */
    diferencia: string;
    cuadra: boolean;
    errores: Record<string, string>;
};

export function evaluar(modo: ModoProrrateo, renglones: RenglonProrrateo[], montoEmpresa: string): EstadoProrrateo {
    const errores: Record<string, string> = {};
    const vistos = new Set<string>();
    let suma = 0n;

    for (const r of renglones) {
        if (!r.destino) {
            errores[r.id] = 'Elige a quién se le carga esta parte.';
            continue;
        }

        const llave = `${r.destino_tipo}:${r.destino}`;

        if (vistos.has(llave)) {
            errores[r.id] = 'Este destino ya está en otro renglón.';
            continue;
        }

        vistos.add(llave);

        const valido = modo === 'porcentaje' ? esPorcentajeValido(r.valor) : esMontoProrrateoValido(r.valor);

        if (!valido) {
            errores[r.id] = modo === 'porcentaje' ? 'Escribe un porcentaje mayor a cero y hasta 100.' : 'Escribe un monto mayor a cero.';
            continue;
        }

        suma += modo === 'porcentaje' ? aMicros(r.valor) : aCentavos(r.valor);
    }

    let objetivo: bigint;

    try {
        objetivo = modo === 'porcentaje' ? CIEN : aCentavos(montoEmpresa || '0');
    } catch {
        objetivo = 0n;
    }

    const dif = objetivo - suma;
    const texto = (v: bigint) => (modo === 'porcentaje' ? deMicros(v < 0n ? -v : v) : deCentavos(v < 0n ? -v : v));

    return {
        suma: texto(suma),
        diferencia: `${dif < 0n ? '-' : ''}${texto(dif)}`,
        cuadra: renglones.length > 0 && dif === 0n && Object.keys(errores).length === 0,
        errores,
    };
}

/**
 * Reparte en partes iguales; el residuo va al ÚLTIMO renglón (mismo criterio que el backend).
 * Porcentajes a 2 decimales para que se lean fácil; montos al centavo.
 */
export function repartirIgual(modo: ModoProrrateo, n: number, montoEmpresa: string): string[] {
    if (n <= 0) {
        return [];
    }

    const total = modo === 'porcentaje' ? 10_000n : aCentavos(montoEmpresa || '0');
    const base = total / BigInt(n);
    const partes = Array.from({ length: n }, () => base);
    partes[n - 1] = total - base * BigInt(n - 1);

    return partes.map((p) => (modo === 'porcentaje' ? deMicros(p * 10_000n) : deCentavos(p)));
}

/** Cuerpo para la API (`prorrateo[]`). */
export function aCuerpo(modo: ModoProrrateo, renglones: RenglonProrrateo[]): { destino_tipo: DestinoProrrateo; destino: string; porcentaje?: string; monto?: string }[] {
    return renglones.map((r) =>
        modo === 'porcentaje'
            ? { destino_tipo: r.destino_tipo, destino: r.destino, porcentaje: deMicros(aMicros(r.valor)) }
            : { destino_tipo: r.destino_tipo, destino: r.destino, monto: deCentavos(aCentavos(r.valor)) },
    );
}

/** Total = subtotal + IVA; a cargo de la empresa = total − lo que paga el empleado (vista previa). */
export function montoEmpresaEstimado(subtotal: string, iva: string, montoEmpleado: string): string | null {
    try {
        const c = aCentavos(subtotal || '0') + aCentavos(iva || '0') - aCentavos(montoEmpleado || '0');

        return c < 0n ? null : deCentavos(c);
    } catch {
        return null;
    }
}
