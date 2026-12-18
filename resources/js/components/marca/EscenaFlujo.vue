<script setup lang="ts">
import { usePreferredReducedMotion } from '@vueuse/core';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import type { EscenaFlujo } from './escenaFlujo';

/** Fondo animado de la marca (isolíneas WebGL). Sin WebGL2 queda el degradado estático. */
const lienzo = ref<HTMLCanvasElement | null>(null);
const lista = ref(false);
const movimiento = usePreferredReducedMotion();
let escena: EscenaFlujo | null = null;

onMounted(async () => {
    if (!lienzo.value) {
        return;
    }

    const { montarEscenaFlujo } = await import('./escenaFlujo');
    escena = await montarEscenaFlujo(lienzo.value, { reducido: movimiento.value === 'reduce' });
    lista.value = escena !== null;
});

onBeforeUnmount(() => escena?.destruir());
</script>

<template>
    <div class="escena absolute inset-0 overflow-hidden" aria-hidden="true">
        <canvas
            ref="lienzo"
            class="absolute inset-0 size-full transition-opacity duration-700"
            :class="lista ? 'opacity-100' : 'opacity-0'"
        />
    </div>
</template>

<style scoped>
.escena {
    background:
        radial-gradient(120% 90% at 70% 40%, oklch(0.3 0.045 200) 0%, transparent 60%),
        radial-gradient(80% 60% at 10% 90%, oklch(0.24 0.04 205) 0%, transparent 70%),
        oklch(0.17 0.03 210);
}
</style>
