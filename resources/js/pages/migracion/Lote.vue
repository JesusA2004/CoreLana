<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { useIntervalFn } from '@vueuse/core';
import { computed, ref, shallowRef, watch } from 'vue';
import { toast } from 'vue-sonner';
import {
    ArrowLeft,
    Check,
    CheckCheck,
    CircleAlert,
    Download,
    FlaskConical,
    Loader2,
    Play,
    RotateCcw,
    Scale,
    ShieldCheck,
    TriangleAlert,
} from '@lucide/vue';
import DialogoConfirmar from '@/components/nucleo/DialogoConfirmar.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import Monto from '@/components/nucleo/Monto.vue';
import { Button } from '@/components/ui/button';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { esMensajeHumano, mensajeDeError, uuidv7 } from '@/lib/api';
import {
    enProceso,
    ESTADOS_LOTE,
    etiquetaFuente,
    indicePaso,
    migracionApi,
    PASOS,
    porcentaje,
} from '@/lib/api/migracion';
import type {
    EtapaConciliacion,
    FilaMigracion,
    LoteMigracion,
    ProblemaFila,
} from '@/lib/api/migracion';
import { humanizar } from '@/lib/estados';
import { formatearEntero } from '@/lib/formato';

const props = defineProps<{ lote: string }>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Configuración', href: '/migracion' },
            { title: 'Migración', href: '/migracion' },
            { title: 'Lote', href: '#' },
        ],
    },
});

const pagina = usePage();
const { puede } = usePermisos();
const yo = computed(() => pagina.props.auth?.usuario?.uuid ?? null);

const lote = shallowRef<LoteMigracion | null>(null);
const error = shallowRef<unknown>(null);

async function cargar(): Promise<void> {
    try {
        const anterior = lote.value;
        lote.value = (await migracionApi.lote(props.lote)).data;
        error.value = null;

        if (anterior && enProceso(anterior) && !enProceso(lote.value)) {
            toast.success(
                `Listo: el lote quedó ${ESTADOS_LOTE[lote.value.estado].etiqueta.toLowerCase()}.`,
            );
            filas.recargar();
            conciliacion.recargar();
        }
    } catch (e) {
        error.value = e;
    }
}

void cargar();

const sondeo = useIntervalFn(() => void cargar(), 2000, { immediate: false });
watch(
    () => lote.value && enProceso(lote.value),
    (v) => (v ? sondeo.resume() : sondeo.pause()),
);

const paso = computed(() => (lote.value ? indicePaso(lote.value.estado) : 0));
const ocupado = computed(() => (lote.value ? enProceso(lote.value) : false));
const esMio = computed(
    () =>
        lote.value?.iniciado_por !== null &&
        lote.value?.iniciado_por === yo.value,
);
const errorLote = computed(() =>
    lote.value?.error && esMensajeHumano(lote.value.error)
        ? lote.value.error
        : lote.value?.error
          ? 'El último proceso no terminó. Revisa las filas con error e intenta de nuevo.'
          : null,
);

// ---- Acciones ----
type Accion =
    | 'validar'
    | 'simular'
    | 'autorizar'
    | 'aplicar'
    | 'revertir'
    | 'conciliar';
const accion = ref<Accion | null>(null);
const procesando = ref(false);
const errorAccion = shallowRef<unknown>(null);
const omitirErrores = ref(false);
let clave = uuidv7();

const TITULOS: Record<Accion, string> = {
    validar: 'Validar archivos',
    simular: 'Simular la migración',
    autorizar: 'Autorizar la aplicación',
    aplicar: 'Aplicar la migración',
    revertir: 'Revertir la migración',
    conciliar: 'Conciliar saldos',
};
const DESCRIPCIONES: Record<Accion, string> = {
    validar: 'Revisa cada fila contra las reglas de CoreLana.',
    simular: 'Calcula saldos sin guardar nada y genera la conciliación.',
    autorizar: 'Otra persona distinta de quien cargó el lote debe autorizar.',
    aplicar: 'Crea los registros en CoreLana. Se puede revertir después.',
    revertir: 'Deshace lo creado por este lote. Queda en la bitácora.',
    conciliar: 'Compara los saldos de origen contra los de CoreLana.',
};

function abrir(a: Accion): void {
    accion.value = a;
    errorAccion.value = null;
    clave = uuidv7();
}

async function confirmar(motivo: string): Promise<void> {
    const a = accion.value;

    if (!a || !lote.value || procesando.value) {
        return;
    }

    procesando.value = true;
    errorAccion.value = null;
    const uuid = lote.value.uuid;

    try {
        switch (a) {
            case 'validar':
                lote.value = (await migracionApi.validar(uuid)).data;
                break;
            case 'simular':
                lote.value = (
                    await migracionApi.simular(uuid, omitirErrores.value)
                ).data;
                break;
            case 'autorizar':
                lote.value = (await migracionApi.autorizar(uuid)).data;
                toast.success('Lote autorizado. Ya se puede aplicar.');
                break;
            case 'aplicar':
                lote.value = (await migracionApi.aplicar(uuid, clave)).data;
                break;
            case 'revertir':
                lote.value = (
                    await migracionApi.revertir(uuid, motivo, clave)
                ).data;
                break;
            case 'conciliar':
                await migracionApi.conciliar(uuid);
                await cargar();
                conciliacion.recargar();
                toast.success('Conciliación actualizada.');
                break;
        }

        accion.value = null;
        filas.recargar();
    } catch (e) {
        errorAccion.value = e;
    } finally {
        procesando.value = false;
    }
}

// ---- Pestañas ----
type Pestana = 'errores' | 'advertencias' | 'conciliacion' | 'historial';
const pestana = ref<Pestana>('errores');
const clavesFila = ref('');
const tipoRegistro = ref('');
const paginaFilas = ref(1);

watch([pestana, clavesFila, tipoRegistro], () => (paginaFilas.value = 1));

const filas = useConsulta(
    (senal) =>
        migracionApi.filas(
            props.lote,
            {
                estado: pestana.value === 'errores' ? 'con_error' : undefined,
                con_advertencias: pestana.value === 'advertencias' || undefined,
                clave: clavesFila.value.trim() || undefined,
                tipo_registro: tipoRegistro.value || undefined,
                page: paginaFilas.value,
                por_pagina: 50,
            },
            senal,
        ),
    { dependencias: [pestana, clavesFila, tipoRegistro, paginaFilas] },
);

const etapa = ref<EtapaConciliacion | ''>('');
const soloDiferencias = ref(true);
const contrato = ref('');
const paginaConc = ref(1);
const verConciliacion = puede('migracion.conciliacion.ver');

const conciliacion = useConsulta(
    (senal) =>
        migracionApi.conciliacion(
            props.lote,
            {
                etapa: etapa.value || undefined,
                solo_diferencias: soloDiferencias.value || undefined,
                numero_contrato: contrato.value.trim() || undefined,
                page: paginaConc.value,
                por_pagina: 50,
            },
            senal,
        ),
    {
        inmediata: verConciliacion,
        dependencias: [etapa, soloDiferencias, contrato, paginaConc],
    },
);

function problemas(f: FilaMigracion): ProblemaFila[] {
    return pestana.value === 'advertencias'
        ? (f.advertencias ?? [])
        : (f.errores ?? []);
}

function textoProblema(p: ProblemaFila): string {
    if (p.mensaje && esMensajeHumano(p.mensaje)) {
        return p.mensaje;
    }

    return p.campo
        ? `Revisa el dato «${humanizar(p.campo)}».`
        : 'Revisa esta fila.';
}

const tiposRegistro = computed(() =>
    lote.value?.tipo_fuente === 'cartera' ? ['credito', 'cuota'] : [],
);
const NOMBRES_REGISTRO: Record<string, string> = {
    credito: 'Saldos',
    cuota: 'Calendario',
    empleado: 'Empleados',
    colocacion: 'Colocación',
    cobranza: 'Cobranza',
};
const paginasFilas = computed(() => {
    const m = filas.datos.value?.meta;

    return m ? Math.max(1, Math.ceil(m.total / m.por_pagina)) : 1;
});
const paginasConc = computed(() => {
    const m = conciliacion.datos.value?.meta;

    return m ? Math.max(1, Math.ceil(m.total / m.por_pagina)) : 1;
});

const ESTADOS_CONC: Record<
    string,
    { rol: 'positivo' | 'negativo' | 'neutro'; etiqueta: string }
> = {
    cuadra: { rol: 'positivo', etiqueta: 'Cuadra' },
    diferencia: { rol: 'negativo', etiqueta: 'Diferencia' },
};
</script>

<template>
    <Head title="Lote de migración" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <EstadoError
            v-if="error && !lote"
            :error="error"
            @reintentar="cargar"
        />

        <div v-else-if="!lote" class="space-y-4">
            <div class="h-10 w-1/3 animate-pulso rounded-md bg-muted" />
            <div class="h-24 animate-pulso rounded-lg bg-muted" />
            <div class="h-64 animate-pulso rounded-lg bg-muted" />
        </div>

        <template v-else>
            <header class="flex flex-wrap items-start gap-3">
                <Link
                    href="/migracion"
                    class="mt-1 flex size-8 items-center justify-center rounded-md hover:bg-muted"
                    aria-label="Volver a las cargas"
                >
                    <ArrowLeft class="size-4" aria-hidden="true" />
                </Link>
                <div class="min-w-0 flex-1">
                    <h1 class="text-titulo">
                        {{ etiquetaFuente(lote.tipo_fuente) }}
                    </h1>
                    <p class="text-sm text-muted-foreground">
                        <template
                            v-for="(a, i) in lote.archivos ?? []"
                            :key="a.archivo"
                            >{{ i ? ' · ' : '' }}{{ a.nombre }}</template
                        >
                        <template v-if="lote.fecha_corte">
                            · corte <Fecha :valor="lote.fecha_corte"
                        /></template>
                    </p>
                </div>
                <InsigniaEstado
                    :estado="lote.estado"
                    :rol="ESTADOS_LOTE[lote.estado].rol"
                    :etiqueta="ESTADOS_LOTE[lote.estado].etiqueta"
                    class="mt-1.5"
                />
            </header>

            <!-- Pasos -->
            <ol class="grid grid-cols-5 gap-1.5" aria-label="Avance del lote">
                <li v-for="(p, i) in PASOS" :key="p.clave" class="space-y-1.5">
                    <div class="h-1.5 overflow-hidden rounded-full bg-muted">
                        <div
                            class="h-full origin-left rounded-full transition-transform duration-(--dur-lenta) ease-(--ease-salida)"
                            :class="
                                lote.estado === 'revertido'
                                    ? 'bg-revertido'
                                    : lote.estado === 'con_errores' && i === 1
                                      ? 'bg-negativo'
                                      : 'bg-primary'
                            "
                            :style="{
                                transform: `scaleX(${i < paso ? 1 : i === paso ? (ocupado ? Math.max(0.08, porcentaje(lote) / 100) : 1) : 0})`,
                                transitionDelay: `${i * 60}ms`,
                            }"
                        />
                    </div>
                    <p
                        class="flex items-center gap-1 text-xs"
                        :class="
                            i <= paso
                                ? 'text-foreground'
                                : 'text-muted-foreground'
                        "
                    >
                        <Check
                            v-if="i < paso"
                            class="size-3.5 text-primary"
                            aria-hidden="true"
                        />{{ p.etiqueta }}
                    </p>
                </li>
            </ol>

            <div
                v-if="ocupado"
                class="flex items-center gap-3 rounded-lg border border-info/30 bg-info-tenue px-4 py-3"
                role="status"
                aria-live="polite"
            >
                <Loader2
                    class="size-5 animate-spin text-info"
                    aria-hidden="true"
                />
                <div class="flex-1">
                    <p class="font-medium">
                        {{ humanizar(lote.etapa_en_curso ?? lote.estado) }}…
                    </p>
                    <p class="cifra text-xs text-muted-foreground">
                        <template v-if="lote.progreso.total"
                            >{{
                                formatearEntero(lote.progreso.procesadas ?? 0)
                            }}
                            de
                            {{ formatearEntero(lote.progreso.total) }}
                            filas</template
                        >
                        <template v-else>En cola</template>
                    </p>
                </div>
                <span class="cifra text-sm font-semibold"
                    >{{ porcentaje(lote) }} %</span
                >
            </div>

            <p
                v-if="errorLote && !ocupado"
                class="flex items-start gap-2 rounded-lg border border-negativo/30 bg-negativo-tenue px-4 py-3 text-sm"
                role="alert"
            >
                <CircleAlert
                    class="mt-0.5 size-4 shrink-0 text-negativo"
                    aria-hidden="true"
                />{{ errorLote }}
            </p>

            <!-- Cifras -->
            <section
                class="grid grid-cols-2 gap-3 md:grid-cols-5"
                aria-label="Filas"
            >
                <article
                    v-for="k in [
                        ['Filas', lote.filas.total, ''],
                        ['Válidas', lote.filas.validas, 'text-positivo'],
                        [
                            'Con error',
                            lote.filas.con_error,
                            lote.filas.con_error ? 'text-negativo' : '',
                        ],
                        [
                            'Con advertencia',
                            lote.filas.con_advertencia,
                            lote.filas.con_advertencia ? 'text-pendiente' : '',
                        ],
                        ['Aplicadas', lote.filas.aplicadas, ''],
                    ] as const"
                    :key="k[0]"
                    class="rounded-lg border bg-card p-3.5"
                >
                    <h2 class="text-meta text-muted-foreground">{{ k[0] }}</h2>
                    <p class="mt-1 text-cifra-lg" :class="k[2]">
                        {{ formatearEntero(k[1]) }}
                    </p>
                </article>
            </section>

            <!-- Acciones -->
            <section
                v-if="!ocupado && lote.estado !== 'revertido'"
                class="flex flex-wrap items-center gap-2 rounded-lg border bg-card px-4 py-3"
            >
                <template
                    v-if="
                        [
                            'cargado',
                            'validado',
                            'con_errores',
                            'simulado',
                        ].includes(lote.estado)
                    "
                >
                    <Button
                        v-if="puede('migracion.lote.validar')"
                        variant="outline"
                        @click="abrir('validar')"
                        ><CheckCheck
                            class="size-4"
                            aria-hidden="true"
                        />Validar</Button
                    >
                    <Button
                        v-if="puede('migracion.lote.simular')"
                        :variant="
                            lote.estado === 'simulado' ? 'outline' : 'default'
                        "
                        @click="abrir('simular')"
                    >
                        <FlaskConical class="size-4" aria-hidden="true" />{{
                            lote.estado === 'simulado'
                                ? 'Simular de nuevo'
                                : 'Simular'
                        }}
                    </Button>
                </template>
                <template
                    v-if="
                        lote.estado === 'simulado' &&
                        puede('migracion.lote.autorizar')
                    "
                >
                    <Button v-if="!esMio" @click="abrir('autorizar')"
                        ><ShieldCheck
                            class="size-4"
                            aria-hidden="true"
                        />Autorizar</Button
                    >
                    <span
                        v-else
                        class="flex items-center gap-1.5 text-sm text-muted-foreground"
                        ><ShieldCheck class="size-4" aria-hidden="true" />Lo
                        autoriza otra persona</span
                    >
                </template>
                <Button
                    v-if="
                        lote.estado === 'autorizado' &&
                        puede('migracion.lote.aplicar')
                    "
                    @click="abrir('aplicar')"
                    ><Play class="size-4" aria-hidden="true" />Aplicar</Button
                >
                <template v-if="lote.estado === 'aplicado'">
                    <Button
                        v-if="verConciliacion"
                        variant="outline"
                        @click="abrir('conciliar')"
                        ><Scale
                            class="size-4"
                            aria-hidden="true"
                        />Conciliar</Button
                    >
                    <Button
                        v-if="puede('migracion.lote.revertir')"
                        variant="outline"
                        class="text-negativo"
                        @click="abrir('revertir')"
                        ><RotateCcw
                            class="size-4"
                            aria-hidden="true"
                        />Revertir</Button
                    >
                </template>
                <p class="ml-auto text-xs text-muted-foreground">
                    <template v-if="lote.autorizado_en"
                        >Autorizado
                        <Fecha :valor="lote.autorizado_en" modo="relativo"
                    /></template>
                    <template v-else-if="lote.simulado_en"
                        >Simulado
                        <Fecha :valor="lote.simulado_en" modo="relativo"
                    /></template>
                    <template v-else-if="lote.creado_en"
                        >Cargado <Fecha :valor="lote.creado_en" modo="relativo"
                    /></template>
                </p>
            </section>

            <!-- Pestañas -->
            <div class="flex gap-1 border-b" role="tablist">
                <button
                    v-for="t in [
                        ['errores', 'Errores', lote.filas.con_error],
                        [
                            'advertencias',
                            'Advertencias',
                            lote.filas.con_advertencia,
                        ],
                        ['conciliacion', 'Conciliación', null],
                        ['historial', 'Historial', null],
                    ] as const"
                    v-show="t[0] !== 'conciliacion' || verConciliacion"
                    :key="t[0]"
                    role="tab"
                    type="button"
                    :aria-selected="pestana === t[0]"
                    class="relative -mb-px flex items-center gap-1.5 border-b-2 px-3 py-2 text-sm transition-colors duration-(--dur-instant)"
                    :class="
                        pestana === t[0]
                            ? 'border-primary text-foreground'
                            : 'border-transparent text-muted-foreground hover:text-foreground'
                    "
                    @click="pestana = t[0]"
                >
                    {{ t[1] }}
                    <span
                        v-if="t[2]"
                        class="rounded-full bg-muted px-1.5 cifra text-[11px]"
                        >{{ formatearEntero(t[2]) }}</span
                    >
                </button>
            </div>

            <Transition name="desvanecer" mode="out-in">
                <section
                    v-if="pestana === 'errores' || pestana === 'advertencias'"
                    :key="pestana"
                    class="space-y-3"
                >
                    <div
                        v-if="
                            pestana === 'errores' &&
                            lote.errores_por_codigo?.length
                        "
                        class="flex flex-wrap gap-1.5"
                    >
                        <span
                            v-for="c in lote.errores_por_codigo"
                            :key="c.codigo"
                            class="rounded-full border bg-negativo-tenue px-2.5 py-0.5 cifra text-xs"
                        >
                            {{ humanizar(c.codigo) }} ·
                            {{ formatearEntero(c.filas) }}
                        </span>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <input
                            v-model="clavesFila"
                            placeholder="Clave o número de contrato"
                            class="h-9 w-64 rounded-md border border-input bg-card px-3 text-sm"
                            aria-label="Buscar por clave"
                        />
                        <select
                            v-if="tiposRegistro.length"
                            v-model="tipoRegistro"
                            class="h-9 rounded-md border border-input bg-card px-2.5 text-sm"
                            aria-label="Archivo"
                        >
                            <option value="">Todos los archivos</option>
                            <option
                                v-for="t in tiposRegistro"
                                :key="t"
                                :value="t"
                            >
                                {{ NOMBRES_REGISTRO[t] ?? t }}
                            </option>
                        </select>
                    </div>
                    <EstadoError
                        v-if="filas.error.value"
                        :error="filas.error.value"
                        compacto
                        @reintentar="filas.recargar"
                    />
                    <div
                        v-else-if="filas.cargando.value && !filas.datos.value"
                        class="space-y-1.5"
                    >
                        <div
                            v-for="n in 5"
                            :key="n"
                            class="h-12 animate-pulso rounded-md bg-muted"
                        />
                    </div>
                    <EstadoVacio
                        v-else-if="!filas.datos.value?.data.length"
                        :titulo="
                            pestana === 'errores'
                                ? 'Sin filas con error'
                                : 'Sin advertencias'
                        "
                        :icono="
                            pestana === 'errores' ? CheckCheck : TriangleAlert
                        "
                    />
                    <div
                        v-else
                        class="overflow-hidden rounded-lg border bg-card"
                    >
                        <table class="w-full text-tabla">
                            <thead
                                class="bg-muted/50 text-left text-xs text-muted-foreground"
                            >
                                <tr>
                                    <th
                                        scope="col"
                                        class="w-20 px-3 py-2 font-medium"
                                    >
                                        Fila
                                    </th>
                                    <th
                                        scope="col"
                                        class="w-40 px-3 py-2 font-medium"
                                    >
                                        Clave
                                    </th>
                                    <th
                                        v-if="tiposRegistro.length"
                                        scope="col"
                                        class="w-28 px-3 py-2 font-medium"
                                    >
                                        Archivo
                                    </th>
                                    <th
                                        scope="col"
                                        class="px-3 py-2 font-medium"
                                    >
                                        {{
                                            pestana === 'errores'
                                                ? 'Qué corregir'
                                                : 'Qué revisar'
                                        }}
                                    </th>
                                </tr>
                            </thead>
                            <TransitionGroup
                                tag="tbody"
                                name="lista"
                                class="divide-y"
                            >
                                <tr
                                    v-for="f in filas.datos.value.data"
                                    :key="f.uuid"
                                    class="align-top"
                                >
                                    <td
                                        class="px-3 py-2 cifra text-muted-foreground"
                                    >
                                        {{ f.numero_fila }}
                                    </td>
                                    <td class="px-3 py-2 clave">
                                        {{ f.clave ?? '—' }}
                                    </td>
                                    <td
                                        v-if="tiposRegistro.length"
                                        class="px-3 py-2 text-muted-foreground"
                                    >
                                        {{
                                            NOMBRES_REGISTRO[f.tipo_registro] ??
                                            f.tipo_registro
                                        }}
                                    </td>
                                    <td class="px-3 py-2">
                                        <ul class="space-y-0.5">
                                            <li
                                                v-for="(p, i) in problemas(f)"
                                                :key="i"
                                                class="flex gap-1.5"
                                            >
                                                <span
                                                    v-if="p.campo"
                                                    class="shrink-0 rounded-sm bg-muted px-1 clave text-[11px]"
                                                    >{{ p.campo }}</span
                                                >{{ textoProblema(p) }}
                                            </li>
                                        </ul>
                                    </td>
                                </tr>
                            </TransitionGroup>
                        </table>
                    </div>
                    <nav
                        v-if="paginasFilas > 1"
                        class="flex items-center justify-end gap-2"
                    >
                        <Button
                            variant="outline"
                            size="sm"
                            :disabled="paginaFilas <= 1"
                            @click="paginaFilas--"
                            >Anterior</Button
                        >
                        <span class="cifra text-sm text-muted-foreground"
                            >{{ paginaFilas }} de {{ paginasFilas }}</span
                        >
                        <Button
                            variant="outline"
                            size="sm"
                            :disabled="paginaFilas >= paginasFilas"
                            @click="paginaFilas++"
                            >Siguiente</Button
                        >
                    </nav>
                </section>

                <section
                    v-else-if="pestana === 'conciliacion'"
                    key="conciliacion"
                    class="space-y-3"
                >
                    <div class="flex flex-wrap items-center gap-2">
                        <select
                            v-model="etapa"
                            class="h-9 rounded-md border border-input bg-card px-2.5 text-sm"
                            aria-label="Etapa"
                        >
                            <option value="">Más reciente</option>
                            <option value="simulacion">Simulación</option>
                            <option value="aplicacion">Aplicación</option>
                            <option value="revision">Revisión</option>
                        </select>
                        <input
                            v-model="contrato"
                            placeholder="Número de contrato"
                            class="h-9 w-52 rounded-md border border-input bg-card px-3 text-sm"
                            aria-label="Número de contrato"
                        />
                        <label class="flex h-9 items-center gap-2 text-sm">
                            <input
                                v-model="soloDiferencias"
                                type="checkbox"
                                class="size-4 accent-(--primary)"
                            />Solo diferencias
                        </label>
                        <Button
                            v-if="puede('migracion.conciliacion.exportar')"
                            variant="outline"
                            size="sm"
                            class="ml-auto"
                            as-child
                        >
                            <a
                                :href="
                                    migracionApi.urlExportarConciliacion(
                                        lote.uuid,
                                        etapa || undefined,
                                    )
                                "
                                ><Download
                                    class="size-4"
                                    aria-hidden="true"
                                />Exportar CSV</a
                            >
                        </Button>
                    </div>
                    <EstadoError
                        v-if="conciliacion.error.value"
                        :error="conciliacion.error.value"
                        compacto
                        @reintentar="conciliacion.recargar"
                    />
                    <template v-else-if="conciliacion.datos.value">
                        <div
                            v-if="conciliacion.datos.value.totales.length"
                            class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3"
                        >
                            <article
                                v-for="(t, i) in conciliacion.datos.value
                                    .totales"
                                :key="t.concepto"
                                class="animate-entrar rounded-lg border bg-card p-3.5"
                                :class="
                                    t.estado === 'diferencia'
                                        ? 'border-negativo/40'
                                        : ''
                                "
                                :style="{ animationDelay: `${i * 40}ms` }"
                            >
                                <header
                                    class="flex items-center justify-between gap-2"
                                >
                                    <h3 class="text-meta text-muted-foreground">
                                        {{ humanizar(t.concepto) }}
                                    </h3>
                                    <InsigniaEstado
                                        :estado="t.estado"
                                        :rol="ESTADOS_CONC[t.estado]?.rol"
                                        :etiqueta="
                                            ESTADOS_CONC[t.estado]?.etiqueta
                                        "
                                    />
                                </header>
                                <dl class="mt-2 grid grid-cols-3 gap-2 text-xs">
                                    <div>
                                        <dt class="text-muted-foreground">
                                            Origen
                                        </dt>
                                        <dd>
                                            <Monto
                                                :valor="t.saldo_origen"
                                                compacto
                                            />
                                        </dd>
                                    </div>
                                    <div>
                                        <dt class="text-muted-foreground">
                                            CoreLana
                                        </dt>
                                        <dd>
                                            <Monto
                                                :valor="t.saldo_corelana"
                                                compacto
                                            />
                                        </dd>
                                    </div>
                                    <div>
                                        <dt class="text-muted-foreground">
                                            Diferencia
                                        </dt>
                                        <dd>
                                            <Monto
                                                :valor="t.diferencia"
                                                signo
                                                compacto
                                            />
                                        </dd>
                                    </div>
                                </dl>
                            </article>
                        </div>
                        <EstadoVacio
                            v-if="!conciliacion.datos.value.data.length"
                            :titulo="
                                soloDiferencias
                                    ? 'Todo cuadra'
                                    : 'Sin renglones'
                            "
                            :icono="Scale"
                        />
                        <div
                            v-else
                            class="overflow-x-auto rounded-lg border bg-card"
                        >
                            <table class="w-full text-tabla">
                                <thead
                                    class="bg-muted/50 text-left text-xs text-muted-foreground"
                                >
                                    <tr>
                                        <th
                                            scope="col"
                                            class="px-3 py-2 font-medium"
                                        >
                                            Contrato
                                        </th>
                                        <th
                                            scope="col"
                                            class="px-3 py-2 font-medium"
                                        >
                                            Concepto
                                        </th>
                                        <th
                                            scope="col"
                                            class="px-3 py-2 text-right font-medium"
                                        >
                                            Origen
                                        </th>
                                        <th
                                            scope="col"
                                            class="px-3 py-2 text-right font-medium"
                                        >
                                            CoreLana
                                        </th>
                                        <th
                                            scope="col"
                                            class="px-3 py-2 text-right font-medium"
                                        >
                                            Diferencia
                                        </th>
                                        <th
                                            scope="col"
                                            class="px-3 py-2 font-medium"
                                        >
                                            Estado
                                        </th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    <tr
                                        v-for="(r, i) in conciliacion.datos
                                            .value.data"
                                        :key="`${r.numero_contrato}-${r.concepto}-${i}`"
                                        class="h-fila"
                                    >
                                        <td class="px-3 clave">
                                            {{ r.numero_contrato ?? 'Total' }}
                                        </td>
                                        <td class="px-3">
                                            {{ humanizar(r.concepto) }}
                                        </td>
                                        <td class="px-3 text-right">
                                            <Monto :valor="r.saldo_origen" />
                                        </td>
                                        <td class="px-3 text-right">
                                            <Monto :valor="r.saldo_corelana" />
                                        </td>
                                        <td class="px-3 text-right">
                                            <Monto
                                                :valor="r.diferencia"
                                                signo
                                            />
                                        </td>
                                        <td class="px-3">
                                            <InsigniaEstado
                                                :estado="r.estado"
                                                :rol="
                                                    ESTADOS_CONC[r.estado]?.rol
                                                "
                                                :etiqueta="
                                                    ESTADOS_CONC[r.estado]
                                                        ?.etiqueta
                                                "
                                            />
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <nav
                            v-if="paginasConc > 1"
                            class="flex items-center justify-end gap-2"
                        >
                            <Button
                                variant="outline"
                                size="sm"
                                :disabled="paginaConc <= 1"
                                @click="paginaConc--"
                                >Anterior</Button
                            >
                            <span class="cifra text-sm text-muted-foreground"
                                >{{ paginaConc }} de {{ paginasConc }}</span
                            >
                            <Button
                                variant="outline"
                                size="sm"
                                :disabled="paginaConc >= paginasConc"
                                @click="paginaConc++"
                                >Siguiente</Button
                            >
                        </nav>
                    </template>
                    <div
                        v-else
                        class="h-40 animate-pulso rounded-lg bg-muted"
                    />
                </section>

                <section v-else key="historial">
                    <EstadoVacio
                        v-if="!lote.historial?.length"
                        titulo="Sin cambios de estado"
                    />
                    <ol v-else class="relative ml-2 space-y-4 border-l pl-5">
                        <li
                            v-for="(h, i) in lote.historial"
                            :key="i"
                            class="relative animate-entrar"
                            :style="{
                                animationDelay: `${Math.min(i, 10) * 30}ms`,
                            }"
                        >
                            <span
                                class="absolute top-1.5 -left-[25px] size-2.5 rounded-full border-2 border-background bg-primary"
                                aria-hidden="true"
                            />
                            <p
                                class="flex flex-wrap items-center gap-2 text-sm"
                            >
                                <InsigniaEstado
                                    :estado="h.estado_nuevo"
                                    :rol="
                                        ESTADOS_LOTE[
                                            h.estado_nuevo as keyof typeof ESTADOS_LOTE
                                        ]?.rol
                                    "
                                    :etiqueta="
                                        ESTADOS_LOTE[
                                            h.estado_nuevo as keyof typeof ESTADOS_LOTE
                                        ]?.etiqueta
                                    "
                                />
                                <span
                                    v-if="h.motivo && esMensajeHumano(h.motivo)"
                                    class="text-muted-foreground"
                                    >{{ h.motivo }}</span
                                >
                            </p>
                            <p class="text-xs text-muted-foreground">
                                <Fecha
                                    :valor="h.ocurrido_en"
                                    modo="fecha_hora"
                                />
                            </p>
                        </li>
                    </ol>
                </section>
            </Transition>
        </template>
    </div>

    <DialogoConfirmar
        :abierto="accion !== null"
        :titulo="accion ? TITULOS[accion] : ''"
        :descripcion="accion ? DESCRIPCIONES[accion] : undefined"
        :texto-confirmar="accion ? TITULOS[accion].split(' ')[0] : 'Confirmar'"
        :destructivo="accion === 'revertir'"
        :pedir-motivo="accion === 'revertir'"
        :procesando="procesando"
        :mostrar-espera="procesando"
        :error="errorAccion"
        @update:abierto="(v) => !v && (accion = null)"
        @confirmar="confirmar"
    >
        <div v-if="lote && accion" class="space-y-3 text-sm">
            <dl class="grid grid-cols-3 gap-2 rounded-md bg-muted/50 p-3 cifra">
                <div>
                    <dt class="text-xs text-muted-foreground">Válidas</dt>
                    <dd class="font-semibold text-positivo">
                        {{ formatearEntero(lote.filas.validas) }}
                    </dd>
                </div>
                <div>
                    <dt class="text-xs text-muted-foreground">Con error</dt>
                    <dd
                        class="font-semibold"
                        :class="lote.filas.con_error ? 'text-negativo' : ''"
                    >
                        {{ formatearEntero(lote.filas.con_error) }}
                    </dd>
                </div>
                <div>
                    <dt class="text-xs text-muted-foreground">Total</dt>
                    <dd class="font-semibold">
                        {{ formatearEntero(lote.filas.total) }}
                    </dd>
                </div>
            </dl>
            <label
                v-if="accion === 'simular' && lote.filas.con_error > 0"
                class="flex items-start gap-2"
            >
                <input
                    v-model="omitirErrores"
                    type="checkbox"
                    class="mt-0.5 size-4 accent-(--primary)"
                />
                <span
                    >Omitir las
                    {{ formatearEntero(lote.filas.con_error) }} filas con error
                    y seguir con las válidas</span
                >
            </label>
            <p v-if="errorAccion" class="sr-only">
                {{ mensajeDeError(errorAccion) }}
            </p>
        </div>
    </DialogoConfirmar>
</template>
