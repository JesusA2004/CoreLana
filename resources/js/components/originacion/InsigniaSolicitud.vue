<script setup lang="ts">
import { computed } from 'vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import type { EstadoSolicitud } from '@/lib/api/originacion';
import { ESTADOS_SOLICITUD } from './flujo';

const props = defineProps<{ estado: EstadoSolicitud | string }>();

const def = computed(() => ESTADOS_SOLICITUD[props.estado as EstadoSolicitud]);
</script>

<template>
    <InsigniaEstado
        :estado="estado"
        :etiqueta="def?.etiqueta"
        :rol="def?.rol"
    />
</template>
