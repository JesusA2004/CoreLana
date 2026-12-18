/**
 * Motor de la capa ambiental de temporada (docs/temporadas.md).
 *
 * Se importa SOLO con import dinámico desde AmbienteTemporada.vue: three y
 * gsap viajan en chunks diferidos y nunca entran al bundle principal.
 *
 * - Un <canvas> WebGL dentro del anfitrión (absoluto, pointer-events: none).
 * - Tope de FPS según el equipo; se detiene con la pestaña oculta y cuando el
 *   anfitrión sale de la vista (IntersectionObserver).
 * - El puntero se observa en window (pasivo): las escenas pueden apartar
 *   partículas o reaccionar a un toque en espacio vacío, nunca a un control.
 */
import { gsap } from 'gsap';
import * as THREE from 'three';
import type { PerfilEquipo } from '@/lib/temporadas/calidad';
import type {
    ContextoEscena,
    DefinicionTemporada,
    EscenaActiva,
    TonoFondo,
} from '@/lib/temporadas/tipos';
import { hayControlEn, seleccionandoTexto } from '@/lib/temporadas/toque';

export interface Motor {
    destruir(): void;
    /** Lanza el evento ocasional ya (pruebas: `corelana:temporada-evento`). */
    dispararEvento(): void;
}

export interface OpcionesMotor {
    anfitrion: HTMLElement;
    perfil: PerfilEquipo;
    tono: TonoFondo;
    intensidad: 'plena' | 'sutil';
    /** El anfitrión cubre la ventana (fixed): el puntero se mide contra ella. */
    pantalla: boolean;
}

const FOV = 40;

function distanciaCamara(alto: number): number {
    return alto / 2 / Math.tan(THREE.MathUtils.degToRad(FOV / 2));
}

function leerToken(nombre: string): string {
    const valor = getComputedStyle(document.documentElement)
        .getPropertyValue(`--festivo-${nombre}`)
        .trim();

    return valor !== '' ? valor : '#ffffff';
}

/** Convierte cualquier color CSS (oklch incluido) a #rrggbb con un canvas 2D. */
function aHex(css: string): string {
    const lienzo = document.createElement('canvas');
    lienzo.width = 1;
    lienzo.height = 1;
    const c2d = lienzo.getContext('2d', { willReadFrequently: true });

    if (!c2d) {
        return '#ffffff';
    }

    c2d.fillStyle = '#ffffff';
    c2d.fillStyle = css;
    c2d.fillRect(0, 0, 1, 1);
    const [r, g, b] = c2d.getImageData(0, 0, 1, 1).data;

    return `#${[r, g, b].map((v) => v.toString(16).padStart(2, '0')).join('')}`;
}

export async function crearMotor(
    definicion: DefinicionTemporada,
    opciones: OpcionesMotor,
): Promise<Motor | null> {
    const { anfitrion, perfil } = opciones;
    const canvas = document.createElement('canvas');
    canvas.className = 'temporada-lienzo';
    canvas.setAttribute('aria-hidden', 'true');

    let renderer: THREE.WebGLRenderer;

    try {
        renderer = new THREE.WebGLRenderer({
            canvas,
            alpha: true,
            antialias: false,
            powerPreference: 'low-power',
            premultipliedAlpha: true,
        });
    } catch {
        // Sin WebGL: queda el fondo estático y el adorno.
        return null;
    }

    anfitrion.appendChild(canvas);

    const medir = (): [number, number] => {
        const r = anfitrion.getBoundingClientRect();

        return [Math.max(1, Math.round(r.width)), Math.max(1, Math.round(r.height))];
    };

    let [ancho, alto] = medir();
    renderer.setPixelRatio(perfil.pixelRatio);
    renderer.setSize(ancho, alto, false);
    renderer.setClearColor(0x000000, 0);
    renderer.outputColorSpace = THREE.SRGBColorSpace;

    const escena = new THREE.Scene();
    const camara = new THREE.PerspectiveCamera(FOV, ancho / alto, 1, distanciaCamara(alto) * 4);
    camara.position.set(0, 0, distanciaCamara(alto));

    const cacheColores = new Map<string, string>();
    const ctx: ContextoEscena = {
        THREE,
        gsap,
        renderer,
        escena,
        camara,
        ancho,
        alto,
        calidad: perfil.calidad,
        movil: perfil.movil,
        densidad: perfil.densidad * (opciones.intensidad === 'sutil' ? 0.45 : 1),
        pixelRatio: perfil.pixelRatio,
        tono: opciones.tono,
        intensidad: opciones.intensidad,
        puntero: { x: 0, y: 0, fuerza: 0 },
        color(nombre) {
            let hex = cacheColores.get(nombre);

            if (!hex) {
                hex = aHex(leerToken(nombre));
                cacheColores.set(nombre, hex);
            }

            return new THREE.Color(hex);
        },
    };

    let activa: EscenaActiva;

    try {
        activa = await definicion.crearEscena(ctx);
    } catch (error) {
        console.warn('[temporadas] la escena no pudo iniciar', error);
        renderer.dispose();
        canvas.remove();

        return null;
    }

    /* ── Ciclo de cuadros ── */
    const intervaloMin = 1000 / perfil.fps - 1;
    let cuadro = 0;
    let ultimo = 0;
    let tiempo = 0;
    let destruido = false;
    let enVista = true;
    let ultimoMovimiento = 0;

    function pintar(ahora: number): void {
        cuadro = requestAnimationFrame(pintar);

        if (ultimo === 0) {
            ultimo = ahora;

            return;
        }

        const transcurrido = ahora - ultimo;

        if (transcurrido < intervaloMin) {
            return;
        }

        ultimo = ahora;
        // Tope: tras un tirón largo la escena no «salta».
        const dt = Math.min(transcurrido / 1000, 0.1);
        tiempo += dt;

        // El empuje del puntero se apaga solo si deja de moverse.
        if (ahora - ultimoMovimiento > 600) {
            ctx.puntero.fuerza = Math.max(0, ctx.puntero.fuerza - dt * 1.5);
        }

        activa.actualizar(dt, tiempo);
        renderer.render(escena, camara);
    }

    function arrancar(): void {
        if (cuadro === 0 && !destruido && enVista && !document.hidden) {
            ultimo = 0;
            cuadro = requestAnimationFrame(pintar);
        }
    }

    function parar(): void {
        cancelAnimationFrame(cuadro);
        cuadro = 0;
    }

    /* ── Eventos ocasionales ── */
    let temporizadorEvento: number | undefined;

    function lanzarEvento(): void {
        try {
            activa.evento?.();
        } catch (error) {
            console.warn('[temporadas] falló el evento', error);
        }
    }

    function programarEvento(primero = false): void {
        if (!activa.evento || destruido) {
            return;
        }

        const [min, max] = activa.intervaloEvento ?? [60, 120];
        const segundos = primero ? 6 + Math.random() * 6 : min + Math.random() * (max - min);
        window.clearTimeout(temporizadorEvento);
        temporizadorEvento = window.setTimeout(() => {
            if (!document.hidden && enVista) {
                lanzarEvento();
            }

            programarEvento();
        }, segundos * 1000);
    }

    /* ── Puntero (pasivo, nunca bloquea) ── */
    function aEscena(clienteX: number, clienteY: number): [number, number] | null {
        const r = anfitrion.getBoundingClientRect();
        const x = clienteX - r.left;
        const y = clienteY - r.top;

        if (x < 0 || y < 0 || x > r.width || y > r.height) {
            return null;
        }

        return [x - r.width / 2, r.height / 2 - y];
    }

    function alMoverPuntero(e: PointerEvent): void {
        if (e.pointerType === 'touch') {
            return;
        }

        const p = aEscena(e.clientX, e.clientY);

        if (!p) {
            return;
        }

        ctx.puntero.x = p[0];
        ctx.puntero.y = p[1];
        ctx.puntero.fuerza = Math.min(1, ctx.puntero.fuerza + 0.25);
        ultimoMovimiento = performance.now();
    }

    function alTocar(e: MouseEvent): void {
        if (!activa.alTocar || e.button !== 0 || seleccionandoTexto() || hayControlEn(e.clientX, e.clientY)) {
            return;
        }

        const p = aEscena(e.clientX, e.clientY);

        if (p) {
            activa.alTocar(p[0], p[1]);
        }
    }

    /* ── Tamaño y visibilidad ── */
    let temporizadorTam: number | undefined;

    function alRedimensionar(): void {
        window.clearTimeout(temporizadorTam);
        temporizadorTam = window.setTimeout(() => {
            const [nuevoAncho, nuevoAlto] = medir();

            if (nuevoAncho === ancho && nuevoAlto === alto) {
                return;
            }

            ancho = nuevoAncho;
            alto = nuevoAlto;
            renderer.setSize(ancho, alto, false);
            camara.aspect = ancho / alto;
            camara.position.z = distanciaCamara(alto);
            camara.far = camara.position.z * 4;
            camara.updateProjectionMatrix();
            ctx.ancho = ancho;
            ctx.alto = alto;
            activa.redimensionar(ancho, alto);
        }, 120);
    }

    function alCambiarVisibilidad(): void {
        if (document.hidden) {
            parar();
        } else {
            arrancar();
        }
    }

    const observadorTam = new ResizeObserver(alRedimensionar);
    observadorTam.observe(anfitrion);

    const observadorVista = new IntersectionObserver((entradas) => {
        enVista = entradas.some((e) => e.isIntersecting);

        if (enVista) {
            arrancar();
        } else {
            parar();
        }
    });
    observadorVista.observe(anfitrion);

    const alPedirEvento = (): void => lanzarEvento();
    const alPerderContexto = (e: Event): void => {
        e.preventDefault();
        parar();
    };

    document.addEventListener('visibilitychange', alCambiarVisibilidad);
    window.addEventListener('pointermove', alMoverPuntero, { passive: true });
    window.addEventListener('click', alTocar, { passive: true });
    window.addEventListener('corelana:temporada-evento', alPedirEvento);
    canvas.addEventListener('webglcontextlost', alPerderContexto);

    requestAnimationFrame(() => canvas.classList.add('temporada-lienzo--lista'));
    arrancar();
    programarEvento(true);

    return {
        dispararEvento: lanzarEvento,
        destruir() {
            destruido = true;
            parar();
            window.clearTimeout(temporizadorEvento);
            window.clearTimeout(temporizadorTam);
            observadorTam.disconnect();
            observadorVista.disconnect();
            document.removeEventListener('visibilitychange', alCambiarVisibilidad);
            window.removeEventListener('pointermove', alMoverPuntero);
            window.removeEventListener('click', alTocar);
            window.removeEventListener('corelana:temporada-evento', alPedirEvento);
            canvas.removeEventListener('webglcontextlost', alPerderContexto);

            try {
                activa.destruir();
            } catch {
                // Que una escena mal hecha no deje el lienzo colgado.
            }

            renderer.dispose();
            renderer.forceContextLoss();
            canvas.classList.remove('temporada-lienzo--lista');
            window.setTimeout(() => canvas.remove(), 500);
        },
    };
}
