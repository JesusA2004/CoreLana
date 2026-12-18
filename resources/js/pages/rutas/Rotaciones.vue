<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed, onMounted, reactive, ref } from 'vue';
import { ArrowRight, Check, CircleAlert, Loader2, Play, Plus, Repeat2, ShieldCheck, Trash2, TriangleAlert, XCircle } from '@lucide/vue';
import { toast } from 'vue-sonner';
import DialogoConfirmar from '@/components/nucleo/DialogoConfirmar.vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import PanelDetalle from '@/components/nucleo/PanelDetalle.vue';
import ProgresoTrabajo from '@/components/nucleo/ProgresoTrabajo.vue';
import CadenaRotacion from '@/components/rutas/CadenaRotacion.vue';
import { armarCadenas, mensajeHallazgoServidor, revisarPlan } from '@/components/rutas/rotacion';
import type { MovimientoBorrador } from '@/components/rutas/rotacion';
import SelectorGestor from '@/components/rutas/SelectorGestor.vue';
import { useDatosCampo } from '@/components/rutas/useDatosCampo';
import { Button } from '@/components/ui/button';
import { useAccionUnica } from '@/composables/useAccionUnica';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { ErrorApi, mensajeDeError } from '@/lib/api';
import { rutasApi } from '@/lib/api/rutas';
import type { EstadoPlan, HallazgoRotacion, PlanRotacion } from '@/lib/api/rutas';
import type { RolEstado } from '@/lib/estados';
import { formatearEntero } from '@/lib/formato';

defineOptions({ layout: { breadcrumbs: [{ title: 'Cobranza y campo', href: '/cobranza/cola' }, { title: 'Rotaciones de rutas', href: '/rutas/rotaciones' }] } });

const { puede } = usePermisos();
const puedeCrear = puede('rutas.rotacion.crear');
const puedeValidar = puede('rutas.rotacion.validar');
const puedeAutorizar = puede('rutas.rotacion.autorizar');
const puedeEjecutar = puede('rutas.rotacion.ejecutar');
const campo = useDatosCampo();
onMounted(() => void campo.cargar());

const planes = useConsulta((senal) => rutasApi.rotaciones({ por_pagina: 50 }, senal).then((r) => r.data));

const ESTADOS: Record<EstadoPlan, { rol: RolEstado; etiqueta: string }> = {
    borrador: { rol: 'neutro', etiqueta: 'Borrador' },
    validado: { rol: 'info', etiqueta: 'Validado' },
    ejecutando: { rol: 'pendiente', etiqueta: 'En proceso' },
    ejecutado: { rol: 'positivo', etiqueta: 'Ejecutado' },
    fallido: { rol: 'negativo', etiqueta: 'No se completó' },
    cancelado: { rol: 'revertido', etiqueta: 'Cancelado' },
};

const etiquetaRutaCorta = (uuid: string): string => campo.ruta(uuid)?.clave ?? 'ruta';

// ── Constructor ───────────────────────────────────────────────────────────
const armando = ref(false);
const borrador = reactive({
    movimientos: [] as MovimientoBorrador[],
    fecha: '',
    motivo: '',
    permiteSinAsignar: false,
});
const errorCrear = ref<unknown>(null);
const aviso = ref('');
const guardando = ref(false);

function ahoraLocal(): string {
    const d = new Date(Date.now() + 60 * 60 * 1000);
    d.setMinutes(d.getMinutes() - d.getTimezoneOffset());

    return d.toISOString().slice(0, 16);
}

function abrirConstructor(): void {
    borrador.movimientos = [{ rutaUuid: '', saliente: null, entrante: null }, { rutaUuid: '', saliente: null, entrante: null }];
    borrador.fecha = ahoraLocal();
    borrador.motivo = '';
    borrador.permiteSinAsignar = false;
    errorCrear.value = null;
    aviso.value = '';
    armando.value = true;
}

function elegirRuta(m: MovimientoBorrador, uuid: string): void {
    m.rutaUuid = uuid;
    m.saliente = campo.ruta(uuid)?.gestor_titular_uuid ?? null;
}

/** Arma un ciclo con las rutas elegidas: cada titular pasa a la ruta del siguiente; el último a la del primero. */
function cerrarCiclo(): void {
    const ms = borrador.movimientos.filter((m) => m.rutaUuid && m.saliente);

    if (ms.length < 2) {
        toast.info('Elige al menos dos rutas con titular para armar el ciclo.');

        return;
    }

    ms.forEach((m, i) => {
        m.entrante = ms[(i + ms.length - 1) % ms.length]!.saliente;
    });
}

const cadenas = computed(() => armarCadenas(borrador.movimientos.filter((m) => m.rutaUuid)));
const hallazgos = computed(() => revisarPlan(borrador.movimientos, borrador.permiteSinAsignar, campo.gestor));
const erroresLocales = computed(() => hallazgos.value.filter((h) => h.nivel === 'error'));
const rutasUsadas = computed(() => new Set(borrador.movimientos.map((m) => m.rutaUuid).filter(Boolean)));

async function crearPlan(): Promise<void> {
    if (guardando.value) {
        return;
    }

    if (!borrador.motivo.trim()) {
        aviso.value = 'Escribe el motivo de la rotación.';

        return;
    }

    if (erroresLocales.value.length) {
        aviso.value = erroresLocales.value[0]!.mensaje;

        return;
    }

    aviso.value = '';
    guardando.value = true;
    errorCrear.value = null;

    try {
        const r = await rutasApi.crearRotacion({
            fecha_efectiva: new Date(borrador.fecha).toISOString(),
            motivo: borrador.motivo.trim(),
            permite_sin_asignar: borrador.permiteSinAsignar,
            movimientos: borrador.movimientos.map((m) => ({ ruta_uuid: m.rutaUuid, gestor_entrante_uuid: m.entrante })),
        });
        armando.value = false;
        detalle.value = r.data;
        toast.success(`Plan ${r.data.folio} creado. Ahora valídalo.`);
        void planes.recargar();
    } catch (e) {
        errorCrear.value = e;
    } finally {
        guardando.value = false;
    }
}

// ── Detalle ───────────────────────────────────────────────────────────────
const detalle = ref<PlanRotacion | null>(null);
const verDetalle = computed({ get: () => detalle.value !== null, set: (v: boolean) => !v && (detalle.value = null) });

async function abrir(p: PlanRotacion): Promise<void> {
    detalle.value = p;

    try {
        detalle.value = (await rutasApi.rotacion(p.uuid)).data;
    } catch (e) {
        toast.error(mensajeDeError(e));
    }
}

type Paso = 'validar' | 'autorizar' | 'ejecutar';
const paso = computed<Paso | null>(() => {
    const p = detalle.value;

    if (!p) {
        return null;
    }

    if (p.estado === 'borrador' || p.estado === 'fallido') {
        return puedeValidar ? 'validar' : null;
    }

    if (p.estado === 'validado' && !p.autorizado_por_uuid) {
        return puedeAutorizar ? 'autorizar' : null;
    }

    if (p.estado === 'validado') {
        return puedeEjecutar ? 'ejecutar' : null;
    }

    return null;
});
const TEXTO_PASO: Record<Paso, string> = { validar: 'Validar plan', autorizar: 'Autorizar', ejecutar: 'Ejecutar rotación' };
const ICONO_PASO = { validar: Check, autorizar: ShieldCheck, ejecutar: Play } as const;

const accion = useAccionUnica(async (clave: string) => {
    const p = detalle.value!;

    if (paso.value === 'validar') {
        try {
            const r = await rutasApi.validarRotacion(p.uuid);
            detalle.value = r.data;

            return r.data;
        } catch (e) {
            // Con hallazgos el backend responde 422 y guarda el resultado en el plan.
            if (e instanceof ErrorApi && e.estado === 422) {
                detalle.value = (await rutasApi.rotacion(p.uuid)).data;

                return detalle.value;
            }

            throw e;
        }
    }

    const r = paso.value === 'autorizar' ? await rutasApi.autorizarRotacion(p.uuid) : await rutasApi.ejecutarRotacion(p.uuid, clave);
    detalle.value = r.data;

    return r.data;
});

async function avanzar(): Promise<void> {
    const actual = paso.value;
    accion.reiniciar();
    const r = await accion.ejecutar();

    if (r) {
        if (actual === 'validar') {
            if (r.validacion?.valido) {
                toast.success('El plan pasó la validación.');
            } else {
                toast.warning('El plan tiene puntos por corregir.');
            }
        } else {
            toast.success(actual === 'autorizar' ? 'Plan autorizado.' : 'Rotación en proceso.');
        }

        void planes.recargar();
    } else if (accion.error.value) {
        toast.error(mensajeDeError(accion.error.value));
    }
}

async function alTerminar(): Promise<void> {
    if (detalle.value) {
        detalle.value = (await rutasApi.rotacion(detalle.value.uuid)).data;
        toast[detalle.value.estado === 'ejecutado' ? 'success' : 'warning'](
            detalle.value.estado === 'ejecutado' ? 'Rotación terminada.' : 'La rotación se detuvo. Revisa el detalle.',
        );
        void planes.recargar();
    }
}

const confirmarCancelar = ref(false);
const cancelando = ref(false);
const errorCancelar = ref<unknown>(null);

async function cancelar(motivo: string): Promise<void> {
    if (!detalle.value) {
        return;
    }

    cancelando.value = true;
    errorCancelar.value = null;

    try {
        detalle.value = (await rutasApi.cancelarRotacion(detalle.value.uuid, motivo || undefined)).data;
        confirmarCancelar.value = false;
        toast.success('Plan cancelado.');
        void planes.recargar();
    } catch (e) {
        errorCancelar.value = e;
    } finally {
        cancelando.value = false;
    }
}

const cadenasDetalle = computed(() =>
    armarCadenas(
        (detalle.value?.movimientos ?? []).map((m) => ({ rutaUuid: m.ruta_uuid, saliente: m.gestor_saliente_uuid, entrante: m.gestor_entrante_uuid })),
    ),
);

function textoHallazgo(h: HallazgoRotacion): string {
    const partes = [mensajeHallazgoServidor(h.codigo)];

    if (h.ruta_uuid) {
        partes.push(`Ruta ${etiquetaRutaCorta(h.ruta_uuid)}.`);
    }

    if (h.gestor_uuid) {
        partes.push(campo.gestor(h.gestor_uuid));
    }

    return partes.join(' ');
}
</script>

<template>
    <Head title="Rotaciones de rutas" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <EncabezadoPagina titulo="Rotaciones de rutas">
            <template #acciones>
                <Button v-if="puedeCrear" @click="abrirConstructor"><Plus class="size-4" aria-hidden="true" /> Nueva rotación</Button>
            </template>
        </EncabezadoPagina>

        <EstadoError v-if="planes.error.value" :error="planes.error.value" @reintentar="planes.recargar" />
        <div v-else-if="planes.cargando.value && !planes.datos.value" class="grid gap-3 md:grid-cols-2">
            <div v-for="n in 4" :key="n" class="h-28 animate-pulso rounded-lg bg-muted" />
        </div>
        <EstadoVacio v-else-if="(planes.datos.value ?? []).length === 0" titulo="Sin rotaciones" :icono="Repeat2" />

        <TransitionGroup v-else tag="ul" name="lista" class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
            <li v-for="(p, i) in planes.datos.value ?? []" :key="p.uuid" class="animate-entrar" :style="{ animationDelay: `${Math.min(i, 9) * 30}ms` }">
                <button
                    type="button"
                    class="flex h-full w-full flex-col gap-3 rounded-lg border bg-card p-4 text-left transition-colors duration-(--dur-instant) hover:border-primary/40"
                    @click="abrir(p)"
                >
                    <span class="flex items-center justify-between gap-2">
                        <span class="clave text-sm font-medium">{{ p.folio }}</span>
                        <InsigniaEstado :estado="p.estado" :rol="ESTADOS[p.estado].rol" :etiqueta="ESTADOS[p.estado].etiqueta" />
                    </span>
                    <span class="line-clamp-2 text-sm">{{ p.motivo }}</span>
                    <span class="mt-auto flex items-center justify-between text-xs text-muted-foreground">
                        <span>Efectiva <Fecha :valor="p.fecha_efectiva" modo="fecha_hora" /></span>
                        <span class="cifra">{{ formatearEntero(p.total) }} rutas</span>
                    </span>
                </button>
            </li>
        </TransitionGroup>

        <!-- Constructor de cadena -->
        <PanelDetalle v-model:abierto="armando" titulo="Nueva rotación" ancho="xl">
            <section class="space-y-2" aria-labelledby="t-movs">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 id="t-movs" class="text-subtitulo">Movimientos</h3>
                    <div class="flex gap-2">
                        <Button variant="outline" size="sm" @click="cerrarCiclo"><Repeat2 class="size-4" aria-hidden="true" /> Armar ciclo</Button>
                        <Button variant="outline" size="sm" @click="borrador.movimientos.push({ rutaUuid: '', saliente: null, entrante: null })">
                            <Plus class="size-4" aria-hidden="true" /> Agregar ruta
                        </Button>
                    </div>
                </div>
                <TransitionGroup tag="ol" name="lista" class="space-y-2">
                    <li
                        v-for="(m, i) in borrador.movimientos"
                        :key="i"
                        class="grid items-center gap-2 rounded-lg border p-2.5 md:grid-cols-[minmax(0,1fr)_minmax(0,0.8fr)_auto_minmax(0,1fr)_auto]"
                    >
                        <label class="sr-only" :for="`rot-ruta-${i}`">Ruta</label>
                        <select
                            :id="`rot-ruta-${i}`"
                            :value="m.rutaUuid"
                            class="h-control w-full rounded-md border border-input bg-card px-2 text-sm"
                            @change="elegirRuta(m, ($event.target as HTMLSelectElement).value)"
                        >
                            <option value="" disabled>Elige la ruta</option>
                            <option v-for="r in campo.rutas.value" :key="r.uuid" :value="r.uuid" :disabled="r.uuid !== m.rutaUuid && rutasUsadas.has(r.uuid)">
                                {{ r.clave }} · {{ r.nombre }}
                            </option>
                        </select>
                        <span class="truncate text-sm text-muted-foreground" :title="campo.gestor(m.saliente)">
                            Hoy: {{ m.rutaUuid ? campo.gestor(m.saliente) : '—' }}
                        </span>
                        <ArrowRight class="hidden size-4 text-primary md:block" aria-hidden="true" />
                        <SelectorGestor :id="`rot-entra-${i}`" v-model="m.entrante" :opciones="campo.directorio.value" permitir-vacio etiqueta-vacio="Queda sin gestor" />
                        <Button variant="ghost" size="icon" class="size-8" :aria-label="`Quitar renglón ${i + 1}`" @click="borrador.movimientos.splice(i, 1)">
                            <Trash2 class="size-4" aria-hidden="true" />
                        </Button>
                    </li>
                </TransitionGroup>
            </section>

            <section v-if="cadenas.length" class="space-y-2" aria-labelledby="t-cadenas">
                <h3 id="t-cadenas" class="text-subtitulo">Así quedará</h3>
                <CadenaRotacion :cadenas="cadenas" :gestor="campo.gestor" :ruta="etiquetaRutaCorta" />
            </section>

            <TransitionGroup v-if="hallazgos.length" tag="ul" name="lista" class="space-y-1.5" aria-label="Puntos a revisar">
                <li
                    v-for="(h, i) in hallazgos"
                    :key="`${h.codigo}-${h.rutaUuid ?? h.gestor ?? i}`"
                    class="flex items-start gap-2 rounded-md px-2.5 py-1.5 text-sm"
                    :class="h.nivel === 'error' ? 'bg-negativo-tenue text-negativo' : 'bg-pendiente-tenue text-pendiente'"
                >
                    <CircleAlert v-if="h.nivel === 'error'" class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    <TriangleAlert v-else class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    <span>{{ h.mensaje }}<template v-if="h.rutaUuid"> ({{ etiquetaRutaCorta(h.rutaUuid) }})</template></span>
                </li>
            </TransitionGroup>

            <section class="grid gap-3 md:grid-cols-[14rem_1fr]" aria-label="Datos del plan">
                <div class="space-y-1.5">
                    <label for="rot-fecha" class="text-sm font-medium">Fecha efectiva</label>
                    <input id="rot-fecha" v-model="borrador.fecha" type="datetime-local" class="h-control w-full rounded-md border border-input bg-card px-2 text-sm" />
                </div>
                <div class="space-y-1.5">
                    <label for="rot-motivo" class="text-sm font-medium">Motivo</label>
                    <input id="rot-motivo" v-model="borrador.motivo" maxlength="500" class="h-control w-full rounded-md border border-input bg-card px-3 text-sm" />
                </div>
                <label class="flex items-center gap-2 text-sm md:col-span-2">
                    <input v-model="borrador.permiteSinAsignar" type="checkbox" class="size-4 accent-(--primary)" />
                    Permitir rutas sin gestor
                </label>
            </section>

            <p v-if="aviso" class="text-sm text-negativo" role="alert">{{ aviso }}</p>
            <EstadoError v-if="errorCrear" :error="errorCrear" compacto />

            <template #acciones>
                <Button variant="outline" :disabled="guardando" @click="armando = false">Cancelar</Button>
                <Button :disabled="guardando" class="min-w-36" @click="crearPlan">
                    <Loader2 v-if="guardando" class="size-4 animate-spin" aria-hidden="true" />
                    {{ guardando ? 'Guardando…' : 'Crear plan' }}
                </Button>
            </template>
        </PanelDetalle>

        <!-- Detalle -->
        <PanelDetalle v-model:abierto="verDetalle" :titulo="detalle ? `Rotación ${detalle.folio}` : 'Rotación'" ancho="lg">
            <template v-if="detalle" #antes>
                <InsigniaEstado class="self-start" :estado="detalle.estado" :rol="ESTADOS[detalle.estado].rol" :etiqueta="ESTADOS[detalle.estado].etiqueta" />
            </template>
            <template v-if="detalle">
                <p class="text-sm">{{ detalle.motivo }}</p>
                <p class="text-sm text-muted-foreground">
                    Efectiva <Fecha :valor="detalle.fecha_efectiva" modo="fecha_hora" />
                    <template v-if="detalle.autorizado_en"> · autorizada <Fecha :valor="detalle.autorizado_en" modo="relativo" /></template>
                </p>

                <ProgresoTrabajo
                    v-if="detalle.estado === 'ejecutando'"
                    :url="rutasApi.urlProgresoRotacion(detalle.uuid)"
                    titulo="Rotando rutas"
                    :estados-terminales="['ejecutado', 'fallido', 'cancelado']"
                    @terminado="alTerminar"
                />

                <section v-if="cadenasDetalle.length" class="space-y-2" aria-labelledby="t-cad-det">
                    <h3 id="t-cad-det" class="text-subtitulo">Movimientos</h3>
                    <CadenaRotacion :cadenas="cadenasDetalle" :gestor="campo.gestor" :ruta="etiquetaRutaCorta" />
                </section>

                <section v-if="detalle.validacion" class="space-y-1.5" aria-labelledby="t-val">
                    <h3 id="t-val" class="flex items-center gap-2 text-subtitulo">
                        Validación
                        <InsigniaEstado
                            :estado="detalle.validacion.valido ? 'valido' : 'con_errores'"
                            :rol="detalle.validacion.valido ? 'positivo' : 'negativo'"
                            :etiqueta="detalle.validacion.valido ? 'Lista para autorizar' : 'Por corregir'"
                        />
                    </h3>
                    <ul class="space-y-1.5">
                        <li v-for="(h, i) in detalle.validacion.errores ?? []" :key="`e${i}`" class="flex items-start gap-2 rounded-md bg-negativo-tenue px-2.5 py-1.5 text-sm text-negativo">
                            <CircleAlert class="mt-0.5 size-4 shrink-0" aria-hidden="true" />{{ textoHallazgo(h) }}
                        </li>
                        <li v-for="(h, i) in detalle.validacion.advertencias ?? []" :key="`a${i}`" class="flex items-start gap-2 rounded-md bg-pendiente-tenue px-2.5 py-1.5 text-sm text-pendiente">
                            <TriangleAlert class="mt-0.5 size-4 shrink-0" aria-hidden="true" />{{ textoHallazgo(h) }}
                        </li>
                    </ul>
                </section>
                <p v-if="detalle.error" class="rounded-md bg-negativo-tenue p-3 text-sm text-negativo">{{ detalle.error }}</p>
            </template>
            <template v-if="detalle && (paso || (puedeCrear && ['borrador', 'validado'].includes(detalle.estado)))" #acciones>
                <Button v-if="puedeCrear && ['borrador', 'validado'].includes(detalle.estado)" variant="ghost" class="text-negativo" @click="confirmarCancelar = true">
                    <XCircle class="size-4" aria-hidden="true" /> Cancelar plan
                </Button>
                <Button v-if="paso" :disabled="accion.procesando.value" class="min-w-36" @click="avanzar">
                    <Loader2 v-if="accion.mostrarEspera.value" class="size-4 animate-spin" aria-hidden="true" />
                    <component :is="ICONO_PASO[paso]" v-else class="size-4" aria-hidden="true" />
                    {{ accion.procesando.value ? 'Procesando…' : TEXTO_PASO[paso] }}
                </Button>
            </template>
        </PanelDetalle>

        <DialogoConfirmar
            v-model:abierto="confirmarCancelar"
            titulo="Cancelar plan de rotación"
            texto-confirmar="Cancelar plan"
            destructivo
            :procesando="cancelando"
            :error="errorCancelar"
            @confirmar="cancelar"
        />
    </div>
</template>
