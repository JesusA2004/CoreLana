<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { MENOS, formatearMonto, formatearMontoCompacto, partesMonto } from '@/lib/formato';
import { cn } from '@/lib/utils';

/**
 * Monto de solo lectura. Recibe la cadena decimal del backend; nunca la convierte a number.
 * - `sentido`: cargo (−, negativo) / abono (+, positivo); el signo siempre acompaña al color.
 * - `revertido`: tachado.
 * - Al cambiar el valor se resalta el fondo 600 ms (sin animar la cifra, §3.3).
 */
const props = withDefaults(
    defineProps<{
        valor: string | null | undefined;
        moneda?: string;
        sentido?: 'cargo' | 'abono' | null;
        signo?: boolean;
        revertido?: boolean;
        compacto?: boolean;
        tamano?: 'normal' | 'lg' | 'xl';
        class?: string;
    }>(),
    { moneda: 'MXN', sentido: null, signo: false, revertido: false, compacto: false, tamano: 'normal' },
);

const partes = computed(() => partesMonto(props.valor, props.moneda));
const exacto = computed(() => formatearMonto(props.valor, props.moneda, { conMoneda: true }));
const compactoTexto = computed(() => formatearMontoCompacto(props.valor, props.moneda));

const prefijo = computed(() => {
    if (partes.value.cero) {
        return '';
    }

    if (props.sentido === 'cargo') {
        return MENOS;
    }

    if (props.sentido === 'abono' || (props.signo && !partes.value.negativo)) {
        return '+';
    }

    return partes.value.negativo ? MENOS : '';
});

const color = computed(() => {
    if (props.revertido) {
        return 'text-revertido';
    }

    if (props.sentido === 'cargo') {
        return 'text-negativo';
    }

    if (props.sentido === 'abono') {
        return 'text-positivo';
    }

    return partes.value.negativo ? 'text-negativo' : '';
});

const resaltado = ref(false);

watch(
    () => props.valor,
    (nuevo, anterior) => {
        if (anterior !== undefined && nuevo !== anterior) {
            resaltado.value = false;
            requestAnimationFrame(() => (resaltado.value = true));
        }
    },
);
</script>

<template>
    <span
        :class="
            cn(
                'cifra inline-flex items-baseline whitespace-nowrap rounded-sm',
                tamano === 'xl' && 'text-cifra-xl',
                tamano === 'lg' && 'text-cifra-lg',
                revertido && 'line-through',
                resaltado && 'animate-resaltar',
                color,
                props.class,
            )
        "
        :title="exacto"
        :aria-label="exacto"
        data-componente="monto"
        @animationend="resaltado = false"
    >
        <template v-if="compacto">{{ prefijo }}{{ compactoTexto.replace(MENOS, '') }}</template>
        <template v-else>
            <span aria-hidden="true">{{ prefijo }}</span>
            <span aria-hidden="true" class="font-normal text-muted-foreground">{{ partes.simbolo }}</span>
            <span aria-hidden="true" class="font-semibold">{{ partes.enteros }}</span>
            <span v-if="partes.centavos" aria-hidden="true" class="font-normal">.{{ partes.centavos }}</span>
        </template>
    </span>
</template>
