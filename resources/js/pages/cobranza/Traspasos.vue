<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed, onMounted, onScopeDispose, reactive, ref, watch } from 'vue';
import { ArrowRight, ArrowRightLeft, Check, Loader2, Plus, ShieldCheck, Play, XCircle } from '@lucide/vue';
import { toast } from 'vue-sonner';
import SelectorCreditos from '@/components/cobranza/SelectorCreditos.vue';
import DialogoConfirmar from '@/components/nucleo/DialogoConfirmar.vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import PanelDetalle from '@/components/nucleo/PanelDetalle.vue';
import Segmentos from '@/components/rutas/Segmentos.vue';
import SelectorGestor from '@/components/rutas/SelectorGestor.vue';
import { useDatosCampo } from '@/components/rutas/useDatosCampo';
import { Button } from '@/components/ui/button';
import { useAccionUnica } from '@/composables/useAccionUnica';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { ErrorApi, mensajeDeError } from '@/lib/api';
import { ETIQUETAS_TIPO_MOTIVO, siguientePasoTraspaso, traspasosApi } from '@/lib/api/traspasos';
import type { CriterioTraspaso, EstadoTraspaso, FiltroTraspaso, TipoMotivoTraspaso, Traspaso } from '@/lib/api/traspasos';
import type { RolEstado } from '@/lib/estados';
import { formatearEntero } from '@/lib/formato';

defineOptions({ layout: { breadcrumbs: [{ title: 'Cobranza y campo', href: '/cobranza/cola' }, { title: 'Traspasos de cartera', href: '/cobranza/traspasos' }] } });

const { puede } = usePermisos();
const puedeCrear = puede('creditos.traspaso.crear');
const puedeAutorizar = puede('creditos.traspaso.autorizar');
const puedeEjecutar = puede('creditos.traspaso.ejecutar');
const campo = useDatosCampo();
onMounted(() => void campo.cargar());

const filtroEstado = ref<'todos' | EstadoTraspaso>('todos');
const lista = useConsulta(
    (senal) => traspasosApi.listar({ estado: filtroEstado.value === 'todos' ? undefined : filtroEstado.value }, senal).then((r) => r.data),
    { dependencias: [filtroEstado] },
);

const ESTADOS: Record<EstadoTraspaso, { rol: RolEstado; etiqueta: string }> = {
    borrador: { rol: 'neutro', etiqueta: 'Borrador' },
    validado: { rol: 'info', etiqueta: 'Validado' },
    autorizado: { rol: 'positivo', etiqueta: 'Autorizado' },
    ejecutando: { rol: 'pendiente', etiqueta: 'En proceso' },
    ejecutado: { rol: 'positivo', etiqueta: 'Ejecutado' },
    fallido: { rol: 'negativo', etiqueta: 'No se completó' },
    cancelado: { rol: 'revertido', etiqueta: 'Cancelado' },
};
const PASOS: EstadoTraspaso[] = ['borrador', 'validado', 'autorizado', 'ejecutando', 'ejecutado'];
const CRITERIOS: Record<CriterioTraspaso, string> = { seleccion: 'Uno por uno', todos: 'Toda la cartera', filtro: 'Por filtros' };

const segmentosEstado = [
    { valor: 'todos' as const, etiqueta: 'Todos' },
    { valor: 'borrador' as const, etiqueta: 'Borrador' },
    { valor: 'validado' as const, etiqueta: 'Validados' },
    { valor: 'autorizado' as const, etiqueta: 'Autorizados' },
    { valor: 'ejecutado' as const, etiqueta: 'Ejecutados' },
];

// ── Detalle ───────────────────────────────────────────────────────────────
const detalle = ref<Traspaso | null>(null);
const verDetalle = computed({ get: () => detalle.value !== null, set: (v: boolean) => !v && (detalle.value = null) });
let sondeo: ReturnType<typeof setTimeout> | null = null;

function detenerSondeo(): void {
    if (sondeo) {
        clearTimeout(sondeo);
        sondeo = null;
    }
}

function sondear(): void {
    detenerSondeo();

    if (detalle.value?.estado !== 'ejecutando') {
        return;
    }

    sondeo = setTimeout(async () => {
        if (!detalle.value) {
            return;
        }

        try {
            detalle.value = (await traspasosApi.mostrar(detalle.value.uuid)).data;

            if (detalle.value.estado !== 'ejecutando') {
                void lista.recargar();
                toast.success(detalle.value.estado === 'ejecutado' ? 'Traspaso terminado.' : 'El traspaso se detuvo. Revisa el detalle.');
            }
        } catch {
            // Se reintenta en el siguiente ciclo.
        }

        sondear();
    }, 2000);
}

watch(() => detalle.value?.estado, sondear);
onScopeDispose(detenerSondeo);

const paso = computed(() => (detalle.value ? siguientePasoTraspaso(detalle.value.estado) : null));
const puedePaso = computed(() =>
    paso.value === 'validar' ? puedeCrear : paso.value === 'autorizar' ? puedeAutorizar : paso.value === 'ejecutar' ? puedeEjecutar : false,
);
const TEXTO_PASO = { validar: 'Validar', autorizar: 'Autorizar', ejecutar: 'Ejecutar traspaso' } as const;
const ICONO_PASO = { validar: Check, autorizar: ShieldCheck, ejecutar: Play } as const;

const accionPaso = useAccionUnica(async (clave: string) => {
    const t = detalle.value!;
    const r =
        paso.value === 'validar'
            ? await traspasosApi.validar(t.uuid)
            : paso.value === 'autorizar'
              ? await traspasosApi.autorizar(t.uuid)
              : await traspasosApi.ejecutar(t.uuid, clave);
    detalle.value = r.data;
    void lista.recargar();

    return r.data;
});

async function avanzar(): Promise<void> {
    accionPaso.reiniciar();
    const r = await accionPaso.ejecutar();

    if (r) {
        toast.success(r.estado === 'ejecutando' ? 'Traspaso en proceso.' : `Traspaso ${ESTADOS[r.estado].etiqueta.toLowerCase()}.`);
    } else if (accionPaso.error.value) {
        toast.error(mensajeDeError(accionPaso.error.value));
    }
}

const confirmarCancelar = ref(false);
const cancelando = ref(false);
const errorCancelar = ref<unknown>(null);

async function cancelar(): Promise<void> {
    if (!detalle.value) {
        return;
    }

    cancelando.value = true;
    errorCancelar.value = null;

    try {
        detalle.value = (await traspasosApi.cancelar(detalle.value.uuid)).data;
        confirmarCancelar.value = false;
        toast.success('Traspaso cancelado.');
        void lista.recargar();
    } catch (e) {
        errorCancelar.value = e;
    } finally {
        cancelando.value = false;
    }
}

function indicePaso(e: EstadoTraspaso): number {
    return e === 'fallido' ? 3 : PASOS.indexOf(e);
}

// ── Nuevo traspaso ────────────────────────────────────────────────────────
const creando = ref(false);
const nuevo = reactive({
    origenRuta: null as string | null,
    origenGestor: null as string | null,
    destinoRuta: null as string | null,
    destinoGestor: null as string | null,
    criterio: 'seleccion' as CriterioTraspaso,
    seleccion: [] as string[],
    filtro: {} as FiltroTraspaso,
    tipoMotivo: 'operativo' as TipoMotivoTraspaso,
    motivo: '',
});
const errores = ref<Record<string, string>>({});
const guardando = ref(false);
const errorCrear = ref<unknown>(null);

function abrirNuevo(): void {
    Object.assign(nuevo, {
        origenRuta: null,
        origenGestor: null,
        destinoRuta: null,
        destinoGestor: null,
        criterio: 'seleccion',
        seleccion: [],
        filtro: {},
        tipoMotivo: 'operativo',
        motivo: '',
    });
    errores.value = {};
    errorCrear.value = null;
    creando.value = true;
}

watch(
    () => nuevo.origenRuta,
    (r) => {
        nuevo.origenGestor = campo.ruta(r)?.gestor_titular_uuid ?? nuevo.origenGestor;
        nuevo.seleccion = [];
    },
);
watch(
    () => nuevo.destinoRuta,
    (r) => {
        const t = campo.ruta(r)?.gestor_titular_uuid;

        if (t) {
            nuevo.destinoGestor = t;
        }
    },
);

const opcionesRuta = computed(() => campo.rutas.value.map((r) => ({ uuid: r.uuid, etiqueta: `${r.clave} · ${r.nombre}` })));
const segmentosCriterio = [
    { valor: 'seleccion' as const, etiqueta: CRITERIOS.seleccion },
    { valor: 'filtro' as const, etiqueta: CRITERIOS.filtro },
    { valor: 'todos' as const, etiqueta: CRITERIOS.todos },
];

function validarNuevo(): boolean {
    const e: Record<string, string> = {};

    if (!nuevo.origenRuta && !nuevo.origenGestor) {
        e.origen = 'Elige la ruta o el gestor de origen.';
    }

    if (!nuevo.destinoGestor) {
        e.destino_usuario = 'Elige el gestor que recibe la cartera.';
    } else if (nuevo.destinoGestor === nuevo.origenGestor && (!nuevo.destinoRuta || nuevo.destinoRuta === nuevo.origenRuta)) {
        e.destino_usuario = 'El destino debe ser distinto del origen.';
    }

    if (nuevo.criterio === 'seleccion' && nuevo.seleccion.length === 0) {
        e.creditos = 'Selecciona al menos un crédito.';
    }

    if (nuevo.criterio === 'filtro' && Object.keys(nuevo.filtro).length === 0) {
        e.filtro = 'Escribe al menos un filtro (nombre de 3 letras o más, contrato, estado o días de atraso).';
    }

    if (nuevo.motivo.trim().length < 5) {
        e.motivo = 'Escribe el motivo (mínimo 5 caracteres).';
    }

    errores.value = e;

    return Object.keys(e).length === 0;
}

async function crear(): Promise<void> {
    if (guardando.value || !validarNuevo()) {
        return;
    }

    guardando.value = true;
    errorCrear.value = null;

    try {
        const r = await traspasosApi.crear({
            criterio: nuevo.criterio,
            origen_ruta: nuevo.origenRuta ?? undefined,
            origen_usuario: nuevo.origenGestor ?? undefined,
            destino_usuario: nuevo.destinoGestor!,
            destino_ruta: nuevo.destinoRuta ?? undefined,
            creditos: nuevo.criterio === 'seleccion' ? nuevo.seleccion : undefined,
            filtro: nuevo.criterio === 'filtro' ? nuevo.filtro : undefined,
            tipo_motivo: nuevo.tipoMotivo,
            motivo: nuevo.motivo.trim(),
        });
        creando.value = false;
        detalle.value = r.data;
        toast.success(`Traspaso ${r.data.folio} creado. Ahora valídalo.`);
        void lista.recargar();
    } catch (e) {
        errorCrear.value = e;

        if (e instanceof ErrorApi) {
            errores.value = { ...errores.value, ...e.campos };
        }
    } finally {
        guardando.value = false;
    }
}
</script>

<template>
    <Head title="Traspasos de cartera" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <EncabezadoPagina titulo="Traspasos de cartera">
            <template #acciones>
                <Segmentos v-model="filtroEstado" :opciones="segmentosEstado" etiqueta="Estado del traspaso" />
                <Button v-if="puedeCrear" @click="abrirNuevo"><Plus class="size-4" aria-hidden="true" /> Nuevo traspaso</Button>
            </template>
        </EncabezadoPagina>

        <EstadoError v-if="lista.error.value" :error="lista.error.value" @reintentar="lista.recargar" />
        <div v-else-if="lista.cargando.value && !lista.datos.value" class="space-y-2">
            <div v-for="n in 5" :key="n" class="h-16 animate-pulso rounded-lg bg-muted" />
        </div>
        <EstadoVacio v-else-if="(lista.datos.value ?? []).length === 0" titulo="Sin traspasos" :icono="ArrowRightLeft" />

        <TransitionGroup v-else tag="ul" name="lista" class="space-y-2">
            <li v-for="(t, i) in lista.datos.value ?? []" :key="t.uuid" class="animate-entrar" :style="{ animationDelay: `${Math.min(i, 10) * 25}ms` }">
                <button
                    type="button"
                    class="grid w-full gap-3 rounded-lg border bg-card p-3 text-left transition-colors duration-(--dur-instant) hover:border-primary/40 md:grid-cols-[7rem_minmax(0,1fr)_10rem_9rem] md:items-center"
                    :class="detalle?.uuid === t.uuid ? 'border-primary/50 bg-muted/40' : ''"
                    @click="detalle = t"
                >
                    <span class="clave text-sm font-medium">{{ t.folio }}</span>
                    <span class="flex min-w-0 flex-wrap items-center gap-2 text-sm">
                        <span class="truncate">{{ t.origen_ruta_uuid ? campo.etiquetaRuta(t.origen_ruta_uuid) : campo.gestor(t.origen_usuario_uuid) }}</span>
                        <ArrowRight class="size-4 shrink-0 text-primary" aria-label="hacia" />
                        <span class="truncate font-medium">{{ campo.gestor(t.destino_usuario_uuid) }}</span>
                        <span class="rounded-md border px-1.5 py-0.5 text-[11px] text-muted-foreground">{{ CRITERIOS[t.criterio] }}</span>
                    </span>
                    <span class="space-y-1">
                        <span class="block h-1.5 overflow-hidden rounded-full bg-muted">
                            <span
                                class="block h-full origin-left rounded-full bg-primary transition-transform duration-(--dur-lenta)"
                                :style="{ transform: `scaleX(${t.progreso.porcentaje / 100})` }"
                            />
                        </span>
                        <span class="cifra block text-xs text-muted-foreground">
                            {{ formatearEntero(t.progreso.procesados) }} de {{ formatearEntero(t.progreso.total) }} créditos
                        </span>
                    </span>
                    <InsigniaEstado class="justify-self-start md:justify-self-end" :estado="t.estado" :rol="ESTADOS[t.estado].rol" :etiqueta="ESTADOS[t.estado].etiqueta" />
                </button>
            </li>
        </TransitionGroup>

        <!-- Detalle con línea de pasos -->
        <PanelDetalle v-model:abierto="verDetalle" :titulo="detalle ? `Traspaso ${detalle.folio}` : 'Traspaso'">
            <template v-if="detalle">
                <ol class="grid grid-cols-5 gap-1" aria-label="Avance del traspaso">
                    <li v-for="(p, i) in PASOS" :key="p" class="space-y-1.5">
                        <span
                            class="block h-1 origin-left rounded-full transition-transform duration-(--dur-lenta) ease-(--ease-salida)"
                            :class="
                                detalle.estado === 'fallido' && i === 3
                                    ? 'bg-negativo'
                                    : detalle.estado === 'cancelado'
                                      ? 'bg-revertido/50'
                                      : i <= indicePaso(detalle.estado)
                                        ? 'bg-primary'
                                        : 'bg-muted'
                            "
                        />
                        <span class="block text-[11px]" :class="i <= indicePaso(detalle.estado) ? 'text-foreground' : 'text-muted-foreground'">{{ ESTADOS[p].etiqueta }}</span>
                    </li>
                </ol>

                <div class="flex items-center gap-3 rounded-lg border bg-muted/30 p-3">
                    <div class="min-w-0 flex-1">
                        <p class="text-meta text-muted-foreground">De</p>
                        <p class="truncate font-medium">{{ detalle.origen_ruta_uuid ? campo.etiquetaRuta(detalle.origen_ruta_uuid) : campo.gestor(detalle.origen_usuario_uuid) }}</p>
                        <p v-if="detalle.origen_ruta_uuid" class="truncate text-xs text-muted-foreground">{{ campo.gestor(detalle.origen_usuario_uuid) }}</p>
                    </div>
                    <ArrowRight class="size-5 shrink-0 text-primary" aria-hidden="true" />
                    <div class="min-w-0 flex-1 text-right">
                        <p class="text-meta text-muted-foreground">Para</p>
                        <p class="truncate font-medium">{{ campo.gestor(detalle.destino_usuario_uuid) }}</p>
                        <p v-if="detalle.destino_ruta_uuid" class="truncate text-xs text-muted-foreground">{{ campo.etiquetaRuta(detalle.destino_ruta_uuid) }}</p>
                    </div>
                </div>

                <div v-if="detalle.estado === 'ejecutando' || detalle.progreso.total > 0" class="space-y-1.5" role="status" aria-live="polite">
                    <div class="flex items-center gap-2 text-sm">
                        <Loader2 v-if="detalle.estado === 'ejecutando'" class="size-4 animate-spin text-primary" aria-hidden="true" />
                        <span class="font-medium">{{ detalle.estado === 'ejecutando' ? 'Moviendo créditos…' : 'Créditos' }}</span>
                        <span class="cifra ml-auto text-muted-foreground">{{ detalle.progreso.porcentaje }} %</span>
                    </div>
                    <div class="h-2 overflow-hidden rounded-full bg-muted" role="progressbar" :aria-valuenow="detalle.progreso.porcentaje" aria-valuemin="0" aria-valuemax="100">
                        <div class="h-full origin-left rounded-full bg-primary transition-transform duration-(--dur-lenta)" :style="{ transform: `scaleX(${detalle.progreso.porcentaje / 100})` }" />
                    </div>
                    <p class="cifra text-xs text-muted-foreground">
                        {{ formatearEntero(detalle.progreso.procesados) }} movidos de {{ formatearEntero(detalle.progreso.total) }}
                        <template v-if="detalle.progreso.omitidos"> · {{ formatearEntero(detalle.progreso.omitidos) }} sin mover</template>
                    </p>
                </div>

                <dl class="grid grid-cols-2 gap-3 text-sm">
                    <div>
                        <dt class="text-meta text-muted-foreground">Criterio</dt>
                        <dd>{{ CRITERIOS[detalle.criterio] }}</dd>
                    </div>
                    <div>
                        <dt class="text-meta text-muted-foreground">Tipo de motivo</dt>
                        <dd>{{ ETIQUETAS_TIPO_MOTIVO[detalle.tipo_motivo] ?? detalle.tipo_motivo }}</dd>
                    </div>
                    <div class="col-span-2">
                        <dt class="text-meta text-muted-foreground">Motivo</dt>
                        <dd>{{ detalle.motivo }}</dd>
                    </div>
                    <div v-if="detalle.filtro && Object.keys(detalle.filtro).length" class="col-span-2">
                        <dt class="text-meta text-muted-foreground">Filtros</dt>
                        <dd class="flex flex-wrap gap-1.5">
                            <span v-if="detalle.filtro.nombre" class="rounded-md border px-1.5 text-xs">Nombre: {{ detalle.filtro.nombre }}</span>
                            <span v-if="detalle.filtro.numero_contrato" class="clave rounded-md border px-1.5 text-xs">{{ detalle.filtro.numero_contrato }}</span>
                            <span v-for="e in detalle.filtro.estado ?? []" :key="e" class="rounded-md border px-1.5 text-xs">{{ e }}</span>
                            <span v-if="detalle.filtro.dias_atraso_min !== undefined || detalle.filtro.dias_atraso_max !== undefined" class="rounded-md border px-1.5 text-xs">
                                Atraso {{ detalle.filtro.dias_atraso_min ?? 0 }}–{{ detalle.filtro.dias_atraso_max ?? '∞' }} días
                            </span>
                        </dd>
                    </div>
                    <div v-if="detalle.validado_en">
                        <dt class="text-meta text-muted-foreground">Validado</dt>
                        <dd><Fecha :valor="detalle.validado_en" modo="fecha_hora" /></dd>
                    </div>
                    <div v-if="detalle.autorizado_en">
                        <dt class="text-meta text-muted-foreground">Autorizado</dt>
                        <dd><Fecha :valor="detalle.autorizado_en" modo="fecha_hora" /></dd>
                    </div>
                    <div v-if="detalle.ejecutado_en">
                        <dt class="text-meta text-muted-foreground">Ejecutado</dt>
                        <dd><Fecha :valor="detalle.ejecutado_en" modo="fecha_hora" /></dd>
                    </div>
                </dl>
                <p v-if="detalle.error" class="rounded-md bg-negativo-tenue p-3 text-sm text-negativo">{{ detalle.error }}</p>
            </template>
            <template v-if="detalle && (paso || ['borrador', 'validado', 'autorizado'].includes(detalle.estado))" #acciones>
                <Button
                    v-if="puedeCrear && ['borrador', 'validado', 'autorizado'].includes(detalle.estado)"
                    variant="ghost"
                    class="text-negativo"
                    @click="confirmarCancelar = true"
                >
                    <XCircle class="size-4" aria-hidden="true" /> Cancelar
                </Button>
                <Button v-if="paso && puedePaso" :disabled="accionPaso.procesando.value" class="min-w-36" @click="avanzar">
                    <Loader2 v-if="accionPaso.mostrarEspera.value" class="size-4 animate-spin" aria-hidden="true" />
                    <component :is="ICONO_PASO[paso]" v-else class="size-4" aria-hidden="true" />
                    {{ accionPaso.procesando.value ? 'Procesando…' : TEXTO_PASO[paso] }}
                </Button>
            </template>
        </PanelDetalle>

        <!-- Nuevo traspaso -->
        <PanelDetalle v-model:abierto="creando" titulo="Nuevo traspaso" ancho="xl">
            <section class="grid gap-4 md:grid-cols-[1fr_auto_1fr] md:items-start" aria-label="Origen y destino">
                <fieldset class="space-y-2 rounded-lg border p-3" :aria-invalid="Boolean(errores.origen)">
                    <legend class="px-1 text-meta text-muted-foreground">Origen</legend>
                    <label for="t-origen-ruta" class="text-sm font-medium">Ruta</label>
                    <select id="t-origen-ruta" v-model="nuevo.origenRuta" class="h-control w-full rounded-md border border-input bg-card px-2 text-sm">
                        <option :value="null">Sin ruta (solo gestor)</option>
                        <option v-for="r in opcionesRuta" :key="r.uuid" :value="r.uuid">{{ r.etiqueta }}</option>
                    </select>
                    <label for="t-origen-gestor" class="text-sm font-medium">Gestor</label>
                    <SelectorGestor id="t-origen-gestor" v-model="nuevo.origenGestor" :opciones="campo.directorio.value" permitir-vacio etiqueta-vacio="Cualquiera de la ruta" />
                    <p v-if="errores.origen" class="text-xs text-negativo">{{ errores.origen }}</p>
                </fieldset>
                <div class="hidden items-center justify-center self-center md:flex" aria-hidden="true">
                    <span class="flex size-10 items-center justify-center rounded-full bg-primary/10 text-primary"><ArrowRight class="size-5" /></span>
                </div>
                <fieldset class="space-y-2 rounded-lg border p-3">
                    <legend class="px-1 text-meta text-muted-foreground">Destino</legend>
                    <label for="t-destino-ruta" class="text-sm font-medium">Ruta</label>
                    <select id="t-destino-ruta" v-model="nuevo.destinoRuta" class="h-control w-full rounded-md border border-input bg-card px-2 text-sm">
                        <option :value="null">Sin ruta (solo gestor)</option>
                        <option v-for="r in opcionesRuta" :key="r.uuid" :value="r.uuid">{{ r.etiqueta }}</option>
                    </select>
                    <label for="t-destino-gestor" class="text-sm font-medium">Gestor que recibe</label>
                    <SelectorGestor id="t-destino-gestor" v-model="nuevo.destinoGestor" :opciones="campo.directorio.value" :invalido="Boolean(errores.destino_usuario)" />
                    <p v-if="errores.destino_usuario" class="text-xs text-negativo">{{ errores.destino_usuario }}</p>
                </fieldset>
            </section>

            <section class="space-y-3" aria-labelledby="t-creditos">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 id="t-creditos" class="text-subtitulo">Créditos</h3>
                    <Segmentos v-model="nuevo.criterio" :opciones="segmentosCriterio" etiqueta="Cómo elegir los créditos" />
                </div>
                <SelectorCreditos
                    v-model:seleccion="nuevo.seleccion"
                    v-model:filtro="nuevo.filtro"
                    :modo="nuevo.criterio"
                    :ruta-uuid="nuevo.origenRuta"
                    :gestor-uuid="nuevo.origenGestor"
                />
                <p v-if="errores.creditos || errores.filtro" class="text-xs text-negativo">{{ errores.creditos ?? errores.filtro }}</p>
            </section>

            <section class="grid gap-3 md:grid-cols-[14rem_1fr]" aria-label="Motivo">
                <div class="space-y-1.5">
                    <label for="t-tipo" class="text-sm font-medium">Tipo de motivo</label>
                    <select id="t-tipo" v-model="nuevo.tipoMotivo" class="h-control w-full rounded-md border border-input bg-card px-2 text-sm">
                        <option v-for="(e, v) in ETIQUETAS_TIPO_MOTIVO" :key="v" :value="v">{{ e }}</option>
                    </select>
                </div>
                <div class="space-y-1.5">
                    <label for="t-motivo" class="text-sm font-medium">Motivo</label>
                    <textarea
                        id="t-motivo"
                        v-model="nuevo.motivo"
                        rows="2"
                        maxlength="500"
                        class="w-full rounded-md border border-input bg-card px-3 py-2 text-sm"
                        :aria-invalid="Boolean(errores.motivo)"
                    />
                    <p v-if="errores.motivo" class="text-xs text-negativo">{{ errores.motivo }}</p>
                </div>
            </section>

            <EstadoError v-if="errorCrear" :error="errorCrear" compacto />

            <template #acciones>
                <Button variant="outline" :disabled="guardando" @click="creando = false">Cancelar</Button>
                <Button :disabled="guardando" class="min-w-36" @click="crear">
                    <Loader2 v-if="guardando" class="size-4 animate-spin" aria-hidden="true" />
                    {{ guardando ? 'Guardando…' : 'Crear traspaso' }}
                </Button>
            </template>
        </PanelDetalle>

        <DialogoConfirmar
            v-model:abierto="confirmarCancelar"
            titulo="Cancelar traspaso"
            texto-confirmar="Cancelar traspaso"
            destructivo
            :procesando="cancelando"
            :error="errorCancelar"
            @confirmar="cancelar"
        />
    </div>
</template>
