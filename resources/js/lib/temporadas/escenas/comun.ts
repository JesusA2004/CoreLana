/**
 * Piezas reutilizables de las escenas (docs/temporadas.md). Todo corre en la
 * GPU: `actualizar` solo mueve uniforms, nunca recorre partículas en CPU.
 *
 * - crearLluvia: partículas que caen o suben con profundidad, vaivén, giro y
 *   empuje suave del puntero (nieve, pétalos, confeti, destellos, burbujas).
 * - crearRafaga: estallido único (confeti dorado de Año Nuevo, toques).
 * - crearListones: cintas ondulantes con giro aparente (Fiestas Patrias).
 * - crearHalo: resplandor radial que respira o titila (velas, sol, calidez).
 *
 * Solo `import type` de three: el módulo llega por `ctx.THREE`.
 */
import type * as T from 'three';
import type { ContextoEscena, EscenaActiva } from '@/lib/temporadas/tipos';

export type FormaParticula =
    | 'circulo'
    | 'petalo'
    | 'confeti'
    | 'destello'
    | 'corazon'
    | 'copo'
    | 'burbuja';

const INDICE_FORMA: Record<FormaParticula, number> = {
    circulo: 0,
    petalo: 1,
    confeti: 2,
    destello: 3,
    corazon: 4,
    copo: 5,
    burbuja: 6,
};

export interface Pieza {
    actualizar(dt: number, t: number): void;
    redimensionar(ancho: number, alto: number): void;
    destruir(): void;
}

/** Generador determinista: la misma temporada siempre se ve igual. */
export function azar(semilla: number): () => number {
    let s = semilla >>> 0 || 1;

    return () => {
        s = (Math.imul(s, 1664525) + 1013904223) >>> 0;

        return s / 4294967296;
    };
}

const FRAGMENTO_FORMAS = /* glsl */ `
    varying vec3 vColor;
    varying float vForma;
    varying float vRot;
    varying float vFlip;
    varying float vAlfa;
    uniform float uOpacidad;

    void main() {
        vec2 p = gl_PointCoord * 2.0 - 1.0;
        p.y = -p.y;
        float c = cos(vRot);
        float s = sin(vRot);
        p = mat2(c, -s, s, c) * p;
        float r = length(p);
        float a = 0.0;
        vec3 color = vColor;

        if (vForma < 0.5) {
            // círculo suave (nieve lejana, polvo dorado)
            a = exp(-r * r * 3.2) * (1.0 - smoothstep(0.85, 1.0, r));
        } else if (vForma < 1.5) {
            // pétalo que gira sobre su eje
            vec2 q = vec2(p.x / max(0.3, abs(vFlip)), p.y);
            float d = length(vec2(q.x * 1.7, q.y + 0.08 * q.x * q.x));
            a = 1.0 - smoothstep(0.72, 0.92, d);
            color *= 0.82 + 0.18 * (1.0 - abs(q.x));
        } else if (vForma < 2.5) {
            // confeti rectangular que voltea
            vec2 q = vec2(p.x / max(0.12, abs(vFlip)), p.y);
            a = (1.0 - smoothstep(0.38, 0.48, abs(q.x))) * (1.0 - smoothstep(0.78, 0.9, abs(q.y)));
            color *= 0.7 + 0.3 * abs(vFlip);
        } else if (vForma < 3.5) {
            // destello de cuatro puntas
            float cruz = max(0.0, 1.0 - abs(p.x * p.y) * 22.0 - r * 0.95);
            a = clamp(cruz + exp(-r * r * 16.0) * 0.9, 0.0, 1.0);
        } else if (vForma < 4.5) {
            // corazón (implícita clásica)
            vec2 q = vec2(p.x, p.y * 1.08 + 0.12) * 1.32;
            float f = pow(dot(q, q) - 1.0, 3.0) - q.x * q.x * q.y * q.y * q.y;
            a = 1.0 - smoothstep(-0.04, 0.04, f);
            color *= 0.85 + 0.15 * (1.0 - r);
        } else if (vForma < 5.5) {
            // copo de seis brazos
            float ang = atan(p.y, p.x);
            float brazo = abs(sin(ang * 3.0)) * r;
            a = (1.0 - smoothstep(0.035, 0.11, brazo)) * (1.0 - smoothstep(0.72, 0.95, r));
            a = max(a, exp(-r * r * 22.0));
        } else {
            // burbuja: aro + brillo
            float aro = 1.0 - smoothstep(0.0, 0.1, abs(r - 0.8));
            float brillo = exp(-dot(p - vec2(-0.32, 0.34), p - vec2(-0.32, 0.34)) * 28.0);
            a = max(aro * 0.75, brillo) + 0.05 * (1.0 - step(0.8, r));
        }

        a *= uOpacidad * vAlfa;

        if (a < 0.003) {
            discard;
        }

        gl_FragColor = vec4(color, a);
    }
`;

function atributosColor(ctx: ContextoEscena, colores: string[]): T.Color[] {
    return (colores.length > 0 ? colores : ['blanco']).map((c) => ctx.color(c));
}

/* ───────────────────────── Lluvia ───────────────────────── */

export interface OpcionesLluvia {
    cantidad: number;
    formas: FormaParticula[];
    colores: string[];
    /** Tamaño en px a profundidad media [min, max]. */
    tam: [number, number];
    /** px/s. */
    velocidad: number;
    viento?: number;
    /** Amplitud del vaivén horizontal (px). */
    vaiven?: number;
    sube?: boolean;
    /** rad/s máximo. */
    giro?: number;
    opacidad?: number;
    aditivo?: boolean;
    /** Las partículas cercanas se apartan del puntero. */
    apartar?: boolean;
    semilla?: number;
}

export interface Lluvia extends Pieza {
    /** Ráfaga de viento (px/s extra), se apaga sola. */
    rafaga(fuerza: number): void;
}

export function crearLluvia(ctx: ContextoEscena, o: OpcionesLluvia): Lluvia {
    const { THREE, gsap } = ctx;
    const n = Math.max(1, Math.round(o.cantidad * ctx.densidad));
    const r = azar(o.semilla ?? 7);
    const semillas = new Float32Array(n * 4);
    const tams = new Float32Array(n);
    const colores = new Float32Array(n * 3);
    const formas = new Float32Array(n);
    const paleta = atributosColor(ctx, o.colores);

    for (let i = 0; i < n; i++) {
        semillas.set([r(), r(), r(), r()], i * 4);
        tams[i] = o.tam[0] + r() * (o.tam[1] - o.tam[0]);
        const c = paleta[i % paleta.length];
        colores.set([c.r, c.g, c.b], i * 3);
        formas[i] = INDICE_FORMA[o.formas[i % o.formas.length]];
    }

    const geometria = new THREE.BufferGeometry();
    // La posición real se calcula en el shader; three exige el atributo.
    geometria.setAttribute('position', new THREE.BufferAttribute(new Float32Array(n * 3), 3));
    geometria.setAttribute('aSemilla', new THREE.BufferAttribute(semillas, 4));
    geometria.setAttribute('aTam', new THREE.BufferAttribute(tams, 1));
    geometria.setAttribute('aColor', new THREE.BufferAttribute(colores, 3));
    geometria.setAttribute('aForma', new THREE.BufferAttribute(formas, 1));

    const uniforms = {
        uT: { value: 0 },
        uTam: { value: new THREE.Vector2(ctx.ancho, ctx.alto) },
        uVel: { value: o.velocidad },
        uViento: { value: o.viento ?? 0 },
        uDesvio: { value: 0 },
        uVaiven: { value: o.vaiven ?? 20 },
        uSube: { value: o.sube ? 1 : 0 },
        uGiro: { value: o.giro ?? 0.8 },
        uPx: { value: ctx.pixelRatio },
        uDist: { value: ctx.camara.position.z },
        uPuntero: { value: new THREE.Vector3(0, 0, 0) },
        uOpacidad: { value: 0 },
    };

    const material = new THREE.ShaderMaterial({
        uniforms,
        transparent: true,
        depthWrite: false,
        depthTest: false,
        blending: o.aditivo ? THREE.AdditiveBlending : THREE.NormalBlending,
        vertexShader: /* glsl */ `
            attribute vec4 aSemilla;
            attribute float aTam;
            attribute vec3 aColor;
            attribute float aForma;
            uniform float uT;
            uniform vec2 uTam;
            uniform float uVel;
            uniform float uViento;
            uniform float uDesvio;
            uniform float uVaiven;
            uniform float uSube;
            uniform float uGiro;
            uniform float uPx;
            uniform float uDist;
            uniform vec3 uPuntero;
            varying vec3 vColor;
            varying float vForma;
            varying float vRot;
            varying float vFlip;
            varying float vAlfa;

            void main() {
                float prof = mix(0.55, 1.3, aSemilla.z);
                float margen = 80.0;
                float h = uTam.y + margen * 2.0;
                float w = uTam.x + margen * 2.0;
                float vel = uVel * prof * (0.7 + 0.6 * aSemilla.w);
                float dir = uSube > 0.5 ? 1.0 : -1.0;
                float fase = aSemilla.w * 6.2831853;
                float y = mod(aSemilla.y * h + dir * vel * uT, h) - h * 0.5;
                float x = aSemilla.x * w + (uViento * uT + uDesvio) * prof
                    + sin(uT * (0.35 + aSemilla.w * 0.55) + fase) * uVaiven * prof;
                x = mod(x, w) - w * 0.5;

                vec2 d = vec2(x, y) - uPuntero.xy;
                float dist2 = dot(d, d);
                x += normalize(d + 0.001).x * uPuntero.z * 60.0 * exp(-dist2 / 16200.0) * prof;
                y += normalize(d + 0.001).y * uPuntero.z * 60.0 * exp(-dist2 / 16200.0) * prof;

                float z = (aSemilla.z - 0.5) * 240.0;
                vec4 mv = modelViewMatrix * vec4(x, y, z, 1.0);
                gl_Position = projectionMatrix * mv;
                gl_PointSize = aTam * prof * uPx * (uDist / -mv.z);

                vColor = aColor;
                vForma = aForma;
                vRot = fase + uT * uGiro * (aSemilla.w - 0.5) * 2.0;
                vFlip = cos(uT * (1.4 + aSemilla.w * 2.2) + fase);
                // Más tenue al fondo: profundidad de campo barata.
                vAlfa = mix(0.45, 1.0, aSemilla.z);
            }
        `,
        fragmentShader: FRAGMENTO_FORMAS,
    });

    const puntos = new THREE.Points(geometria, material);
    puntos.frustumCulled = false;
    ctx.escena.add(puntos);

    const estado = { viento: 0 };
    const opacidad = o.opacidad ?? 0.7;
    const entrada = gsap.to(uniforms.uOpacidad, { value: opacidad, duration: 2.4, ease: 'power2.out' });
    let tweenViento: { kill(): unknown } | null = null;

    return {
        actualizar(dt, t) {
            uniforms.uT.value = t;
            uniforms.uDesvio.value += estado.viento * dt;

            if (o.apartar) {
                uniforms.uPuntero.value.set(ctx.puntero.x, ctx.puntero.y, ctx.puntero.fuerza);
            }
        },
        redimensionar(ancho, alto) {
            uniforms.uTam.value.set(ancho, alto);
            uniforms.uDist.value = ctx.camara.position.z;
        },
        rafaga(fuerza) {
            tweenViento?.kill();
            tweenViento = gsap
                .timeline()
                .to(estado, { viento: fuerza, duration: 1.4, ease: 'sine.inOut' })
                .to(estado, { viento: 0, duration: 3.2, ease: 'sine.inOut' });
        },
        destruir() {
            entrada.kill();
            tweenViento?.kill();
            ctx.escena.remove(puntos);
            geometria.dispose();
            material.dispose();
        },
    };
}

/* ───────────────────────── Ráfaga ───────────────────────── */

export interface OpcionesRafaga {
    cantidad: number;
    formas: FormaParticula[];
    colores: string[];
    tam: [number, number];
    /** px/s iniciales [min, max]. */
    velocidad: [number, number];
    /** px/s². */
    gravedad?: number;
    /** s. */
    duracion?: number;
    opacidad?: number;
    aditivo?: boolean;
    /** Ángulo central (rad, 0 = derecha, π/2 = arriba) y apertura total. */
    angulo?: number;
    apertura?: number;
    semilla?: number;
}

export interface Rafaga extends Pieza {
    disparar(x: number, y: number): void;
}

export function crearRafaga(ctx: ContextoEscena, o: OpcionesRafaga): Rafaga {
    const { THREE } = ctx;
    const n = Math.max(8, Math.round(o.cantidad * Math.max(0.5, ctx.densidad)));
    const r = azar(o.semilla ?? 11);
    const dirs = new Float32Array(n * 2);
    const semillas = new Float32Array(n * 4);
    const tams = new Float32Array(n);
    const colores = new Float32Array(n * 3);
    const formas = new Float32Array(n);
    const paleta = atributosColor(ctx, o.colores);
    const centro = o.angulo ?? Math.PI / 2;
    const apertura = o.apertura ?? Math.PI * 2;

    for (let i = 0; i < n; i++) {
        const ang = centro + (r() - 0.5) * apertura;
        const vel = o.velocidad[0] + Math.pow(r(), 0.7) * (o.velocidad[1] - o.velocidad[0]);
        dirs.set([Math.cos(ang) * vel, Math.sin(ang) * vel], i * 2);
        semillas.set([r(), r(), r(), r()], i * 4);
        tams[i] = o.tam[0] + r() * (o.tam[1] - o.tam[0]);
        const c = paleta[i % paleta.length];
        colores.set([c.r, c.g, c.b], i * 3);
        formas[i] = INDICE_FORMA[o.formas[i % o.formas.length]];
    }

    const geometria = new THREE.BufferGeometry();
    geometria.setAttribute('position', new THREE.BufferAttribute(new Float32Array(n * 3), 3));
    geometria.setAttribute('aDir', new THREE.BufferAttribute(dirs, 2));
    geometria.setAttribute('aSemilla', new THREE.BufferAttribute(semillas, 4));
    geometria.setAttribute('aTam', new THREE.BufferAttribute(tams, 1));
    geometria.setAttribute('aColor', new THREE.BufferAttribute(colores, 3));
    geometria.setAttribute('aForma', new THREE.BufferAttribute(formas, 1));

    const uniforms = {
        uT: { value: 0 },
        uT0: { value: -1000 },
        uOrigen: { value: new THREE.Vector2(0, 0) },
        uGravedad: { value: o.gravedad ?? 260 },
        uDur: { value: o.duracion ?? 4.5 },
        uPx: { value: ctx.pixelRatio },
        uDist: { value: ctx.camara.position.z },
        uOpacidad: { value: o.opacidad ?? 0.9 },
    };

    const material = new THREE.ShaderMaterial({
        uniforms,
        transparent: true,
        depthWrite: false,
        depthTest: false,
        blending: o.aditivo ? THREE.AdditiveBlending : THREE.NormalBlending,
        vertexShader: /* glsl */ `
            attribute vec2 aDir;
            attribute vec4 aSemilla;
            attribute float aTam;
            attribute vec3 aColor;
            attribute float aForma;
            uniform float uT;
            uniform float uT0;
            uniform vec2 uOrigen;
            uniform float uGravedad;
            uniform float uDur;
            uniform float uPx;
            uniform float uDist;
            varying vec3 vColor;
            varying float vForma;
            varying float vRot;
            varying float vFlip;
            varying float vAlfa;

            void main() {
                float tau = uT - uT0;
                float vivo = step(0.0, tau) * (1.0 - step(uDur, tau));
                float k = 2.2;
                float fase = aSemilla.w * 6.2831853;
                vec2 pos = uOrigen + aDir * (1.0 - exp(-k * tau)) / k;
                pos.y -= 0.5 * uGravedad * 0.35 * tau * tau;
                pos.x += sin(tau * 3.0 + fase) * 14.0 * min(tau, 1.5);
                float z = (aSemilla.z - 0.5) * 160.0;
                vec4 mv = modelViewMatrix * vec4(pos, z, 1.0);
                gl_Position = projectionMatrix * mv;
                gl_PointSize = aTam * uPx * (uDist / -mv.z) * vivo;
                vColor = aColor;
                vForma = aForma;
                vRot = fase + tau * (aSemilla.y - 0.5) * 8.0;
                vFlip = cos(tau * (3.0 + aSemilla.x * 4.0) + fase);
                vAlfa = vivo * (1.0 - smoothstep(uDur * 0.55, uDur, tau)) * smoothstep(0.0, 0.08, tau);
            }
        `,
        fragmentShader: FRAGMENTO_FORMAS,
    });

    const puntos = new THREE.Points(geometria, material);
    puntos.frustumCulled = false;
    ctx.escena.add(puntos);
    let ahora = 0;

    return {
        actualizar(_dt, t) {
            ahora = t;
            uniforms.uT.value = t;
        },
        redimensionar() {
            uniforms.uDist.value = ctx.camara.position.z;
        },
        disparar(x, y) {
            uniforms.uOrigen.value.set(x, y);
            uniforms.uT0.value = ahora;
        },
        destruir() {
            ctx.escena.remove(puntos);
            geometria.dispose();
            material.dispose();
        },
    };
}

/* ───────────────────────── Listones ───────────────────────── */

export interface OpcionesListones {
    colores: string[];
    /** Ancho de la cinta en px. */
    grosor: number;
    /** Amplitud de la onda en px. */
    amplitud: number;
    opacidad?: number;
    /** Posición vertical de cada cinta (fracción del alto, −0.5 abajo … 0.5 arriba). */
    alturas?: number[];
}

export function crearListones(ctx: ContextoEscena, o: OpcionesListones): Pieza {
    const { THREE, gsap } = ctx;
    const segmentos = ctx.calidad === 'baja' ? 64 : 120;
    const geometria = new THREE.PlaneGeometry(1, 1, segmentos, 1);
    const mallas: T.Mesh[] = [];
    const materiales: T.ShaderMaterial[] = [];
    const alturas = o.alturas ?? o.colores.map((_, i) => 0.28 - i * 0.12);
    const opacidad = o.opacidad ?? 0.55;

    o.colores.forEach((token, i) => {
        const material = new THREE.ShaderMaterial({
            uniforms: {
                uT: { value: 0 },
                uLargo: { value: ctx.ancho * 1.35 },
                uGrosor: { value: o.grosor },
                uAmp: { value: o.amplitud },
                uY: { value: alturas[i] * ctx.alto },
                uFase: { value: i * 1.7 },
                uColor: { value: ctx.color(token) },
                uOpacidad: { value: 0 },
            },
            transparent: true,
            depthWrite: false,
            depthTest: false,
            side: THREE.DoubleSide,
            vertexShader: /* glsl */ `
                uniform float uT;
                uniform float uLargo;
                uniform float uGrosor;
                uniform float uAmp;
                uniform float uY;
                uniform float uFase;
                varying float vU;
                varying float vGiro;

                void main() {
                    float x = position.x * uLargo;
                    float f = 6.2831853 / max(uLargo, 1.0);
                    float onda = sin(x * f * 1.6 + uT * 0.55 + uFase) * uAmp
                        + sin(x * f * 0.7 - uT * 0.33 + uFase * 1.3) * uAmp * 0.45;
                    float giro = cos(x * f * 1.25 + uT * 0.7 + uFase);
                    float y = uY + onda + position.y * uGrosor * (0.25 + 0.75 * abs(giro));
                    vU = position.x + 0.5;
                    vGiro = giro;
                    gl_Position = projectionMatrix * modelViewMatrix * vec4(x, y, 0.0, 1.0);
                }
            `,
            fragmentShader: /* glsl */ `
                uniform vec3 uColor;
                uniform float uOpacidad;
                varying float vU;
                varying float vGiro;

                void main() {
                    float luz = 0.62 + 0.38 * abs(vGiro);
                    float brillo = pow(abs(vGiro), 14.0) * 0.22;
                    float bordes = smoothstep(0.0, 0.14, vU) * (1.0 - smoothstep(0.86, 1.0, vU));
                    gl_FragColor = vec4(uColor * luz + brillo, uOpacidad * bordes);
                }
            `,
        });
        const malla = new THREE.Mesh(geometria, material);
        malla.rotation.z = -0.08 + i * 0.05;
        malla.frustumCulled = false;
        ctx.escena.add(malla);
        mallas.push(malla);
        materiales.push(material);
        gsap.to(material.uniforms.uOpacidad, { value: opacidad, duration: 2.8, delay: i * 0.35, ease: 'power2.out' });
    });

    return {
        actualizar(_dt, t) {
            for (const m of materiales) {
                m.uniforms.uT.value = t;
            }
        },
        redimensionar(ancho, alto) {
            materiales.forEach((m, i) => {
                m.uniforms.uLargo.value = ancho * 1.35;
                m.uniforms.uY.value = alturas[i] * alto;
            });
        },
        destruir() {
            for (const m of mallas) {
                ctx.escena.remove(m);
            }

            for (const m of materiales) {
                gsap.killTweensOf(m.uniforms.uOpacidad);
                m.dispose();
            }

            geometria.dispose();
        },
    };
}

/* ───────────────────────── Halo ───────────────────────── */

export interface OpcionesHalo {
    color: string;
    /** px. */
    radio: number;
    /** Fracción del lienzo (−0.5 … 0.5) desde el centro. */
    x: number;
    y: number;
    opacidad?: number;
    /** respira: pulso lento · titila: llama de vela. */
    modo?: 'respira' | 'titila';
}

export function crearHalo(ctx: ContextoEscena, o: OpcionesHalo): Pieza {
    const { THREE, gsap } = ctx;
    const geometria = new THREE.PlaneGeometry(2, 2);
    const material = new THREE.ShaderMaterial({
        uniforms: {
            uT: { value: 0 },
            uColor: { value: ctx.color(o.color) },
            uOpacidad: { value: 0 },
            uTitila: { value: o.modo === 'titila' ? 1 : 0 },
            uSemilla: { value: o.x * 13.1 + o.y * 7.7 },
        },
        transparent: true,
        depthWrite: false,
        depthTest: false,
        blending: ctx.tono === 'oscuro' ? THREE.AdditiveBlending : THREE.NormalBlending,
        vertexShader: /* glsl */ `
            varying vec2 vP;
            void main() {
                vP = position.xy;
                gl_Position = projectionMatrix * modelViewMatrix * vec4(position, 1.0);
            }
        `,
        fragmentShader: /* glsl */ `
            uniform float uT;
            uniform vec3 uColor;
            uniform float uOpacidad;
            uniform float uTitila;
            uniform float uSemilla;
            varying vec2 vP;
            void main() {
                float r = length(vP);
                float lento = 0.88 + 0.12 * sin(uT * 0.6 + uSemilla);
                float vela = 0.82 + 0.1 * sin(uT * 7.3 + uSemilla) + 0.08 * sin(uT * 12.7 + uSemilla * 2.0);
                float pulso = mix(lento, vela, uTitila);
                float a = exp(-r * r * 4.2) * (1.0 - smoothstep(0.9, 1.0, r)) * pulso;
                gl_FragColor = vec4(uColor, a * uOpacidad);
            }
        `,
    });
    const malla = new THREE.Mesh(geometria, material);
    malla.frustumCulled = false;
    const colocar = (ancho: number, alto: number): void => {
        malla.position.set(o.x * ancho, o.y * alto, -1);
        malla.scale.set(o.radio, o.radio, 1);
    };
    colocar(ctx.ancho, ctx.alto);
    ctx.escena.add(malla);
    const entrada = gsap.to(material.uniforms.uOpacidad, { value: o.opacidad ?? 0.35, duration: 3, ease: 'sine.out' });

    return {
        actualizar(_dt, t) {
            material.uniforms.uT.value = t;
        },
        redimensionar: colocar,
        destruir() {
            entrada.kill();
            ctx.escena.remove(malla);
            geometria.dispose();
            material.dispose();
        },
    };
}

/* ───────────────────────── Composición ───────────────────────── */

export function componer(
    piezas: Pieza[],
    extra: Partial<Pick<EscenaActiva, 'evento' | 'intervaloEvento' | 'alTocar'>> = {},
): EscenaActiva {
    return {
        ...extra,
        actualizar(dt, t) {
            for (const p of piezas) {
                p.actualizar(dt, t);
            }
        },
        redimensionar(ancho, alto) {
            for (const p of piezas) {
                p.redimensionar(ancho, alto);
            }
        },
        destruir() {
            for (const p of piezas) {
                p.destruir();
            }
        },
    };
}

/** Colores según el fondo: sobre claro, los blancos se vuelven escarcha/plata. */
export function segunTono(ctx: ContextoEscena, oscuro: string[], claro: string[]): string[] {
    return ctx.tono === 'oscuro' ? oscuro : claro;
}
