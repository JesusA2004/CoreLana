<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { ArrowLeft, Building2, ChartPie, FileSpreadsheet, PiggyBank, Receipt, TrendingDown, Users } from '@lucide/vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import GraficaBarras from '@/components/nucleo/graficas/GraficaBarras.vue';
import Monto from '@/components/nucleo/Monto.vue';
import TarjetaKpi from '@/components/nucleo/TarjetaKpi.vue';
import GeneradorReporte from '@/components/reportes/GeneradorReporte.vue';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { gastosApi } from '@/lib/api/gastos';
import type { GrupoResumen } from '@/lib/api/gastos';
import { organizacionApi } from '@/lib/api/reportes';
import { aCentavos } from '@/lib/decimalVista';
import { formatearEntero, formatearMontoCompacto, hoyIso } from '@/lib/formato';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Gastos', href: '/gastos' },
            { title: 'Resumen', href: '/gastos/resumen' },
        ],
    },
});

const { puede } = usePermisos();

const hoy = hoyIso();
const desde = ref(`${hoy.slice(0, 8)}01`);
const hasta = ref(hoy);
const elegidas = ref<string[]>([]);
const agrupar = ref<'clasificacion' | 'categoria' | 'sucursal'>('clasificacion');
const pestana = ref<'resumen' | 'colaborador' | 'lendus'>('resumen');

const sucursales = useConsulta((s) => organizacionApi.sucursales(s).then((r) => r.data).catch(() => []));
const rangoValido = computed(() => Boolean(desde.value && hasta.value && hasta.value >= desde.value));

const resumen = useConsulta(
    (s) =>
        rangoValido.value
            ? gastosApi.resumen({ desde: desde.value, hasta: hasta.value, agrupar: agrupar.value, sucursales: elegidas.value.length ? elegidas.value : undefined }, s).then((r) => r.data)
            : Promise.resolve(null),
    { dependencias: [desde, hasta, agrupar, elegidas] },
);

const lendus = useConsulta(
    (s) =>
        rangoValido.value && puede('gastos.gasto.exportar')
            ? gastosApi.exportacionLendus({ desde: desde.value, hasta: hasta.value, limite: 200, sucursales: elegidas.value.length ? elegidas.value : undefined }, s).then((r) => r.data)
            : Promise.resolve(null),
    { inmediata: false, dependencias: [desde, hasta, elegidas] },
);

function verPestana(p: typeof pestana.value): void {
    pestana.value = p;

    if (p === 'lendus' && !lendus.datos.value && !lendus.cargando.value) {
        void lendus.recargar();
    }
}

function nombreGrupo(g: GrupoResumen): string {
    const v = agrupar.value === 'clasificacion' ? g.cl_nombre : agrupar.value === 'categoria' ? g.c_nombre : g.s_nombre;

    return typeof v === 'string' && v ? v : 'Sin clasificar';
}

const grupos = computed(() => [...(resumen.datos.value?.grupos ?? [])].sort((a, b) => (aCentavos(b.monto_empresa) > aCentavos(a.monto_empresa) ? 1 : -1)));

/** Para la gráfica: pesos enteros (proporción visual); las cifras exactas van en la tabla. */
const filasGrafica = computed(() => grupos.value.slice(0, 12).map((g) => ({ etiqueta: nombreGrupo(g), valores: [Number(aCentavos(g.monto_empresa) / 100n)] })));

function participacion(g: GrupoResumen): number {
    const total = aCentavos(resumen.datos.value?.kpi.total ?? '0');

    return total === 0n ? 0 : Number((aCentavos(g.monto_empresa) * 1000n) / total) / 10;
}

function alternar(uuid: string): void {
    elegidas.value = elegidas.value.includes(uuid) ? elegidas.value.filter((x) => x !== uuid) : [...elegidas.value, uuid];
}

const previos = computed(() => ({ desde: desde.value, hasta: hasta.value, sucursales: elegidas.value }));
const TITULOS_LENDUS = computed(() => {
    const t = lendus.datos.value?.titulo;

    return Array.isArray(t) ? t : t ? [t] : [];
});

function celda(fila: Record<string, unknown> | unknown[], encabezado: string, i: number): string {
    const v = Array.isArray(fila) ? fila[i] : fila[encabezado];

    return v === null || v === undefined ? '' : String(v);
}
</script>

<template>
    <Head title="Resumen de gastos" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <EncabezadoPagina titulo="Resumen de gastos">
            <template #antes>
                <Link href="/gastos" class="inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground">
                    <ArrowLeft class="size-3.5" aria-hidden="true" />Gastos
                </Link>
            </template>
        </EncabezadoPagina>

        <section class="flex flex-wrap items-end gap-3 rounded-lg border bg-card p-3" aria-label="Filtros">
            <div class="space-y-1">
                <label for="r-desde" class="text-xs text-muted-foreground">Desde</label>
                <input id="r-desde" v-model="desde" type="date" :max="hasta" class="h-control rounded-md border border-input bg-card px-3 text-sm" />
            </div>
            <div class="space-y-1">
                <label for="r-hasta" class="text-xs text-muted-foreground">Hasta</label>
                <input id="r-hasta" v-model="hasta" type="date" :min="desde" class="h-control rounded-md border border-input bg-card px-3 text-sm" />
            </div>
            <div v-if="(sucursales.datos.value ?? []).length > 1" class="flex min-w-0 flex-1 flex-wrap gap-1.5" role="group" aria-label="Sucursales">
                <button
                    v-for="s in sucursales.datos.value"
                    :key="s.uuid"
                    type="button"
                    :aria-pressed="elegidas.includes(s.uuid)"
                    :class="[
                        'h-7 rounded-full border px-3 text-xs transition-[background-color,color,transform] duration-(--dur-rapida) active:scale-[0.97]',
                        elegidas.includes(s.uuid) ? 'border-primary bg-primary text-primary-foreground' : 'bg-card hover:bg-muted',
                    ]"
                    @click="alternar(s.uuid)"
                >
                    {{ s.nombre }}
                </button>
            </div>
            <p v-if="!rangoValido" class="w-full text-sm text-negativo">La fecha "hasta" no puede ser anterior a "desde".</p>
        </section>

        <div class="inline-flex self-start rounded-md border bg-card p-0.5" role="tablist" aria-label="Vista">
            <button
                v-for="p in [
                    { v: 'resumen', t: 'Resumen', i: ChartPie, ok: true },
                    { v: 'colaborador', t: 'Costo por colaborador', i: Users, ok: puede('reportes.costo_por_colaborador.solicitar') || puede('reportes.costo_por_sucursal.solicitar') },
                    { v: 'lendus', t: 'Exportación Lendus', i: FileSpreadsheet, ok: puede('gastos.gasto.exportar') || puede('reportes.gastos_lendus.solicitar') },
                ] as const"
                v-show="p.ok"
                :key="p.v"
                type="button"
                role="tab"
                :aria-selected="pestana === p.v"
                :class="[
                    'flex h-8 items-center gap-1.5 rounded px-3 text-sm transition-colors duration-(--dur-rapida)',
                    pestana === p.v ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground',
                ]"
                @click="verPestana(p.v)"
            >
                <component :is="p.i" class="size-4" aria-hidden="true" />{{ p.t }}
            </button>
        </div>

        <Transition name="desvanecer" mode="out-in">
            <div v-if="pestana === 'resumen'" key="resumen" class="space-y-5">
                <EstadoError v-if="resumen.error.value" :error="resumen.error.value" @reintentar="resumen.recargar" />
                <template v-else>
                    <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="Indicadores">
                        <TarjetaKpi etiqueta="Gasto a cargo de la empresa" :icono="Receipt" :cargando="resumen.cargando.value && !resumen.datos.value">
                            <Monto :valor="resumen.datos.value?.kpi.total ?? '0'" tamano="xl" />
                        </TarjetaKpi>
                        <TarjetaKpi etiqueta="OPEX" :icono="TrendingDown" :cargando="resumen.cargando.value && !resumen.datos.value">
                            <Monto :valor="resumen.datos.value?.kpi.opex ?? '0'" tamano="xl" />
                        </TarjetaKpi>
                        <TarjetaKpi etiqueta="Cuenta para EBITDA" :icono="PiggyBank" :cargando="resumen.cargando.value && !resumen.datos.value">
                            <Monto :valor="resumen.datos.value?.kpi.ebitda ?? '0'" tamano="xl" />
                        </TarjetaKpi>
                        <TarjetaKpi etiqueta="Fuera de OPEX" :icono="Building2" :cargando="resumen.cargando.value && !resumen.datos.value">
                            <Monto :valor="resumen.datos.value?.kpi.excluido_opex ?? '0'" tamano="xl" />
                        </TarjetaKpi>
                    </section>

                    <section class="space-y-3 rounded-lg border bg-card p-4">
                        <header class="flex flex-wrap items-center justify-between gap-2">
                            <h2 class="text-subtitulo">Por {{ agrupar === 'clasificacion' ? 'clasificación' : agrupar }}</h2>
                            <div class="inline-flex rounded-md border bg-muted/50 p-0.5" role="tablist" aria-label="Agrupar por">
                                <button
                                    v-for="a in [
                                        { v: 'clasificacion', t: 'Clasificación' },
                                        { v: 'categoria', t: 'Categoría' },
                                        { v: 'sucursal', t: 'Sucursal' },
                                    ] as const"
                                    :key="a.v"
                                    type="button"
                                    role="tab"
                                    :aria-selected="agrupar === a.v"
                                    :class="['h-7 rounded px-2.5 text-xs transition-colors', agrupar === a.v ? 'bg-card shadow-sm' : 'text-muted-foreground hover:text-foreground']"
                                    @click="agrupar = a.v"
                                >
                                    {{ a.t }}
                                </button>
                            </div>
                        </header>

                        <div v-if="resumen.cargando.value && !resumen.datos.value" class="h-64 animate-pulso rounded-md bg-muted" />
                        <EstadoVacio v-else-if="grupos.length === 0" titulo="No hay gastos aplicados en este rango" :icono="Receipt" />
                        <div v-else class="grid gap-5 xl:grid-cols-5">
                            <GraficaBarras
                                :key="agrupar"
                                class="xl:col-span-3"
                                titulo="Gasto a cargo de la empresa por grupo"
                                :filas="filasGrafica"
                                :series="['A cargo de la empresa']"
                                :formato="(v: number) => formatearMontoCompacto(String(v))"
                            />
                            <ul class="divide-y xl:col-span-2">
                                <li v-for="(g, i) in grupos" :key="i" class="space-y-1.5 py-2.5">
                                    <p class="flex items-baseline justify-between gap-3 text-sm">
                                        <span class="min-w-0 truncate">{{ nombreGrupo(g) }}</span>
                                        <Monto :valor="g.monto_empresa" class="font-medium" />
                                    </p>
                                    <div class="flex items-center gap-2">
                                        <div class="h-1.5 flex-1 overflow-hidden rounded-full bg-muted">
                                            <div
                                                class="h-full origin-left animate-entrar rounded-full bg-(--chart-1)"
                                                :style="{ transform: `scaleX(${participacion(g) / 100})`, animationDelay: `${i * 30}ms` }"
                                            />
                                        </div>
                                        <span class="cifra w-12 text-right text-xs text-muted-foreground">{{ participacion(g).toFixed(1) }} %</span>
                                        <span class="cifra w-16 text-right text-xs text-muted-foreground">{{ formatearEntero(g.gastos) }} gastos</span>
                                    </div>
                                </li>
                            </ul>
                        </div>
                    </section>
                </template>
            </div>

            <div v-else-if="pestana === 'colaborador'" key="colaborador" class="grid gap-4 xl:grid-cols-2">
                <section v-if="puede('reportes.costo_por_colaborador.solicitar')" class="space-y-3 rounded-lg border bg-card p-4">
                    <h2 class="flex items-center gap-2 text-subtitulo"><Users class="size-4 text-primary" aria-hidden="true" />Costo por colaborador</h2>
                    <GeneradorReporte tipo="costo_por_colaborador" :previos="previos" />
                </section>
                <section v-if="puede('reportes.costo_por_sucursal.solicitar')" class="space-y-3 rounded-lg border bg-card p-4">
                    <h2 class="flex items-center gap-2 text-subtitulo"><Building2 class="size-4 text-primary" aria-hidden="true" />Costo por sucursal</h2>
                    <GeneradorReporte tipo="costo_por_sucursal" :previos="previos" />
                </section>
            </div>

            <div v-else key="lendus" class="space-y-4">
                <section v-if="puede('reportes.gastos_lendus.solicitar')" class="space-y-3 rounded-lg border bg-card p-4">
                    <h2 class="flex items-center gap-2 text-subtitulo"><FileSpreadsheet class="size-4 text-info" aria-hidden="true" />Gastos (compatible Lendus)</h2>
                    <GeneradorReporte tipo="gastos_lendus" :previos="previos" />
                </section>

                <section v-if="puede('gastos.gasto.exportar')" class="space-y-3 rounded-lg border bg-card p-4">
                    <header class="flex flex-wrap items-baseline justify-between gap-2">
                        <h2 class="text-subtitulo">Vista previa</h2>
                        <span class="text-xs text-muted-foreground"><Fecha :valor="desde" /> – <Fecha :valor="hasta" /></span>
                    </header>
                    <EstadoError v-if="lendus.error.value" :error="lendus.error.value" compacto @reintentar="lendus.recargar" />
                    <div v-else-if="lendus.cargando.value && !lendus.datos.value" class="h-40 animate-pulso rounded-md bg-muted" />
                    <EstadoVacio v-else-if="!lendus.datos.value?.filas.length" titulo="No hay gastos en este rango" :icono="FileSpreadsheet" />
                    <template v-else>
                        <p v-for="(t, i) in TITULOS_LENDUS" :key="i" class="text-sm" :class="i === 0 ? 'font-medium' : 'text-muted-foreground'">{{ t }}</p>
                        <div class="max-h-[28rem] overflow-auto rounded-md border">
                            <table class="w-full text-tabla whitespace-nowrap">
                                <thead class="sticky top-0 bg-muted text-left text-xs">
                                    <tr>
                                        <th v-for="h in lendus.datos.value.encabezados" :key="h" scope="col" class="px-3 py-2 font-medium">{{ h }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    <tr v-for="(f, i) in lendus.datos.value.filas" :key="i" class="h-9">
                                        <td v-for="(h, j) in lendus.datos.value.encabezados" :key="h" class="px-3">{{ celda(f, h, j) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <p v-if="lendus.datos.value.truncado" class="text-xs text-muted-foreground">
                            Se muestran las primeras {{ formatearEntero(lendus.datos.value.filas.length) }} filas. El archivo completo sale con «Generar reporte».
                        </p>
                    </template>
                </section>
            </div>
        </Transition>
    </div>
</template>
