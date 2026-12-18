<script setup lang="ts">
import { usePreferredReducedMotion } from '@vueuse/core';
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import { MapPinned } from '@lucide/vue';
import 'maplibre-gl/dist/maplibre-gl.css';
import type { Map as MapaLibre, Marker } from 'maplibre-gl';
import { limites, proyectar } from './proyeccion';

/**
 * Mapa de campo con MapLibre (estilo en VITE_MAPA_ESTILO_URL; nunca Google). Sin estilo
 * configurado dibuja un esquema proporcional con las mismas posiciones. Marcadores con entrada
 * escalonada (≤ 200 ms en total); con movimiento reducido se usa jumpTo en lugar de flyTo.
 */
export type MarcadorCampo = {
    id: string;
    latitud: number;
    longitud: number;
    tipo: 'gestor' | 'alerta';
    etiqueta: string;
    detalle?: string;
    tono: 'positivo' | 'pendiente' | 'negativo' | 'neutro';
};

const props = defineProps<{ marcadores: MarcadorCampo[]; seleccionado: string | null }>();
const emit = defineEmits<{ seleccionar: [id: string] }>();

const estilo = (import.meta.env.VITE_MAPA_ESTILO_URL as string | undefined) ?? '';
const contenedor = ref<HTMLElement | null>(null);
const mapa = shallowRef<MapaLibre | null>(null);
const reducido = usePreferredReducedMotion();
let marcadores: Marker[] = [];
let encuadrado = false;

const TONOS: Record<MarcadorCampo['tono'], string> = {
    positivo: 'var(--positivo)',
    pendiente: 'var(--pendiente)',
    negativo: 'var(--negativo)',
    neutro: 'var(--muted-foreground)',
};

function elementoMarcador(m: MarcadorCampo, i: number): HTMLElement {
    const el = document.createElement('button');
    el.type = 'button';
    el.className = `marcador-campo marcador-${m.tipo}`;
    el.style.setProperty('--tono', TONOS[m.tono]);
    el.style.animationDelay = `${Math.min(200, i * (200 / Math.max(1, props.marcadores.length)))}ms`;
    el.setAttribute('aria-label', `${m.etiqueta}${m.detalle ? `, ${m.detalle}` : ''}`);
    el.dataset.seleccionado = String(props.seleccionado === m.id);
    el.addEventListener('click', () => emit('seleccionar', m.id));

    return el;
}

async function pintar(): Promise<void> {
    const m = mapa.value;

    if (!m) {
        return;
    }

    const { Marker: ClaseMarcador } = await import('maplibre-gl');
    marcadores.forEach((x) => x.remove());
    marcadores = props.marcadores.map((p, i) => new ClaseMarcador({ element: elementoMarcador(p, i) }).setLngLat([p.longitud, p.latitud]).addTo(m));

    const caja = limites(props.marcadores);

    if (caja && !encuadrado) {
        encuadrado = true;
        m.fitBounds(caja, { padding: 64, maxZoom: 15, duration: reducido.value === 'reduce' ? 0 : 400 });
    }
}

function enfocar(id: string | null): void {
    const p = props.marcadores.find((x) => x.id === id);

    if (!p || !mapa.value) {
        return;
    }

    const destino = { center: [p.longitud, p.latitud] as [number, number], zoom: Math.max(mapa.value.getZoom(), 14) };

    if (reducido.value === 'reduce') {
        mapa.value.jumpTo(destino);
    } else {
        mapa.value.flyTo({ ...destino, duration: 600 });
    }
}

onMounted(async () => {
    if (!estilo || !contenedor.value) {
        return;
    }

    const { Map: ClaseMapa } = await import('maplibre-gl');
    const m = new ClaseMapa({ container: contenedor.value, style: estilo, center: [-99.13, 19.43], zoom: 10, attributionControl: { compact: true } });
    m.on('load', () => {
        mapa.value = m;
        void pintar();
    });
});

onBeforeUnmount(() => {
    marcadores.forEach((x) => x.remove());
    mapa.value?.remove();
});

watch(() => props.marcadores, () => void pintar());
watch(
    () => props.seleccionado,
    (id) => {
        marcadores.forEach((mk, i) => (mk.getElement().dataset.seleccionado = String(props.marcadores[i]?.id === id)));
        enfocar(id);
    },
);

const esquema = computed(() => proyectar(props.marcadores));
</script>

<template>
    <div class="relative h-full min-h-[24rem] overflow-hidden rounded-lg border bg-card">
        <div v-if="estilo" ref="contenedor" class="absolute inset-0" role="region" aria-label="Mapa de campo" />

        <!-- Esquema sin estilo de mapa -->
        <div v-else class="esquema absolute inset-0" role="region" aria-label="Esquema de posiciones de campo">
            <svg class="absolute inset-0 size-full text-border" aria-hidden="true">
                <defs>
                    <pattern id="reticula" width="32" height="32" patternUnits="userSpaceOnUse">
                        <path d="M32 0H0V32" fill="none" stroke="currentColor" stroke-width="0.6" />
                    </pattern>
                    <radialGradient id="halo" cx="50%" cy="50%" r="60%">
                        <stop offset="0%" stop-color="var(--primary)" stop-opacity="0.10" />
                        <stop offset="100%" stop-color="var(--primary)" stop-opacity="0" />
                    </radialGradient>
                </defs>
                <rect width="100%" height="100%" fill="url(#reticula)" />
                <rect width="100%" height="100%" fill="url(#halo)" />
                <circle cx="50%" cy="50%" r="22%" fill="none" stroke="currentColor" stroke-dasharray="3 5" />
                <circle cx="50%" cy="50%" r="40%" fill="none" stroke="currentColor" stroke-dasharray="3 5" />
            </svg>
            <button
                v-for="(p, i) in esquema"
                :key="p.id"
                type="button"
                class="marcador-campo absolute -translate-x-1/2 -translate-y-1/2"
                :class="`marcador-${p.tipo}`"
                :style="{
                    left: `${p.x * 100}%`,
                    top: `${p.y * 100}%`,
                    '--tono': TONOS[p.tono],
                    animationDelay: `${Math.min(200, i * (200 / Math.max(1, esquema.length)))}ms`,
                }"
                :data-seleccionado="seleccionado === p.id"
                :aria-label="`${p.etiqueta}${p.detalle ? `, ${p.detalle}` : ''}`"
                @click="emit('seleccionar', p.id)"
            >
                <span v-if="p.tipo === 'gestor'" class="marcador-nombre">{{ p.etiqueta }}</span>
            </button>
            <div v-if="esquema.length === 0" class="absolute inset-0 flex flex-col items-center justify-center gap-2 text-muted-foreground">
                <MapPinned class="size-6" aria-hidden="true" />
                <p class="text-sm">Sin jornadas abiertas en este momento</p>
            </div>
            <p class="absolute bottom-2 left-3 text-[11px] text-muted-foreground">Vista esquemática · posiciones proporcionales</p>
        </div>
    </div>
</template>

<style>
.marcador-campo {
    position: relative;
    display: block;
    width: 14px;
    height: 14px;
    border-radius: 9999px;
    background: var(--tono);
    box-shadow:
        0 0 0 3px color-mix(in oklch, var(--tono) 25%, transparent),
        0 1px 2px rgb(0 0 0 / 0.25);
    animation: marcador-entrar var(--dur-media) var(--ease-salida) both;
    transition: transform var(--dur-rapida) var(--ease-estandar);
    cursor: pointer;
}
.marcador-campo:hover,
.marcador-campo[data-seleccionado='true'] {
    transform: scale(1.35);
    z-index: 2;
}
.marcador-alerta {
    border-radius: 3px;
    rotate: 45deg;
}
.marcador-nombre {
    position: absolute;
    left: 50%;
    top: calc(100% + 4px);
    translate: -50% 0;
    white-space: nowrap;
    font-size: 11px;
    padding: 0 4px;
    border-radius: 4px;
    background: color-mix(in oklch, var(--card) 85%, transparent);
    color: var(--foreground);
    pointer-events: none;
}
@keyframes marcador-entrar {
    from {
        opacity: 0;
        scale: 0.4;
    }
}
@media (prefers-reduced-motion: reduce) {
    .marcador-campo {
        animation: none;
        transition: none;
    }
}
</style>
