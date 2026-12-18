<script setup lang="ts">
import { useDebounceFn } from '@vueuse/core';
import { computed, onMounted, ref, shallowRef, watch } from 'vue';
import { Copy, EyeOff, Trash2, TriangleAlert } from '@lucide/vue';
import { dibujarEnCanvas } from '@/lib/ticket/canvas';
import { ErrorTicket, renderizarTicket } from '@/lib/ticket';
import type {
    DatosTicket,
    DisenoTicket,
    MapaBits,
    ResultadoRender,
    TipoBloque,
} from '@/lib/ticket';
import { nombreBloque } from './estudio';

/**
 * Lienzo del estudio: dibuja el mapa de bits del MOTOR (el mismo que imprime la app) al ancho
 * real de la impresora, con zoom entero sin suavizado. Encima, una capa de selección usa
 * `operaciones[]` (y, alto) para resaltar, duplicar o eliminar el bloque. Repinta con 100 ms
 * de espera tras cada cambio.
 */
const props = defineProps<{
    diseno: DisenoTicket;
    datos: DatosTicket;
    recursos: Readonly<Record<string, MapaBits>>;
    zoom: number;
    seleccionado: string | null;
    conErrores: ReadonlySet<string>;
    editable: boolean;
    arrastrando: TipoBloque | null;
}>();

const emit = defineEmits<{
    seleccionar: [id: string];
    duplicar: [id: string];
    eliminar: [id: string];
    soltar: [tipo: TipoBloque, indice: number];
    resultado: [resultado: ResultadoRender | null, error: string | null];
}>();

const canvas = ref<HTMLCanvasElement | null>(null);
const resultado = shallowRef<ResultadoRender | null>(null);
const errorMotor = ref<string | null>(null);
const indiceSoltar = ref<number | null>(null);

function pintar(): void {
    try {
        const r = renderizarTicket(props.diseno, props.datos, {
            recursos: props.recursos,
        });
        resultado.value = r;
        errorMotor.value = null;

        if (canvas.value) {
            dibujarEnCanvas(canvas.value, r.mapaBits, {
                escala: props.zoom,
                tinta: '#141414',
                papel: '#fdfdfb',
            });
        }

        emit('resultado', r, null);
    } catch (e) {
        errorMotor.value =
            e instanceof ErrorTicket
                ? e.message
                : 'No pudimos dibujar el ticket con estos datos. Revisa el último cambio.';
        emit('resultado', null, errorMotor.value);
    }
}

const repintar = useDebounceFn(pintar, 100);

watch(
    () => [props.diseno, props.datos, props.recursos],
    () => void repintar(),
    { deep: true },
);
watch(() => props.zoom, pintar);
onMounted(pintar);

const anchoPx = computed(
    () =>
        resultado.value?.mapaBits.ancho ??
        (props.diseno.ancho_papel === 80 ? 576 : 384),
);
const visibles = computed(
    () => new Set(resultado.value?.operaciones.map((o) => o.bloque) ?? []),
);
const ocultos = computed(() =>
    props.diseno.bloques.filter((b) => !visibles.value.has(b.id)),
);
const marcas = computed(() => {
    const mm = props.diseno.ancho_papel;
    const pasoPx = anchoPx.value / mm;

    return Array.from({ length: Math.floor(mm / 5) + 1 }, (_, i) => ({
        mm: i * 5,
        x: i * 5 * pasoPx * props.zoom,
    }));
});

function alArrastrarSobre(evento: DragEvent): void {
    if (!props.editable || !props.arrastrando) {
        return;
    }

    evento.preventDefault();
    const caja = (evento.currentTarget as HTMLElement).getBoundingClientRect();
    const y = (evento.clientY - caja.top) / props.zoom;
    const ops = resultado.value?.operaciones ?? [];
    const destino = ops.findIndex((o) => y < o.y + o.alto / 2);
    const idDestino = destino === -1 ? null : ops[destino]?.bloque;
    indiceSoltar.value = idDestino
        ? props.diseno.bloques.findIndex((b) => b.id === idDestino)
        : props.diseno.bloques.length;
}

function alSoltar(evento: DragEvent): void {
    evento.preventDefault();

    if (props.arrastrando && indiceSoltar.value !== null) {
        emit('soltar', props.arrastrando, indiceSoltar.value);
    }

    indiceSoltar.value = null;
}

const lineaSoltar = computed(() => {
    if (indiceSoltar.value === null) {
        return null;
    }

    const id = props.diseno.bloques[indiceSoltar.value]?.id;
    const op = resultado.value?.operaciones.find((o) => o.bloque === id);
    const ultimo = resultado.value?.operaciones.at(-1);

    return (op ? op.y : ultimo ? ultimo.y + ultimo.alto : 0) * props.zoom;
});

defineExpose({ canvas, resultado });
</script>

<template>
    <div class="flex flex-col items-center gap-3">
        <div class="relative" :style="{ width: `${anchoPx * zoom}px` }">
            <div
                class="mb-1 flex h-4 items-end text-[9px] text-muted-foreground select-none"
                aria-hidden="true"
            >
                <span
                    v-for="m in marcas"
                    :key="m.mm"
                    class="absolute -translate-x-1/2"
                    :style="{ left: `${m.x}px` }"
                >
                    <span
                        class="block h-1.5 w-px bg-border"
                        :class="m.mm % 10 === 0 ? 'h-2.5' : ''"
                    />
                    <span
                        v-if="m.mm % 10 === 0"
                        class="absolute top-[-11px] left-1/2 -translate-x-1/2 cifra"
                        >{{ m.mm }}</span
                    >
                </span>
            </div>
            <div
                class="papel relative rounded-t-[3px] shadow-e2 ring-1 ring-black/5"
                @dragover="alArrastrarSobre"
                @dragleave="indiceSoltar = null"
                @drop="alSoltar"
            >
                <canvas
                    ref="canvas"
                    class="block [image-rendering:pixelated]"
                    role="img"
                    :aria-label="`Vista previa del ticket de ${diseno.ancho_papel} mm`"
                />
                <div class="absolute inset-0">
                    <div
                        v-for="op in resultado?.operaciones ?? []"
                        :key="op.bloque"
                        class="capa group absolute inset-x-0 cursor-pointer transition-[background-color,box-shadow] duration-(--dur-instant)"
                        :class="[
                            op.bloque === seleccionado
                                ? 'seleccionada'
                                : 'hover:bg-primary/5',
                            conErrores.has(op.bloque) ? 'con-error' : '',
                        ]"
                        :style="{
                            top: `${op.y * zoom}px`,
                            height: `${Math.max(4, op.alto * zoom)}px`,
                        }"
                        @click="emit('seleccionar', op.bloque)"
                    >
                        <span
                            v-if="op.bloque === seleccionado"
                            class="absolute top-1/2 -left-2 -translate-x-full -translate-y-1/2 rounded-sm bg-primary px-1.5 py-0.5 text-[10px] font-medium whitespace-nowrap text-primary-foreground"
                        >
                            {{ nombreBloque(op.tipo) }}
                        </span>
                        <div
                            v-if="editable && op.bloque === seleccionado"
                            class="absolute top-1/2 -right-2 flex translate-x-full -translate-y-1/2 flex-col gap-1"
                        >
                            <button
                                type="button"
                                class="accion"
                                aria-label="Duplicar bloque (Ctrl+D)"
                                @click.stop="emit('duplicar', op.bloque)"
                            >
                                <Copy class="size-3.5" aria-hidden="true" />
                            </button>
                            <button
                                type="button"
                                class="accion hover:!text-negativo"
                                aria-label="Eliminar bloque (Supr)"
                                @click.stop="emit('eliminar', op.bloque)"
                            >
                                <Trash2 class="size-3.5" aria-hidden="true" />
                            </button>
                        </div>
                    </div>
                    <div
                        v-if="lineaSoltar !== null"
                        class="pointer-events-none absolute inset-x-0 h-0.5 rounded-full bg-primary shadow-[0_0_0_3px_color-mix(in_oklch,var(--primary)_25%,transparent)]"
                        :style="{ top: `${lineaSoltar}px` }"
                    />
                </div>
            </div>
        </div>

        <p
            v-if="errorMotor"
            class="flex max-w-sm items-start gap-2 rounded-md border border-negativo/30 bg-negativo-tenue px-3 py-2 text-sm"
            role="alert"
        >
            <TriangleAlert
                class="mt-0.5 size-4 shrink-0 text-negativo"
                aria-hidden="true"
            />{{ errorMotor }}
        </p>

        <details
            v-if="ocultos.length"
            class="w-full max-w-sm rounded-md border bg-card px-3 py-2 text-sm"
        >
            <summary
                class="flex cursor-pointer items-center gap-2 text-muted-foreground"
            >
                <EyeOff class="size-4" aria-hidden="true" /> Ocultos con estos
                datos ({{ ocultos.length }})
            </summary>
            <ul class="mt-2 space-y-1">
                <li v-for="b in ocultos" :key="b.id">
                    <button
                        type="button"
                        class="w-full rounded-sm px-2 py-1 text-left hover:bg-muted"
                        @click="emit('seleccionar', b.id)"
                    >
                        {{ nombreBloque(b.tipo) }}
                        <span class="clave text-xs text-muted-foreground">{{
                            b.id
                        }}</span>
                    </button>
                </li>
            </ul>
        </details>
    </div>
</template>

<style scoped>
.papel {
    background: #fdfdfb;
}
.papel::after {
    content: '';
    position: absolute;
    inset-inline: 0;
    bottom: -6px;
    height: 12px;
    background: radial-gradient(circle at 6px 0, transparent 5px, #fdfdfb 5.5px)
        repeat-x;
    background-size: 12px 12px;
    pointer-events: none;
}
.capa.seleccionada {
    background-color: color-mix(in oklch, var(--primary) 9%, transparent);
    box-shadow: inset 0 0 0 1.5px var(--primary);
}
.capa.con-error {
    box-shadow: inset 0 0 0 1.5px var(--negativo);
    background-color: color-mix(in oklch, var(--negativo) 8%, transparent);
}
.accion {
    display: flex;
    width: 1.75rem;
    height: 1.75rem;
    align-items: center;
    justify-content: center;
    border-radius: 0.375rem;
    border: 1px solid var(--border);
    background: var(--card);
    color: var(--muted-foreground);
    box-shadow: 0 1px 2px rgb(0 0 0 / 0.06);
}
.accion:hover {
    color: var(--foreground);
}
</style>
