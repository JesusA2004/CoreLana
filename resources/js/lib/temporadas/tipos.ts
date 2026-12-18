/**
 * Contrato de la decoración de temporada (docs/temporadas.md).
 *
 * El servidor (App\Nucleo\Temporadas\ServicioTemporadas) es la única fuente
 * de verdad de QUÉ temporada aplica: el frontend nunca calcula fechas, solo
 * dibuja la prop compartida `temporada`.
 *
 * Reglas de una escena (escenas/<clave>.ts):
 * - Nunca `import` normal de three o gsap: llegan por `ctx` (solo `import type`).
 *   Así la definición pesa unos KB y, con movimiento reducido, no se descargan.
 * - Colores: nombres de token `--festivo-<nombre>`, nunca hex sueltos.
 * - Todo lo que se agregue a `ctx.escena` se libera en `destruir()`.
 * - Sutileza: el número es el héroe. Opacidades bajas, pocas partículas.
 */
import type { gsap as GsapNamespace } from 'gsap';
import type * as ThreeNamespace from 'three';

export type ClaveTemporada =
    | 'ano_nuevo'
    | 'dia_de_reyes'
    | 'amor_y_amistad'
    | 'dia_de_la_mujer'
    | 'primavera'
    | 'dia_del_nino'
    | 'dia_del_trabajo'
    | 'dia_de_las_madres'
    | 'dia_del_padre'
    | 'verano'
    | 'fiestas_patrias'
    | 'dia_de_muertos'
    | 'dia_del_hombre'
    | 'navidad'
    | 'fin_de_ano';

/** Prop compartida `temporada` (HandleInertiaRequests). */
export interface TemporadaActiva {
    clave: ClaveTemporada;
    nombre: string;
    /** Fechas de negocio `YYYY-MM-DD` (inclusive). */
    desde: string;
    hasta: string;
    /** Vista previa de la sesión (`?temporada=<clave>`; `?temporada=real` la quita). */
    vista_previa: boolean;
}

export type CalidadEscena = 'alta' | 'media' | 'baja';
export type TonoFondo = 'oscuro' | 'claro';

export type Three = typeof ThreeNamespace;
export type Gsap = typeof GsapNamespace;

/** Lo que el motor entrega a `crearEscena`. */
export interface ContextoEscena {
    THREE: Three;
    gsap: Gsap;
    renderer: ThreeNamespace.WebGLRenderer;
    escena: ThreeNamespace.Scene;
    /** Perspectiva calibrada: en z = 0, 1 unidad = 1 px CSS; origen al centro, «y» hacia arriba. */
    camara: ThreeNamespace.PerspectiveCamera;
    /** Tamaño del lienzo en px CSS (se actualiza antes de `redimensionar`). */
    ancho: number;
    alto: number;
    calidad: CalidadEscena;
    movil: boolean;
    /** Multiplicador de cantidad de partículas (0.3–1). */
    densidad: number;
    pixelRatio: number;
    /** Luminancia del fondo detrás del lienzo: elige colores y mezcla. */
    tono: TonoFondo;
    /** `sutil` en el shell de la app (menos y más tenue); `plena` en el panel de marca. */
    intensidad: 'plena' | 'sutil';
    /** Token `--festivo-<nombre>` ya resuelto. */
    color(nombre: string): ThreeNamespace.Color;
    /**
     * Puntero en coordenadas de escena (el motor lo actualiza, pasivo).
     * `fuerza` 0–1 se apaga sola cuando el puntero se va o se queda quieto.
     */
    puntero: { x: number; y: number; fuerza: number };
}

export interface EscenaActiva {
    /** Cada cuadro (s). No crear objetos aquí. */
    actualizar(dt: number, t: number): void;
    redimensionar(ancho: number, alto: number): void;
    /** Evento ocasional (ráfaga de viento, estrella fugaz…); termina solo en ≤ 10 s. */
    evento?(): void;
    intervaloEvento?: [number, number];
    /**
     * Toque sobre un espacio vacío del lienzo (coordenadas de escena). Nunca
     * llega si debajo hay un control de la interfaz (lib/temporadas/toque.ts).
     */
    alTocar?(x: number, y: number): void;
    destruir(): void;
}

/* ───────────── Adorno en SVG (sin three ni gsap) ───────────── */

/**
 * Cordón del adorno:
 * - hilo: cordón fino · cuentas: hilo con perlas · focos: luces cálidas que titilan
 * - papel_picado: banderas de papel con calado real (máscara SVG)
 * - banderines: banderitas triangulares
 */
export type EstiloCordon =
    'hilo' | 'cuentas' | 'focos' | 'papel_picado' | 'banderines';

export interface CordonAdorno {
    estilo: EstiloCordon;
    /** Tokens `--festivo-*` (nombre sin prefijo). El primero es el del cordón. */
    colores: string[];
    /** Arcos en el panel (en el encabezado se ajusta solo). */
    arcos?: number;
    /** Caída máxima del arco en px (panel). */
    comba?: number;
    /** Elementos por arco (focos, cuentas, banderas). */
    porArco?: number;
}

export type FormaColgante =
    | 'esfera'
    | 'estrella'
    | 'copo'
    | 'flor'
    | 'corazon'
    | 'campana'
    | 'rombo'
    | 'luna';

export interface ColganteAdorno {
    forma: FormaColgante;
    /** % del ancho donde se ancla. */
    x: number;
    /** Largo del hilo (px). */
    hilo: number;
    /** Tamaño (px). */
    tam: number;
    color: string;
    color2?: string;
    /** Grados máximos de balanceo (por defecto 5). */
    balanceo?: number;
}

export interface ConfigAdorno {
    cordon: CordonAdorno;
    colgantes: ColganteAdorno[];
    /** Halo detrás del monograma (posición «marca»). */
    marca: {
        brillo: string;
        /** Destellos alrededor del monograma. */
        destellos: string[];
    };
}

export interface DefinicionTemporada {
    clave: ClaveTemporada;
    /** 2–3 tokens para el fondo estático (movimiento reducido o sin WebGL). */
    paleta: string[];
    adorno: ConfigAdorno;
    crearEscena(ctx: ContextoEscena): EscenaActiva | Promise<EscenaActiva>;
}

export function definirTemporada(
    definicion: DefinicionTemporada,
): DefinicionTemporada {
    return definicion;
}
