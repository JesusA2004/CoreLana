<script setup lang="ts">
/**
 * Botón opcional para ocultar o mostrar la decoración de la temporada en este
 * navegador (se recuerda por temporada y año). No se pinta si no hay temporada.
 */
import { Sparkles } from '@lucide/vue';
import { computed } from 'vue';
import { useTemporada } from '@/lib/temporadas/estado';

const { temporada, oculto, ocultar, mostrar } = useTemporada();

const etiqueta = computed(() =>
    temporada.value
        ? `${oculto.value ? 'Mostrar' : 'Ocultar'} la decoración de ${temporada.value.nombre}`
        : '',
);

function alternar(): void {
    if (oculto.value) {
        mostrar();
    } else {
        ocultar();
    }
}
</script>

<template>
    <button
        v-if="temporada"
        type="button"
        class="inline-flex size-8 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-accent hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
        :title="etiqueta"
        :aria-label="etiqueta"
        :aria-pressed="!oculto"
        @click="alternar"
    >
        <Sparkles class="size-4" :class="{ 'opacity-40': oculto }" aria-hidden="true" />
    </button>
</template>
