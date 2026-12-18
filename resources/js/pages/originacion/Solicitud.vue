<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import {
    ArrowLeft,
    ChevronDown,
    FileDown,
    Gauge,
    Loader2,
    ThumbsDown,
    ThumbsUp,
    MinusCircle,
} from '@lucide/vue';
import {
    TabsContent,
    TabsIndicator,
    TabsList,
    TabsRoot,
    TabsTrigger,
} from 'reka-ui';
import { toast } from 'vue-sonner';
import DialogoMovimiento from '@/components/originacion/DialogoMovimiento.vue';
import InsigniaSolicitud from '@/components/originacion/InsigniaSolicitud.vue';
import LineaFlujo from '@/components/originacion/LineaFlujo.vue';
import PanelEvaluacion from '@/components/originacion/PanelEvaluacion.vue';
import {
    ESTADOS_SOLICITUD,
    etiquetaCatalogo,
    movimientosDisponibles,
} from '@/components/originacion/flujo';
import type { Movimiento } from '@/components/originacion/flujo';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import Monto from '@/components/nucleo/Monto.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { mensajeDeError } from '@/lib/api';
import { originacionApi } from '@/lib/api/originacion';
import type { EstadoSolicitud } from '@/lib/api/originacion';
import { formatearTasa } from '@/lib/formato';

const props = defineProps<{ solicitud: string }>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Originación', href: '/originacion/solicitudes' },
            { title: 'Solicitud', href: '/originacion/solicitudes' },
        ],
    },
});

const { puede } = usePermisos();
const detalle = useConsulta((s) =>
    originacionApi.solicitud(props.solicitud, s).then((r) => r.data),
);
const s = computed(() => detalle.datos.value);
const historial = useConsulta(
    (sg) => originacionApi.historial(props.solicitud, sg).then((r) => r.data),
    { inmediata: false },
);
const verificaciones = useConsulta(
    (sg) =>
        originacionApi.verificaciones(props.solicitud, sg).then((r) => r.data),
    { inmediata: false },
);

const pestana = ref('resumen');
watch(pestana, (p) => {
    if (p === 'historial' && !historial.datos.value) {
        void historial.recargar();
        void verificaciones.recargar();
    }
});

const movimientos = computed(() =>
    s.value ? movimientosDisponibles(s.value.estado, puede) : [],
);
const principal = computed(
    () =>
        movimientos.value.find(
            (m) =>
                !['rechazada', 'cancelada', 'devuelta_a_promotor'].includes(
                    m.hacia,
                ),
        ) ?? null,
);
const secundarios = computed(() =>
    movimientos.value.filter((m) => m !== principal.value),
);

const evaluacion = computed(
    () =>
        [...(s.value?.evaluaciones ?? [])].sort(
            (a, b) => b.numero - a.numero,
        )[0] ?? null,
);
const conComite = computed(
    () =>
        s.value?.instancia_aprobacion === 'comite' ||
        s.value?.estado === 'en_comite',
);

const dialogo = reactive<{
    abierto: boolean;
    mov: (Movimiento & { hacia: EstadoSolicitud }) | null;
}>({ abierto: false, mov: null });
function mover(m: Movimiento & { hacia: EstadoSolicitud }): void {
    dialogo.mov = m;
    dialogo.abierto = true;
}

async function alMover(): Promise<void> {
    await detalle.recargar();
    historial.datos.value = null;

    if (s.value) {
        toast.success(
            `La solicitud quedó en ${ESTADOS_SOLICITUD[s.value.estado]?.etiqueta ?? s.value.estado}.`,
        );
    }
}

// Evaluar
const evaluando = ref(false);
async function evaluar(): Promise<void> {
    evaluando.value = true;

    try {
        await originacionApi.evaluar(props.solicitud);
        await detalle.recargar();
        pestana.value = 'evaluacion';
        toast.success('La evaluación quedó registrada.');
    } catch (e) {
        toast.error(mensajeDeError(e));
    } finally {
        evaluando.value = false;
    }
}

// Votar en comité
const votando = ref<string | null>(null);
async function votar(
    voto: 'a_favor' | 'en_contra' | 'abstencion',
): Promise<void> {
    votando.value = voto;

    try {
        await originacionApi.votar(props.solicitud, voto);
        await detalle.recargar();
        toast.success('Tu voto quedó registrado.');
    } catch (e) {
        toast.error(mensajeDeError(e));
    } finally {
        votando.value = null;
    }
}

// Contrato
const descargando = ref(false);
async function descargarContrato(): Promise<void> {
    if (!s.value?.contrato) {
        return;
    }

    descargando.value = true;

    try {
        const r = await originacionApi.descargarContrato(s.value.contrato.uuid);
        window.open(r.data.url, '_blank', 'noopener');
    } catch (e) {
        toast.error(mensajeDeError(e));
    } finally {
        descargando.value = false;
    }
}

const PESTANAS = computed(() => [
    { valor: 'resumen', etiqueta: 'Resumen' },
    { valor: 'evaluacion', etiqueta: 'Evaluación de riesgo' },
    { valor: 'dictamen', etiqueta: 'Dictamen y comité' },
    { valor: 'contrato', etiqueta: 'Contrato' },
    { valor: 'historial', etiqueta: 'Historial' },
]);
</script>

<template>
    <Head :title="s ? `Solicitud ${s.folio}` : 'Solicitud'" />

    <div class="flex min-w-0 flex-col gap-5 p-4 md:p-6">
        <EstadoError
            v-if="detalle.error.value"
            :error="detalle.error.value"
            @reintentar="detalle.recargar"
        />

        <template v-else-if="!s">
            <div class="h-28 animate-pulso rounded-lg bg-muted" />
            <div class="h-64 animate-pulso rounded-lg bg-muted" />
        </template>

        <template v-else>
            <header class="space-y-5 rounded-xl border bg-card p-5">
                <div class="flex flex-wrap items-start gap-4">
                    <div class="min-w-0 flex-1 space-y-1">
                        <Link
                            href="/originacion/solicitudes"
                            class="inline-flex items-center gap-1 text-xs text-muted-foreground hover:text-foreground"
                        >
                            <ArrowLeft
                                class="size-3.5"
                                aria-hidden="true"
                            />Solicitudes
                        </Link>
                        <div class="flex flex-wrap items-center gap-2">
                            <h1 class="text-titulo">
                                {{ s.solicitante?.nombre ?? 'Solicitud' }}
                            </h1>
                            <InsigniaSolicitud :estado="s.estado" />
                            <InsigniaEstado
                                v-if="s.subestatus"
                                :estado="s.subestatus"
                                :etiqueta="etiquetaCatalogo(s.subestatus)"
                                rol="info"
                            />
                        </div>
                        <p
                            class="flex flex-wrap gap-x-3 text-sm text-muted-foreground"
                        >
                            <span class="clave">{{ s.folio }}</span>
                            <span v-if="s.contrato" class="clave">{{
                                s.contrato.numero_contrato
                            }}</span>
                            <span>{{ s.producto?.nombre }}</span>
                            <span>{{ s.sucursal?.nombre }}</span>
                        </p>
                    </div>
                    <div class="text-right">
                        <p class="text-meta text-muted-foreground">
                            Monto solicitado
                        </p>
                        <Monto :valor="s.monto_solicitado" tamano="lg" />
                        <p class="cifra text-xs text-muted-foreground">
                            {{ s.plazo }} pagos ·
                            {{ etiquetaCatalogo(s.frecuencia) }}
                        </p>
                    </div>
                </div>

                <LineaFlujo :estado="s.estado" :con-comite="conComite" />

                <div
                    v-if="
                        movimientos.length ||
                        puede('originacion.solicitud.evaluar')
                    "
                    class="flex flex-wrap items-center justify-end gap-2 border-t pt-4"
                >
                    <Button
                        v-if="
                            puede('originacion.solicitud.evaluar') &&
                            ['en_analisis', 'dictaminada'].includes(s.estado)
                        "
                        variant="outline"
                        :disabled="evaluando"
                        @click="evaluar"
                    >
                        <Loader2
                            v-if="evaluando"
                            class="size-4 animate-spin"
                            aria-hidden="true"
                        />
                        <Gauge v-else class="size-4" aria-hidden="true" />{{
                            evaluando
                                ? 'Evaluando…'
                                : evaluacion
                                  ? 'Evaluar de nuevo'
                                  : 'Evaluar riesgo'
                        }}
                    </Button>
                    <DropdownMenu v-if="secundarios.length">
                        <DropdownMenuTrigger as-child>
                            <Button variant="outline"
                                >Más acciones<ChevronDown
                                    class="size-4"
                                    aria-hidden="true"
                            /></Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" class="w-56">
                            <DropdownMenuItem
                                v-for="m in secundarios"
                                :key="m.hacia"
                                :class="
                                    ['rechazada', 'cancelada'].includes(m.hacia)
                                        ? 'text-negativo focus:text-negativo'
                                        : ''
                                "
                                @select="mover(m)"
                            >
                                {{ m.etiqueta }}
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                    <Button v-if="principal" @click="mover(principal)">{{
                        principal.etiqueta
                    }}</Button>
                </div>
            </header>

            <TabsRoot v-model="pestana" class="flex flex-col gap-5">
                <TabsList
                    class="relative flex gap-1 overflow-x-auto border-b"
                    aria-label="Secciones de la solicitud"
                >
                    <TabsTrigger
                        v-for="p in PESTANAS"
                        :key="p.valor"
                        :value="p.valor"
                        class="shrink-0 px-3 pb-2.5 text-sm text-muted-foreground transition-colors hover:text-foreground data-[state=active]:font-medium data-[state=active]:text-foreground"
                    >
                        {{ p.etiqueta }}
                    </TabsTrigger>
                    <TabsIndicator
                        class="absolute bottom-0 left-0 h-0.5 w-(--reka-tabs-indicator-size) translate-x-(--reka-tabs-indicator-position) rounded-full bg-primary transition-[translate,width] duration-(--dur-media) ease-(--ease-estandar)"
                    />
                </TabsList>

                <TabsContent
                    value="resumen"
                    class="grid animate-aparecer gap-4 xl:grid-cols-3"
                >
                    <section
                        class="rounded-lg border bg-card p-4"
                        aria-labelledby="t-cond"
                    >
                        <h2 id="t-cond" class="mb-3 text-subtitulo">
                            Condiciones solicitadas
                        </h2>
                        <dl class="grid grid-cols-2 gap-x-4 gap-y-2.5 text-sm">
                            <dt class="text-muted-foreground">Monto</dt>
                            <dd class="text-right">
                                <Monto :valor="s.monto_solicitado" />
                            </dd>
                            <dt class="text-muted-foreground">Plazo</dt>
                            <dd class="text-right cifra">
                                {{ s.plazo }} ·
                                {{ etiquetaCatalogo(s.frecuencia) }}
                            </dd>
                            <dt class="text-muted-foreground">Gracia</dt>
                            <dd class="text-right cifra">
                                {{ s.periodos_gracia }}
                            </dd>
                            <dt class="text-muted-foreground">Destino</dt>
                            <dd class="text-right">
                                {{ etiquetaCatalogo(s.destino) }}
                            </dd>
                            <dt class="text-muted-foreground">Canal</dt>
                            <dd class="text-right">
                                {{ etiquetaCatalogo(s.canal) }}
                            </dd>
                            <dt class="text-muted-foreground">Origen</dt>
                            <dd class="text-right">
                                {{ etiquetaCatalogo(s.origen_credito) }}
                            </dd>
                            <dt class="text-muted-foreground">
                                Fecha de solicitud
                            </dt>
                            <dd class="text-right">
                                <Fecha :valor="s.fecha_solicitud" />
                            </dd>
                            <dt class="text-muted-foreground">
                                Desembolso estimado
                            </dt>
                            <dd class="text-right">
                                <Fecha :valor="s.fecha_desembolso_estimada" />
                            </dd>
                        </dl>
                        <p
                            v-if="s.destino_detalle"
                            class="mt-3 border-t pt-3 text-sm text-muted-foreground"
                        >
                            {{ s.destino_detalle }}
                        </p>
                    </section>

                    <section
                        class="rounded-lg border bg-card p-4"
                        aria-labelledby="t-avales"
                    >
                        <h2 id="t-avales" class="mb-3 text-subtitulo">
                            Avales y garantías
                        </h2>
                        <p
                            v-if="!s.avales?.length && !s.garantias?.length"
                            class="text-sm text-muted-foreground"
                        >
                            Sin avales ni garantías.
                        </p>
                        <ul class="divide-y text-sm">
                            <li
                                v-for="a in s.avales"
                                :key="a.uuid"
                                class="flex items-center gap-2 py-2"
                            >
                                <span class="flex-1">{{ a.nombre }}</span>
                                <span class="text-xs text-muted-foreground">{{
                                    etiquetaCatalogo(a.tipo)
                                }}</span>
                            </li>
                            <li
                                v-for="g in s.garantias"
                                :key="g.uuid"
                                class="flex items-center gap-2 py-2"
                            >
                                <span class="flex-1"
                                    >{{ etiquetaCatalogo(g.tipo) }}
                                    <span class="text-muted-foreground">{{
                                        g.descripcion
                                    }}</span></span
                                >
                                <Monto
                                    :valor="g.valor_estimado"
                                    :moneda="g.moneda"
                                />
                            </li>
                        </ul>
                    </section>

                    <section
                        class="rounded-lg border bg-card p-4"
                        aria-labelledby="t-visitas"
                    >
                        <h2 id="t-visitas" class="mb-3 text-subtitulo">
                            Visitas de investigación
                        </h2>
                        <p
                            v-if="!s.visitas?.length"
                            class="text-sm text-muted-foreground"
                        >
                            Sin visitas programadas.
                        </p>
                        <ul class="divide-y text-sm">
                            <li
                                v-for="v in s.visitas"
                                :key="v.uuid"
                                class="space-y-0.5 py-2"
                            >
                                <div class="flex items-center gap-2">
                                    <span class="flex-1">{{
                                        etiquetaCatalogo(v.tipo)
                                    }}</span>
                                    <InsigniaEstado
                                        :estado="v.resultado ?? v.estado"
                                        :etiqueta="
                                            etiquetaCatalogo(
                                                v.resultado ?? v.estado,
                                            )
                                        "
                                    />
                                </div>
                                <p class="text-xs text-muted-foreground">
                                    <Fecha
                                        :valor="v.programada_para"
                                        modo="fecha_hora"
                                    />
                                </p>
                            </li>
                        </ul>
                    </section>

                    <section
                        v-if="
                            s.rechazos_previos?.length || s.devoluciones?.length
                        "
                        class="rounded-lg border border-pendiente/30 bg-pendiente-tenue/40 p-4 xl:col-span-3"
                    >
                        <h2 class="mb-2 text-subtitulo">
                            Antecedentes del solicitante
                        </h2>
                        <ul class="space-y-1.5 text-sm">
                            <li
                                v-for="r in s.rechazos_previos"
                                :key="r.rechazo_uuid"
                            >
                                Rechazada <Fecha :valor="r.rechazado_en" /> ·
                                {{ etiquetaCatalogo(r.motivo) }}
                                <span
                                    v-if="r.folio"
                                    class="clave text-xs text-muted-foreground"
                                    >{{ r.folio }}</span
                                >
                            </li>
                            <li v-for="d in s.devoluciones" :key="d.uuid">
                                Devuelta <Fecha :valor="d.devuelto_en" />:
                                {{ d.observaciones }}
                            </li>
                        </ul>
                    </section>
                </TabsContent>

                <TabsContent value="evaluacion" class="animate-aparecer">
                    <PanelEvaluacion
                        v-if="evaluacion"
                        :evaluacion="evaluacion"
                    />
                    <EstadoVacio
                        v-else
                        titulo="Aún no se evalúa"
                        :icono="Gauge"
                    >
                        <Button
                            v-if="
                                puede('originacion.solicitud.evaluar') &&
                                ['en_analisis', 'dictaminada'].includes(
                                    s.estado,
                                )
                            "
                            :disabled="evaluando"
                            @click="evaluar"
                        >
                            {{ evaluando ? 'Evaluando…' : 'Evaluar riesgo' }}
                        </Button>
                    </EstadoVacio>
                </TabsContent>

                <TabsContent
                    value="dictamen"
                    class="grid animate-aparecer gap-4 xl:grid-cols-2"
                >
                    <section
                        class="rounded-lg border bg-card p-4"
                        aria-labelledby="t-dict"
                    >
                        <h2 id="t-dict" class="mb-3 text-subtitulo">
                            Dictamen
                        </h2>
                        <template v-if="s.dictamen">
                            <div class="mb-3 flex items-center gap-2">
                                <InsigniaEstado
                                    :estado="s.dictamen.recomendacion"
                                    :etiqueta="`Recomienda ${etiquetaCatalogo(s.dictamen.recomendacion).toLowerCase()}`"
                                    :rol="
                                        s.dictamen.recomendacion === 'aprobar'
                                            ? 'positivo'
                                            : s.dictamen.recomendacion ===
                                                'rechazar'
                                              ? 'negativo'
                                              : 'pendiente'
                                    "
                                />
                                <span
                                    class="ml-auto text-xs text-muted-foreground"
                                    ><Fecha
                                        :valor="s.dictamen.dictaminado_en"
                                        modo="fecha_hora"
                                /></span>
                            </div>
                            <p class="text-sm whitespace-pre-line">
                                {{ s.dictamen.justificacion }}
                            </p>
                            <dl
                                v-if="s.dictamen.monto_propuesto"
                                class="mt-3 grid grid-cols-2 gap-y-1.5 border-t pt-3 text-sm"
                            >
                                <dt class="text-muted-foreground">
                                    Monto propuesto
                                </dt>
                                <dd class="text-right">
                                    <Monto
                                        :valor="s.dictamen.monto_propuesto"
                                    />
                                </dd>
                                <dt class="text-muted-foreground">
                                    Plazo propuesto
                                </dt>
                                <dd class="text-right cifra">
                                    {{ s.dictamen.plazo_propuesto ?? '—' }}
                                </dd>
                            </dl>
                        </template>
                        <p v-else class="text-sm text-muted-foreground">
                            Sin dictamen todavía.
                        </p>
                    </section>

                    <section
                        class="space-y-3 rounded-lg border bg-card p-4"
                        aria-labelledby="t-comite"
                    >
                        <h2 id="t-comite" class="text-subtitulo">Comité</h2>
                        <div
                            v-if="
                                s.estado === 'en_comite' &&
                                puede('originacion.comite.votar')
                            "
                            class="grid grid-cols-3 gap-2"
                        >
                            <Button
                                variant="outline"
                                class="border-positivo/40 text-positivo hover:bg-positivo-tenue"
                                :disabled="Boolean(votando)"
                                @click="votar('a_favor')"
                            >
                                <Loader2
                                    v-if="votando === 'a_favor'"
                                    class="size-4 animate-spin"
                                    aria-hidden="true"
                                /><ThumbsUp
                                    v-else
                                    class="size-4"
                                    aria-hidden="true"
                                />A favor
                            </Button>
                            <Button
                                variant="outline"
                                class="border-negativo/40 text-negativo hover:bg-negativo-tenue"
                                :disabled="Boolean(votando)"
                                @click="votar('en_contra')"
                            >
                                <Loader2
                                    v-if="votando === 'en_contra'"
                                    class="size-4 animate-spin"
                                    aria-hidden="true"
                                /><ThumbsDown
                                    v-else
                                    class="size-4"
                                    aria-hidden="true"
                                />En contra
                            </Button>
                            <Button
                                variant="outline"
                                :disabled="Boolean(votando)"
                                @click="votar('abstencion')"
                            >
                                <Loader2
                                    v-if="votando === 'abstencion'"
                                    class="size-4 animate-spin"
                                    aria-hidden="true"
                                /><MinusCircle
                                    v-else
                                    class="size-4"
                                    aria-hidden="true"
                                />Abstención
                            </Button>
                        </div>
                        <p
                            v-else-if="s.estado !== 'en_comite'"
                            class="text-sm text-muted-foreground"
                        >
                            {{
                                conComite
                                    ? 'La solicitud aún no llega a comité o ya fue resuelta.'
                                    : 'Esta solicitud no requiere comité.'
                            }}
                        </p>
                        <div
                            v-for="c in s.contrapropuestas"
                            :key="c.uuid"
                            class="rounded-md border bg-muted/30 p-3 text-sm"
                        >
                            <div class="mb-1 flex items-center gap-2">
                                <span class="font-medium">Contrapropuesta</span>
                                <InsigniaEstado
                                    :estado="c.estado"
                                    class="ml-auto"
                                />
                            </div>
                            <dl class="grid grid-cols-2 gap-y-1">
                                <dt class="text-muted-foreground">Monto</dt>
                                <dd class="text-right">
                                    <Monto :valor="c.monto" />
                                </dd>
                                <dt class="text-muted-foreground">Plazo</dt>
                                <dd class="text-right cifra">
                                    {{ c.plazo }} ·
                                    {{ etiquetaCatalogo(c.frecuencia) }}
                                </dd>
                                <dt class="text-muted-foreground">Cuota</dt>
                                <dd class="text-right">
                                    <Monto :valor="c.cuota_periodica" />
                                </dd>
                                <dt class="text-muted-foreground">
                                    Tasa anual
                                </dt>
                                <dd class="text-right cifra">
                                    {{ formatearTasa(c.tasa_anual) }}
                                </dd>
                            </dl>
                            <p class="mt-2 text-xs text-muted-foreground">
                                {{ c.motivo }}
                            </p>
                        </div>
                    </section>
                </TabsContent>

                <TabsContent value="contrato" class="animate-aparecer">
                    <section
                        v-if="s.contrato"
                        class="space-y-4 rounded-lg border bg-card p-4"
                    >
                        <div class="flex flex-wrap items-center gap-3">
                            <div>
                                <p class="text-meta text-muted-foreground">
                                    Número de contrato
                                </p>
                                <p class="clave text-lg font-semibold">
                                    {{ s.contrato.numero_contrato }}
                                </p>
                            </div>
                            <InsigniaEstado :estado="s.contrato.estado" />
                            <Button
                                v-if="puede('originacion.contrato.descargar')"
                                class="ml-auto"
                                variant="outline"
                                :disabled="descargando"
                                @click="descargarContrato"
                            >
                                <Loader2
                                    v-if="descargando"
                                    class="size-4 animate-spin"
                                    aria-hidden="true"
                                />
                                <FileDown
                                    v-else
                                    class="size-4"
                                    aria-hidden="true"
                                />Descargar PDF
                            </Button>
                        </div>
                        <p
                            v-if="s.contrato.plantilla_ejemplo"
                            class="rounded-md bg-pendiente-tenue px-3 py-2 text-sm text-pendiente"
                        >
                            Se generó con la plantilla de ejemplo; requiere
                            revisión legal antes de firmarse.
                        </p>
                        <dl class="grid gap-y-2 text-sm sm:grid-cols-4">
                            <div>
                                <dt class="text-meta text-muted-foreground">
                                    Generado
                                </dt>
                                <dd>
                                    <Fecha
                                        :valor="s.contrato.generado_en"
                                        modo="fecha_hora"
                                    />
                                </dd>
                            </div>
                            <div>
                                <dt class="text-meta text-muted-foreground">
                                    Firmado
                                </dt>
                                <dd>
                                    <Fecha
                                        :valor="s.contrato.firmado_en"
                                        modo="fecha_hora"
                                    />
                                </dd>
                            </div>
                            <div>
                                <dt class="text-meta text-muted-foreground">
                                    RECA
                                </dt>
                                <dd>{{ s.contrato.numero_reca ?? '—' }}</dd>
                            </div>
                            <div>
                                <dt class="text-meta text-muted-foreground">
                                    Huella
                                </dt>
                                <dd
                                    class="truncate clave text-xs"
                                    :title="s.contrato.hash_sha256"
                                >
                                    {{ s.contrato.hash_sha256.slice(0, 16) }}…
                                </dd>
                            </div>
                        </dl>
                        <div>
                            <h3 class="mb-1.5 text-sm font-medium">Firmas</h3>
                            <p
                                v-if="!s.contrato.firmas.length"
                                class="text-sm text-muted-foreground"
                            >
                                Sin firmas registradas.
                            </p>
                            <ul class="flex flex-wrap gap-2">
                                <li
                                    v-for="f in s.contrato.firmas"
                                    :key="f.uuid"
                                    class="rounded-md border bg-muted/30 px-2.5 py-1 text-xs"
                                >
                                    {{ etiquetaCatalogo(f.rol) }} ·
                                    {{ etiquetaCatalogo(f.metodo) }} ·
                                    <Fecha :valor="f.firmado_en" />
                                </li>
                            </ul>
                        </div>
                    </section>
                    <EstadoVacio
                        v-else
                        titulo="Sin contrato"
                        descripcion="El contrato se genera cuando la solicitud queda aprobada."
                        :icono="FileDown"
                    />
                </TabsContent>

                <TabsContent
                    value="historial"
                    class="grid animate-aparecer gap-4 xl:grid-cols-3"
                >
                    <section
                        class="rounded-lg border bg-card p-4 xl:col-span-2"
                        aria-labelledby="t-hist"
                    >
                        <h2 id="t-hist" class="mb-3 text-subtitulo">
                            Historial de estados
                        </h2>
                        <EstadoError
                            v-if="historial.error.value"
                            :error="historial.error.value"
                            compacto
                            @reintentar="historial.recargar"
                        />
                        <div
                            v-else-if="!historial.datos.value"
                            class="space-y-2"
                        >
                            <div
                                v-for="n in 4"
                                :key="n"
                                class="h-10 animate-pulso rounded bg-muted"
                            />
                        </div>
                        <ol v-else class="relative space-y-4 border-l pl-5">
                            <li
                                v-for="(h, i) in [
                                    ...historial.datos.value,
                                ].reverse()"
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
                                <div class="flex flex-wrap items-center gap-2">
                                    <InsigniaSolicitud
                                        :estado="h.estado_nuevo"
                                    />
                                    <span class="text-xs text-muted-foreground"
                                        ><Fecha
                                            :valor="h.ocurrido_en"
                                            modo="fecha_hora"
                                    /></span>
                                </div>
                                <p
                                    v-if="h.motivo"
                                    class="mt-1 text-sm text-muted-foreground"
                                >
                                    {{ h.motivo }}
                                </p>
                            </li>
                        </ol>
                    </section>
                    <section
                        class="rounded-lg border bg-card p-4"
                        aria-labelledby="t-verif"
                    >
                        <h2 id="t-verif" class="mb-3 text-subtitulo">
                            Verificaciones
                        </h2>
                        <p
                            v-if="
                                verificaciones.datos.value &&
                                !verificaciones.datos.value.length
                            "
                            class="text-sm text-muted-foreground"
                        >
                            Sin verificaciones.
                        </p>
                        <ul class="divide-y text-sm">
                            <li
                                v-for="(v, i) in verificaciones.datos.value ??
                                []"
                                :key="i"
                                class="flex items-center gap-2 py-2"
                            >
                                <span class="flex-1"
                                    >{{ etiquetaCatalogo(v.tipo) }}
                                    <span class="text-xs text-muted-foreground"
                                        >·
                                        {{ etiquetaCatalogo(v.momento) }}</span
                                    ></span
                                >
                                <InsigniaEstado
                                    :estado="v.resultado"
                                    :etiqueta="etiquetaCatalogo(v.resultado)"
                                />
                            </li>
                        </ul>
                    </section>
                </TabsContent>
            </TabsRoot>
        </template>
    </div>

    <DialogoMovimiento
        v-if="s"
        v-model:abierto="dialogo.abierto"
        :solicitud="s"
        :movimiento="dialogo.mov"
        @hecho="alMover"
    />
</template>
