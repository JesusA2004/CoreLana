<script setup lang="ts">
import { ArrowRight, Repeat2 } from '@lucide/vue';
import type { Cadena } from './rotacion';

/** Dibuja cadenas A→B→C y ciclos A→B→C→A: cada gestor toma la ruta indicada debajo. */
defineProps<{
    cadenas: Cadena[];
    gestor: (uuid: string | null) => string;
    ruta: (uuid: string) => string;
}>();
</script>

<template>
    <ul class="space-y-2" aria-label="Movimientos encadenados">
        <li
            v-for="(c, i) in cadenas"
            :key="i"
            class="flex animate-entrar flex-wrap items-center gap-1.5 rounded-lg border bg-muted/30 p-2.5"
            :style="{ animationDelay: `${i * 40}ms` }"
        >
            <span
                class="mr-1 inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-[11px] font-medium"
                :class="c.ciclo ? 'bg-primary/10 text-primary' : 'bg-muted text-muted-foreground'"
            >
                <Repeat2 v-if="c.ciclo" class="size-3.5" aria-hidden="true" />
                {{ c.ciclo ? 'Ciclo' : 'Cadena' }}
            </span>
            <template v-for="(e, j) in c.eslabones" :key="e.rutaUuid">
                <span class="inline-flex flex-col rounded-md border bg-card px-2 py-1 leading-tight">
                    <span class="text-sm font-medium">{{ gestor(e.gestor) }}</span>
                    <span class="text-[11px] text-muted-foreground">toma {{ ruta(e.rutaUuid) }}</span>
                </span>
                <ArrowRight v-if="j < c.eslabones.length - 1 || c.ciclo" class="size-4 text-primary" aria-hidden="true" />
            </template>
            <span v-if="c.ciclo && c.eslabones[0]" class="text-sm text-muted-foreground">{{ gestor(c.eslabones[0].gestor) }}</span>
        </li>
    </ul>
</template>
