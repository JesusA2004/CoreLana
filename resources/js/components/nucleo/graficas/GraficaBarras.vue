<script setup lang="ts">
import { GroupedBar } from '@unovis/ts/components/grouped-bar';
import VisAxis from '@unovis/vue/components/axis';
import VisGroupedBar from '@unovis/vue/components/grouped-bar';
import VisTooltip from '@unovis/vue/components/tooltip';
import VisXYContainer from '@unovis/vue/containers/xy-container';
import { usePreferredReducedMotion } from '@vueuse/core';
import { computed } from 'vue';

/**
 * Barras agrupadas (docs/diseno-ui.md §2.2 paleta categórica --chart-1..6, §3.2 entrada única
 * de 300 ms, sin reanimar en refrescos). Solo PRESENTA: los valores llegan ya calculados por el
 * backend (montos como número únicamente para la proporción visual; el texto usa `formato`).
 * Incluye una tabla equivalente para lectores de pantalla.
 */
export type FilaGrafica = { etiqueta: string; valores: (number | null)[] };

const props = withDefaults(
    defineProps<{
        filas: FilaGrafica[];
        series: string[];
        titulo: string;
        alto?: number;
        horizontal?: boolean;
        formato?: (valor: number) => string;
    }>(),
    { alto: 260, horizontal: false, formato: (v: number) => new Intl.NumberFormat('es-MX').format(v) },
);

const reducido = usePreferredReducedMotion();
const duracion = computed(() => (reducido.value === 'reduce' ? 0 : 300));
const colores = ['var(--chart-1)', 'var(--chart-2)', 'var(--chart-3)', 'var(--chart-4)', 'var(--chart-5)', 'var(--chart-6)'];

type Punto = { i: number; fila: FilaGrafica };
const datos = computed<Punto[]>(() => props.filas.map((fila, i) => ({ i, fila })));
const y = computed(() => props.series.map((_, s) => (d: Punto) => d.fila.valores[s] ?? 0));
const color = (_: Punto, s: number): string => colores[s % colores.length]!;
const tickX = (i: number): string => {
    const e = props.filas[Math.round(i)]?.etiqueta ?? '';

    return e.length > 14 ? `${e.slice(0, 13)}…` : e;
};

const disparadores = computed(() => ({
    [GroupedBar.selectors.bar]: (d: Punto) =>
        `<div class="grafica-tooltip"><strong>${escapar(d.fila.etiqueta)}</strong>${props.series
            .map((s, i) => `<span><i style="background:${colores[i % colores.length]}"></i>${escapar(s)}: ${props.formato(d.fila.valores[i] ?? 0)}</span>`)
            .join('')}</div>`,
}));

function escapar(t: string): string {
    return t.replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`);
}
</script>

<template>
    <figure class="grafica space-y-2">
        <figcaption class="sr-only">{{ titulo }}</figcaption>
        <ul v-if="series.length > 1" class="flex flex-wrap gap-3 text-xs text-muted-foreground" aria-hidden="true">
            <li v-for="(s, i) in series" :key="s" class="flex items-center gap-1.5">
                <span class="size-2.5 rounded-sm" :style="{ background: colores[i % colores.length] }" />{{ s }}
            </li>
        </ul>
        <div aria-hidden="true">
            <VisXYContainer :data="datos" :height="alto" :duration="duracion" :margin="{ top: 6, right: 8 }">
                <VisGroupedBar
                    :x="(d: Punto) => d.i"
                    :y="y"
                    :color="color"
                    :orientation="horizontal ? 'horizontal' : 'vertical'"
                    :rounded-corners="4"
                    :group-padding="0.2"
                    :bar-padding="0.08"
                />
                <VisAxis type="x" :tick-format="tickX" :num-ticks="filas.length" :grid-line="false" :tick-line="false" />
                <VisAxis type="y" :tick-format="formato" :num-ticks="4" :domain-line="false" />
                <VisTooltip :triggers="disparadores" />
            </VisXYContainer>
        </div>
        <table class="sr-only">
            <caption>{{ titulo }}</caption>
            <thead>
                <tr>
                    <th scope="col">Concepto</th>
                    <th v-for="s in series" :key="s" scope="col">{{ s }}</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="f in filas" :key="f.etiqueta">
                    <th scope="row">{{ f.etiqueta }}</th>
                    <td v-for="(v, i) in f.valores" :key="i">{{ v === null ? '—' : formato(v) }}</td>
                </tr>
            </tbody>
        </table>
    </figure>
</template>

<style>
.grafica {
    --vis-axis-tick-label-color: var(--muted-foreground);
    --vis-axis-grid-color: var(--border);
    --vis-axis-domain-color: var(--border);
    --vis-axis-tick-label-font-size: 11px;
    --vis-font-family: var(--font-sans);
    --vis-tooltip-background-color: var(--popover);
    --vis-tooltip-border-color: var(--border);
    --vis-tooltip-text-color: var(--popover-foreground);
    --vis-tooltip-padding: 8px 10px;
    --vis-tooltip-border-radius: 8px;
}
.grafica-tooltip {
    display: grid;
    gap: 2px;
    font-size: 12px;
}
.grafica-tooltip i {
    display: inline-block;
    width: 8px;
    height: 8px;
    margin-right: 6px;
    border-radius: 2px;
}
</style>
