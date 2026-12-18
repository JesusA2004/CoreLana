<script setup lang="ts">
import { onScopeDispose, ref, watch } from 'vue';
import { CircleCheck, CircleX, Loader2 } from '@lucide/vue';
import { ErrorApi, mensajeDeError, obtenerConEtag } from '@/lib/api';
import type { ProgresoTrabajo, Sobre } from '@/lib/api/tipos';
import { formatearEntero } from '@/lib/formato';

/**
 * "Pantalla de carga" de operaciones grandes (reportes, importaciones, lotes, traspasos):
 * consulta `url` cada `intervalo` ms con If-None-Match (ETag → 304 sin cuerpo) hasta un estado
 * terminal. La barra usa `transform: scaleX` (no anima width, §3.3).
 */
const props = withDefaults(
    defineProps<{
        url: string;
        titulo?: string;
        intervalo?: number;
        estadosTerminales?: string[];
    }>(),
    {
        titulo: 'Procesando',
        intervalo: 2000,
        estadosTerminales: () => ['completado', 'terminado', 'terminada', 'fallido', 'fallida', 'cancelado', 'expirado'],
    },
);

const emit = defineEmits<{ terminado: [progreso: ProgresoTrabajo] }>();

const progreso = ref<ProgresoTrabajo | null>(null);
const error = ref<ErrorApi | null>(null);
let etag: string | null = null;
let temporizador: ReturnType<typeof setTimeout> | null = null;
let control: AbortController | null = null;

function porcentaje(p: ProgresoTrabajo | null): number {
    if (!p) {
        return 0;
    }

    if (p.porcentaje !== null && p.porcentaje !== undefined && p.porcentaje !== '') {
        return Math.max(0, Math.min(100, Number(p.porcentaje)));
    }

    return p.total ? Math.min(100, Math.round(((p.procesados ?? 0) / p.total) * 100)) : 0;
}

async function consultar(): Promise<void> {
    control = new AbortController();

    try {
        const r = await obtenerConEtag<Sobre<ProgresoTrabajo> | ProgresoTrabajo>(props.url, etag, control.signal);
        etag = r.etag;

        if (r.modificado && r.datos) {
            progreso.value = 'data' in r.datos ? r.datos.data : r.datos;
        }

        error.value = null;
    } catch (e) {
        if (e instanceof DOMException && e.name === 'AbortError') {
            return;
        }

        error.value = e instanceof ErrorApi ? e : null;
    }

    const estado = progreso.value?.estado ?? '';

    if (progreso.value && props.estadosTerminales.includes(estado)) {
        emit('terminado', progreso.value);

        return;
    }

    temporizador = setTimeout(() => void consultar(), props.intervalo);
}

function detener(): void {
    if (temporizador) {
        clearTimeout(temporizador);
    }

    control?.abort();
}

watch(
    () => props.url,
    () => {
        detener();
        etag = null;
        progreso.value = null;
        void consultar();
    },
    { immediate: true },
);

onScopeDispose(detener);
</script>

<template>
    <div class="space-y-2 rounded-md border bg-card p-4" role="status" aria-live="polite">
        <div class="flex items-center gap-2">
            <CircleCheck
                v-if="progreso && ['completado', 'terminado', 'terminada'].includes(progreso.estado)"
                class="size-4 text-positivo"
                aria-hidden="true"
            />
            <CircleX
                v-else-if="progreso && ['fallido', 'fallida', 'cancelado', 'expirado'].includes(progreso.estado)"
                class="size-4 text-negativo"
                aria-hidden="true"
            />
            <Loader2 v-else class="size-4 animate-spin text-primary" aria-hidden="true" />
            <span class="font-medium">{{ titulo }}</span>
            <span class="cifra ml-auto text-sm text-muted-foreground">{{ porcentaje(progreso) }} %</span>
        </div>
        <div
            class="h-1.5 overflow-hidden rounded-full bg-muted"
            role="progressbar"
            :aria-valuenow="porcentaje(progreso)"
            aria-valuemin="0"
            aria-valuemax="100"
        >
            <div
                class="h-full origin-left rounded-full bg-primary transition-transform duration-(--dur-lenta) ease-(--ease-estandar)"
                :style="{ transform: `scaleX(${porcentaje(progreso) / 100})` }"
            />
        </div>
        <p class="cifra text-xs text-muted-foreground">
            <template v-if="progreso?.total">
                {{ formatearEntero(progreso.procesados ?? 0) }} de {{ formatearEntero(progreso.total) }}
            </template>
            <template v-if="progreso?.posicion_en_cola"> · posición en cola {{ progreso.posicion_en_cola }}</template>
            <template v-if="progreso?.error"> · {{ progreso.error }}</template>
            <template v-if="error"> · {{ mensajeDeError(error) }} Lo seguimos intentando.</template>
        </p>
    </div>
</template>
