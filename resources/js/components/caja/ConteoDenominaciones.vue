<script setup lang="ts">
import { computed } from 'vue';
import Monto from '@/components/nucleo/Monto.vue';
import type { Denominacion } from '@/lib/api/tipos';
import { multiplicarEntero, sumar } from '@/lib/decimalVista';

/**
 * Conteo por denominaciones (apertura, arqueo, cierre, entrega, recepción). Emite el arreglo
 * `conteo` tal como lo espera la API. El total mostrado es una vista previa exacta (BigInt) y se
 * marca "estimado": el efectivo contado oficial lo calcula el backend al registrar.
 */
const props = defineProps<{
    denominaciones: Denominacion[];
    moneda?: string;
    deshabilitado?: boolean;
    titulo?: string;
}>();

const cantidades = defineModel<Record<string, number>>({ default: () => ({}) });

const ordenadas = computed(() =>
    [...props.denominaciones]
        .filter((d) => d.activa)
        .sort((a, b) => (a.tipo === b.tipo ? a.orden - b.orden : a.tipo === 'billete' ? -1 : 1)),
);

function clave(d: Denominacion): string {
    return `${d.tipo}:${d.valor}`;
}

function actualizar(d: Denominacion, e: Event): void {
    const texto = (e.target as HTMLInputElement).value.replace(/\D/g, '');
    const n = texto === '' ? 0 : Math.min(1_000_000, Number.parseInt(texto, 10));
    cantidades.value = { ...cantidades.value, [clave(d)]: n };
}

function importe(d: Denominacion): string {
    return multiplicarEntero(d.valor, cantidades.value[clave(d)] ?? 0);
}

const total = computed(() => sumar('0', ...ordenadas.value.map(importe)));
</script>


<template>
    <fieldset class="rounded-md border bg-card" :disabled="deshabilitado">
        <legend class="sr-only">{{ titulo ?? 'Conteo por denominaciones' }}</legend>
        <table class="w-full text-tabla">
            <thead>
                <tr class="border-b">
                    <th scope="col" class="text-meta h-9 px-3 text-left text-muted-foreground">Denominación</th>
                    <th scope="col" class="text-meta h-9 w-28 px-3 text-right text-muted-foreground">Cantidad</th>
                    <th scope="col" class="text-meta h-9 px-3 text-right text-muted-foreground">Importe</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="d in ordenadas" :key="clave(d)" class="border-b last:border-0">
                    <th scope="row" class="px-3 py-1 text-left font-normal">
                        <Monto :valor="d.valor" :moneda="d.moneda" />
                        <span class="ml-2 text-xs text-muted-foreground">{{ d.tipo === 'billete' ? 'billete' : 'moneda' }}</span>
                    </th>
                    <td class="px-3 py-1 text-right">
                        <input
                            :value="cantidades[clave(d)] || ''"
                            inputmode="numeric"
                            pattern="[0-9]*"
                            autocomplete="off"
                            placeholder="0"
                            class="cifra h-control w-24 rounded-md border border-input bg-background px-2 text-right"
                            :aria-label="`Cantidad de ${d.tipo === 'billete' ? 'billetes' : 'monedas'} de ${d.valor}`"
                            @input="(e) => actualizar(d, e)"
                        />
                    </td>
                    <td class="px-3 py-1 text-right"><Monto :valor="importe(d)" :moneda="d.moneda" /></td>
                </tr>
            </tbody>
            <tfoot>
                <tr class="border-t bg-muted/50">
                    <th scope="row" colspan="2" class="px-3 py-2 text-left">
                        Total contado <span class="text-xs font-normal text-muted-foreground">(estimado)</span>
                    </th>
                    <td class="px-3 py-2 text-right" aria-live="polite">
                        <Monto :valor="total" :moneda="moneda ?? 'MXN'" tamano="lg" />
                    </td>
                </tr>
            </tfoot>
        </table>
    </fieldset>
</template>
