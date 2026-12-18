<script setup lang="ts">
/**
 * Marca CoreLana: monograma CL (C abierta + L) + logotipo. `animada` dibuja los trazos del
 * monograma una vez (stroke-dashoffset) y revela el logotipo.
 */
withDefaults(defineProps<{ animada?: boolean; tamano?: number; conTexto?: boolean }>(), {
    animada: false,
    tamano: 40,
    conTexto: true,
});
</script>

<template>
    <span class="relative inline-flex items-center gap-3 overflow-hidden" :class="animada && 'marca-animada'" role="img" aria-label="CoreLana">
        <svg :width="tamano" :height="tamano" viewBox="0 0 64 64" fill="none" aria-hidden="true">
            <rect x="1" y="1" width="62" height="62" rx="14" class="marco" stroke="currentColor" stroke-opacity="0.22" stroke-width="2" />
            <path class="trazo trazo-c" d="M35 19.5a13 13 0 1 0 0 25" stroke="var(--marca)" stroke-width="6" stroke-linecap="round" pathLength="1" />
            <path class="trazo trazo-l" d="M41 19v26h9" stroke="var(--marca)" stroke-width="6" stroke-linecap="round" stroke-linejoin="round" pathLength="1" />
        </svg>
        <svg v-if="conTexto" :height="tamano * 0.5" viewBox="0 0 168 32" fill="currentColor" class="logotipo" aria-hidden="true">
            <text x="0" y="25" font-family="'IBM Plex Sans Variable','IBM Plex Sans',sans-serif" font-size="28" font-weight="600" letter-spacing="-0.6">
                Core<tspan fill="var(--marca)" font-weight="400">Lana</tspan>
            </text>
        </svg>
    </span>
</template>

<style scoped>
.marca-animada .trazo {
    stroke-dasharray: 1;
    stroke-dashoffset: 1;
    animation: dibujar 900ms cubic-bezier(0.65, 0, 0.35, 1) forwards;
}
.marca-animada .trazo-l {
    animation-delay: 320ms;
}
.marca-animada .logotipo {
    opacity: 0;
    transform: translateX(-6px);
    animation: revelar 520ms var(--ease-salida) 700ms forwards;
}
.marca-animada::after {
    content: '';
    position: absolute;
    inset: -20% auto -20% 0;
    width: 40%;
    background: linear-gradient(100deg, transparent, rgb(255 255 255 / 0.55), transparent);
    mix-blend-mode: overlay;
    transform: translateX(-120%) skewX(-18deg);
    animation: barrido 1100ms cubic-bezier(0.65, 0, 0.35, 1) 1250ms both, barrido 1100ms cubic-bezier(0.65, 0, 0.35, 1) 9s infinite;
    pointer-events: none;
}
@keyframes barrido {
    0% {
        transform: translateX(-120%) skewX(-18deg);
    }
    60%,
    100% {
        transform: translateX(380%) skewX(-18deg);
    }
}
@keyframes dibujar {
    to {
        stroke-dashoffset: 0;
    }
}
@keyframes revelar {
    to {
        opacity: 1;
        transform: none;
    }
}
@media (prefers-reduced-motion: reduce) {
    .marca-animada::after {
        display: none;
    }
    .marca-animada .trazo,
    .marca-animada .logotipo {
        animation: none;
        stroke-dashoffset: 0;
        opacity: 1;
        transform: none;
    }
}
</style>
