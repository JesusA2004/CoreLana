<script setup lang="ts">
import { computed, onScopeDispose, ref, watch } from 'vue';
import { estadoSla } from './sla';

/**
 * Cuenta regresiva del SLA con un anillo que se llena conforme se consume el plazo. Se refresca
 * cada segundo solo en la última hora (y cada 30 s antes), sin animar números.
 */
const props = withDefaults(
    defineProps<{ ocurridoEn: string; venceEn: string; compacto?: boolean }>(),
    { compacto: false },
);

const ahora = ref(Date.now());
const sla = computed(() =>
    estadoSla(props.ocurridoEn, props.venceEn, ahora.value),
);
let temporizador: ReturnType<typeof setTimeout> | null = null;

function programar(): void {
    if (temporizador) {
        clearTimeout(temporizador);
    }

    temporizador = setTimeout(() => {
        ahora.value = Date.now();
        programar();
    }, sla.value.refrescarEn);
}

watch(
    () => [props.ocurridoEn, props.venceEn],
    () => {
        ahora.value = Date.now();
        programar();
    },
    { immediate: true },
);

onScopeDispose(() => temporizador && clearTimeout(temporizador));

const COLOR = {
    vencido: 'text-vencido',
    pendiente: 'text-pendiente',
    neutro: 'text-primary',
} as const;
const color = computed(
    () => COLOR[sla.value.rol as keyof typeof COLOR] ?? 'text-primary',
);
const R = 7;
const C = 2 * Math.PI * R;
</script>

<template>
    <span
        :class="[
            'inline-flex items-center gap-1.5 whitespace-nowrap',
            sla.vencido
                ? 'font-medium text-vencido'
                : sla.rol === 'pendiente'
                  ? 'text-pendiente'
                  : 'text-muted-foreground',
        ]"
    >
        <svg
            viewBox="0 0 18 18"
            class="size-4 shrink-0 -rotate-90"
            aria-hidden="true"
        >
            <circle
                cx="9"
                cy="9"
                :r="R"
                fill="none"
                stroke="currentColor"
                stroke-opacity="0.18"
                stroke-width="2.5"
            />
            <circle
                cx="9"
                cy="9"
                :r="R"
                fill="none"
                stroke="currentColor"
                stroke-width="2.5"
                stroke-linecap="round"
                :class="[
                    color,
                    'transition-[stroke-dashoffset] duration-(--dur-lenta) ease-(--ease-estandar)',
                ]"
                :stroke-dasharray="C"
                :stroke-dashoffset="C * (1 - sla.consumido)"
            />
        </svg>
        <span
            :class="['cifra', compacto ? 'text-xs' : 'text-sm']"
            :title="new Date(venceEn).toLocaleString('es-MX')"
            >{{ sla.texto }}</span
        >
    </span>
</template>
