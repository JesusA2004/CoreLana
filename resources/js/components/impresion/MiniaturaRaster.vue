<script setup lang="ts">
import { onMounted, ref, watch } from 'vue';
import { dibujarEnCanvas } from '@/lib/ticket/canvas';
import type { MapaBits } from '@/lib/ticket';

/** Miniatura del raster de 1 bit tal como lo imprime la térmica. */
const props = defineProps<{ mapa: MapaBits | null; etiqueta: string }>();
const canvas = ref<HTMLCanvasElement | null>(null);

function pintar(): void {
    if (canvas.value && props.mapa) {
        dibujarEnCanvas(canvas.value, props.mapa, {
            tinta: '#141414',
            papel: '#fdfdfb',
        });
    }
}

onMounted(pintar);
watch(() => props.mapa, pintar);
</script>

<template>
    <canvas
        v-if="mapa"
        ref="canvas"
        class="max-h-full max-w-full object-contain [image-rendering:pixelated]"
        role="img"
        :aria-label="etiqueta"
    />
    <span
        v-else
        class="h-full w-full animate-pulso rounded-sm bg-muted"
        aria-hidden="true"
    />
</template>
