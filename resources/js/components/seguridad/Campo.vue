<script setup lang="ts">
/**
 * Envoltura de un control de formulario: etiqueta, control (slot) y mensaje del campo.
 * El mensaje usa aria-live para que el lector lo anuncie y el campo se marca con `sacudir`.
 */
defineProps<{
    id: string;
    etiqueta: string;
    error?: string | null;
    opcional?: boolean;
    class?: string;
}>();
</script>

<template>
    <div :class="['space-y-1.5', $props.class]">
        <label
            :for="id"
            class="flex items-baseline justify-between gap-2 text-sm font-medium"
        >
            <span>{{ etiqueta }}</span>
            <span
                v-if="opcional"
                class="text-xs font-normal text-muted-foreground"
                >Opcional</span
            >
        </label>
        <div :class="error ? 'sacudir' : ''">
            <slot />
        </div>
        <Transition name="desvanecer">
            <p
                v-if="error"
                :id="`${id}-error`"
                class="text-xs text-negativo"
                aria-live="polite"
            >
                {{ error }}
            </p>
        </Transition>
    </div>
</template>
