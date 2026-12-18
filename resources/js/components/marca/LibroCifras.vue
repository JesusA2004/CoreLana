<script setup lang="ts">
import { useDocumentVisibility, useIntervalFn } from '@vueuse/core';
import { computed, onMounted, ref, watch } from 'vue';

/**
 * Ilustración del panel de marca ("cada peso, en su lugar"): renglones de un libro que
 * ruedan como odómetro hasta asentarse alineados al punto decimal, se traza la raya y
 * aparece el total, que SIEMPRE cuadra (suma exacta con BigInt, nunca float).
 * Cada pocos segundos un renglón cambia y el total se reacomoda. Decorativo (aria-hidden).
 * Con movimiento reducido se muestra quieto.
 */
const BASE = [184250, 62000, 9875, 120430, 45615, 7340];

const centavos = ref<number[]>(BASE.map(() => 0));
const listo = ref(false);
const visible = useDocumentVisibility();
const reducido = typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;

function digitos(c: number | bigint): string[] {
    const texto = (BigInt(c) / 100n).toLocaleString('en-US') + '.' + String(BigInt(c) % 100n).padStart(2, '0');

    return texto.split('');
}

const renglones = computed(() => centavos.value.map((c) => digitos(c)));
const total = computed(() => digitos(centavos.value.reduce((s, c) => s + BigInt(c), 0n)));
const ancho = computed(() => Math.max(...renglones.value.map((r) => r.length), total.value.length));

function relleno(r: string[]): (string | null)[] {
    return [...Array(ancho.value - r.length).fill(null), ...r];
}

onMounted(() => {
    requestAnimationFrame(() => {
        centavos.value = [...BASE];
        listo.value = true;
    });
});

let semilla = 7;
function aleatorio(): number {
    semilla = (semilla * 16807) % 2147483647;

    return semilla / 2147483647;
}

const { pause, resume } = useIntervalFn(
    () => {
        const i = Math.floor(aleatorio() * BASE.length);
        const nuevo = [...centavos.value];
        nuevo[i] = Math.max(1000, Math.round(BASE[i] * (0.6 + aleatorio() * 0.8)));
        centavos.value = nuevo;
    },
    5200,
    { immediate: false },
);

watch(
    [visible, listo],
    ([v, l]) => {
        if (reducido) {
            return;
        }

        if (v === 'visible' && l) {
            resume();
        } else {
            pause();
        }
    },
    { immediate: true },
);
</script>

<template>
    <div class="libro" :class="{ listo }" aria-hidden="true">
        <div v-for="(r, i) in renglones" :key="i" class="renglon" :style="{ '--i': i }">
            <span v-for="(d, j) in relleno(r)" :key="j" class="celda" :style="{ '--j': j }">
                <span v-if="d !== null && /\d/.test(d)" class="rodillo" :style="{ '--d': Number(d) }">
                    <span v-for="n in 10" :key="n">{{ n - 1 }}</span>
                </span>
                <span v-else-if="d !== null" class="signo">{{ d }}</span>
            </span>
        </div>
        <span class="raya" />
        <div class="renglon total" :style="{ '--i': renglones.length + 1 }">
            <span v-for="(d, j) in relleno(total)" :key="j" class="celda" :style="{ '--j': j }">
                <span v-if="d !== null && /\d/.test(d)" class="rodillo" :style="{ '--d': Number(d) }">
                    <span v-for="n in 10" :key="n">{{ n - 1 }}</span>
                </span>
                <span v-else-if="d !== null" class="signo">{{ d }}</span>
            </span>
        </div>
    </div>
</template>

<style scoped>
.libro {
    --alto: 1.5em;
    display: inline-flex;
    flex-direction: column;
    align-items: flex-end;
    font-family: 'IBM Plex Mono', ui-monospace, monospace;
    font-size: 13px;
    font-variant-numeric: tabular-nums;
    color: rgb(255 255 255 / 0.5);
    translate: calc(var(--px, 0) * -14px) calc(var(--py, 0) * -10px);
    transition: translate 900ms cubic-bezier(0.22, 1, 0.36, 1);
}
.renglon {
    display: flex;
    opacity: 0;
    transform: translateX(18px);
    transition:
        opacity 600ms var(--ease-salida),
        transform 900ms cubic-bezier(0.22, 1, 0.36, 1);
    transition-delay: calc(500ms + var(--i) * 90ms);
}
.listo .renglon {
    opacity: 1;
    transform: none;
}
.celda {
    display: inline-block;
    width: 0.62em;
    height: var(--alto);
    overflow: hidden;
    text-align: center;
}
.rodillo {
    display: flex;
    flex-direction: column;
    transform: translateY(calc(var(--d) * var(--alto) * -1));
    transition: transform 1400ms cubic-bezier(0.18, 1.25, 0.4, 1);
    transition-delay: calc(650ms + var(--i) * 90ms + var(--j) * 28ms);
}
.rodillo > span,
.signo {
    display: block;
    height: var(--alto);
    line-height: var(--alto);
}
.raya {
    margin: 4px 0;
    height: 1px;
    width: 100%;
    background: rgb(94 234 212 / 0.55);
    transform: scaleX(0);
    transform-origin: right;
    transition: transform 900ms var(--ease-salida) 1500ms;
}
.listo .raya {
    transform: scaleX(1);
}
.total {
    color: rgb(204 251 241 / 0.95);
    font-weight: 500;
}
@media (prefers-reduced-motion: reduce) {
    .libro,
    .renglon,
    .rodillo,
    .raya {
        transition: none;
    }
}
</style>
