<script setup lang="ts" generic="V extends string">
import { motion } from 'motion-v';
import { useId } from 'vue';

/** Control segmentado con indicador que se desliza (layout animation; se omite con movimiento reducido). */
defineProps<{
    opciones: { valor: V; etiqueta: string; cuenta?: number | null }[];
    etiqueta: string;
}>();

const modelo = defineModel<V>({ required: true });
const grupo = useId();
</script>

<template>
    <div role="tablist" :aria-label="etiqueta" class="inline-flex items-center gap-0.5 rounded-lg border bg-muted/60 p-0.5">
        <button
            v-for="o in opciones"
            :key="o.valor"
            type="button"
            role="tab"
            :aria-selected="modelo === o.valor"
            class="relative h-8 rounded-md px-3 text-sm transition-colors duration-(--dur-instant)"
            :class="modelo === o.valor ? 'text-foreground' : 'text-muted-foreground hover:text-foreground'"
            @click="modelo = o.valor"
        >
            <motion.span
                v-if="modelo === o.valor"
                :layout-id="`seg-${grupo}`"
                class="absolute inset-0 rounded-md bg-card shadow-sm ring-1 ring-border"
                :transition="{ type: 'spring', stiffness: 380, damping: 32 }"
            />
            <span class="relative flex items-center gap-1.5">
                {{ o.etiqueta }}
                <span v-if="o.cuenta !== undefined && o.cuenta !== null" class="cifra rounded-sm bg-muted px-1 text-[11px] text-muted-foreground">{{ o.cuenta }}</span>
            </span>
        </button>
    </div>
</template>
