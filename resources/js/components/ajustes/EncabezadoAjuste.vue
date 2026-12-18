<script setup lang="ts">
import type { Component } from 'vue';

defineProps<{ titulo: string; descripcion?: string; icono?: Component }>();
</script>

<template>
    <header class="flex items-center gap-3 border-b pb-4">
        <span v-if="icono" class="flex size-9 items-center justify-center rounded-lg bg-primary/10 text-primary">
            <component :is="icono" class="size-[18px]" :stroke-width="1.75" aria-hidden="true" />
        </span>
        <div class="min-w-0">
            <h2 class="text-subtitulo">{{ titulo }}</h2>
            <p v-if="descripcion" class="text-sm text-muted-foreground">{{ descripcion }}</p>
        </div>
        <slot />
    </header>
</template>
