<script setup lang="ts">
import type { OpcionGestor } from './directorio';

/** Selector de gestor a partir del directorio de campo. */
withDefaults(
    defineProps<{
        id: string;
        opciones: OpcionGestor[];
        marcador?: string;
        permitirVacio?: boolean;
        etiquetaVacio?: string;
        invalido?: boolean;
    }>(),
    { marcador: 'Elige un gestor', permitirVacio: false, etiquetaVacio: 'Sin asignar', invalido: false },
);

const modelo = defineModel<string | null>({ required: true });
</script>

<template>
    <select
        :id="id"
        :value="modelo ?? ''"
        class="h-control w-full min-w-0 rounded-md border border-input bg-card px-2 text-sm"
        :aria-invalid="invalido"
        @change="modelo = ($event.target as HTMLSelectElement).value || null"
    >
        <option value="" :disabled="!permitirVacio">{{ permitirVacio ? etiquetaVacio : marcador }}</option>
        <option v-for="o in opciones" :key="o.uuid" :value="o.uuid">{{ o.etiqueta }}{{ o.detalle ? ` — ${o.detalle}` : '' }}</option>
    </select>
</template>
