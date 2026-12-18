<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import { useDebounceFn } from '@vueuse/core';
import { AnimatePresence, motion, MotionConfig } from 'motion-v';
import { computed, reactive, ref, watch } from 'vue';
import {
    AlarmClock,
    Download,
    Hand,
    Inbox,
    Layers,
    RefreshCw,
    UserRound,
} from '@lucide/vue';
import { toast } from 'vue-sonner';
import { CLASE_CAMPO } from '@/components/originacion/estilos';
import PanelCaso from '@/components/revisiones/PanelCaso.vue';
import TemporizadorSla from '@/components/revisiones/TemporizadorSla.vue';
import {
    TRAMOS_ANTIGUEDAD,
    antiguedad,
    etiquetaTipo,
} from '@/components/revisiones/sla';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import GraficaBarras from '@/components/nucleo/graficas/GraficaBarras.vue';
import Monto from '@/components/nucleo/Monto.vue';
import TarjetaKpi from '@/components/nucleo/TarjetaKpi.vue';
import { Button } from '@/components/ui/button';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { mensajeDeError } from '@/lib/api';
import { revisionesApi } from '@/lib/api/revisiones';
import type { CasoRevision } from '@/lib/api/revisiones';
import { formatearEntero } from '@/lib/formato';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Originación', href: '/revisiones' },
            { title: 'Bandeja de revisiones', href: '/revisiones' },
        ],
    },
});

const { puede } = usePermisos();
const yo = computed(() => String(usePage().props.auth?.usuario?.uuid ?? ''));
const verMetricas = puede('revisiones.metricas.ver');

// ── Filtros ───────────────────────────────────────────────────────────────────
const filtro = reactive({
    tipo: '',
    asignado: '',
    vencidos: false,
    estado: 'vigentes',
});

function consulta(): Record<string, string | boolean | undefined> {
    return {
        tipo: filtro.tipo || undefined,
        asignado: filtro.asignado || undefined,
        vencidos: filtro.vencidos ? true : undefined,
        estado: filtro.estado,
    };
}

// ── Casos (cursor; "Cargar más" acumula) ────────────────────────────────────────
const casos = ref<CasoRevision[]>([]);
const siguiente = ref<string | null>(null);
const cargando = ref(false);
const error = ref<unknown>(null);
let control: AbortController | null = null;

async function cargar(acumular = false): Promise<void> {
    control?.abort();
    const actual = new AbortController();
    control = actual;
    cargando.value = true;
    error.value = null;

    try {
        const r = await revisionesApi.casos(
            {
                ...consulta(),
                cursor: acumular ? (siguiente.value ?? undefined) : undefined,
                por_pagina: 50,
            },
            actual.signal,
        );

        if (!actual.signal.aborted) {
            casos.value = acumular ? [...casos.value, ...r.data] : r.data;
            siguiente.value = r.meta.siguiente_cursor;
        }
    } catch (e) {
        if (!(e instanceof DOMException && e.name === 'AbortError')) {
            error.value = e;
        }
    } finally {
        if (control === actual) {
            cargando.value = false;
        }
    }
}

const recargar = useDebounceFn(() => void cargar(), 150);
watch(filtro, () => void recargar());
void cargar();

// ── Métricas ──────────────────────────────────────────────────────────────────
const metricas = useConsulta(
    (s) => revisionesApi.metricas({}, s).then((r) => r.data),
    { inmediata: verMetricas },
);

const colas = computed(() =>
    [...(metricas.datos.value?.abiertos_por_tipo ?? [])].sort(
        (a, b) => b.abiertos - a.abiertos,
    ),
);
const totales = computed(() =>
    colas.value.reduce(
        (t, c) => ({
            abiertos: t.abiertos + c.abiertos,
            vencidos: t.vencidos + c.vencidos,
            asignados: t.asignados + c.asignados,
        }),
        {
            abiertos: 0,
            vencidos: 0,
            asignados: 0,
        },
    ),
);
const filasAntiguedad = computed(() =>
    TRAMOS_ANTIGUEDAD.map((t) => ({
        etiqueta: t.etiqueta,
        valores: [metricas.datos.value?.antiguedad[t.clave] ?? 0],
    })),
);
const resolucionPromedio = computed(() => {
    const filas = metricas.datos.value?.resolucion_por_tipo ?? [];
    const resueltos = filas.reduce((n, f) => n + f.resueltos, 0);

    return resueltos
        ? Math.round(
              filas.reduce(
                  (n, f) => n + f.minutos_promedio_resolucion * f.resueltos,
                  0,
              ) / resueltos,
          )
        : null;
});

// ── Acciones rápidas ──────────────────────────────────────────────────────────
const tomando = ref<string | null>(null);
async function tomar(c: CasoRevision): Promise<void> {
    tomando.value = c.uuid;

    try {
        const r = (await revisionesApi.tomar(c.uuid)).data;
        casos.value = casos.value.map((x) => (x.uuid === c.uuid ? r : x));
        toast.success('El caso quedó a tu cargo.');
    } catch (e) {
        toast.error(mensajeDeError(e));
    } finally {
        tomando.value = null;
    }
}

const elegido = ref<CasoRevision | null>(null);
const panel = ref(false);
function abrir(c: CasoRevision): void {
    elegido.value = c;
    panel.value = true;
}

function alCambiar(): void {
    void cargar();

    if (verMetricas) {
        void metricas.recargar();
    }
}

const urlExportar = computed(() =>
    revisionesApi.urlExportar({
        tipo: filtro.tipo,
        asignado: filtro.asignado,
        estado: filtro.estado,
        vencidos: filtro.vencidos ? '1' : '',
    }),
);

const PRIORIDAD: Record<number, { etiqueta: string; clase: string }> = {
    1: { etiqueta: 'Alta', clase: 'bg-negativo' },
    2: { etiqueta: 'Media', clase: 'bg-pendiente' },
    3: { etiqueta: 'Baja', clase: 'bg-muted-foreground/40' },
};
</script>

<template>
    <Head title="Bandeja de revisiones" />

    <MotionConfig reduced-motion="user">
        <div class="flex flex-col gap-5 p-4 md:p-6">
            <EncabezadoPagina titulo="Bandeja de revisiones">
                <template #acciones>
                    <Button
                        v-if="puede('revisiones.bandeja.exportar')"
                        as-child
                        variant="outline"
                    >
                        <a :href="urlExportar"
                            ><Download
                                class="size-4"
                                aria-hidden="true"
                            />Exportar</a
                        >
                    </Button>
                    <Button
                        variant="ghost"
                        size="icon-sm"
                        :disabled="cargando"
                        aria-label="Actualizar"
                        @click="alCambiar"
                    >
                        <RefreshCw
                            :class="['size-4', cargando ? 'animate-spin' : '']"
                            aria-hidden="true"
                        />
                    </Button>
                </template>
            </EncabezadoPagina>

            <section
                v-if="verMetricas"
                class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4"
                aria-label="Indicadores de la bandeja"
            >
                <TarjetaKpi
                    etiqueta="Abiertos"
                    :icono="Inbox"
                    :cargando="metricas.cargando.value && !metricas.datos.value"
                    :valor="formatearEntero(totales.abiertos)"
                >
                    <template #ayuda
                        >{{ formatearEntero(totales.asignados) }} con
                        responsable</template
                    >
                </TarjetaKpi>
                <TarjetaKpi
                    etiqueta="Fuera de tiempo"
                    :icono="AlarmClock"
                    :cargando="metricas.cargando.value && !metricas.datos.value"
                >
                    <span :class="totales.vencidos > 0 ? 'text-vencido' : ''">{{
                        formatearEntero(totales.vencidos)
                    }}</span>
                    <template #ayuda
                        >Más antiguo:
                        {{
                            antiguedad(
                                (metricas.datos.value?.antiguedad
                                    .horas_mas_antiguo ?? 0) * 60,
                            )
                        }}</template
                    >
                </TarjetaKpi>
                <TarjetaKpi
                    etiqueta="Resolución promedio"
                    :icono="Layers"
                    :cargando="metricas.cargando.value && !metricas.datos.value"
                    :valor="
                        resolucionPromedio === null
                            ? '—'
                            : antiguedad(resolucionPromedio)
                    "
                    ayuda="Últimos 7 días"
                />
                <article
                    class="rounded-lg border bg-card p-4 sm:col-span-2 xl:col-span-1 xl:row-span-1"
                >
                    <h3 class="mb-1 text-meta text-muted-foreground">
                        Antigüedad de lo abierto
                    </h3>
                    <GraficaBarras
                        v-if="metricas.datos.value"
                        :filas="filasAntiguedad"
                        :series="['Casos']"
                        titulo="Casos abiertos por antigüedad"
                        :alto="96"
                    />
                    <div v-else class="h-24 animate-pulso rounded bg-muted" />
                </article>
            </section>

            <div class="flex flex-wrap items-center gap-2">
                <div
                    class="flex flex-wrap gap-1.5"
                    role="group"
                    aria-label="Colas por tipo"
                >
                    <button
                        type="button"
                        :aria-pressed="filtro.tipo === ''"
                        :class="[
                            'relative h-8 rounded-full border px-3 text-sm transition-colors duration-(--dur-instant)',
                            filtro.tipo === ''
                                ? 'border-primary text-primary'
                                : 'bg-card text-muted-foreground hover:text-foreground',
                        ]"
                        @click="filtro.tipo = ''"
                    >
                        Todas
                    </button>
                    <button
                        v-for="q in colas"
                        :key="q.tipo"
                        type="button"
                        :aria-pressed="filtro.tipo === q.tipo"
                        :class="[
                            'flex h-8 items-center gap-1.5 rounded-full border px-3 text-sm transition-colors duration-(--dur-instant)',
                            filtro.tipo === q.tipo
                                ? 'border-primary bg-primary/10 text-primary'
                                : 'bg-card text-muted-foreground hover:text-foreground',
                        ]"
                        @click="
                            filtro.tipo = filtro.tipo === q.tipo ? '' : q.tipo
                        "
                    >
                        {{ etiquetaTipo(q.tipo) }}
                        <span
                            class="rounded-full bg-muted px-1.5 cifra text-xs"
                            >{{ q.abiertos }}</span
                        >
                        <span
                            v-if="q.vencidos"
                            class="size-1.5 rounded-full bg-vencido"
                            :aria-label="`${q.vencidos} fuera de tiempo`"
                        />
                    </button>
                </div>
                <div class="ml-auto flex flex-wrap items-center gap-2">
                    <select
                        v-model="filtro.asignado"
                        :class="[CLASE_CAMPO, 'h-8 w-auto']"
                        aria-label="Responsable"
                    >
                        <option value="">Cualquier responsable</option>
                        <option value="yo">Asignados a mí</option>
                        <option value="sin_asignar">Sin asignar</option>
                    </select>
                    <select
                        v-model="filtro.estado"
                        :class="[CLASE_CAMPO, 'h-8 w-auto']"
                        aria-label="Estado"
                    >
                        <option value="vigentes">Pendientes</option>
                        <option value="resuelto">Resueltos</option>
                        <option value="descartado">Descartados</option>
                        <option value="todos">Todos</option>
                    </select>
                    <label
                        class="flex h-8 cursor-pointer items-center gap-2 rounded-md border bg-card px-3 text-sm"
                    >
                        <input
                            v-model="filtro.vencidos"
                            type="checkbox"
                            class="accent-(--primary)"
                        />Fuera de tiempo
                    </label>
                </div>
            </div>

            <EstadoError v-if="error" :error="error" @reintentar="cargar" />
            <EstadoVacio
                v-else-if="!cargando && !casos.length"
                :titulo="
                    filtro.estado === 'vigentes' &&
                    !filtro.tipo &&
                    !filtro.asignado &&
                    !filtro.vencidos
                        ? 'Bandeja al día'
                        : 'Sin casos con estos filtros'
                "
                :icono="Inbox"
            />
            <div v-else class="overflow-hidden rounded-lg border bg-card">
                <div
                    class="hidden grid-cols-[6px_1.4fr_2fr_8rem_11rem_9rem_7rem] items-center gap-3 border-b px-4 py-2 text-meta text-muted-foreground lg:grid"
                >
                    <span />
                    <span>Tipo</span>
                    <span>Caso</span>
                    <span class="text-right">Monto</span>
                    <span>Tiempo de atención</span>
                    <span>Responsable</span>
                    <span />
                </div>
                <template v-if="cargando && !casos.length">
                    <div
                        v-for="n in 6"
                        :key="n"
                        class="h-14 animate-pulso border-b bg-muted/40 last:border-0"
                    />
                </template>
                <ul>
                    <AnimatePresence>
                        <motion.li
                            v-for="(c, i) in casos"
                            :key="c.uuid"
                            layout
                            :initial="{ opacity: 0, y: 6 }"
                            :animate="{
                                opacity: 1,
                                y: 0,
                                transition: { delay: Math.min(i, 12) * 0.02 },
                            }"
                            :exit="{ opacity: 0, x: 20 }"
                            class="border-b last:border-0"
                        >
                            <div
                                role="button"
                                tabindex="0"
                                :class="[
                                    'grid cursor-pointer grid-cols-[6px_1fr_auto] items-center gap-x-3 gap-y-1 px-4 py-3 transition-colors duration-(--dur-instant) hover:bg-muted/50 focus-visible:bg-muted/50 focus-visible:outline-none lg:grid-cols-[6px_1.4fr_2fr_8rem_11rem_9rem_7rem]',
                                    elegido?.uuid === c.uuid && panel
                                        ? 'bg-muted'
                                        : '',
                                ]"
                                @click="abrir(c)"
                                @keydown.enter="abrir(c)"
                            >
                                <span
                                    :class="[
                                        'h-8 w-1.5 rounded-full lg:row-span-1',
                                        PRIORIDAD[c.prioridad]?.clase ??
                                            'bg-muted',
                                    ]"
                                    :title="`Prioridad ${PRIORIDAD[c.prioridad]?.etiqueta ?? c.prioridad}`"
                                />
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-medium">
                                        {{ etiquetaTipo(c.tipo) }}
                                    </p>
                                    <p
                                        class="truncate text-xs text-muted-foreground"
                                    >
                                        {{ c.sucursal ?? 'Empresa' }}
                                    </p>
                                </div>
                                <p
                                    class="col-start-2 truncate text-sm text-muted-foreground lg:col-start-auto"
                                >
                                    {{ c.resumen ?? c.motivo ?? '—' }}
                                </p>
                                <div
                                    class="row-start-1 text-right lg:row-start-auto"
                                >
                                    <Monto :valor="c.monto" class="text-sm" />
                                </div>
                                <div class="col-start-2 lg:col-start-auto">
                                    <TemporizadorSla
                                        v-if="
                                            ['abierto', 'asignado'].includes(
                                                c.estado,
                                            )
                                        "
                                        :ocurrido-en="c.ocurrido_en"
                                        :vence-en="c.vence_en"
                                        compacto
                                    />
                                    <span
                                        v-else
                                        class="text-xs text-muted-foreground"
                                        >{{
                                            antiguedad(c.antiguedad_minutos)
                                        }}</span
                                    >
                                </div>
                                <span
                                    class="hidden items-center gap-1.5 text-sm lg:flex"
                                >
                                    <UserRound
                                        class="size-3.5 text-muted-foreground"
                                        aria-hidden="true"
                                    />
                                    <span
                                        :class="
                                            c.asignado_a_uuid
                                                ? ''
                                                : 'text-muted-foreground'
                                        "
                                        >{{
                                            c.asignado_a_uuid
                                                ? c.asignado_a_uuid === yo
                                                    ? 'Tú'
                                                    : 'Asignado'
                                                : 'Sin asignar'
                                        }}</span
                                    >
                                </span>
                                <div class="hidden justify-end lg:flex">
                                    <Button
                                        v-if="
                                            puede('revisiones.caso.tomar') &&
                                            ['abierto', 'asignado'].includes(
                                                c.estado,
                                            ) &&
                                            c.asignado_a_uuid !== yo
                                        "
                                        size="sm"
                                        variant="outline"
                                        :disabled="tomando === c.uuid"
                                        @click.stop="tomar(c)"
                                    >
                                        <Hand
                                            class="size-3.5"
                                            aria-hidden="true"
                                        />Tomar
                                    </Button>
                                </div>
                            </div>
                        </motion.li>
                    </AnimatePresence>
                </ul>
                <div v-if="siguiente" class="border-t p-2 text-center">
                    <Button
                        variant="ghost"
                        size="sm"
                        :disabled="cargando"
                        @click="cargar(true)"
                        >{{ cargando ? 'Cargando…' : 'Cargar más' }}</Button
                    >
                </div>
            </div>
        </div>
    </MotionConfig>

    <PanelCaso v-model:abierto="panel" :caso="elegido" @cambio="alCambiar" />
</template>
