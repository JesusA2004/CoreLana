<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { useDebounceFn, useStorage } from '@vueuse/core';
import { AnimatePresence, motion, MotionConfig } from 'motion-v';
import { computed, reactive, ref, shallowRef, watch } from 'vue';
import {
    Ban,
    CornerUpLeft,
    FilePlus2,
    KanbanSquare,
    List,
    RefreshCw,
    Search,
    XCircle,
} from '@lucide/vue';
import DialogoMovimiento from '@/components/originacion/DialogoMovimiento.vue';
import DialogoNuevaSolicitud from '@/components/originacion/DialogoNuevaSolicitud.vue';
import InsigniaSolicitud from '@/components/originacion/InsigniaSolicitud.vue';
import TarjetaSolicitud from '@/components/originacion/TarjetaSolicitud.vue';
import { CLASE_CAMPO } from '@/components/originacion/estilos';
import {
    COLUMNAS_TABLERO,
    ESTADOS_SOLICITUD,
    PUNTO_ROL,
    movimiento,
    movimientosDisponibles,
} from '@/components/originacion/flujo';
import type { Movimiento } from '@/components/originacion/flujo';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import TablaDatos from '@/components/nucleo/tabla/TablaDatos.vue';
import type {
    Columna,
    DefinicionFiltro,
} from '@/components/nucleo/tabla/tipos';
import { Button } from '@/components/ui/button';
import { usePermisos } from '@/composables/usePuede';
import { useTablaCursor } from '@/composables/useTablaCursor';
import { originacionApi } from '@/lib/api/originacion';
import type {
    EstadoSolicitud,
    Solicitud,
    SucursalResumen,
} from '@/lib/api/originacion';
import { formatearEntero } from '@/lib/formato';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Originación', href: '/originacion/solicitudes' },
            { title: 'Solicitudes', href: '/originacion/solicitudes' },
        ],
    },
});

const { puede } = usePermisos();
const vista = useStorage<'tablero' | 'lista'>(
    'corelana.originacion.vista',
    'tablero',
);
const POR_COLUMNA = 30;

// ── Filtros comunes ────────────────────────────────────────────────────────────
const filtro = reactive({ texto: '', sucursal: '' });
const sucursales = ref<SucursalResumen[]>([]);
originacionApi
    .sucursales()
    .then((r) => (sucursales.value = r.data))
    .catch(() => (sucursales.value = []));

/** Un número de contrato empieza con 3 letras + 2 dígitos + letra de frecuencia (ORI26S…). */
function parametrosBusqueda(texto: string): Record<string, string | undefined> {
    const t = texto.trim().toUpperCase();

    if (!t) {
        return {};
    }

    return /^[A-Z]{3}\d{2}[A-Z]/.test(t)
        ? { numero_contrato: t }
        : { folio: t };
}

// ── Tablero ────────────────────────────────────────────────────────────────────
type Columna_ = {
    estado: EstadoSolicitud;
    filas: Solicitud[];
    hayMas: boolean;
};
const columnas = shallowRef<Columna_[]>(
    COLUMNAS_TABLERO.map((c) => ({
        estado: c.estado,
        filas: [],
        hayMas: false,
    })),
);
const cargando = ref(false);
const error = ref<unknown>(null);
let control: AbortController | null = null;

async function cargarTablero(): Promise<void> {
    control?.abort();
    const actual = new AbortController();
    control = actual;
    cargando.value = true;
    error.value = null;
    const base = {
        ...parametrosBusqueda(filtro.texto),
        sucursal: filtro.sucursal || undefined,
        por_pagina: POR_COLUMNA,
    };

    try {
        const resultado = await Promise.all(
            COLUMNAS_TABLERO.map(async (c) => {
                const estados = [c.estado, ...(c.agrupa ?? [])];
                const paginas = await Promise.all(
                    estados.map((e) =>
                        originacionApi.solicitudes(
                            { ...base, estado: e },
                            actual.signal,
                        ),
                    ),
                );
                const filas = paginas.flatMap((p) => p.data);
                const hayMas = paginas.some((p) =>
                    Boolean(
                        (p.meta as { next_cursor?: string } | undefined)
                            ?.next_cursor,
                    ),
                );

                return { estado: c.estado, filas, hayMas };
            }),
        );

        if (!actual.signal.aborted) {
            columnas.value = resultado;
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

const recargarConPausa = useDebounceFn(() => {
    void cargarTablero();
    void tabla.recargar();
}, 300);
watch(filtro, () => void recargarConPausa());
void cargarTablero();

const total = computed(() =>
    columnas.value.reduce((n, c) => n + c.filas.length, 0),
);

// ── Arrastre ───────────────────────────────────────────────────────────────────
const arrastrada = ref<Solicitud | null>(null);
const ocupadas = ref(new Set<string>());

function destinoValido(estado: EstadoSolicitud): boolean {
    return (
        arrastrada.value !== null &&
        movimiento(arrastrada.value.estado, estado, puede) !== null
    );
}

const ZONAS: {
    estado: EstadoSolicitud;
    etiqueta: string;
    icono: typeof Ban;
}[] = [
    {
        estado: 'devuelta_a_promotor',
        etiqueta: 'Devolver',
        icono: CornerUpLeft,
    },
    { estado: 'rechazada', etiqueta: 'Rechazar', icono: XCircle },
    { estado: 'cancelada', etiqueta: 'Cancelar', icono: Ban },
];
const zonasVisibles = computed(() =>
    ZONAS.filter((z) => destinoValido(z.estado)),
);

const sobre = ref<EstadoSolicitud | null>(null);

function alMoverPuntero(e: PointerEvent): void {
    if (!arrastrada.value) {
        return;
    }

    sobre.value = destinoEn(e.clientX, e.clientY);
}

function destinoEn(x: number, y: number): EstadoSolicitud | null {
    for (const el of document.elementsFromPoint(x, y)) {
        const d = (el as HTMLElement).dataset?.destino;

        if (d) {
            return d as EstadoSolicitud;
        }
    }

    return null;
}

function alSoltar(s: Solicitud, x: number, y: number): void {
    const destino = destinoEn(x, y);
    arrastrada.value = null;
    sobre.value = null;

    if (!destino || destino === s.estado) {
        return;
    }

    const m = movimiento(s.estado, destino, puede);

    if (m) {
        abrirMovimiento(s, { ...m, hacia: destino });
    }
}

// ── Diálogo de movimiento ───────────────────────────────────────────────────────
const dialogo = reactive<{
    abierto: boolean;
    solicitud: Solicitud | null;
    mov: (Movimiento & { hacia: EstadoSolicitud }) | null;
}>({
    abierto: false,
    solicitud: null,
    mov: null,
});

function abrirMovimiento(
    s: Solicitud,
    m: Movimiento & { hacia: EstadoSolicitud },
): void {
    dialogo.solicitud = s;
    dialogo.mov = m;
    dialogo.abierto = true;
}

async function alTerminarMovimiento(): Promise<void> {
    const uuid = dialogo.solicitud?.uuid;

    if (uuid) {
        ocupadas.value.add(uuid);
    }

    await cargarTablero();

    if (uuid) {
        ocupadas.value.delete(uuid);
    }
}

// ── Lista ──────────────────────────────────────────────────────────────────────
const tabla = useTablaCursor<Solicitud>(
    ({ cursor, filtros, limite, senal }) =>
        originacionApi.solicitudes(
            {
                ...parametrosBusqueda(filtros.numero_contrato || filtro.texto),
                sucursal: filtro.sucursal || undefined,
                estado: filtros.estado || undefined,
                desde: filtros.desde || undefined,
                cursor: cursor ?? undefined,
                por_pagina: limite,
            },
            senal,
        ),
    {
        limite: 25,
        filtrosIniciales: { numero_contrato: '', estado: '', desde: '' },
        inmediata: vista.value === 'lista',
    },
);

watch(vista, (v) => v === 'lista' && void tabla.recargar());

const definicionesFiltro: DefinicionFiltro[] = [
    {
        clave: 'estado',
        etiqueta: 'Estado',
        tipo: 'seleccion',
        opciones: (Object.keys(ESTADOS_SOLICITUD) as EstadoSolicitud[]).map(
            (e) => ({ valor: e, etiqueta: ESTADOS_SOLICITUD[e].etiqueta }),
        ),
    },
    { clave: 'desde', etiqueta: 'Desde', tipo: 'fecha' },
];

const columnasTabla: Columna<Solicitud>[] = [
    { clave: 'folio', etiqueta: 'Folio', tipo: 'clave', ocultable: false },
    {
        clave: 'contrato',
        etiqueta: 'Contrato',
        tipo: 'clave',
        valor: (s) => s.contrato?.numero_contrato ?? '—',
    },
    { clave: 'solicitante.nombre', etiqueta: 'Solicitante' },
    { clave: 'producto.nombre', etiqueta: 'Producto' },
    { clave: 'sucursal.nombre', etiqueta: 'Sucursal', visible: false },
    { clave: 'estado', etiqueta: 'Estado' },
    { clave: 'monto_solicitado', etiqueta: 'Monto', tipo: 'monto' },
    { clave: 'plazo', etiqueta: 'Plazo', tipo: 'entero' },
    { clave: 'fecha_solicitud', etiqueta: 'Fecha', tipo: 'fecha' },
    {
        clave: 'estado_cambiado_en',
        etiqueta: 'Último cambio',
        tipo: 'fecha_hora',
        visible: false,
    },
];

const nueva = ref(false);
function abrirFicha(s: Solicitud): void {
    router.visit(`/originacion/solicitudes/${s.uuid}`);
}
</script>

<template>
    <Head title="Solicitudes" />

    <MotionConfig reduced-motion="user">
        <div
            class="flex min-w-0 flex-col gap-5 p-4 md:p-6"
            @pointermove="alMoverPuntero"
        >
            <EncabezadoPagina titulo="Solicitudes">
                <template #acciones>
                    <div
                        class="flex rounded-md border bg-card p-0.5"
                        role="group"
                        aria-label="Vista"
                    >
                        <button
                            v-for="v in [
                                {
                                    valor: 'tablero',
                                    etiqueta: 'Tablero',
                                    icono: KanbanSquare,
                                },
                                {
                                    valor: 'lista',
                                    etiqueta: 'Lista',
                                    icono: List,
                                },
                            ] as const"
                            :key="v.valor"
                            type="button"
                            :aria-pressed="vista === v.valor"
                            :class="[
                                'relative flex h-7 items-center gap-1.5 rounded-sm px-2.5 text-sm transition-colors duration-(--dur-instant)',
                                vista === v.valor
                                    ? 'text-foreground'
                                    : 'text-muted-foreground hover:text-foreground',
                            ]"
                            @click="vista = v.valor"
                        >
                            <motion.span
                                v-if="vista === v.valor"
                                layout-id="vista-solicitudes"
                                class="absolute inset-0 rounded-sm bg-muted"
                                :transition="{
                                    type: 'spring',
                                    stiffness: 380,
                                    damping: 32,
                                }"
                            />
                            <component
                                :is="v.icono"
                                class="relative size-4"
                                aria-hidden="true"
                            />
                            <span class="relative">{{ v.etiqueta }}</span>
                        </button>
                    </div>
                    <Button
                        v-if="puede('originacion.solicitud.crear')"
                        @click="nueva = true"
                    >
                        <FilePlus2 class="size-4" aria-hidden="true" />Nueva
                        solicitud
                    </Button>
                </template>
            </EncabezadoPagina>

            <div class="flex flex-wrap items-center gap-2">
                <div class="relative w-full sm:w-72">
                    <Search
                        class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                        aria-hidden="true"
                    />
                    <input
                        v-model="filtro.texto"
                        type="search"
                        :class="[CLASE_CAMPO, 'pl-9']"
                        placeholder="Folio o número de contrato"
                        aria-label="Buscar por folio o número de contrato"
                    />
                </div>
                <select
                    v-if="sucursales.length > 1"
                    v-model="filtro.sucursal"
                    :class="[CLASE_CAMPO, 'w-auto min-w-44']"
                    aria-label="Sucursal"
                >
                    <option value="">Todas las sucursales</option>
                    <option
                        v-for="s in sucursales"
                        :key="s.uuid"
                        :value="s.uuid"
                    >
                        {{ s.nombre }}
                    </option>
                </select>
                <span
                    v-if="vista === 'tablero'"
                    class="ml-auto cifra text-sm text-muted-foreground"
                    >{{ formatearEntero(total) }} en curso</span
                >
                <Button
                    v-if="vista === 'tablero'"
                    variant="ghost"
                    size="icon-sm"
                    :disabled="cargando"
                    aria-label="Actualizar"
                    @click="cargarTablero"
                >
                    <RefreshCw
                        :class="['size-4', cargando ? 'animate-spin' : '']"
                        aria-hidden="true"
                    />
                </Button>
            </div>

            <template v-if="vista === 'tablero'">
                <EstadoError
                    v-if="error"
                    :error="error"
                    @reintentar="cargarTablero"
                />
                <div
                    v-else
                    class="-mx-4 overflow-x-auto px-4 pb-4 md:-mx-6 md:px-6"
                    :class="arrastrada ? 'overflow-x-visible' : ''"
                >
                    <div class="flex min-h-[60vh] gap-3">
                        <section
                            v-for="col in columnas"
                            :key="col.estado"
                            :data-destino="col.estado"
                            :aria-label="ESTADOS_SOLICITUD[col.estado].etiqueta"
                            :class="[
                                'flex w-72 shrink-0 flex-col rounded-xl border bg-muted/40 transition-[opacity,box-shadow,background-color] duration-(--dur-rapida)',
                                arrastrada &&
                                !destinoValido(col.estado) &&
                                col.estado !== arrastrada.estado
                                    ? 'opacity-45'
                                    : '',
                                arrastrada && destinoValido(col.estado)
                                    ? 'border-dashed border-primary/60 bg-primary/5'
                                    : '',
                                sobre === col.estado &&
                                destinoValido(col.estado)
                                    ? 'bg-primary/10 ring-2 ring-primary/50'
                                    : '',
                            ]"
                        >
                            <header
                                class="flex items-center gap-2 px-3 pt-3 pb-2"
                            >
                                <span
                                    :class="[
                                        'size-2 rounded-full',
                                        PUNTO_ROL[
                                            ESTADOS_SOLICITUD[col.estado].rol
                                        ],
                                    ]"
                                    aria-hidden="true"
                                />
                                <h2 class="text-sm font-semibold">
                                    {{ ESTADOS_SOLICITUD[col.estado].etiqueta }}
                                </h2>
                                <span
                                    class="ml-auto rounded-full bg-background px-2 cifra text-xs text-muted-foreground"
                                >
                                    {{ col.filas.length
                                    }}{{ col.hayMas ? '+' : '' }}
                                </span>
                            </header>
                            <div class="flex flex-1 flex-col gap-2 px-2 pb-2">
                                <template v-if="cargando && !col.filas.length">
                                    <div
                                        v-for="n in 2"
                                        :key="n"
                                        class="h-24 animate-pulso rounded-lg bg-muted"
                                    />
                                </template>
                                <TarjetaSolicitud
                                    v-for="(s, i) in col.filas"
                                    :key="s.uuid"
                                    :solicitud="s"
                                    :indice="i"
                                    :ocupada="ocupadas.has(s.uuid)"
                                    :movimientos="
                                        movimientosDisponibles(s.estado, puede)
                                    "
                                    @abrir="abrirFicha(s)"
                                    @mover="(m) => abrirMovimiento(s, m)"
                                    @arrastre-inicio="arrastrada = s"
                                    @arrastre-fin="(x, y) => alSoltar(s, x, y)"
                                />
                                <p
                                    v-if="!cargando && !col.filas.length"
                                    class="px-2 py-6 text-center text-xs text-muted-foreground"
                                >
                                    Sin solicitudes
                                </p>
                                <button
                                    v-if="col.hayMas"
                                    type="button"
                                    class="mt-auto rounded-md py-1.5 text-xs text-primary hover:bg-background"
                                    @click="
                                        tabla.filtros.estado = col.estado;
                                        vista = 'lista';
                                    "
                                >
                                    Ver todas
                                </button>
                            </div>
                        </section>
                    </div>
                </div>

                <AnimatePresence>
                    <motion.div
                        v-if="arrastrada && zonasVisibles.length"
                        class="pointer-events-none fixed inset-x-0 bottom-6 z-40 flex justify-center gap-3 px-4"
                        :initial="{ opacity: 0, y: 24 }"
                        :animate="{ opacity: 1, y: 0 }"
                        :exit="{ opacity: 0, y: 24 }"
                        :transition="{
                            type: 'spring',
                            stiffness: 380,
                            damping: 32,
                        }"
                    >
                        <div
                            v-for="z in zonasVisibles"
                            :key="z.estado"
                            :data-destino="z.estado"
                            :class="[
                                'pointer-events-auto flex h-14 min-w-36 items-center justify-center gap-2 rounded-xl border-2 border-dashed px-5 text-sm font-medium shadow-e2 backdrop-blur transition-[transform,background-color] duration-(--dur-rapida)',
                                z.estado === 'devuelta_a_promotor'
                                    ? 'border-vencido/60 bg-vencido-tenue/90 text-vencido'
                                    : 'border-negativo/60 bg-negativo-tenue/90 text-negativo',
                                sobre === z.estado ? 'scale-105' : '',
                            ]"
                        >
                            <component
                                :is="z.icono"
                                class="size-4"
                                aria-hidden="true"
                            />{{ z.etiqueta }}
                        </div>
                    </motion.div>
                </AnimatePresence>
            </template>

            <TablaDatos
                v-else
                id-tabla="originacion-solicitudes"
                etiqueta="Solicitudes"
                :columnas="columnasTabla"
                :filas="tabla.filas.value"
                :cargando="tabla.cargando.value"
                :error="tabla.error.value"
                :filtros="tabla.filtros"
                :definiciones-filtro="definicionesFiltro"
                :pagina="tabla.pagina.value"
                :hay-siguiente="tabla.haySiguiente.value"
                :hay-anterior="tabla.hayAnterior.value"
                titulo-vacio="Sin solicitudes"
                @filtrar="(c, v) => (tabla.filtros[c] = v)"
                @limpiar-filtros="tabla.limpiarFiltros"
                @siguiente="tabla.siguiente"
                @anterior="tabla.anterior"
                @reintentar="tabla.recargar"
                @seleccionar="abrirFicha"
            >
                <template #celda-estado="{ fila }">
                    <InsigniaSolicitud :estado="fila.estado" />
                </template>
            </TablaDatos>
        </div>
    </MotionConfig>

    <DialogoMovimiento
        v-if="dialogo.solicitud"
        v-model:abierto="dialogo.abierto"
        :solicitud="dialogo.solicitud"
        :movimiento="dialogo.mov"
        @hecho="alTerminarMovimiento"
    />
    <DialogoNuevaSolicitud v-model:abierto="nueva" @creada="abrirFicha" />
</template>
