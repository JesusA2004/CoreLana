<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { ChartColumn, Target, Trophy } from '@lucide/vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import GraficaBarras from '@/components/nucleo/graficas/GraficaBarras.vue';
import type { FilaGrafica } from '@/components/nucleo/graficas/GraficaBarras.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import Monto from '@/components/nucleo/Monto.vue';
import Segmentos from '@/components/rutas/Segmentos.vue';
import { useConsulta } from '@/composables/useConsulta';
import { cobranzaApi } from '@/lib/api/cobranza';
import type { AlcanceEfectividad } from '@/lib/api/cobranza';
import type { FilaEfectividad, PeriodoCobranza } from '@/lib/api/tipos';
import { aCentavos as centavosExactos } from '@/lib/decimalVista';
import { formatearEntero, formatearMontoCompacto, formatearPorcentaje, redondearCadena } from '@/lib/formato';

defineOptions({ layout: { breadcrumbs: [{ title: 'Cobranza y campo', href: '/cobranza/cola' }, { title: 'Efectividad', href: '/cobranza/efectividad' }] } });

const pagina = usePage();
const moneda = computed(() => pagina.props.auth?.empresa?.moneda_base ?? 'MXN');
const alcance = ref<AlcanceEfectividad>('gestor');
const periodoUuid = ref<string | null>(null);

/** Centésimas exactas (BigInt) de una cadena decimal con cualquier escala. */
const aCentavos = (v: string): bigint => centavosExactos(redondearCadena(v, 2));

const periodos = useConsulta<PeriodoCobranza[]>(async (senal) => {
    const lista = (await cobranzaApi.periodos(senal)).data;

    return [...lista].sort((a, b) => b.desde.localeCompare(a.desde));
});

watch(
    () => periodos.datos.value,
    (l) => {
        if (l?.length && !periodoUuid.value) {
            periodoUuid.value = l[0]!.uuid;
        }
    },
);

const periodo = computed(() => periodos.datos.value?.find((p) => p.uuid === periodoUuid.value) ?? null);

const efectividad = useConsulta<FilaEfectividad[]>(
    async (senal) => (periodoUuid.value ? (await cobranzaApi.efectividad(periodoUuid.value, alcance.value, senal)).data : []),
    { dependencias: [periodoUuid, alcance], inmediata: false },
);

/** Orden por efectividad (comparación exacta de cadenas decimales vía centavos). */
const filas = computed(() =>
    [...(efectividad.datos.value ?? [])].sort((a, b) => {
        const pa = a.porcentaje_efectividad === null ? -1n : aCentavos(a.porcentaje_efectividad);
        const pb = b.porcentaje_efectividad === null ? -1n : aCentavos(b.porcentaje_efectividad);

        return pb > pa ? 1 : pb < pa ? -1 : 0;
    }),
);

/** Solo para dibujar barras: número aproximado del monto (nunca se usa para calcular). */
const aNumero = (v: string | null): number => (v === null ? 0 : Number(aCentavos(v)) / 100);

const grafica = computed<FilaGrafica[]>(() =>
    [...filas.value]
        .sort((a, b) => (aCentavos(b.monto_meta) > aCentavos(a.monto_meta) ? 1 : -1))
        .slice(0, 12)
        .map((f) => ({ etiqueta: f.alcance_nombre ?? 'Sin nombre', valores: [aNumero(f.monto_meta), aNumero(f.cobrado_total)] })),
);

const formatoMonto = (v: number): string => formatearMontoCompacto(v.toFixed(2), moneda.value);

const ALCANCES = [
    { valor: 'gestor' as const, etiqueta: 'Por gestor' },
    { valor: 'ruta' as const, etiqueta: 'Por ruta' },
    { valor: 'sucursal' as const, etiqueta: 'Por sucursal' },
];

function proporcion(f: FilaEfectividad): number {
    if (f.porcentaje_efectividad === null) {
        return 0;
    }

    return Math.min(1, Number(aCentavos(f.porcentaje_efectividad)) / 10000);
}

function rolEfectividad(f: FilaEfectividad): 'positivo' | 'pendiente' | 'vencido' | 'neutro' {
    if (f.porcentaje_efectividad === null) {
        return 'neutro';
    }

    const c = aCentavos(f.porcentaje_efectividad);

    return c >= 9000n ? 'positivo' : c >= 7000n ? 'pendiente' : 'vencido';
}
</script>

<template>
    <Head title="Efectividad de cobranza" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <EncabezadoPagina titulo="Efectividad de cobranza">
            <template #acciones>
                <label for="periodo" class="sr-only">Periodo</label>
                <select id="periodo" v-model="periodoUuid" class="h-control w-56 rounded-md border border-input bg-card px-2 text-sm">
                    <option v-for="p in periodos.datos.value ?? []" :key="p.uuid" :value="p.uuid">{{ p.nombre }}</option>
                </select>
                <Segmentos v-model="alcance" :opciones="ALCANCES" etiqueta="Agrupar efectividad" />
            </template>
        </EncabezadoPagina>

        <EstadoError v-if="periodos.error.value" :error="periodos.error.value" @reintentar="periodos.recargar" />
        <EstadoVacio
            v-else-if="periodos.datos.value && periodos.datos.value.length === 0"
            titulo="Aún no hay periodos de cobranza"
            :icono="Target"
        />

        <template v-else>
            <p v-if="periodo" class="-mt-3 text-sm text-muted-foreground">
                <Fecha :valor="periodo.desde" /> al <Fecha :valor="periodo.hasta" /> ·
                <InsigniaEstado :estado="periodo.estado" />
            </p>

            <EstadoError v-if="efectividad.error.value" :error="efectividad.error.value" @reintentar="efectividad.recargar" />
            <div v-else-if="efectividad.cargando.value && !efectividad.datos.value" class="grid gap-4 xl:grid-cols-12">
                <div class="h-80 animate-pulso rounded-lg bg-muted xl:col-span-7" />
                <div class="h-80 animate-pulso rounded-lg bg-muted xl:col-span-5" />
            </div>
            <EstadoVacio v-else-if="filas.length === 0" titulo="Sin metas en este periodo" :icono="ChartColumn" />

            <div v-else class="grid gap-4 xl:grid-cols-12">
                <section class="space-y-3 rounded-lg border bg-card p-4 xl:col-span-7" aria-labelledby="t-meta-cobrado">
                    <h2 id="t-meta-cobrado" class="text-subtitulo">Meta contra cobrado</h2>
                    <GraficaBarras
                        :key="`${periodoUuid}-${alcance}`"
                        :filas="grafica"
                        :series="['Meta', 'Cobrado']"
                        titulo="Meta contra cobrado"
                        :alto="300"
                        :formato="formatoMonto"
                    />
                </section>

                <section class="space-y-2 rounded-lg border bg-card p-4 xl:col-span-5" aria-labelledby="t-ranking">
                    <h2 id="t-ranking" class="flex items-center gap-2 text-subtitulo">
                        <Trophy class="size-4 text-primary" aria-hidden="true" /> Ranking
                    </h2>
                    <TransitionGroup tag="ol" name="lista" class="divide-y">
                        <li v-for="(f, i) in filas" :key="f.alcance_uuid ?? `${i}`" class="grid grid-cols-[1.5rem_minmax(0,1fr)_auto] items-center gap-3 py-2.5">
                            <span class="cifra text-sm text-muted-foreground">{{ i + 1 }}</span>
                            <div class="min-w-0 space-y-1">
                                <p class="truncate text-sm font-medium">{{ f.alcance_nombre ?? 'Sin nombre' }}</p>
                                <div class="h-1.5 overflow-hidden rounded-full bg-muted">
                                    <div
                                        class="h-full origin-left animate-entrar rounded-full"
                                        :class="{
                                            'bg-positivo': rolEfectividad(f) === 'positivo',
                                            'bg-pendiente': rolEfectividad(f) === 'pendiente',
                                            'bg-vencido': rolEfectividad(f) === 'vencido',
                                        }"
                                        :style="{ transform: `scaleX(${proporcion(f)})`, animationDelay: `${Math.min(i, 10) * 30}ms` }"
                                    />
                                </div>
                                <p class="text-xs text-muted-foreground">
                                    <Monto :valor="f.cobrado_total" :moneda="moneda" compacto /> de <Monto :valor="f.monto_meta" :moneda="moneda" compacto /> ·
                                    {{ formatearEntero(f.contratos_cobrados) }}/{{ formatearEntero(f.contratos_meta) }} contratos
                                </p>
                            </div>
                            <span class="cifra w-16 text-right text-base font-semibold">{{ formatearPorcentaje(f.porcentaje_efectividad) }}</span>
                        </li>
                    </TransitionGroup>
                </section>

                <section class="overflow-x-auto rounded-lg border bg-card xl:col-span-12" aria-labelledby="t-desglose">
                    <h2 id="t-desglose" class="px-4 pt-4 text-subtitulo">Desglose por cartera</h2>
                    <table class="mt-2 w-full text-tabla">
                        <thead class="border-y bg-muted/40 text-left text-meta text-muted-foreground">
                            <tr>
                                <th class="px-3 py-2 font-medium">Nombre</th>
                                <th class="px-3 py-2 text-right font-medium">Meta</th>
                                <th class="px-3 py-2 text-right font-medium">Sana</th>
                                <th class="px-3 py-2 text-right font-medium">Atraso</th>
                                <th class="px-3 py-2 text-right font-medium">Vencida</th>
                                <th class="px-3 py-2 text-right font-medium">Total cobrado</th>
                                <th class="px-3 py-2 text-right font-medium">% sano</th>
                                <th class="px-3 py-2 text-right font-medium">Efectividad</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(f, i) in filas" :key="f.alcance_uuid ?? `${i}`" class="h-fila border-b last:border-0">
                                <td class="px-3">{{ f.alcance_nombre ?? 'Sin nombre' }}</td>
                                <td class="px-3 text-right"><Monto :valor="f.monto_meta" :moneda="moneda" /></td>
                                <td class="px-3 text-right"><Monto :valor="f.cobrado_sano" :moneda="moneda" /></td>
                                <td class="px-3 text-right"><Monto :valor="f.cobrado_atraso" :moneda="moneda" /></td>
                                <td class="px-3 text-right"><Monto :valor="f.cobrado_vencido" :moneda="moneda" /></td>
                                <td class="px-3 text-right font-semibold"><Monto :valor="f.cobrado_total" :moneda="moneda" /></td>
                                <td class="cifra px-3 text-right">{{ formatearPorcentaje(f.porcentaje_sano) }}</td>
                                <td class="px-3 text-right">
                                    <InsigniaEstado :estado="rolEfectividad(f)" :rol="rolEfectividad(f)" :etiqueta="formatearPorcentaje(f.porcentaje_efectividad)" />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </section>
            </div>
        </template>
    </div>
</template>
