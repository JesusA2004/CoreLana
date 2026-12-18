<script setup lang="ts">
/**
 * Capa ambiental de temporada (docs/temporadas.md): nieve, pétalos, listones…
 *
 * - `alcance="contenedor"` (por defecto): llena su padre, que debe ser
 *   `relative` (p. ej. el panel de marca del acceso).
 * - `alcance="pantalla"`: fija a toda la ventana, debajo de menús y diálogos.
 * - `intensidad="sutil"`: menos partículas y más tenues (shell de la app).
 *
 * three y gsap se descargan aparte (import dinámico de lib/temporadas/motor)
 * y SOLO si hay temporada, la decoración no está oculta, el equipo tiene
 * WebGL y no se pidió reducir movimiento. En esos casos queda un fondo
 * estático con los colores de la temporada. Nunca recibe clics.
 */
import {
    computed,
    onBeforeUnmount,
    onMounted,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import {
    hayWebgl,
    movimientoReducido,
    observarMovimiento,
    perfilEquipo,
    tonoDeFondo,
} from '@/lib/temporadas/calidad';
import { useTemporada } from '@/lib/temporadas/estado';
import type { Motor } from '@/lib/temporadas/motor';

const props = withDefaults(
    defineProps<{
        alcance?: 'contenedor' | 'pantalla';
        intensidad?: 'plena' | 'sutil';
    }>(),
    { alcance: 'contenedor', intensidad: 'plena' },
);

const { temporada, definicion, oculto } = useTemporada();
const anfitrion = useTemplateRef<HTMLElement>('anfitrion');
const reducido = ref(false);
const animada = ref(false);
let quitarObservador: (() => void) | null = null;

const visible = computed(
    () => temporada.value !== null && definicion.value !== null && !oculto.value,
);

/** Fondo estático: dos o tres manchas de luz muy tenues con la paleta de la temporada. */
const fondo = computed(() => {
    const paleta = definicion.value?.paleta ?? [];
    const [a, b, c] = [paleta[0], paleta[1] ?? paleta[0], paleta[2] ?? paleta[0]];

    if (!a) {
        return {};
    }

    return {
        backgroundImage: [
            `radial-gradient(60% 50% at 18% 12%, color-mix(in oklab, var(--festivo-${a}) 26%, transparent), transparent 70%)`,
            `radial-gradient(50% 45% at 88% 84%, color-mix(in oklab, var(--festivo-${b}) 20%, transparent), transparent 70%)`,
            `radial-gradient(40% 35% at 70% 20%, color-mix(in oklab, var(--festivo-${c}) 12%, transparent), transparent 70%)`,
        ].join(','),
    };
});

/* ── Motor ── */
let motor: Motor | null = null;
let claveMotor = '';
let generacion = 0;

function detenerMotor(): void {
    generacion++;
    motor?.destruir();
    motor = null;
    claveMotor = '';
    animada.value = false;
}

async function sincronizarMotor(): Promise<void> {
    const def = definicion.value;
    const host = anfitrion.value;
    const debe = def !== null && host !== null && visible.value && !reducido.value;

    if (!debe) {
        detenerMotor();

        return;
    }

    if (claveMotor === def.clave) {
        return;
    }

    detenerMotor();

    if (!hayWebgl()) {
        return;
    }

    const mia = ++generacion;
    claveMotor = def.clave;

    try {
        const { crearMotor } = await import('@/lib/temporadas/motor');

        if (mia !== generacion) {
            return;
        }

        const creado = await crearMotor(def, {
            anfitrion: host,
            perfil: perfilEquipo(),
            tono: tonoDeFondo(host),
            intensidad: props.intensidad,
            pantalla: props.alcance === 'pantalla',
        });

        if (mia !== generacion) {
            creado?.destruir();

            return;
        }

        motor = creado;
        animada.value = creado !== null;
    } catch (error) {
        // Sin red para el chunk o sin WebGL: queda el fondo estático.
        console.warn('[temporadas] no se pudo iniciar el ambiente', error);
        claveMotor = '';
    }
}

watch([definicion, oculto, reducido, anfitrion], () => void sincronizarMotor());

onMounted(() => {
    reducido.value = movimientoReducido();
    quitarObservador = observarMovimiento(() => {
        reducido.value = movimientoReducido();
    });
    void sincronizarMotor();
});

onBeforeUnmount(() => {
    quitarObservador?.();
    detenerMotor();
});
</script>

<template>
    <div
        v-if="visible && temporada"
        ref="anfitrion"
        class="ambiente-temporada"
        :class="[
            `ambiente-temporada--${props.alcance}`,
            `ambiente-temporada--${props.intensidad}`,
            { 'ambiente-temporada--animada': animada },
        ]"
        :data-temporada="temporada.clave"
        aria-hidden="true"
    >
        <div class="ambiente-temporada__fondo" :style="fondo" />
    </div>
</template>

<style scoped>
.ambiente-temporada {
    position: absolute;
    inset: 0;
    overflow: hidden;
    pointer-events: none;
    user-select: none;
    contain: strict;
    z-index: 0;
}

.ambiente-temporada--pantalla {
    position: fixed;
    /* Encima del contenido, debajo de menús, toasts y diálogos (z-50). */
    z-index: 15;
}

.ambiente-temporada__fondo {
    position: absolute;
    inset: 0;
    opacity: 0;
    animation: ambiente-aparece 1.6s var(--ease-salida, ease-out) 0.1s forwards;
}

.ambiente-temporada--sutil .ambiente-temporada__fondo {
    animation-name: ambiente-aparece-sutil;
}

.ambiente-temporada--pantalla .ambiente-temporada__fondo {
    display: none;
}

.ambiente-temporada :deep(.temporada-lienzo) {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    opacity: 0;
    transition: opacity 1.2s var(--ease-salida, ease-out);
}

.ambiente-temporada :deep(.temporada-lienzo--lista) {
    opacity: 1;
}

.ambiente-temporada--sutil :deep(.temporada-lienzo--lista) {
    opacity: 0.6;
}

@keyframes ambiente-aparece {
    to {
        opacity: 1;
    }
}

@keyframes ambiente-aparece-sutil {
    to {
        opacity: 0.5;
    }
}

@media (prefers-reduced-motion: reduce) {
    .ambiente-temporada__fondo {
        animation: none;
        opacity: 1;
    }
}

@media print {
    .ambiente-temporada {
        display: none !important;
    }
}
</style>
