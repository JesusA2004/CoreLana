<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { onKeyStroke } from '@vueuse/core';
import { AnimatePresence, motion, MotionConfig } from 'motion-v';
import { computed, reactive, ref, watch } from 'vue';
import {
    CheckCheck,
    CornerUpLeft,
    ExternalLink,
    History,
    Inbox,
    RefreshCw,
    ShieldAlert,
    XCircle,
} from '@lucide/vue';
import { toast } from 'vue-sonner';
import DialogoMovimiento from '@/components/originacion/DialogoMovimiento.vue';
import InsigniaSolicitud from '@/components/originacion/InsigniaSolicitud.vue';
import { etiquetaCatalogo, movimiento } from '@/components/originacion/flujo';
import type { Movimiento } from '@/components/originacion/flujo';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import Monto from '@/components/nucleo/Monto.vue';
import { Button } from '@/components/ui/button';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { originacionApi } from '@/lib/api/originacion';
import type { EstadoSolicitud, Solicitud } from '@/lib/api/originacion';
import { formatearEntero } from '@/lib/formato';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Originación', href: '/originacion/solicitudes' },
            { title: 'Mesa de control', href: '/originacion/mesa-control' },
        ],
    },
});

const { puede } = usePermisos();

const cola = useConsulta((s) =>
    originacionApi
        .solicitudes({ estado: 'en_mesa_control', por_pagina: 100 }, s)
        .then((r) => r.data),
);
// La más antigua primero: la mesa atiende por orden de llegada.
const filas = computed(() =>
    [...(cola.datos.value ?? [])].sort((a, b) =>
        a.estado_cambiado_en.localeCompare(b.estado_cambiado_en),
    ),
);

const elegida = ref<string | null>(null);
watch(filas, (f) => {
    if (!f.some((s) => s.uuid === elegida.value)) {
        elegida.value = f[0]?.uuid ?? null;
    }
});

const detalle = useConsulta(
    async (s) =>
        elegida.value
            ? (await originacionApi.solicitud(elegida.value, s)).data
            : null,
    { dependencias: [elegida], inmediata: false },
);
const d = computed(() =>
    detalle.datos.value?.uuid === elegida.value ? detalle.datos.value : null,
);

function mover(paso: number): void {
    const i = filas.value.findIndex((s) => s.uuid === elegida.value);
    const siguiente =
        filas.value[Math.min(filas.value.length - 1, Math.max(0, i + paso))];

    if (siguiente) {
        elegida.value = siguiente.uuid;
    }
}

onKeyStroke('ArrowDown', (e) => {
    if (
        !(
            e.target instanceof HTMLInputElement ||
            e.target instanceof HTMLTextAreaElement
        ) &&
        !dialogo.abierto
    ) {
        e.preventDefault();
        mover(1);
    }
});
onKeyStroke('ArrowUp', (e) => {
    if (
        !(
            e.target instanceof HTMLInputElement ||
            e.target instanceof HTMLTextAreaElement
        ) &&
        !dialogo.abierto
    ) {
        e.preventDefault();
        mover(-1);
    }
});

const ACCIONES: {
    hacia: EstadoSolicitud;
    icono: typeof CheckCheck;
    variante: 'default' | 'outline' | 'destructive';
}[] = [
    { hacia: 'rechazada', icono: XCircle, variante: 'destructive' },
    { hacia: 'devuelta_a_promotor', icono: CornerUpLeft, variante: 'outline' },
    { hacia: 'en_investigacion', icono: CheckCheck, variante: 'default' },
];

const acciones = computed(() =>
    ACCIONES.map((a) => ({
        ...a,
        mov: movimiento('en_mesa_control', a.hacia, puede),
    })).filter((a): a is typeof a & { mov: Movimiento } => a.mov !== null),
);

const dialogo = reactive<{
    abierto: boolean;
    mov: (Movimiento & { hacia: EstadoSolicitud }) | null;
}>({ abierto: false, mov: null });

function ejecutar(mov: Movimiento, hacia: EstadoSolicitud): void {
    dialogo.mov = { ...mov, hacia };
    dialogo.abierto = true;
}

async function alResolver(s: Solicitud | null): Promise<void> {
    const anterior = elegida.value;
    mover(1);

    if (elegida.value === anterior) {
        elegida.value = null;
    }

    toast.success(
        s?.estado === 'en_investigacion'
            ? 'Validada. Pasó a investigación.'
            : 'Listo. La solicitud salió de la mesa.',
    );
    await cola.recargar();
}

function horasEnMesa(s: Solicitud): number {
    return Math.floor(
        (Date.now() - Date.parse(s.estado_cambiado_en)) / 3_600_000,
    );
}
</script>

<template>
    <Head title="Mesa de control" />

    <MotionConfig reduced-motion="user">
        <div class="flex min-h-0 flex-1 flex-col gap-5 p-4 md:p-6">
            <EncabezadoPagina titulo="Mesa de control">
                <template #acciones>
                    <span class="cifra text-sm text-muted-foreground"
                        >{{ formatearEntero(filas.length) }} por revisar</span
                    >
                    <Button
                        variant="ghost"
                        size="icon-sm"
                        :disabled="cola.cargando.value"
                        aria-label="Actualizar"
                        @click="cola.recargar"
                    >
                        <RefreshCw
                            :class="[
                                'size-4',
                                cola.cargando.value ? 'animate-spin' : '',
                            ]"
                            aria-hidden="true"
                        />
                    </Button>
                </template>
            </EncabezadoPagina>

            <EstadoError
                v-if="cola.error.value"
                :error="cola.error.value"
                @reintentar="cola.recargar"
            />
            <EstadoVacio
                v-else-if="!cola.cargando.value && !filas.length"
                titulo="La mesa está al día"
                :icono="Inbox"
            />

            <div
                v-else
                class="grid min-h-0 flex-1 gap-4 lg:grid-cols-[22rem_1fr]"
            >
                <ol
                    class="flex max-h-[calc(100svh-12rem)] flex-col gap-1.5 overflow-y-auto pr-1"
                    aria-label="Solicitudes en mesa de control"
                >
                    <template v-if="cola.cargando.value && !filas.length">
                        <li
                            v-for="n in 6"
                            :key="n"
                            class="h-16 animate-pulso rounded-lg bg-muted"
                        />
                    </template>
                    <AnimatePresence>
                        <motion.li
                            v-for="(s, i) in filas"
                            :key="s.uuid"
                            layout
                            :initial="{ opacity: 0, x: -8 }"
                            :animate="{
                                opacity: 1,
                                x: 0,
                                transition: { delay: Math.min(i, 10) * 0.025 },
                            }"
                            :exit="{
                                opacity: 0,
                                x: 24,
                                transition: { duration: 0.18 },
                            }"
                        >
                            <button
                                type="button"
                                :aria-current="
                                    elegida === s.uuid ? 'true' : undefined
                                "
                                :class="[
                                    'relative flex w-full items-center gap-3 rounded-lg border px-3 py-2.5 text-left transition-colors duration-(--dur-instant)',
                                    elegida === s.uuid
                                        ? 'border-primary/50 bg-primary/5'
                                        : 'bg-card hover:border-primary/30',
                                ]"
                                @click="elegida = s.uuid"
                            >
                                <motion.span
                                    v-if="elegida === s.uuid"
                                    layout-id="mesa-elegida"
                                    class="absolute inset-y-2 left-0 w-[3px] rounded-full bg-primary"
                                    :transition="{
                                        type: 'spring',
                                        stiffness: 380,
                                        damping: 32,
                                    }"
                                />
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-sm font-medium">
                                        {{ s.solicitante?.nombre ?? '—' }}
                                    </p>
                                    <p
                                        class="clave text-xs text-muted-foreground"
                                    >
                                        {{ s.folio }} · {{ s.sucursal?.nombre }}
                                    </p>
                                </div>
                                <div class="text-right">
                                    <Monto
                                        :valor="s.monto_solicitado"
                                        class="text-sm"
                                    />
                                    <p
                                        :class="[
                                            'cifra text-[11px]',
                                            horasEnMesa(s) >= 24
                                                ? 'font-medium text-vencido'
                                                : 'text-muted-foreground',
                                        ]"
                                    >
                                        <Fecha
                                            :valor="s.estado_cambiado_en"
                                            modo="relativo"
                                        />
                                    </p>
                                </div>
                            </button>
                        </motion.li>
                    </AnimatePresence>
                </ol>

                <section
                    class="min-w-0 rounded-xl border bg-card"
                    aria-live="polite"
                >
                    <div
                        v-if="detalle.cargando.value && !d"
                        class="space-y-3 p-5"
                    >
                        <div class="h-8 w-1/2 animate-pulso rounded bg-muted" />
                        <div class="h-40 animate-pulso rounded bg-muted" />
                    </div>
                    <EstadoError
                        v-else-if="detalle.error.value"
                        :error="detalle.error.value"
                        @reintentar="detalle.recargar"
                    />
                    <Transition v-else name="desvanecer" mode="out-in">
                        <div
                            v-if="d"
                            :key="d.uuid"
                            class="flex h-full flex-col"
                        >
                            <header
                                class="flex flex-wrap items-start gap-3 border-b p-5"
                            >
                                <div class="min-w-0 flex-1">
                                    <div
                                        class="flex flex-wrap items-center gap-2"
                                    >
                                        <h2 class="text-subtitulo">
                                            {{ d.solicitante?.nombre }}
                                        </h2>
                                        <InsigniaSolicitud :estado="d.estado" />
                                    </div>
                                    <p
                                        class="clave text-xs text-muted-foreground"
                                    >
                                        {{ d.folio }} ·
                                        {{ d.producto?.nombre }} ·
                                        {{ d.sucursal?.nombre }}
                                    </p>
                                </div>
                                <Link
                                    :href="`/originacion/solicitudes/${d.uuid}`"
                                    class="inline-flex items-center gap-1 text-sm text-primary hover:underline"
                                >
                                    Ficha completa<ExternalLink
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />
                                </Link>
                            </header>

                            <div class="grid flex-1 gap-5 p-5 xl:grid-cols-2">
                                <dl
                                    class="grid grid-cols-2 content-start gap-x-4 gap-y-2.5 text-sm"
                                >
                                    <dt class="text-muted-foreground">Monto</dt>
                                    <dd class="text-right">
                                        <Monto :valor="d.monto_solicitado" />
                                    </dd>
                                    <dt class="text-muted-foreground">Plazo</dt>
                                    <dd class="text-right cifra">
                                        {{ d.plazo }} ·
                                        {{ etiquetaCatalogo(d.frecuencia) }}
                                    </dd>
                                    <dt class="text-muted-foreground">
                                        Destino
                                    </dt>
                                    <dd class="text-right">
                                        {{ etiquetaCatalogo(d.destino) }}
                                    </dd>
                                    <dt class="text-muted-foreground">
                                        Origen
                                    </dt>
                                    <dd class="text-right">
                                        {{ etiquetaCatalogo(d.origen_credito) }}
                                    </dd>
                                    <dt class="text-muted-foreground">
                                        Cliente
                                    </dt>
                                    <dd class="text-right clave">
                                        {{ d.cliente?.numero_cliente ?? '—' }}
                                    </dd>
                                    <dt class="text-muted-foreground">
                                        Avales
                                    </dt>
                                    <dd class="text-right cifra">
                                        {{ d.avales?.length ?? 0 }}
                                    </dd>
                                    <dt class="text-muted-foreground">
                                        Garantías
                                    </dt>
                                    <dd class="text-right cifra">
                                        {{ d.garantias?.length ?? 0 }}
                                    </dd>
                                    <dt class="text-muted-foreground">
                                        Desembolso estimado
                                    </dt>
                                    <dd class="text-right">
                                        <Fecha
                                            :valor="d.fecha_desembolso_estimada"
                                        />
                                    </dd>
                                </dl>

                                <div class="space-y-4">
                                    <section aria-labelledby="t-rechazos">
                                        <h3
                                            id="t-rechazos"
                                            class="mb-2 flex items-center gap-1.5 text-sm font-semibold"
                                        >
                                            <ShieldAlert
                                                class="size-4 text-muted-foreground"
                                                aria-hidden="true"
                                            />Rechazos anteriores
                                        </h3>
                                        <p
                                            v-if="!d.rechazos_previos?.length"
                                            class="text-sm text-muted-foreground"
                                        >
                                            Sin rechazos anteriores.
                                        </p>
                                        <ul v-else class="space-y-2">
                                            <li
                                                v-for="r in d.rechazos_previos"
                                                :key="r.rechazo_uuid"
                                                class="rounded-md border border-negativo/20 bg-negativo-tenue/50 p-2.5 text-sm"
                                            >
                                                <div
                                                    class="flex items-center gap-2"
                                                >
                                                    <span class="font-medium">{{
                                                        etiquetaCatalogo(
                                                            r.motivo,
                                                        )
                                                    }}</span>
                                                    <InsigniaEstado
                                                        class="ml-auto"
                                                        :estado="r.categoria"
                                                        :etiqueta="
                                                            etiquetaCatalogo(
                                                                r.categoria,
                                                            )
                                                        "
                                                        rol="negativo"
                                                    />
                                                </div>
                                                <p
                                                    v-if="r.comentario"
                                                    class="mt-1 text-muted-foreground"
                                                >
                                                    {{ r.comentario }}
                                                </p>
                                                <p
                                                    class="mt-1 text-xs text-muted-foreground"
                                                >
                                                    <Fecha
                                                        :valor="r.rechazado_en"
                                                    /> <span
                                                        v-if="r.folio"
                                                        class="clave"
                                                        >· {{ r.folio }}</span
                                                    >
                                                </p>
                                            </li>
                                        </ul>
                                    </section>
                                    <section
                                        v-if="d.devoluciones?.length"
                                        aria-labelledby="t-devol"
                                    >
                                        <h3
                                            id="t-devol"
                                            class="mb-2 flex items-center gap-1.5 text-sm font-semibold"
                                        >
                                            <History
                                                class="size-4 text-muted-foreground"
                                                aria-hidden="true"
                                            />Devoluciones de esta solicitud
                                        </h3>
                                        <ul class="space-y-2">
                                            <li
                                                v-for="x in d.devoluciones"
                                                :key="x.uuid"
                                                class="rounded-md bg-muted/50 p-2.5 text-sm"
                                            >
                                                {{ x.observaciones }}
                                                <p
                                                    class="mt-1 text-xs text-muted-foreground"
                                                >
                                                    <Fecha
                                                        :valor="x.devuelto_en"
                                                        modo="fecha_hora"
                                                    />
                                                </p>
                                            </li>
                                        </ul>
                                    </section>
                                </div>
                            </div>

                            <footer
                                v-if="acciones.length"
                                class="flex flex-wrap items-center justify-end gap-2 border-t bg-muted/30 px-5 py-3"
                            >
                                <span
                                    class="mr-auto hidden text-xs text-muted-foreground sm:inline"
                                >
                                    <kbd class="rounded-sm border px-1 clave"
                                        >↑</kbd
                                    > <kbd class="rounded-sm border px-1 clave"
                                        >↓</kbd
                                    >
                                    para moverte
                                </span>
                                <Button
                                    v-for="a in acciones"
                                    :key="a.hacia"
                                    :variant="a.variante"
                                    @click="ejecutar(a.mov, a.hacia)"
                                >
                                    <component
                                        :is="a.icono"
                                        class="size-4"
                                        aria-hidden="true"
                                    />{{
                                        a.hacia === 'en_investigacion'
                                            ? 'Validar'
                                            : a.mov.etiqueta
                                    }}
                                </Button>
                            </footer>
                        </div>
                    </Transition>
                </section>
            </div>
        </div>
    </MotionConfig>

    <DialogoMovimiento
        v-if="d"
        v-model:abierto="dialogo.abierto"
        :solicitud="d"
        :movimiento="dialogo.mov"
        @hecho="alResolver"
    />
</template>
