<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { useMediaQuery } from '@vueuse/core';
import { motion, MotionConfig } from 'motion-v';
import { computed, ref, watch } from 'vue';
import EscenaFlujo from '@/components/marca/EscenaFlujo.vue';
import LibroCifras from '@/components/marca/LibroCifras.vue';
import MarcaCoreLana from '@/components/marca/MarcaCoreLana.vue';
import AdornoTemporada from '@/components/temporadas/AdornoTemporada.vue';
import AmbienteTemporada from '@/components/temporadas/AmbienteTemporada.vue';
import { estadoAcceso } from '@/composables/useAcceso';
import { useVariablesPuntero } from '@/composables/useVariablesPuntero';

/**
 * Layout de acceso persistente (no se desmonta entre Iniciar sesión / Recuperar / Restablecer /
 * Confirmar). Pantalla dividida: un panel de marca con la escena animada y un panel con el
 * formulario. Cada vista declara de qué lado va el panel; al cambiar de vista el panel se
 * DESLIZA al otro lado (con leve escala y desenfoque a medio vuelo) y los campos entran
 * escalonados cuando aterriza. En móvil el panel es una banda superior y el cambio es vertical.
 * Al entrar a la app el panel se expande a pantalla completa antes de navegar (estadoAcceso).
 * Con movimiento reducido, Motion omite las transformaciones.
 */
const props = withDefaults(
    defineProps<{
        title?: string;
        description?: string;
        lado?: 'izquierda' | 'derecha';
        titular?: string;
    }>(),
    { title: '', description: '', lado: 'izquierda', titular: 'Cada peso, en su lugar.' },
);

const pagina = usePage();
const escritorio = useMediaQuery('(min-width: 768px)');
const esLocal = computed(() => pagina.props.ambiente === 'local');
const raiz = ref<HTMLElement | null>(null);
useVariablesPuntero(raiz);

/** Número de viaje: sube con cada cambio de lado para re-disparar los keyframes. */
const viajes = ref(0);
const primerLado = props.lado;
watch(
    () => props.lado,
    () => viajes.value++,
);

const panelDerecha = computed(() => props.lado === 'derecha');
const DURACION = 0.85;
const transicion = { duration: DURACION, ease: [0.76, 0, 0.24, 1] as [number, number, number, number] };

const animacionPanel = computed(() => {
    const viaje = viajes.value;

    if (estadoAcceso.saliendo) {
        return escritorio.value
            ? { x: '0%', width: '100%', scale: 1, filter: 'blur(0px)', borderRadius: '0px' }
            : { height: '100svh', y: 0, opacity: 1 };
    }

    if (!escritorio.value) {
        return viaje === 0 ? { x: '0%', y: 0 } : { x: '0%', y: [0, -24, 0], opacity: [1, 0.55, 1] };
    }

    const x = panelDerecha.value ? '100%' : '0%';

    return viaje === 0
        ? { x }
        : { x, scale: [1, 0.955, 1], filter: ['blur(0px)', 'blur(3px)', 'blur(0px)'], borderRadius: ['0px', '28px', '0px'] };
});

const animacionFormulario = computed(() => ({
    x: escritorio.value ? (panelDerecha.value ? '0%' : '100%') : '0%',
    opacity: estadoAcceso.saliendo ? 0 : 1,
}));
const transicionPanel = computed(() => (estadoAcceso.saliendo ? { duration: 0.7, ease: [0.83, 0, 0.17, 1] as [number, number, number, number] } : transicion));
const inicialPanel = { x: primerLado === 'derecha' ? '100%' : '0%' };
const inicialFormulario = { x: primerLado === 'derecha' ? '0%' : '100%' };
const retrasoEntrada = computed(() => (viajes.value === 0 ? 0.25 : DURACION * 0.7));
</script>

<template>
    <MotionConfig reduced-motion="user">
        <div ref="raiz" class="acceso relative min-h-svh overflow-hidden bg-(--acceso-fondo) text-(--acceso-texto)">
            <motion.aside
                class="panel relative z-10 h-56 overflow-hidden text-white md:absolute md:inset-y-0 md:left-0 md:h-auto md:w-1/2"
                :initial="escritorio ? inicialPanel : { x: '0%' }"
                :animate="animacionPanel"
                :transition="transicionPanel"
            >
                <EscenaFlujo />
                <AmbienteTemporada />
                <AdornoTemporada posicion="panel" />
                <div class="relative flex h-full flex-col justify-between p-6 md:p-12">
                    <div class="relative isolate self-start">
                        <MarcaCoreLana animada :tamano="40" class="text-white" />
                        <AdornoTemporada posicion="marca" />
                    </div>
                    <div class="flex items-end justify-between gap-8">
                        <Transition name="titular" mode="out-in">
                            <h2 :key="titular" class="titular max-w-md text-balance">{{ titular }}</h2>
                        </Transition>
                        <LibroCifras class="hidden shrink-0 lg:inline-flex" />
                    </div>
                </div>
            </motion.aside>

            <motion.main
                class="relative flex min-h-[calc(100svh-14rem)] items-center justify-center px-6 py-10 md:absolute md:inset-y-0 md:left-0 md:min-h-svh md:w-1/2 md:px-12"
                :initial="escritorio ? inicialFormulario : { x: '0%' }"
                :animate="animacionFormulario"
                :transition="transicion"
            >
                <div class="w-full max-w-[400px]">
                    <Transition name="vista" mode="out-in">
                        <div :key="String(pagina.component)" class="escalonado" :style="{ '--retraso': `${retrasoEntrada}s` }">
                            <header class="mb-8">
                                <h1 class="text-[28px] leading-tight font-semibold tracking-[-0.02em]">{{ title }}</h1>
                                <p v-if="description" class="mt-2 text-[15px] leading-relaxed text-(--acceso-tenue)">
                                    {{ description }}
                                </p>
                            </header>
                            <slot />
                        </div>
                    </Transition>
                </div>
                <span
                    v-if="esLocal"
                    class="absolute right-5 bottom-4 flex items-center gap-1.5 text-[11px] text-(--acceso-tenue)/80"
                    title="Ambiente local"
                >
                    <span class="size-1.5 rounded-full bg-(--acceso-aviso)" aria-hidden="true" />Local
                </span>
            </motion.main>
        </div>
    </MotionConfig>
</template>

<style scoped>
.acceso {
    --acceso-fondo: oklch(0.985 0.004 195);
    --acceso-texto: oklch(0.22 0.025 210);
    --acceso-tenue: oklch(0.48 0.02 210);
    --acceso-campo: oklch(1 0 0);
    --acceso-campo-foco: oklch(1 0 0);
    --acceso-borde: oklch(0.86 0.01 200);
    --acceso-borde-fuerte: oklch(0.7 0.015 205);
    --acceso-acento: oklch(0.5 0.09 188);
    --acceso-boton: oklch(0.3 0.045 205);
    --acceso-boton-texto: oklch(0.97 0.02 180);
    --acceso-exito: oklch(0.5 0.13 150);
    --acceso-error: oklch(0.53 0.19 25);
    --acceso-aviso: oklch(0.52 0.12 70);
}
:global(.dark) .acceso {
    --acceso-fondo: oklch(0.16 0.022 208);
    --acceso-texto: oklch(0.95 0.008 195);
    --acceso-tenue: oklch(0.72 0.018 200);
    --acceso-campo: oklch(0.2 0.024 206);
    --acceso-campo-foco: oklch(0.22 0.026 205);
    --acceso-borde: oklch(0.32 0.022 205);
    --acceso-borde-fuerte: oklch(0.45 0.025 200);
    --acceso-acento: oklch(0.86 0.11 180);
    --acceso-boton: oklch(0.86 0.11 180);
    --acceso-boton-texto: oklch(0.2 0.04 205);
    --acceso-exito: oklch(0.8 0.15 152);
    --acceso-error: oklch(0.74 0.15 22);
    --acceso-aviso: oklch(0.83 0.14 80);
}
.panel {
    will-change: transform;
    z-index: 20;
    box-shadow: 0 0 80px -20px oklch(0.15 0.03 205 / 0.6);
}
.titular {
    font-size: clamp(30px, 3.6vw, 52px);
    line-height: 1.04;
    font-weight: 600;
    letter-spacing: -0.035em;
}
@media (max-width: 767px) {
    .titular {
        font-size: 26px;
    }
}
.titular-enter-active {
    transition:
        opacity 420ms var(--ease-salida) 380ms,
        transform 520ms var(--ease-salida) 380ms;
}
.titular-leave-active {
    transition:
        opacity 220ms var(--ease-entrada),
        transform 220ms var(--ease-entrada);
}
.titular-enter-from {
    opacity: 0;
    transform: translateY(14px);
}
.titular-leave-to {
    opacity: 0;
    transform: translateY(-10px);
}
.vista-leave-active {
    transition: opacity 200ms var(--ease-entrada);
}
.vista-leave-to {
    opacity: 0;
}
.escalonado > :deep(header),
.escalonado :deep(form > *),
.escalonado :deep([data-escalonar] > *) {
    animation: subir 560ms var(--ease-salida) both;
    animation-delay: var(--retraso);
}
.escalonado :deep(form > *:nth-child(1)) {
    animation-delay: calc(var(--retraso) + 70ms);
}
.escalonado :deep(form > *:nth-child(2)) {
    animation-delay: calc(var(--retraso) + 140ms);
}
.escalonado :deep(form > *:nth-child(3)) {
    animation-delay: calc(var(--retraso) + 210ms);
}
.escalonado :deep(form > *:nth-child(n + 4)) {
    animation-delay: calc(var(--retraso) + 280ms);
}
@keyframes subir {
    from {
        opacity: 0;
        transform: translateY(12px);
    }
    to {
        opacity: 1;
        transform: none;
    }
}
@media (prefers-reduced-motion: reduce) {
    .escalonado > :deep(header),
    .escalonado :deep(form > *),
    .escalonado :deep([data-escalonar] > *) {
        animation: none;
    }
}
</style>
