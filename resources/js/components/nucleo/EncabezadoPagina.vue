<script setup lang="ts">
defineProps<{
    titulo: string;
    descripcion?: string;
}>();
</script>

<template>
    <header class="flex flex-wrap items-end justify-between gap-3">
        <div class="min-w-0 space-y-0.5">
            <slot name="antes" />
            <h1 class="text-titulo">{{ titulo }}</h1>
            <p v-if="descripcion" class="text-muted-foreground">{{ descripcion }}</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <slot name="acciones" />
        </div>
    </header>
</template>
