<script setup lang="ts">
import { computed } from 'vue';
import { Check } from '@lucide/vue';
import type { EstadoSolicitud } from '@/lib/api/originacion';

/** Recorrido de la solicitud por el flujo principal, con el paso actual resaltado. */
const props = defineProps<{ estado: EstadoSolicitud; conComite?: boolean }>();

const PASOS = computed<
    {
        estado: EstadoSolicitud;
        etiqueta: string;
        equivalentes?: EstadoSolicitud[];
    }[]
>(() => [
    {
        estado: 'captura',
        etiqueta: 'Captura',
        equivalentes: ['devuelta_a_promotor'],
    },
    { estado: 'en_mesa_control', etiqueta: 'Mesa de control' },
    { estado: 'en_investigacion', etiqueta: 'Investigación' },
    { estado: 'en_analisis', etiqueta: 'Análisis' },
    {
        estado: 'dictaminada',
        etiqueta: 'Dictamen',
        equivalentes: props.conComite
            ? []
            : ['en_comite', 'contrapropuesta', 'aceptada_por_cliente'],
    },
    ...(props.conComite
        ? [
              {
                  estado: 'en_comite' as EstadoSolicitud,
                  etiqueta: 'Comité',
                  equivalentes: [
                      'contrapropuesta',
                      'aceptada_por_cliente',
                  ] as EstadoSolicitud[],
              },
          ]
        : []),
    { estado: 'aprobada', etiqueta: 'Aprobada' },
    { estado: 'contrato_generado', etiqueta: 'Contrato' },
    { estado: 'contrato_firmado', etiqueta: 'Firma' },
    { estado: 'lista_para_desembolso', etiqueta: 'Desembolso' },
]);

const interrumpida = computed(() =>
    ['rechazada', 'rechazada_por_cliente', 'cancelada', 'expirada'].includes(
        props.estado,
    ),
);

const actual = computed(() => {
    const i = PASOS.value.findIndex(
        (p) =>
            p.estado === props.estado || p.equivalentes?.includes(props.estado),
    );

    return i;
});

const progreso = computed(() =>
    PASOS.value.length < 2 || actual.value < 0
        ? 0
        : actual.value / (PASOS.value.length - 1),
);
</script>

<template>
    <ol
        class="relative flex items-start justify-between gap-1"
        aria-label="Avance de la solicitud"
    >
        <div
            class="absolute top-3 right-3 left-3 h-0.5 rounded-full bg-border"
            aria-hidden="true"
        >
            <div
                :class="[
                    'h-full origin-left rounded-full transition-transform duration-(--dur-lenta) ease-(--ease-salida)',
                    interrumpida ? 'bg-negativo/60' : 'bg-primary',
                ]"
                :style="{ transform: `scaleX(${progreso})` }"
            />
        </div>
        <li
            v-for="(p, i) in PASOS"
            :key="p.estado"
            class="relative z-10 flex min-w-0 flex-1 flex-col items-center gap-1.5 text-center"
            :aria-current="i === actual ? 'step' : undefined"
        >
            <span
                :class="[
                    'flex size-6 items-center justify-center rounded-full border-2 text-[11px] font-semibold transition-colors duration-(--dur-media)',
                    i < actual ||
                    (i === actual && estado === 'lista_para_desembolso')
                        ? 'border-primary bg-primary text-primary-foreground'
                        : i === actual
                          ? interrumpida
                              ? 'border-negativo bg-negativo-tenue text-negativo'
                              : 'border-primary bg-background text-primary ring-4 ring-primary/15'
                          : 'border-border bg-background text-muted-foreground',
                ]"
            >
                <Check
                    v-if="i < actual || estado === 'lista_para_desembolso'"
                    class="size-3.5"
                    aria-hidden="true"
                />
                <template v-else>{{ i + 1 }}</template>
            </span>
            <span
                :class="[
                    'hidden text-[11px] leading-tight sm:block',
                    i === actual
                        ? 'font-medium text-foreground'
                        : 'text-muted-foreground',
                ]"
                >{{ p.etiqueta }}</span
            >
        </li>
    </ol>
</template>
