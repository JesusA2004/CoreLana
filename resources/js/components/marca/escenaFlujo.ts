/**
 * Escena "curvas de nivel del flujo": un campo de isolíneas (como un mapa topográfico del dinero)
 * deformado con ruido fbm; un destello recorre las curvas como pagos que fluyen y el puntero
 * curva suavemente el campo. WebGL2 con `ogl` (cargado bajo demanda). Con movimiento reducido
 * se dibuja un solo cuadro estático.
 */
import type { Mesh, Renderer } from 'ogl';

const VERTICE = /* glsl */ `#version 300 es
in vec2 position;
void main() { gl_Position = vec4(position, 0.0, 1.0); }
`;

const FRAGMENTO = /* glsl */ `#version 300 es
precision highp float;
uniform float uTiempo;
uniform vec2 uRes;
uniform vec2 uPuntero;
uniform float uIntensidad;
out vec4 salida;

vec2 hash(vec2 p) {
    p = vec2(dot(p, vec2(127.1, 311.7)), dot(p, vec2(269.5, 183.3)));
    return -1.0 + 2.0 * fract(sin(p) * 43758.5453123);
}

float ruido(vec2 p) {
    vec2 i = floor(p);
    vec2 f = fract(p);
    vec2 u = f * f * (3.0 - 2.0 * f);
    return mix(mix(dot(hash(i), f), dot(hash(i + vec2(1.0, 0.0)), f - vec2(1.0, 0.0)), u.x),
               mix(dot(hash(i + vec2(0.0, 1.0)), f - vec2(0.0, 1.0)), dot(hash(i + vec2(1.0, 1.0)), f - vec2(1.0, 1.0)), u.x), u.y);
}

float fbm(vec2 p) {
    float v = 0.0;
    float a = 0.5;
    mat2 m = mat2(1.6, 1.2, -1.2, 1.6);
    for (int i = 0; i < 5; i++) { v += a * ruido(p); p = m * p; a *= 0.5; }
    return v;
}

void main() {
    vec2 p = (gl_FragCoord.xy - 0.5 * uRes) / uRes.y;
    vec2 puntero = (uPuntero - 0.5) * vec2(uRes.x / uRes.y, 1.0);
    float d = length(p - puntero);
    float t = uTiempo * 0.035;

    vec2 q = vec2(fbm(p * 1.25 + vec2(0.0, t)), fbm(p * 1.25 + vec2(5.2, 1.3 - t)));
    vec2 deformado = p + puntero * 0.035 + 0.6 * q + 0.18 * (puntero - p) * exp(-d * 2.2);
    float h = fbm(deformado * 1.55 + t * 0.5);

    float n = h * 15.0;
    float f = fract(n);
    float w = fwidth(n);
    float linea = 1.0 - smoothstep(0.0, w * 1.35, min(f, 1.0 - f));
    float nm = n / 5.0;
    float fm = fract(nm);
    float mayor = 1.0 - smoothstep(0.0, fwidth(nm) * 1.6, min(fm, 1.0 - fm));

    float destello = pow(0.5 + 0.5 * sin(n * 0.85 - uTiempo * 0.7 + p.x * 2.4), 10.0);

    vec3 hondo = vec3(0.012, 0.067, 0.078);
    vec3 petroleo = vec3(0.035, 0.172, 0.188);
    vec3 base = mix(hondo, petroleo, smoothstep(-0.7, 0.9, p.y + 0.35 * h + 0.25 * p.x));
    vec3 teal = vec3(0.494, 0.945, 0.863);
    float vineta = smoothstep(1.45, 0.15, length(p * vec2(0.78, 1.0)));

    // Capa de fondo: curvas más anchas y tenues con paralaje inverso (profundidad).
    vec2 pf = p * 0.62 - puntero * 0.05;
    float h2 = fbm(pf * 1.1 + vec2(t * 0.35 + 9.0, -t * 0.25));
    float n2 = h2 * 9.0;
    float f2 = fract(n2);
    float linea2 = 1.0 - smoothstep(0.0, fwidth(n2) * 2.2, min(f2, 1.0 - f2));
    float niebla = smoothstep(0.2, 0.9, h2);

    vec3 c = base;
    c += petroleo * 0.55 * niebla;
    c += teal * linea2 * 0.045 * vineta * uIntensidad;
    c += teal * linea * (0.07 + 0.5 * destello) * vineta * uIntensidad;
    c += teal * mayor * 0.05 * vineta;
    c += teal * 0.07 * exp(-d * 3.2) * vineta;
    salida = vec4(c, 1.0);
}
`;

export type EscenaFlujo = { destruir: () => void };

export async function montarEscenaFlujo(
    lienzo: HTMLCanvasElement,
    opciones: { reducido: boolean },
): Promise<EscenaFlujo | null> {
    const { Renderer, Program, Mesh, Triangle } = await import('ogl');

    let renderer: Renderer;

    try {
        renderer = new Renderer({ canvas: lienzo, webgl: 2, dpr: Math.min(window.devicePixelRatio || 1, 1.5), alpha: false });
    } catch {
        return null;
    }

    const gl = renderer.gl;

    if (!(gl instanceof WebGL2RenderingContext)) {
        return null;
    }

    const programa = new Program(gl, {
        vertex: VERTICE,
        fragment: FRAGMENTO,
        uniforms: {
            uTiempo: { value: 12 },
            uRes: { value: [1, 1] },
            uPuntero: { value: [0.62, 0.55] },
            uIntensidad: { value: opciones.reducido ? 1 : 0 },
        },
    });
    const malla: Mesh = new Mesh(gl, { geometry: new Triangle(gl), program: programa });

    const puntero = { x: 0.62, y: 0.55, ox: 0.62, oy: 0.55 };
    let cuadro = 0;
    let vivo = true;
    const inicio = performance.now();

    function redimensionar(): void {
        const caja = (lienzo.parentElement ?? lienzo).getBoundingClientRect();
        renderer.setSize(Math.max(1, caja.width), Math.max(1, caja.height));
        programa.uniforms.uRes.value = [gl.drawingBufferWidth, gl.drawingBufferHeight];
        // Cambiar el tamaño limpia el lienzo: se vuelve a pintar en el mismo cuadro (sin parpadeo negro).
        renderer.render({ scene: malla });
    }

    function alMover(e: PointerEvent): void {
        const caja = lienzo.getBoundingClientRect();
        puntero.ox = (e.clientX - caja.left) / caja.width;
        puntero.oy = 1 - (e.clientY - caja.top) / caja.height;
    }

    function animar(ahora: number): void {
        if (!vivo) {
            return;
        }

        const s = (ahora - inicio) / 1000;
        puntero.x += (puntero.ox - puntero.x) * 0.045;
        puntero.y += (puntero.oy - puntero.y) * 0.045;
        programa.uniforms.uTiempo.value = 12 + s;
        programa.uniforms.uPuntero.value = [puntero.x, puntero.y];
        // Entrada: las curvas "se encienden" en 1.6 s.
        programa.uniforms.uIntensidad.value = Math.min(1, s / 1.6);
        renderer.render({ scene: malla });
        cuadro = requestAnimationFrame(animar);
    }

    function alVisibilidad(): void {
        if (opciones.reducido) {
            return;
        }

        cancelAnimationFrame(cuadro);

        if (document.visibilityState === 'visible') {
            cuadro = requestAnimationFrame(animar);
        }
    }

    const observador = new ResizeObserver(redimensionar);
    observador.observe(lienzo.parentElement ?? lienzo);
    redimensionar();

    if (opciones.reducido) {
        renderer.render({ scene: malla });
    } else {
        window.addEventListener('pointermove', alMover, { passive: true });
        document.addEventListener('visibilitychange', alVisibilidad);
        cuadro = requestAnimationFrame(animar);
    }

    return {
        destruir: () => {
            vivo = false;
            cancelAnimationFrame(cuadro);
            observador.disconnect();
            window.removeEventListener('pointermove', alMover);
            document.removeEventListener('visibilitychange', alVisibilidad);
            gl.getExtension('WEBGL_lose_context')?.loseContext();
        },
    };
}
