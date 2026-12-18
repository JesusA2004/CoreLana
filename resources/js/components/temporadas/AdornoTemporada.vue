<script setup lang="ts">
/**
 * Adorno de temporada en SVG (docs/temporadas.md). No descarga three ni gsap.
 *
 * - `posicion="panel"`: cuelga del borde superior de su padre `relative`
 *   (panel de marca del acceso): cordón en combas + colgantes que se mecen.
 * - `posicion="encabezado"`: hilo fino que cuelga bajo el encabezado de la
 *   app (el encabezado debe ser `relative`/`sticky`); ≈ 18 px, sin tapar cifras.
 * - `posicion="marca"`: halo cálido y destellos detrás del monograma; se
 *   coloca dentro del contenedor `relative` del logotipo.
 *
 * Decorativo: pointer-events none, oculto al imprimir; con «reducir
 * movimiento» queda quieto.
 */
import {
    computed,
    onBeforeUnmount,
    onMounted,
    ref,
    useId,
    useTemplateRef,
    watch,
} from 'vue';
import { dibujarAdorno } from '@/lib/temporadas/adorno';
import {
    movimientoReducido,
    observarMovimiento,
} from '@/lib/temporadas/calidad';
import { useTemporada } from '@/lib/temporadas/estado';

const props = withDefaults(
    defineProps<{
        posicion?: 'panel' | 'encabezado' | 'marca';
    }>(),
    { posicion: 'panel' },
);

const { temporada, definicion, oculto } = useTemporada();
const visible = computed(
    () => temporada.value !== null && definicion.value !== null && !oculto.value,
);

const raiz = useTemplateRef<HTMLElement>('raiz');
const lienzo = useTemplateRef<SVGSVGElement>('lienzo');
const reducido = ref(false);
const prefijo = `adorno-${useId().replace(/[^a-zA-Z0-9_-]/g, '')}`;
let ancho = 0;
let quitarObservador: (() => void) | null = null;
let observadorTam: ResizeObserver | null = null;

function redibujar(): void {
    const def = definicion.value;
    const svg = lienzo.value;

    if (!def || !svg || ancho <= 0 || props.posicion === 'marca') {
        return;
    }

    dibujarAdorno(svg, def.adorno, ancho, props.posicion, prefijo);
}

watch(raiz, (el, _anterior, alLimpiar) => {
    if (!el || typeof ResizeObserver === 'undefined') {
        return;
    }

    observadorTam = new ResizeObserver((entradas) => {
        const nuevo = Math.round(entradas[0]?.contentRect.width ?? 0);

        if (nuevo !== ancho) {
            ancho = nuevo;
            redibujar();
        }
    });
    observadorTam.observe(el);
    alLimpiar(() => observadorTam?.disconnect());
});

watch([definicion, lienzo], () => redibujar());

/** Destellos alrededor del monograma (posiciones fijas, colores de la temporada). */
const destellos = computed(() => {
    const colores = definicion.value?.adorno.marca.destellos ?? [];

    if (colores.length === 0) {
        return [];
    }

    return [
        { x: 8, y: 14, tam: 9, retraso: 0 },
        { x: 92, y: 22, tam: 7, retraso: 1.1 },
        { x: 84, y: 88, tam: 10, retraso: 2.3 },
        { x: 14, y: 80, tam: 6, retraso: 0.6 },
        { x: 52, y: 2, tam: 5, retraso: 1.8 },
    ].map((d, i) => ({ ...d, color: `var(--festivo-${colores[i % colores.length]})` }));
});

const brillo = computed(() =>
    definicion.value ? `var(--festivo-${definicion.value.adorno.marca.brillo})` : 'transparent',
);

onMounted(() => {
    reducido.value = movimientoReducido();
    quitarObservador = observarMovimiento(() => {
        reducido.value = movimientoReducido();
    });
});

onBeforeUnmount(() => {
    quitarObservador?.();
    observadorTam?.disconnect();
});
</script>

<template>
    <div
        v-if="visible && temporada && props.posicion === 'marca'"
        class="adorno-marca"
        :class="{ 'adorno-temporada--quieto': reducido }"
        :style="{ '--brillo': brillo }"
        :data-temporada="temporada.clave"
        aria-hidden="true"
    >
        <span class="adorno-marca__halo" />
        <svg
            v-for="(d, i) in destellos"
            :key="i"
            class="adorno-marca__destello"
            viewBox="-10 -10 20 20"
            :style="{
                left: `${d.x}%`,
                top: `${d.y}%`,
                width: `${d.tam}px`,
                height: `${d.tam}px`,
                color: d.color,
                animationDelay: `${d.retraso}s`,
            }"
        >
            <path
                d="M0 -10 C1 -2 2 -1 10 0 C2 1 1 2 0 10 C-1 2 -2 1 -10 0 C-2 -1 -1 -2 0 -10 Z"
                fill="currentColor"
            />
        </svg>
    </div>
    <div
        v-else-if="visible && temporada"
        ref="raiz"
        class="adorno-temporada"
        :class="[
            `adorno-temporada--${props.posicion}`,
            { 'adorno-temporada--quieto': reducido },
        ]"
        :data-temporada="temporada.clave"
        aria-hidden="true"
    >
        <svg ref="lienzo" class="adorno-temporada__svg" focusable="false" />
    </div>
</template>

<style scoped>
.adorno-temporada {
    position: absolute;
    left: 0;
    right: 0;
    pointer-events: none;
    user-select: none;
    filter: drop-shadow(0 2px 3px rgb(0 0 0 / 0.16));
    animation: adorno-entra 900ms var(--ease-salida, ease-out) both;
}

.adorno-temporada--panel {
    top: 0;
    z-index: 2;
}

.adorno-temporada--encabezado {
    top: calc(100% - 1px);
    z-index: 1;
    filter: drop-shadow(0 1px 1px rgb(0 0 0 / 0.12));
}

.adorno-temporada__svg {
    display: block;
    overflow: visible;
}

/* Colgantes: balanceo pendular desde su punto de anclaje. */
.adorno-temporada :deep(.adorno-colgante) {
    transform-box: view-box;
    animation: adorno-mece var(--dur, 4.5s) ease-in-out var(--retraso, 0s) infinite alternate;
}

.adorno-temporada :deep(.adorno-bandera__tela) {
    transform-box: fill-box;
    transform-origin: 50% 0;
    animation: adorno-ondea var(--dur, 4s) ease-in-out var(--retraso, 0s) infinite alternate;
}

.adorno-temporada :deep(.adorno-foco) {
    animation: adorno-titila var(--dur, 2.4s) ease-in-out var(--retraso, 0s) infinite alternate;
}

.adorno-temporada :deep(.adorno-destello) {
    animation: adorno-brilla 3.2s ease-in-out infinite alternate;
}

@keyframes adorno-entra {
    from {
        opacity: 0;
        transform: translateY(-6px);
    }
    to {
        opacity: 1;
        transform: none;
    }
}

@keyframes adorno-mece {
    from {
        transform: rotate(calc(var(--balanceo, 5deg) * -1));
    }
    to {
        transform: rotate(var(--balanceo, 5deg));
    }
}

@keyframes adorno-ondea {
    from {
        transform: skewX(-4deg) scaleY(0.97);
    }
    to {
        transform: skewX(4deg) scaleY(1);
    }
}

@keyframes adorno-titila {
    from {
        opacity: 0.55;
    }
    to {
        opacity: 1;
    }
}

@keyframes adorno-brilla {
    from {
        filter: brightness(0.92);
    }
    to {
        filter: brightness(1.18);
    }
}

/* ── Monograma ── */
.adorno-marca {
    position: absolute;
    inset: -40%;
    pointer-events: none;
    z-index: -1;
}

.adorno-marca__halo {
    position: absolute;
    inset: 0;
    border-radius: 9999px;
    background: radial-gradient(
        closest-side,
        color-mix(in oklab, var(--brillo) 42%, transparent),
        color-mix(in oklab, var(--brillo) 12%, transparent) 55%,
        transparent 100%
    );
    animation: marca-respira 5.5s ease-in-out infinite alternate;
}

.adorno-marca__destello {
    position: absolute;
    translate: -50% -50%;
    opacity: 0;
    animation: marca-destello 3.6s ease-in-out infinite;
}

@keyframes marca-respira {
    from {
        opacity: 0.7;
        scale: 0.94;
    }
    to {
        opacity: 1;
        scale: 1.04;
    }
}

@keyframes marca-destello {
    0%,
    100% {
        opacity: 0;
        scale: 0.4;
        rotate: 0deg;
    }
    45% {
        opacity: 0.95;
        scale: 1;
        rotate: 45deg;
    }
}

/* Movimiento reducido: decoración estática. */
.adorno-temporada--quieto,
.adorno-temporada--quieto :deep(*),
.adorno-temporada--quieto .adorno-marca__halo {
    animation: none !important;
}

.adorno-marca.adorno-temporada--quieto .adorno-marca__destello {
    animation: none;
    opacity: 0.8;
}

@media (prefers-reduced-motion: reduce) {
    .adorno-temporada,
    .adorno-temporada :deep(*),
    .adorno-marca__halo {
        animation: none !important;
    }

    .adorno-marca__destello {
        animation: none;
        opacity: 0.8;
    }
}

@media print {
    .adorno-temporada,
    .adorno-marca {
        display: none !important;
    }
}
</style>
