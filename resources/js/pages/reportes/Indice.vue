<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { useIntervalFn } from '@vueuse/core';
import { computed, onMounted, ref } from 'vue';
import type { Component } from 'vue';
import { ArrowRight, CalendarRange, Download, FileClock, FileSpreadsheet, Landmark, Receipt, RefreshCw, Search, Users } from '@lucide/vue';
import { toast } from 'vue-sonner';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import PanelDetalle from '@/components/nucleo/PanelDetalle.vue';
import GeneradorReporte from '@/components/reportes/GeneradorReporte.vue';
import { familiaReporte } from '@/components/reportes/parametros';
import type { ValoresParametros } from '@/components/reportes/parametros';
import { Button } from '@/components/ui/button';
import { useConsulta } from '@/composables/useConsulta';
import { usePuede } from '@/composables/usePuede';
import { mensajeDeError } from '@/lib/api';
import { descargarSolicitud, reportesApi } from '@/lib/api/reportes';
import type { SolicitudReporte, TipoReporte } from '@/lib/api/reportes';
import { formatearEntero } from '@/lib/formato';

defineOptions({ layout: { breadcrumbs: [{ title: 'Reportes', href: '/reportes' }] } });

const puedeTodas = usePuede('reportes.solicitud.ver_todas');
const puedeCortes = usePuede('reportes.corte.ver');
const puedeDescargar = usePuede('reportes.solicitud.descargar');

const tipos = useConsulta((s) => reportesApi.tipos(s).then((r) => r.data));
const busqueda = ref('');

type Familia = 'lendus' | 'cartera' | 'gastos' | 'otros';
const FAMILIAS: { clave: Familia; titulo: string; icono: Component }[] = [
    { clave: 'lendus', titulo: 'Compatibles con Lendus', icono: FileSpreadsheet },
    { clave: 'cartera', titulo: 'Cartera', icono: Landmark },
    { clave: 'gastos', titulo: 'Gastos y costos', icono: Receipt },
    { clave: 'otros', titulo: 'Control', icono: FileClock },
];

const grupos = computed(() => {
    const q = busqueda.value.trim().toLowerCase();
    const lista = (tipos.datos.value ?? []).filter((t) => !q || t.nombre.toLowerCase().includes(q) || (t.descripcion ?? '').toLowerCase().includes(q));

    return FAMILIAS.map((f) => ({ ...f, tipos: lista.filter((t) => familiaReporte(t.clave) === f.clave) })).filter((g) => g.tipos.length > 0);
});

const ICONO_TIPO: Record<string, Component> = { costo_por_colaborador: Users, opex_por_periodo: CalendarRange };

// Panel de generación
const elegido = ref<TipoReporte | null>(null);
const previos = ref<ValoresParametros>({});
const abierto = computed({
    get: () => elegido.value !== null,
    set: (v: boolean) => {
        if (!v) {
            elegido.value = null;
        }
    },
});

function abrir(t: TipoReporte, valores: ValoresParametros = {}): void {
    previos.value = valores;
    elegido.value = t;
}

// Historial
const todas = ref(false);
const historial = useConsulta((s) => reportesApi.solicitudes({ todas: todas.value || undefined }, s).then((r) => r.data), {
    dependencias: [todas],
});
const hayActivas = computed(() => (historial.datos.value ?? []).some((s) => s.estado === 'en_cola' || s.estado === 'procesando'));

useIntervalFn(() => {
    if (hayActivas.value && !historial.cargando.value) {
        void historial.recargar();
    }
}, 4000);

const nombreTipo = (clave: string) => tipos.datos.value?.find((t) => t.clave === clave)?.nombre ?? clave.replace(/_/g, ' ');

const descargando = ref<string | null>(null);

async function descargar(s: SolicitudReporte): Promise<void> {
    descargando.value = s.uuid;

    try {
        await descargarSolicitud(s.uuid);
    } catch (e) {
        toast.error(mensajeDeError(e));
    } finally {
        descargando.value = null;
    }
}

function tamano(bytes: number | null): string {
    if (!bytes) {
        return '';
    }

    return bytes < 1024 * 1024 ? `${formatearEntero(Math.ceil(bytes / 1024))} KB` : `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}

function porcentaje(s: SolicitudReporte): number {
    return Math.max(0, Math.min(100, Number(s.porcentaje ?? 0)));
}

// Enlace directo: /reportes?tipo=cartera_corte&corte=<uuid>
onMounted(() => {
    const url = new URL(window.location.href);
    const tipo = url.searchParams.get('tipo');

    if (!tipo) {
        return;
    }

    const valores: ValoresParametros = {};

    for (const [k, v] of url.searchParams.entries()) {
        if (k !== 'tipo') {
            valores[k] = v;
        }
    }

    const intentar = () => {
        const t = tipos.datos.value?.find((x) => x.clave === tipo);

        if (t) {
            abrir(t, valores);
        }
    };

    if (tipos.datos.value) {
        intentar();
    } else {
        const detener = setInterval(() => {
            if (tipos.datos.value || tipos.error.value) {
                clearInterval(detener);
                intentar();
            }
        }, 100);
    }
});
</script>

<template>
    <Head title="Reportes" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <EncabezadoPagina titulo="Reportes">
            <template #acciones>
                <Button v-if="puedeCortes" variant="outline" as-child>
                    <Link href="/reportes/cortes"><CalendarRange class="size-4" aria-hidden="true" />Cortes</Link>
                </Button>
            </template>
        </EncabezadoPagina>

        <div class="grid gap-6 xl:grid-cols-12">
            <section class="space-y-5 xl:col-span-8" aria-label="Catálogo de reportes">
                <div class="relative max-w-sm">
                    <Search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
                    <input
                        v-model="busqueda"
                        type="search"
                        placeholder="Buscar reporte"
                        aria-label="Buscar reporte"
                        class="h-control w-full rounded-md border border-input bg-card pr-3 pl-9 text-sm focus-visible:ring-2 focus-visible:ring-ring/40 focus-visible:outline-none"
                    />
                </div>

                <EstadoError v-if="tipos.error.value" :error="tipos.error.value" @reintentar="tipos.recargar" />
                <div v-else-if="tipos.cargando.value && !tipos.datos.value" class="grid gap-3 sm:grid-cols-2">
                    <div v-for="n in 6" :key="n" class="h-28 animate-pulso rounded-lg bg-muted" />
                </div>
                <EstadoVacio
                    v-else-if="grupos.length === 0"
                    :titulo="busqueda ? 'Ningún reporte coincide' : 'No tienes reportes disponibles'"
                    :descripcion="busqueda ? 'Prueba con otra palabra.' : 'Pide a tu administrador el permiso del reporte que necesitas.'"
                    :icono="FileSpreadsheet"
                />

                <div v-for="(g, gi) in grupos" :key="g.clave" class="space-y-2.5">
                    <h2 class="flex items-center gap-2 text-meta text-muted-foreground">
                        <component :is="g.icono" class="size-4" aria-hidden="true" />{{ g.titulo }}
                    </h2>
                    <ul class="grid gap-3 sm:grid-cols-2">
                        <li
                            v-for="(t, i) in g.tipos"
                            :key="t.clave"
                            class="animate-entrar"
                            :style="{ animationDelay: `${Math.min((gi * 3 + i) * 35, 300)}ms` }"
                        >
                            <button
                                type="button"
                                class="tarjeta-reporte group relative flex h-full w-full flex-col gap-2 overflow-hidden rounded-lg border bg-card p-4 text-left transition-[border-color,box-shadow,transform] duration-(--dur-rapida) ease-(--ease-estandar) hover:-translate-y-0.5 hover:border-primary/50 hover:shadow-e1 focus-visible:ring-2 focus-visible:ring-ring/50 focus-visible:outline-none active:translate-y-0"
                                @click="abrir(t)"
                            >
                                <span class="flex items-start gap-3">
                                    <span
                                        :class="[
                                            'flex size-9 shrink-0 items-center justify-center rounded-md transition-colors duration-(--dur-rapida)',
                                            g.clave === 'lendus' ? 'bg-info-tenue text-info' : 'bg-accent text-primary group-hover:bg-primary group-hover:text-primary-foreground',
                                        ]"
                                    >
                                        <component :is="ICONO_TIPO[t.clave] ?? g.icono" class="size-[18px]" :stroke-width="1.75" aria-hidden="true" />
                                    </span>
                                    <span class="min-w-0 flex-1">
                                        <span class="block font-medium">{{ t.nombre }}</span>
                                        <span v-if="t.descripcion" class="mt-0.5 line-clamp-2 block text-sm text-muted-foreground">{{ t.descripcion }}</span>
                                    </span>
                                    <ArrowRight
                                        class="size-4 shrink-0 -translate-x-1 text-muted-foreground opacity-0 transition-[opacity,transform] duration-(--dur-rapida) group-hover:translate-x-0 group-hover:opacity-100"
                                        aria-hidden="true"
                                    />
                                </span>
                                <span class="mt-auto flex flex-wrap gap-1.5 pt-1">
                                    <span v-for="f in t.formatos" :key="f" class="clave rounded border px-1.5 text-[10px] text-muted-foreground uppercase">{{ f }}</span>
                                    <span v-if="t.layout_fijo" class="rounded bg-info-tenue px-1.5 text-[10px] text-info">Layout fijo</span>
                                </span>
                            </button>
                        </li>
                    </ul>
                </div>
            </section>

            <aside class="space-y-3 xl:col-span-4" aria-labelledby="t-historial">
                <header class="flex items-center justify-between gap-2">
                    <h2 id="t-historial" class="text-subtitulo">{{ todas ? 'Reportes de la empresa' : 'Mis reportes' }}</h2>
                    <div class="flex items-center gap-1">
                        <button
                            v-if="puedeTodas"
                            type="button"
                            class="h-7 rounded-md border px-2 text-xs transition-colors hover:bg-muted"
                            :aria-pressed="todas"
                            @click="todas = !todas"
                        >
                            {{ todas ? 'Solo míos' : 'Toda la empresa' }}
                        </button>
                        <Button variant="ghost" size="icon-sm" aria-label="Actualizar" :disabled="historial.cargando.value" @click="historial.recargar">
                            <RefreshCw :class="['size-4', historial.cargando.value ? 'animate-spin' : '']" aria-hidden="true" />
                        </Button>
                    </div>
                </header>

                <div class="rounded-lg border bg-card">
                    <EstadoError v-if="historial.error.value" :error="historial.error.value" compacto @reintentar="historial.recargar" />
                    <div v-else-if="historial.cargando.value && !historial.datos.value" class="space-y-2 p-3">
                        <div v-for="n in 4" :key="n" class="h-14 animate-pulso rounded bg-muted" />
                    </div>
                    <EstadoVacio
                        v-else-if="(historial.datos.value ?? []).length === 0"
                        titulo="Aún no has generado reportes"
                        :icono="FileClock"
                    />
                    <TransitionGroup v-else tag="ul" name="lista" class="relative divide-y">
                        <li v-for="s in historial.datos.value" :key="s.uuid" class="flex items-center gap-3 px-3 py-2.5">
                            <div class="min-w-0 flex-1 space-y-1">
                                <p class="truncate text-sm font-medium">{{ nombreTipo(s.tipo_reporte) }}</p>
                                <p class="flex flex-wrap items-center gap-x-2 text-xs text-muted-foreground">
                                    <Fecha :valor="s.solicitado_en" modo="relativo" />
                                    <span class="clave uppercase">{{ s.formato }}</span>
                                    <span v-if="s.tamano_bytes">{{ tamano(s.tamano_bytes) }}</span>
                                </p>
                                <div
                                    v-if="s.estado === 'procesando' || s.estado === 'en_cola'"
                                    class="h-1 overflow-hidden rounded-full bg-muted"
                                    role="progressbar"
                                    :aria-valuenow="porcentaje(s)"
                                    aria-valuemin="0"
                                    aria-valuemax="100"
                                >
                                    <div
                                        class="h-full origin-left rounded-full bg-primary transition-transform duration-(--dur-lenta)"
                                        :style="{ transform: `scaleX(${porcentaje(s) / 100})` }"
                                    />
                                </div>
                                <p v-if="s.estado === 'fallido' && s.error" class="text-xs text-negativo">{{ s.error }}</p>
                            </div>
                            <InsigniaEstado v-if="s.estado !== 'completado'" :estado="s.estado" />
                            <Button
                                v-else-if="puedeDescargar"
                                variant="outline"
                                size="icon-sm"
                                :aria-label="`Descargar ${nombreTipo(s.tipo_reporte)}`"
                                :disabled="descargando === s.uuid"
                                @click="descargar(s)"
                            >
                                <Download class="size-4" aria-hidden="true" />
                            </Button>
                        </li>
                    </TransitionGroup>
                </div>
            </aside>
        </div>
    </div>

    <PanelDetalle v-model:abierto="abierto" :titulo="elegido?.nombre ?? ''" :descripcion="elegido?.descripcion ?? undefined">
        <GeneradorReporte v-if="elegido" :key="elegido.clave" :tipo="elegido.clave" :previos="previos" @creada="historial.recargar" @terminada="historial.recargar" />
    </PanelDetalle>
</template>
