<script setup lang="ts">
import { computed } from 'vue';
import { usePermisos } from '@/composables/usePuede';

/**
 * Muestra su contenido solo si el usuario tiene el permiso (o alguno de la lista).
 * Solo oculta: el backend autoriza siempre. Slot `#denegado` opcional.
 */
const props = defineProps<{
    permiso?: string;
    alguno?: readonly string[];
}>();

const { puede, puedeAlguno } = usePermisos();

const permitido = computed(() => {
    if (props.permiso && !puede(props.permiso)) {
        return false;
    }

    if (props.alguno && props.alguno.length > 0 && !puedeAlguno(props.alguno)) {
        return false;
    }

    return Boolean(props.permiso || props.alguno?.length);
});
</script>

<template>
    <slot v-if="permitido" />
    <slot v-else name="denegado" />
</template>
