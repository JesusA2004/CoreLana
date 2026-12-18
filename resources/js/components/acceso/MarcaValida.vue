<script setup lang="ts">
/** Palomita que se dibuja (confirmación breve). Con movimiento reducido aparece completa. Idea de Dasti (SuccessCheck). */
withDefaults(defineProps<{ tamano?: number }>(), { tamano: 20 });
</script>

<template>
    <svg :width="tamano" :height="tamano" viewBox="0 0 24 24" fill="none" aria-hidden="true">
        <circle class="anillo" cx="12" cy="12" r="10.5" stroke="currentColor" stroke-width="1.6" />
        <path class="palomita" d="M7.2 12.4l3.2 3.1 6.4-6.8" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
    </svg>
</template>

<style scoped>
.anillo {
    stroke-dasharray: 66;
    stroke-dashoffset: 66;
    animation: trazar 0.45s var(--ease-salida) forwards;
}
.palomita {
    stroke-dasharray: 16;
    stroke-dashoffset: 16;
    animation: trazar 0.3s var(--ease-salida) 0.32s forwards;
}
@keyframes trazar {
    to {
        stroke-dashoffset: 0;
    }
}
@media (prefers-reduced-motion: reduce) {
    .anillo,
    .palomita {
        animation: none;
        stroke-dashoffset: 0;
    }
}
</style>
