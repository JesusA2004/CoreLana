<script setup lang="ts">
import { ref } from 'vue';
import { EyeOff, GripVertical, TriangleAlert } from '@lucide/vue';
import type { Bloque } from '@/lib/ticket';
import { nombreBloque } from './estudio';

/**
 * Orden de los bloques. Se reordena arrastrando (asa) o con Alt+↑/↓ desde el teclado;
 * la lista anima su reacomodo con FLIP (clase `lista`, sin movimiento si se pidió reducir).
 */
const props = defineProps<{
    bloques: Bloque[];
    seleccionado: string | null;
    conErrores: ReadonlySet<string>;
    ocultos: ReadonlySet<string>;
    editable: boolean;
}>();

const emit = defineEmits<{
    seleccionar: [id: string];
    mover: [desde: number, hasta: number];
}>();

const arrastrado = ref<number | null>(null);
const sobre = ref<number | null>(null);

function resumen(b: Bloque): string {
    switch (b.tipo) {
        case 'texto':
        case 'legal':
        case 'qr':
        case 'codigo_barras':
            return b.contenido;
        case 'campo':
            return `${b.etiqueta}: ${b.valor}`;
        case 'firma':
            return b.leyenda ?? '';
        case 'espacio':
            return `${b.alto} px`;
        case 'separador':
            return b.linea ?? 'solida';
        default:
            return '';
    }
}

function soltar(i: number): void {
    if (arrastrado.value !== null && arrastrado.value !== i) {
        emit('mover', arrastrado.value, i);
    }

    arrastrado.value = null;
    sobre.value = null;
}

function tecla(evento: KeyboardEvent, i: number): void {
    if (!props.editable || !evento.altKey) {
        return;
    }

    if (evento.key === 'ArrowUp' && i > 0) {
        evento.preventDefault();
        emit('mover', i, i - 1);
    } else if (evento.key === 'ArrowDown' && i < props.bloques.length - 1) {
        evento.preventDefault();
        emit('mover', i, i + 1);
    }
}
</script>

<template>
    <TransitionGroup
        tag="ol"
        name="lista"
        class="space-y-0.5"
        aria-label="Bloques del ticket"
    >
        <li
            v-for="(b, i) in bloques"
            :key="b.id"
            :draggable="editable"
            class="group relative flex items-center gap-1.5 rounded-md border border-transparent px-1.5 py-1 text-sm transition-colors duration-(--dur-instant)"
            :class="[
                b.id === seleccionado
                    ? 'border-primary/40 bg-primary/8'
                    : 'hover:bg-muted',
                sobre === i && arrastrado !== null && arrastrado !== i
                    ? 'ring-2 ring-primary/40'
                    : '',
                arrastrado === i ? 'opacity-40' : '',
            ]"
            @dragstart="
                (e: DragEvent) => {
                    arrastrado = i;
                    e.dataTransfer?.setData('text/plain', b.id);
                }
            "
            @dragover.prevent="sobre = i"
            @dragend="
                arrastrado = null;
                sobre = null;
            "
            @drop.prevent="soltar(i)"
        >
            <GripVertical
                v-if="editable"
                class="size-3.5 shrink-0 cursor-grab text-muted-foreground/60 group-hover:text-muted-foreground"
                aria-hidden="true"
            />
            <button
                type="button"
                class="flex min-w-0 flex-1 items-center gap-2 text-left focus-visible:outline-none"
                :aria-current="b.id === seleccionado ? 'true' : undefined"
                :aria-keyshortcuts="
                    editable ? 'Alt+ArrowUp Alt+ArrowDown' : undefined
                "
                @click="emit('seleccionar', b.id)"
                @keydown="tecla($event, i)"
            >
                <span class="w-20 shrink-0 truncate text-xs font-medium">{{
                    nombreBloque(b.tipo)
                }}</span>
                <span
                    class="min-w-0 flex-1 truncate clave text-[11px] text-muted-foreground"
                    >{{ resumen(b) }}</span
                >
            </button>
            <EyeOff
                v-if="ocultos.has(b.id)"
                class="size-3.5 shrink-0 text-muted-foreground"
                aria-label="Oculto con estos datos"
            />
            <TriangleAlert
                v-if="conErrores.has(b.id)"
                class="size-3.5 shrink-0 text-negativo"
                aria-label="Tiene datos por corregir"
            />
        </li>
    </TransitionGroup>
</template>
