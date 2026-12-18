<script setup lang="ts">
import { Check } from '@lucide/vue';
import { onBeforeUnmount, ref } from 'vue';

/**
 * Botón principal de acceso: reposo → procesando (barra que recorre el botón) → éxito
 * (palomita) o bloqueado (cuenta regresiva). Micro‑interacciones: atracción magnética leve
 * hacia el cursor (solo puntero fino, sin movimiento reducido) y onda al presionar.
 */
const props = defineProps<{
    procesando?: boolean;
    exito?: boolean;
    bloqueado?: boolean;
    textoProcesando?: string;
}>();

const boton = ref<HTMLButtonElement | null>(null);
const ondas = ref<{ id: number; x: number; y: number }[]>([]);
let siguiente = 0;
const magnetico = typeof window !== 'undefined' && window.matchMedia?.('(pointer: fine)').matches && !window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;

function mover(e: PointerEvent): void {
    if (!magnetico || !boton.value || props.procesando) {
        return;
    }

    const r = boton.value.getBoundingClientRect();
    const dx = (e.clientX - (r.left + r.width / 2)) / r.width;
    const dy = (e.clientY - (r.top + r.height / 2)) / r.height;
    boton.value.style.setProperty('--mx', `${(dx * 8).toFixed(2)}px`);
    boton.value.style.setProperty('--my', `${(dy * 6).toFixed(2)}px`);
}

function salir(): void {
    boton.value?.style.setProperty('--mx', '0px');
    boton.value?.style.setProperty('--my', '0px');
}

function presionar(e: PointerEvent): void {
    if (!boton.value || props.procesando || props.bloqueado) {
        return;
    }

    const r = boton.value.getBoundingClientRect();
    const id = siguiente++;
    ondas.value.push({ id, x: e.clientX - r.left, y: e.clientY - r.top });
    setTimeout(() => (ondas.value = ondas.value.filter((o) => o.id !== id)), 650);
}

onBeforeUnmount(() => (ondas.value = []));
</script>

<template>
    <button
        ref="boton"
        type="submit"
        class="boton"
        :class="{ procesando, exito, bloqueado }"
        :disabled="procesando || exito || bloqueado"
        :aria-busy="procesando || undefined"
        @pointermove="mover"
        @pointerleave="salir"
        @pointerdown="presionar"
    >
        <span v-for="o in ondas" :key="o.id" class="onda" :style="{ left: `${o.x}px`, top: `${o.y}px` }" aria-hidden="true" />
        <span class="contenido">
            <Transition name="desvanecer" mode="out-in">
                <span v-if="exito" key="exito" class="flex items-center gap-2"><Check class="size-5" aria-hidden="true" />Listo</span>
                <span v-else-if="procesando" key="proc">{{ textoProcesando ?? 'Verificando…' }}</span>
                <span v-else-if="bloqueado" key="bloq"><slot name="bloqueado" /></span>
                <span v-else key="reposo"><slot /></span>
            </Transition>
        </span>
        <span class="barra" aria-hidden="true" />
    </button>
</template>

<style scoped>
.boton {
    --mx: 0px;
    --my: 0px;
    position: relative;
    overflow: hidden;
    isolation: isolate;
    height: 52px;
    width: 100%;
    border-radius: 12px;
    background: var(--acceso-boton);
    color: var(--acceso-boton-texto);
    font-size: 15px;
    font-weight: 600;
    translate: var(--mx) var(--my);
    transition:
        translate 380ms cubic-bezier(0.34, 1.56, 0.64, 1),
        scale var(--dur-instant) var(--ease-estandar),
        background-color var(--dur-media) var(--ease-estandar),
        box-shadow var(--dur-media) var(--ease-salida);
    box-shadow: 0 12px 30px -14px color-mix(in oklch, var(--acceso-boton) 80%, transparent);
}
.boton::before {
    content: '';
    position: absolute;
    inset: 0;
    z-index: -1;
    background: linear-gradient(105deg, transparent 35%, color-mix(in oklch, var(--acceso-boton-texto) 18%, transparent) 50%, transparent 65%);
    translate: -120% 0;
    transition: translate 700ms var(--ease-salida);
}
.boton:hover:not(:disabled)::before {
    translate: 120% 0;
}
.boton:hover:not(:disabled) {
    box-shadow: 0 16px 36px -12px color-mix(in oklch, var(--acceso-boton) 85%, transparent);
}
.boton:active:not(:disabled) {
    scale: 0.985;
}
.boton:focus-visible {
    outline: 2px solid var(--acceso-acento);
    outline-offset: 3px;
}
.boton:disabled {
    cursor: default;
}
.bloqueado {
    opacity: 0.75;
}
.contenido {
    position: relative;
    display: inline-flex;
    align-items: center;
    justify-content: center;
}
.onda {
    position: absolute;
    width: 12px;
    height: 12px;
    margin: -6px 0 0 -6px;
    border-radius: 999px;
    background: color-mix(in oklch, var(--acceso-boton-texto) 35%, transparent);
    pointer-events: none;
    animation: onda 650ms var(--ease-salida) forwards;
}
.barra {
    position: absolute;
    left: 0;
    bottom: 0;
    height: 3px;
    width: 40%;
    background: var(--acceso-boton-texto);
    opacity: 0;
    border-radius: 3px;
}
.procesando .barra {
    opacity: 0.55;
    animation: recorrer 1.1s var(--ease-estandar) infinite;
}
.exito {
    background: var(--acceso-exito);
}
@keyframes onda {
    from {
        transform: scale(0);
        opacity: 1;
    }
    to {
        transform: scale(40);
        opacity: 0;
    }
}
@keyframes recorrer {
    from {
        transform: translateX(-100%);
    }
    to {
        transform: translateX(260%);
    }
}
@media (prefers-reduced-motion: reduce) {
    .boton,
    .boton::before {
        transition: none;
    }
    .onda {
        display: none;
    }
}
</style>
