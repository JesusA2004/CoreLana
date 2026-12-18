<script setup lang="ts">
import type { Component } from 'vue';
import { Inbox } from '@lucide/vue';

withDefaults(
    defineProps<{
        titulo: string;
        descripcion?: string;
        icono?: Component;
        /** "Pendiente de backend: <recurso>" cuando el endpoint aún no existe. */
        pendienteBackend?: string;
    }>(),
    { icono: () => Inbox },
);
</script>

<template>
    <div
        class="flex animate-aparecer flex-col items-center justify-center gap-3 px-6 py-12 text-center"
        role="status"
    >
        <div class="flex size-10 items-center justify-center rounded-md bg-muted text-muted-foreground">
            <component :is="icono" class="size-5" :stroke-width="1.75" aria-hidden="true" />
        </div>
        <div class="max-w-md space-y-1">
            <p class="text-subtitulo">{{ titulo }}</p>
            <p v-if="descripcion" class="text-muted-foreground">{{ descripcion }}</p>
            <p v-if="pendienteBackend" class="clave text-xs text-pendiente">
                Pendiente de backend: {{ pendienteBackend }}
            </p>
        </div>
        <slot />
    </div>
</template>
