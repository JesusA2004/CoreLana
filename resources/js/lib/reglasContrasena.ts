/**
 * Requisitos de contraseña a partir de la cadena `passwordrules` que genera Laravel
 * (`Password::defaults()->toPasswordRulesString()`, p. ej. "minlength: 12; required: lower;
 * required: upper; required: digit; required: special;"). Solo guía al usuario mientras escribe;
 * el backend valida siempre.
 */
export type Requisito = { clave: string; texto: string; cumple: boolean };

const TEXTOS: Record<string, string> = {
    lower: 'Una letra minúscula',
    upper: 'Una letra mayúscula',
    digit: 'Un número',
    special: 'Un símbolo (por ejemplo ! # $ %)',
};

const PRUEBAS: Record<string, (v: string) => boolean> = {
    lower: (v) => /\p{Ll}/u.test(v),
    upper: (v) => /\p{Lu}/u.test(v),
    digit: (v) => /\d/.test(v),
    special: (v) => /[^\p{L}\d\s]/u.test(v),
};

export function leerReglas(reglas: string | null | undefined): { minimo: number; requeridos: string[] } {
    let minimo = 8;
    const requeridos: string[] = [];

    for (const parte of (reglas ?? '').split(';')) {
        const [clave, valor] = parte.split(':').map((t) => t.trim());

        if (clave === 'minlength' && valor && Number.isFinite(Number(valor))) {
            minimo = Number(valor);
        }

        if (clave === 'required' && valor) {
            for (const v of valor.split(',').map((t) => t.trim())) {
                if (TEXTOS[v] && !requeridos.includes(v)) {
                    requeridos.push(v);
                }
            }
        }
    }

    return { minimo, requeridos };
}

export function evaluarContrasena(valor: string, reglas: string | null | undefined): Requisito[] {
    const { minimo, requeridos } = leerReglas(reglas);

    return [
        { clave: 'minlength', texto: `Al menos ${minimo} caracteres`, cumple: Array.from(valor).length >= minimo },
        ...requeridos.map((r) => ({ clave: r, texto: TEXTOS[r]!, cumple: PRUEBAS[r]!(valor) })),
    ];
}

/** 0 a 4: cuántos requisitos cumple, escalado a 4 segmentos para el medidor. */
export function nivelContrasena(requisitos: Requisito[], valor: string): number {
    if (valor.length === 0) {
        return 0;
    }

    const cumplidos = requisitos.filter((r) => r.cumple).length;

    return Math.max(1, Math.round((cumplidos / requisitos.length) * 4));
}
