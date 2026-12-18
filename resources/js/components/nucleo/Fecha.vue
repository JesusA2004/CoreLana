<script setup lang="ts">
import { computed } from 'vue';
import { formatearFecha, formatearFechaHora, formatearRelativo } from '@/lib/formato';

/**
 * Fecha de negocio (`date`, sin hora) o instante (`timestamptz`). En modo relativo muestra
 * "hace 5 min" con el valor absoluto en el tooltip (docs/diseno-ui.md §1).
 */
const props = withDefaults(
    defineProps<{
        valor: string | null | undefined;
        modo?: 'fecha' | 'fecha_hora' | 'relativo';
    }>(),
    { modo: 'fecha' },
);

const absoluto = computed(() =>
    props.modo === 'fecha' ? formatearFecha(props.valor) : formatearFechaHora(props.valor),
);
const texto = computed(() => (props.modo === 'relativo' ? formatearRelativo(props.valor) : absoluto.value));
</script>

<template>
    <time class="cifra whitespace-nowrap" :datetime="valor ?? undefined" :title="absoluto">{{ texto }}</time>
</template>
