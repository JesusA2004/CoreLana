/**
 * Cuánto movimiento se puede permitir este equipo (docs/temporadas.md).
 * Módulo ligero: no arrastra three ni gsap.
 */
import type { CalidadEscena } from '@/lib/temporadas/tipos';

export interface PerfilEquipo {
    calidad: CalidadEscena;
    movil: boolean;
    /** Multiplicador de partículas (0.3–1). */
    densidad: number;
    /** Tope de cuadros por segundo. */
    fps: number;
    /** Tope de devicePixelRatio del lienzo. */
    pixelRatio: number;
}

interface NavegadorExtendido extends Navigator {
    deviceMemory?: number;
    connection?: { saveData?: boolean };
}

export function perfilEquipo(): PerfilEquipo {
    const nav = navigator as NavegadorExtendido;
    const nucleos = nav.hardwareConcurrency || 4;
    const memoria = nav.deviceMemory ?? 8;
    const movil = window.matchMedia('(max-width: 639px)').matches;
    const ahorro = nav.connection?.saveData === true;
    const dpr = window.devicePixelRatio || 1;

    let calidad: CalidadEscena = 'media';

    if (ahorro || nucleos <= 4 || memoria <= 4) {
        calidad = 'baja';
    } else if (nucleos >= 8 && memoria >= 8 && !movil) {
        calidad = 'alta';
    }

    const base = { alta: 1, media: 0.7, baja: 0.45 }[calidad];

    return {
        calidad,
        movil,
        densidad: Math.max(0.3, movil ? base * 0.55 : base),
        fps: calidad === 'baja' ? 30 : calidad === 'media' ? 45 : 60,
        pixelRatio: Math.min(
            dpr,
            calidad === 'alta' ? 2 : calidad === 'media' ? 1.5 : 1,
        ),
    };
}

/** `prefers-reduced-motion` o la clase `.sin-animaciones` en <html>. */
export function movimientoReducido(): boolean {
    return (
        window.matchMedia('(prefers-reduced-motion: reduce)').matches ||
        document.documentElement.classList.contains('sin-animaciones')
    );
}

/** Avisa cuando cambia cualquiera de las dos preferencias. Regresa el «quitar». */
export function observarMovimiento(alCambiar: () => void): () => void {
    const consulta = window.matchMedia('(prefers-reduced-motion: reduce)');
    consulta.addEventListener('change', alCambiar);
    const observador = new MutationObserver(alCambiar);
    observador.observe(document.documentElement, {
        attributes: true,
        attributeFilter: ['class'],
    });

    return () => {
        consulta.removeEventListener('change', alCambiar);
        observador.disconnect();
    };
}

/** ¿Hay WebGL? (sin crear un contexto que quede colgado). */
export function hayWebgl(): boolean {
    try {
        const lienzo = document.createElement('canvas');
        const gl =
            lienzo.getContext('webgl2') ?? lienzo.getContext('webgl');
        gl?.getExtension('WEBGL_lose_context')?.loseContext();

        return gl !== null;
    } catch {
        return false;
    }
}

/**
 * Luminancia del primer fondo opaco detrás de `el`: decide si la escena se
 * dibuja para fondo oscuro (nieve blanca, mezcla aditiva) o claro.
 * Usa un canvas 2D para convertir cualquier color CSS (oklch incluido) a sRGB.
 */
export function tonoDeFondo(el: HTMLElement): 'oscuro' | 'claro' {
    const lienzo = document.createElement('canvas');
    lienzo.width = 1;
    lienzo.height = 1;
    const c2d = lienzo.getContext('2d', { willReadFrequently: true });
    let nodo: HTMLElement | null = el;

    while (nodo && c2d) {
        const fondo = getComputedStyle(nodo).backgroundColor;

        if (fondo && fondo !== 'transparent' && !/rgba\(.*,\s*0\)$/.test(fondo)) {
            c2d.clearRect(0, 0, 1, 1);
            c2d.fillStyle = '#000';
            c2d.fillStyle = fondo;
            c2d.fillRect(0, 0, 1, 1);
            const [r, g, b, a] = c2d.getImageData(0, 0, 1, 1).data;

            if (a > 200) {
                const lum = (0.2126 * r + 0.7152 * g + 0.0722 * b) / 255;

                return lum < 0.5 ? 'oscuro' : 'claro';
            }
        }

        nodo = nodo.parentElement;
    }

    return document.documentElement.classList.contains('dark')
        ? 'oscuro'
        : 'claro';
}
