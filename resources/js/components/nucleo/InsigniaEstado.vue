<script setup lang="ts">
import { computed } from 'vue';
import { Ban, CircleCheck, CircleDashed, Clock3, Info, TriangleAlert, Undo2 } from '@lucide/vue';
import { CLASES_ROL, definicionEstado } from '@/lib/estados';
import type { RolEstado } from '@/lib/estados';
import { cn } from '@/lib/utils';

/** Estado con ícono + texto (nunca solo color, WCAG 1.4.1). */
const props = defineProps<{
    estado: string | null | undefined;
    etiqueta?: string;
    rol?: RolEstado;
    class?: string;
}>();

const def = computed(() => definicionEstado(props.estado));
const rol = computed<RolEstado>(() => props.rol ?? def.value.rol);
const ICONOS = {
    positivo: CircleCheck,
    negativo: Ban,
    vencido: Clock3,
    pendiente: TriangleAlert,
    revertido: Undo2,
    info: Info,
    neutro: CircleDashed,
} as const;
</script>

<template>
    <span
        :class="
            cn(
                'inline-flex h-5 items-center gap-1 rounded-sm px-1.5 text-xs font-medium whitespace-nowrap',
                CLASES_ROL[rol],
                props.class,
            )
        "
        data-componente="insignia-estado"
    >
        <component :is="ICONOS[rol]" class="size-3" :stroke-width="2" aria-hidden="true" />
        {{ etiqueta ?? def.etiqueta }}
    </span>
</template>
