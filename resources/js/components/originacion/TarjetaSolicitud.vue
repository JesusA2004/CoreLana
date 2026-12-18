<script setup lang="ts">
import { motion } from 'motion-v';
import { ref } from 'vue';
import { GripVertical, MoveRight } from '@lucide/vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import Monto from '@/components/nucleo/Monto.vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import type { EstadoSolicitud, Solicitud } from '@/lib/api/originacion';
import { ESTADOS_SOLICITUD, PUNTO_ROL, etiquetaCatalogo } from './flujo';
import type { Movimiento } from './flujo';

/**
 * Tarjeta del tablero. Se arrastra con resorte (motion-v) solo si tiene algún movimiento
 * permitido; al soltar vuelve a su lugar y el tablero decide el destino por la posición del
 * puntero. El menú "Mover a…" ofrece lo mismo con teclado.
 */
const props = defineProps<{
    solicitud: Solicitud;
    movimientos: (Movimiento & { hacia: EstadoSolicitud })[];
    indice: number;
    ocupada?: boolean;
}>();

const emit = defineEmits<{
    abrir: [];
    mover: [m: Movimiento & { hacia: EstadoSolicitud }];
    arrastreInicio: [];
    arrastreFin: [x: number, y: number];
}>();

const arrastrando = ref(false);
let arrastrada = false;

function alIniciar(): void {
    arrastrando.value = true;
    arrastrada = true;
    emit('arrastreInicio');
}

function alTerminar(e: PointerEvent): void {
    arrastrando.value = false;
    emit('arrastreFin', e.clientX, e.clientY);
    // El clic que sigue al soltar no debe abrir la ficha.
    setTimeout(() => (arrastrada = false), 0);
}

function alClic(): void {
    if (!arrastrada) {
        emit('abrir');
    }
}
</script>

<template>
    <motion.article
        :drag="movimientos.length > 0 && !ocupada"
        :drag-snap-to-origin="true"
        :drag-elastic="0.6"
        :drag-transition="{ bounceStiffness: 380, bounceDamping: 32 }"
        :while-drag="{
            scale: 1.03,
            rotate: -1.2,
            boxShadow: '0 18px 40px -12px rgb(0 0 0 / 0.35)',
        }"
        :initial="{ opacity: 0, y: 8 }"
        :animate="{ opacity: 1, y: 0 }"
        :transition="{
            duration: 0.22,
            delay: Math.min(indice, 8) * 0.03,
            ease: [0.16, 1, 0.3, 1],
        }"
        :on-drag-start="alIniciar"
        :on-drag-end="alTerminar"
        :class="[
            'group relative cursor-pointer touch-none rounded-lg border bg-card p-3 select-none',
            'transition-colors duration-(--dur-instant) hover:border-primary/40 focus-visible:ring-2 focus-visible:ring-ring/50 focus-visible:outline-none',
            arrastrando ? 'z-50 cursor-grabbing border-primary/60' : '',
            ocupada ? 'pointer-events-none opacity-60' : '',
        ]"
        :style="{ zIndex: arrastrando ? 50 : 'auto' }"
        tabindex="0"
        role="button"
        :aria-label="`Solicitud ${solicitud.folio}, ${solicitud.solicitante?.nombre ?? ''}`"
        @click="alClic"
        @keydown.enter.self="emit('abrir')"
    >
        <header class="flex items-start gap-2">
            <GripVertical
                v-if="movimientos.length"
                class="mt-0.5 size-4 shrink-0 text-muted-foreground/50 transition-colors group-hover:text-muted-foreground"
                aria-hidden="true"
            />
            <div class="min-w-0 flex-1">
                <p class="truncate text-sm font-medium">
                    {{ solicitud.solicitante?.nombre ?? 'Sin solicitante' }}
                </p>
                <p class="clave text-xs text-muted-foreground">
                    {{ solicitud.folio }}
                </p>
            </div>
            <DropdownMenu v-if="movimientos.length">
                <DropdownMenuTrigger
                    class="flex size-7 shrink-0 items-center justify-center rounded-md text-muted-foreground opacity-0 transition-opacity group-hover:opacity-100 hover:bg-muted focus-visible:opacity-100"
                    :aria-label="`Mover ${solicitud.folio}`"
                    @click.stop
                    @pointerdown.stop
                >
                    <MoveRight class="size-4" aria-hidden="true" />
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" class="w-56" @click.stop>
                    <DropdownMenuLabel class="text-meta text-muted-foreground"
                        >Mover a</DropdownMenuLabel
                    >
                    <DropdownMenuItem
                        v-for="m in movimientos"
                        :key="m.hacia"
                        @select="emit('mover', m)"
                    >
                        <span
                            class="size-2 rounded-full"
                            :class="PUNTO_ROL[ESTADOS_SOLICITUD[m.hacia].rol]"
                        />
                        {{ m.etiqueta }}
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
        </header>

        <div class="mt-3 flex items-end justify-between gap-2">
            <Monto :valor="solicitud.monto_solicitado" class="font-semibold" />
            <span class="cifra text-xs text-muted-foreground"
                >{{ solicitud.plazo }} ·
                {{ etiquetaCatalogo(solicitud.frecuencia) }}</span
            >
        </div>

        <footer
            class="mt-2 flex items-center gap-2 text-xs text-muted-foreground"
        >
            <span class="truncate">{{
                solicitud.producto?.nombre ?? '—'
            }}</span>
            <span class="ml-auto shrink-0"
                ><Fecha :valor="solicitud.estado_cambiado_en" modo="relativo"
            /></span>
        </footer>

        <ul
            v-if="solicitud.etiquetas?.length"
            class="mt-2 flex flex-wrap gap-1"
        >
            <li
                v-for="e in solicitud.etiquetas.slice(0, 3)"
                :key="e"
                class="rounded-sm bg-muted px-1.5 py-0.5 text-[11px] text-muted-foreground"
            >
                {{ etiquetaCatalogo(e) }}
            </li>
        </ul>
    </motion.article>
</template>
