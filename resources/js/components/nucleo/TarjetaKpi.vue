<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import type { Component } from 'vue';
import { ArrowUpRight } from '@lucide/vue';

/** KPI: etiqueta, valor (slot o texto, sin animar cifras) y enlace al detalle filtrado. */
defineProps<{
    etiqueta: string;
    valor?: string;
    ayuda?: string;
    icono?: Component;
    href?: string;
    cargando?: boolean;
}>();
</script>

<template>
    <article
        class="group relative flex animate-entrar flex-col gap-2 rounded-lg border bg-card p-4 transition-colors duration-(--dur-instant) hover:border-primary/40"
    >
        <header class="flex items-center gap-2 text-muted-foreground">
            <component :is="icono" v-if="icono" class="size-4" :stroke-width="1.75" aria-hidden="true" />
            <h3 class="text-meta">{{ etiqueta }}</h3>
            <Link
                v-if="href"
                :href="href"
                class="ml-auto opacity-60 transition-opacity duration-(--dur-instant) group-hover:opacity-100 after:absolute after:inset-0"
                :aria-label="`Ver detalle de ${etiqueta}`"
            >
                <ArrowUpRight class="size-4" aria-hidden="true" />
            </Link>
        </header>
        <div v-if="cargando" class="h-9 w-2/3 animate-pulso rounded-md bg-muted" />
        <div v-else class="text-cifra-xl">
            <slot>{{ valor ?? '—' }}</slot>
        </div>
        <p v-if="ayuda || $slots.ayuda" class="text-xs text-muted-foreground">
            <slot name="ayuda">{{ ayuda }}</slot>
        </p>
    </article>
</template>
