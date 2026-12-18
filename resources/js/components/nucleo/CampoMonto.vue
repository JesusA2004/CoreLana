<script setup lang="ts">
import { ref, watch } from 'vue';
import { normalizarCaptura } from '@/lib/decimalVista';
import { formatearMonto } from '@/lib/formato';
import { cn } from '@/lib/utils';

/**
 * CampoMonto: acepta "1,234.5" o "$1234.50" y emite la cadena normalizada "1234.50"
 * ("" si no es válida). `inputmode="decimal"`, sin spinner; al salir muestra separadores.
 */
const modelo = defineModel<string>({ default: '' });

const props = defineProps<{
    id?: string;
    moneda?: string;
    grande?: boolean;
    invalido?: boolean;
    class?: string;
}>();

defineOptions({ inheritAttrs: false });

function vista(v: string): string {
    return v ? formatearMonto(v, props.moneda ?? 'MXN').replace(/^[^\d]+/, '') : '';
}

const texto = ref(vista(modelo.value));
const enfocado = ref(false);
const entrada = ref<HTMLInputElement | null>(null);

watch(modelo, (v) => {
    if (!enfocado.value) {
        texto.value = vista(v);
    }
});

function alEscribir(e: Event): void {
    const v = (e.target as HTMLInputElement).value.replace(/[^\d.,]/g, '');
    texto.value = v;
    modelo.value = normalizarCaptura(v) ?? '';
}

function alEnfocar(): void {
    enfocado.value = true;
    texto.value = modelo.value ? modelo.value.replace(/\.00$/, '') : texto.value;
}

function alSalir(): void {
    enfocado.value = false;
    texto.value = vista(modelo.value);
}

defineExpose({ enfocar: () => entrada.value?.focus(), seleccionar: () => entrada.value?.select() });
</script>

<template>
    <div :class="cn('relative', props.class)">
        <span
            :class="[
                'pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-muted-foreground',
                grande ? 'text-xl' : 'text-sm',
            ]"
            aria-hidden="true"
            >$</span
        >
        <input
            :id="id"
            ref="entrada"
            v-bind="$attrs"
            :value="texto"
            type="text"
            inputmode="decimal"
            autocomplete="off"
            :aria-invalid="invalido || undefined"
            :class="[
                'cifra w-full rounded-md border border-input bg-card pr-14 text-right font-semibold transition-shadow duration-(--dur-instant) focus-visible:ring-2 focus-visible:ring-ring/40 aria-invalid:border-negativo',
                grande ? 'h-14 pl-8 text-cifra-lg' : 'h-control pl-6 text-sm',
            ]"
            @input="alEscribir"
            @focus="alEnfocar"
            @blur="alSalir"
        />
        <span class="pointer-events-none absolute top-1/2 right-3 -translate-y-1/2 text-xs text-muted-foreground">
            {{ moneda ?? 'MXN' }}
        </span>
    </div>
</template>
