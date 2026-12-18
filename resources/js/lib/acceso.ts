/**
 * Validación de las pantallas de acceso. Replica las reglas del servidor para que un intento
 * claramente inválido nunca llegue a /login (respuesta inmediata y menos carga ante bots).
 * El servidor sigue siendo la autoridad.
 */

export const LIMITES = { correoMax: 254, contrasenaMin: 8, contrasenaMax: 128 } as const;

const PATRON_CORREO = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;

export function validarCorreo(valor: string): string | null {
    const v = valor.trim();

    if (v === '') {
        return 'Escribe tu correo electrónico.';
    }

    if (v.length > LIMITES.correoMax) {
        return `El correo no puede tener más de ${LIMITES.correoMax} caracteres.`;
    }

    return PATRON_CORREO.test(v) ? null : 'Ese correo no parece válido.';
}

export function validarContrasena(valor: string): string | null {
    if (valor === '') {
        return 'Escribe tu contraseña.';
    }

    if (valor.length < LIMITES.contrasenaMin) {
        return `La contraseña debe tener al menos ${LIMITES.contrasenaMin} caracteres.`;
    }

    return valor.length > LIMITES.contrasenaMax ? `La contraseña no puede tener más de ${LIMITES.contrasenaMax} caracteres.` : null;
}

export function validarConfirmacion(contrasena: string, confirmacion: string): string | null {
    if (confirmacion === '') {
        return 'Confirma tu contraseña.';
    }

    return contrasena === confirmacion ? null : 'Las contraseñas no coinciden.';
}

/** Segundos de bloqueo: cabecera Retry-After o el número dentro del mensaje de bloqueo. */
export function segundosDeBloqueo(retryAfter: string | null | undefined, mensaje?: string): number | null {
    const cabecera = retryAfter ? Number.parseInt(retryAfter, 10) : Number.NaN;

    if (Number.isFinite(cabecera) && cabecera > 0) {
        return cabecera;
    }

    const m = mensaje ? /(\d+)\s*(segundo|second)/i.exec(mensaje) : null;

    return m ? Number.parseInt(m[1], 10) : null;
}
