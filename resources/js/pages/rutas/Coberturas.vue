<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { CalendarRange, CircleCheck, ClipboardList, Loader2, Plus, ShieldCheck, Square, UserRoundCog, XCircle } from '@lucide/vue';
import { toast } from 'vue-sonner';
import SelectorCreditos from '@/components/cobranza/SelectorCreditos.vue';
import { useContratos } from '@/components/cobranza/useContratos';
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
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { ErrorApi } from '@/lib/api';
import { cobranzaApi } from '@/lib/api/cobranza';
import type { TareaVolante } from '@/lib/api/cobranza';
import { ETIQUETAS_MOTIVO_COBERTURA, rutasApi } from '@/lib/api/rutas';
import type { Cobertura, MotivoCobertura } from '@/lib/api/rutas';
import type { FiltroTraspaso } from '@/lib/api/traspasos';
import type { RolEstado } from '@/lib/estados';
import { hoyIso } from '@/lib/formato';

defineOptions({ layout: { breadcrumbs: [{ title: 'Cobranza y campo', href: '/cobranza/cola' }, { title: 'Coberturas del volante', href: '/rutas/coberturas' }] } });

const { puede } = usePermisos();
const puedeCrear = puede('rutas.cobertura.crear');
const puedeAutorizar = puede('rutas.cobertura.autorizar');
const puedeFinalizar = puede('rutas.cobertura.finalizar');
const verTareas = puede('cobranza.tarea.ver');
const puedeAsignar = puede('cobranza.tarea.asignar');
const campo = useDatosCampo();
const { contratos, resolver } = useContratos();
onMounted(() => void campo.cargar());

const vista = ref<'coberturas' | 'tareas'>('coberturas');
const estado = ref<'' | 'programada' | 'activa' | 'finalizada' | 'cancelada'>('');

const coberturas = useConsulta(
    (senal) => rutasApi.coberturas({ estado: estado.value || undefined, por_pagina: 50 }, senal).then((r) => r.data),
    { dependencias: [estado] },
);
const tareas = useConsulta((senal) => cobranzaApi.tareas({ estado: 'vigente', por_pagina: 100 }, senal).then((r) => r.data), { inmediata: verTareas });

watch(
    () => tareas.datos.value,
    (t) => t && void resolver(t.map((x) => x.credito_uuid)),
);

const ESTADOS: Record<string, { rol: RolEstado; etiqueta: string }> = {
    programada: { rol: 'info', etiqueta: 'Programada' },
    activa: { rol: 'positivo', etiqueta: 'Activa' },
    finalizada: { rol: 'neutro', etiqueta: 'Finalizada' },
    cancelada: { rol: 'revertido', etiqueta: 'Cancelada' },
    pendiente: { rol: 'pendiente', etiqueta: 'Por autorizar' },
};
const est = (c: Cobertura) => ESTADOS[c.estado_efectivo] ?? ESTADOS[c.estado] ?? { rol: 'neutro' as RolEstado, etiqueta: c.estado };

const vistas = computed(() => [
    { valor: 'coberturas' as const, etiqueta: 'Coberturas', cuenta: coberturas.datos.value?.length ?? null },
    ...(verTareas ? [{ valor: 'tareas' as const, etiqueta: 'Cuentas asignadas', cuenta: tareas.datos.value?.length ?? null }] : []),
]);
const segmentosEstado = [
    { valor: '' as const, etiqueta: 'Todas' },
    { valor: 'programada' as const, etiqueta: 'Programadas' },
    { valor: 'activa' as const, etiqueta: 'Activas' },
    { valor: 'finalizada' as const, etiqueta: 'Finalizadas' },
];

// Acciones sobre una cobertura
const trabajando = ref<string | null>(null);

async function autorizar(c: Cobertura): Promise<void> {
    trabajando.value = c.uuid;

    try {
        await rutasApi.autorizarCobertura(c.uuid);
        toast.success('Cobertura autorizada.');
        await coberturas.recargar();
    } catch (e) {
        toast.error(e instanceof ErrorApi ? e.message : 'Algo no salió bien. Intenta de nuevo en un momento.');
    } finally {
        trabajando.value = null;
    }
}

const aFinalizar = ref<Cobertura | null>(null);
const errorFinalizar = ref<unknown>(null);

async function finalizar(motivo: string): Promise<void> {
    if (!aFinalizar.value) {
        return;
    }

    trabajando.value = aFinalizar.value.uuid;
    errorFinalizar.value = null;

    try {
        await rutasApi.finalizarCobertura(aFinalizar.value.uuid, motivo || undefined);
        toast.success('Cobertura finalizada.');
        aFinalizar.value = null;
        await coberturas.recargar();
    } catch (e) {
        errorFinalizar.value = e;
    } finally {
        trabajando.value = null;
    }
}

// Nueva cobertura
const nueva = ref(false);
const form = reactive({ ruta: '', volante: null as string | null, motivo: 'vacaciones' as MotivoCobertura, detalle: '', desde: hoyIso(), hasta: '' });
const erroresForm = ref<Record<string, string>>({});
const errorForm = ref<unknown>(null);
const guardando = ref(false);

async function crearCobertura(): Promise<void> {
    const e: Record<string, string> = {};

    if (!form.ruta) {
        e.ruta_uuid = 'Elige la ruta que se cubre.';
    }

    if (!form.volante) {
        e.gestor_volante_uuid = 'Elige al gestor volante.';
    }

    if (form.hasta && form.hasta <= form.desde) {
        e.hasta = 'La fecha final debe ser posterior al inicio.';
    }

    erroresForm.value = e;

    if (Object.keys(e).length || guardando.value) {
        return;
    }

    guardando.value = true;
    errorForm.value = null;

    try {
        await rutasApi.crearCobertura({
            ruta_uuid: form.ruta,
            gestor_volante_uuid: form.volante!,
            motivo: form.motivo,
            detalle: form.detalle.trim() || undefined,
            desde: form.desde,
            hasta: form.hasta || undefined,
        });
        toast.success('Cobertura registrada.');
        nueva.value = false;
        await coberturas.recargar();
    } catch (err) {
        errorForm.value = err;

        if (err instanceof ErrorApi) {
            erroresForm.value = err.campos;
        }
    } finally {
        guardando.value = false;
    }
}

function abrirNueva(): void {
    Object.assign(form, { ruta: '', volante: null, motivo: 'vacaciones', detalle: '', desde: hoyIso(), hasta: '' });
    erroresForm.value = {};
    errorForm.value = null;
    nueva.value = true;
}

// Asignar cuentas al volante
const asignando = ref(false);
const asignacion = reactive({
    volante: null as string | null,
    ruta: null as string | null,
    seleccion: [] as string[],
    filtro: {} as FiltroTraspaso,
    hasta: '',
    cobertura: '' as string,
    motivo: '',
});
const erroresAsig = ref<Record<string, string>>({});
const errorAsig = ref<unknown>(null);

function abrirAsignacion(c?: Cobertura): void {
    Object.assign(asignacion, {
        volante: c?.gestor_volante_uuid ?? null,
        ruta: c?.ruta_uuid ?? null,
        seleccion: [],
        filtro: {},
        hasta: c?.hasta?.slice(0, 10) ?? '',
        cobertura: c?.uuid ?? '',
        motivo: '',
    });
    erroresAsig.value = {};
    errorAsig.value = null;
    asignando.value = true;
}

async function asignar(): Promise<void> {
    const e: Record<string, string> = {};

    if (!asignacion.volante) {
        e.volante_uuid = 'Elige al gestor volante.';
    }

    if (asignacion.seleccion.length === 0) {
        e.creditos = 'Selecciona al menos una cuenta.';
    }

    if (!asignacion.hasta) {
        e.hasta = 'Indica hasta qué día puede cobrarlas.';
    }

    if (asignacion.motivo.trim().length < 3) {
        e.motivo = 'Escribe el motivo (mínimo 3 caracteres).';
    }

    erroresAsig.value = e;

    if (Object.keys(e).length || guardando.value) {
        return;
    }

    guardando.value = true;
    errorAsig.value = null;

    try {
        const r = await cobranzaApi.asignarTareas({
            volante_uuid: asignacion.volante!,
            creditos: asignacion.seleccion,
            hasta: `${asignacion.hasta}T23:59:59`,
            cobertura_uuid: asignacion.cobertura || undefined,
            motivo: asignacion.motivo.trim(),
        });
        toast.success(r.data.length === 1 ? 'Se asignó 1 cuenta.' : `Se asignaron ${r.data.length} cuentas.`);
        asignando.value = false;
        vista.value = 'tareas';
        await tareas.recargar();
    } catch (err) {
        errorAsig.value = err;

        if (err instanceof ErrorApi) {
            erroresAsig.value = err.campos;
        }
    } finally {
        guardando.value = false;
    }
}

const aRevocar = ref<TareaVolante | null>(null);
const errorRevocar = ref<unknown>(null);

async function revocar(motivo: string): Promise<void> {
    if (!aRevocar.value) {
        return;
    }

    guardando.value = true;
    errorRevocar.value = null;

    try {
        await cobranzaApi.revocarTarea(aRevocar.value.uuid, motivo);
        toast.success('Cuenta retirada al volante.');
        aRevocar.value = null;
        await tareas.recargar();
    } catch (e) {
        errorRevocar.value = e;
    } finally {
        guardando.value = false;
    }
}
</script>

<template>
    <Head title="Coberturas del volante" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <EncabezadoPagina titulo="Coberturas del volante">
            <template #acciones>
                <Segmentos v-if="vistas.length > 1" v-model="vista" :opciones="vistas" etiqueta="Vista" />
                <Button v-if="puedeAsignar" variant="outline" @click="abrirAsignacion()"><ClipboardList class="size-4" aria-hidden="true" /> Asignar cuentas</Button>
                <Button v-if="puedeCrear" @click="abrirNueva"><Plus class="size-4" aria-hidden="true" /> Nueva cobertura</Button>
            </template>
        </EncabezadoPagina>

        <template v-if="vista === 'coberturas'">
            <Segmentos v-model="estado" :opciones="segmentosEstado" etiqueta="Estado de la cobertura" class="self-start" />
            <EstadoError v-if="coberturas.error.value" :error="coberturas.error.value" @reintentar="coberturas.recargar" />
            <div v-else-if="coberturas.cargando.value && !coberturas.datos.value" class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                <div v-for="n in 6" :key="n" class="h-40 animate-pulso rounded-lg bg-muted" />
            </div>
            <EstadoVacio v-else-if="(coberturas.datos.value ?? []).length === 0" titulo="Sin coberturas" :icono="UserRoundCog" />

            <TransitionGroup v-else tag="ul" name="lista" class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                <li
                    v-for="(c, i) in coberturas.datos.value ?? []"
                    :key="c.uuid"
                    class="flex animate-entrar flex-col gap-3 rounded-lg border bg-card p-4"
                    :style="{ animationDelay: `${Math.min(i, 9) * 30}ms` }"
                >
                    <header class="flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <p class="truncate font-medium">{{ campo.etiquetaRuta(c.ruta_uuid) }}</p>
                            <p class="text-xs text-muted-foreground">{{ ETIQUETAS_MOTIVO_COBERTURA[c.motivo] }}<template v-if="c.entre_sucursales"> · entre sucursales</template></p>
                        </div>
                        <InsigniaEstado :estado="c.estado_efectivo" :rol="est(c).rol" :etiqueta="!c.autorizada_en && c.estado === 'programada' ? 'Por autorizar' : est(c).etiqueta" />
                    </header>
                    <div class="grid grid-cols-2 gap-2 rounded-md bg-muted/40 p-2.5 text-sm">
                        <div class="min-w-0">
                            <p class="text-meta text-muted-foreground">Titular</p>
                            <p class="truncate">{{ campo.gestor(c.gestor_titular_uuid) }}</p>
                        </div>
                        <div class="min-w-0">
                            <p class="text-meta text-muted-foreground">Volante</p>
                            <p class="truncate font-medium">{{ campo.gestor(c.gestor_volante_uuid) }}</p>
                        </div>
                    </div>
                    <p class="flex items-center gap-1.5 text-sm text-muted-foreground">
                        <CalendarRange class="size-4" aria-hidden="true" />
                        <Fecha :valor="c.desde" /> <template v-if="c.hasta">al <Fecha :valor="c.hasta" /></template><template v-else>sin fecha final</template>
                    </p>
                    <p v-if="c.detalle" class="line-clamp-2 text-sm">{{ c.detalle }}</p>
                    <footer class="mt-auto flex flex-wrap justify-end gap-1.5">
                        <Button v-if="puedeAsignar && ['programada', 'activa'].includes(c.estado_efectivo)" variant="ghost" size="sm" @click="abrirAsignacion(c)">
                            <ClipboardList class="size-4" aria-hidden="true" /> Asignar cuentas
                        </Button>
                        <Button v-if="puedeFinalizar && c.estado_efectivo === 'activa'" variant="ghost" size="sm" @click="aFinalizar = c">
                            <Square class="size-4" aria-hidden="true" /> Finalizar
                        </Button>
                        <Button v-if="puedeAutorizar && !c.autorizada_en && c.estado === 'programada'" size="sm" :disabled="trabajando === c.uuid" @click="autorizar(c)">
                            <Loader2 v-if="trabajando === c.uuid" class="size-4 animate-spin" aria-hidden="true" />
                            <ShieldCheck v-else class="size-4" aria-hidden="true" /> Autorizar
                        </Button>
                    </footer>
                </li>
            </TransitionGroup>
        </template>

        <template v-else>
            <EstadoError v-if="tareas.error.value" :error="tareas.error.value" @reintentar="tareas.recargar" />
            <EstadoVacio v-else-if="(tareas.datos.value ?? []).length === 0" titulo="Sin cuentas asignadas a volantes" :icono="ClipboardList" />
            <div v-else class="overflow-hidden rounded-lg border bg-card">
                <table class="w-full text-tabla">
                    <thead class="border-b bg-muted/40 text-left text-meta text-muted-foreground">
                        <tr>
                            <th class="px-3 py-2 font-medium">Contrato</th>
                            <th class="px-3 py-2 font-medium">Volante</th>
                            <th class="px-3 py-2 font-medium">Vigencia</th>
                            <th class="px-3 py-2 font-medium">Motivo</th>
                            <th class="px-3 py-2"><span class="sr-only">Acciones</span></th>
                        </tr>
                    </thead>
                    <TransitionGroup tag="tbody" name="lista">
                        <tr v-for="t in tareas.datos.value ?? []" :key="t.uuid" class="h-fila border-b last:border-0">
                            <td class="px-3">
                                <span class="clave">{{ t.credito_uuid ? contratos[t.credito_uuid]?.numero ?? '…' : '—' }}</span>
                                <span class="block truncate text-xs text-muted-foreground">{{ t.credito_uuid ? contratos[t.credito_uuid]?.cliente ?? '' : '' }}</span>
                            </td>
                            <td class="px-3">{{ campo.gestor(t.volante_uuid) }}</td>
                            <td class="px-3 text-sm"><Fecha :valor="t.desde" /> – <Fecha :valor="t.hasta" /></td>
                            <td class="max-w-64 truncate px-3 text-muted-foreground">{{ t.motivo }}</td>
                            <td class="px-3 text-right">
                                <Button v-if="puedeAsignar" variant="ghost" size="sm" class="text-negativo" @click="aRevocar = t">
                                    <XCircle class="size-4" aria-hidden="true" /> Retirar
                                </Button>
                            </td>
                        </tr>
                    </TransitionGroup>
                </table>
            </div>
        </template>

        <!-- Nueva cobertura -->
        <PanelDetalle v-model:abierto="nueva" titulo="Nueva cobertura" ancho="md">
            <div class="space-y-1.5">
                <label for="cob-ruta" class="text-sm font-medium">Ruta que se cubre</label>
                <select id="cob-ruta" v-model="form.ruta" class="h-control w-full rounded-md border border-input bg-card px-2 text-sm" :aria-invalid="Boolean(erroresForm.ruta_uuid)">
                    <option value="" disabled>Elige la ruta</option>
                    <option v-for="r in campo.rutas.value" :key="r.uuid" :value="r.uuid">{{ r.clave }} · {{ r.nombre }}</option>
                </select>
                <p v-if="form.ruta" class="text-xs text-muted-foreground">Titular: {{ campo.gestor(campo.ruta(form.ruta)?.gestor_titular_uuid) }}</p>
                <p v-if="erroresForm.ruta_uuid" class="text-xs text-negativo">{{ erroresForm.ruta_uuid }}</p>
            </div>
            <div class="space-y-1.5">
                <label for="cob-volante" class="text-sm font-medium">Gestor volante</label>
                <SelectorGestor id="cob-volante" v-model="form.volante" :opciones="campo.directorio.value" :invalido="Boolean(erroresForm.gestor_volante_uuid)" />
                <p v-if="erroresForm.gestor_volante_uuid" class="text-xs text-negativo">{{ erroresForm.gestor_volante_uuid }}</p>
            </div>
            <div class="space-y-1.5">
                <span class="text-sm font-medium">Motivo</span>
                <div class="flex flex-wrap gap-1.5" role="radiogroup" aria-label="Motivo">
                    <button
                        v-for="(e, v) in ETIQUETAS_MOTIVO_COBERTURA"
                        :key="v"
                        type="button"
                        role="radio"
                        :aria-checked="form.motivo === v"
                        class="h-8 rounded-full border px-3 text-sm transition-colors duration-(--dur-instant)"
                        :class="form.motivo === v ? 'border-primary bg-primary text-primary-foreground' : 'hover:bg-muted'"
                        @click="form.motivo = v"
                    >
                        {{ e }}
                    </button>
                </div>
            </div>
            <div class="grid grid-cols-2 gap-3">
                <div class="space-y-1.5">
                    <label for="cob-desde" class="text-sm font-medium">Desde</label>
                    <input id="cob-desde" v-model="form.desde" type="date" class="h-control w-full rounded-md border border-input bg-card px-2 text-sm" />
                </div>
                <div class="space-y-1.5">
                    <label for="cob-hasta" class="text-sm font-medium">Hasta</label>
                    <input id="cob-hasta" v-model="form.hasta" type="date" :min="form.desde" class="h-control w-full rounded-md border border-input bg-card px-2 text-sm" :aria-invalid="Boolean(erroresForm.hasta)" />
                    <p v-if="erroresForm.hasta" class="text-xs text-negativo">{{ erroresForm.hasta }}</p>
                </div>
            </div>
            <div class="space-y-1.5">
                <label for="cob-detalle" class="text-sm font-medium">Detalle</label>
                <textarea id="cob-detalle" v-model="form.detalle" rows="2" maxlength="500" class="w-full rounded-md border border-input bg-card px-3 py-2 text-sm" />
            </div>
            <EstadoError v-if="errorForm" :error="errorForm" compacto />
            <template #acciones>
                <Button variant="outline" :disabled="guardando" @click="nueva = false">Cancelar</Button>
                <Button :disabled="guardando" class="min-w-32" @click="crearCobertura">
                    <Loader2 v-if="guardando" class="size-4 animate-spin" aria-hidden="true" />
                    <CircleCheck v-else class="size-4" aria-hidden="true" />
                    {{ guardando ? 'Guardando…' : 'Registrar' }}
                </Button>
            </template>
        </PanelDetalle>

        <!-- Asignar cuentas al volante -->
        <PanelDetalle v-model:abierto="asignando" titulo="Asignar cuentas al volante" ancho="xl">
            <div class="grid gap-3 md:grid-cols-3">
                <div class="space-y-1.5">
                    <label for="asig-volante" class="text-sm font-medium">Gestor volante</label>
                    <SelectorGestor id="asig-volante" v-model="asignacion.volante" :opciones="campo.directorio.value" :invalido="Boolean(erroresAsig.volante_uuid)" />
                    <p v-if="erroresAsig.volante_uuid" class="text-xs text-negativo">{{ erroresAsig.volante_uuid }}</p>
                </div>
                <div class="space-y-1.5">
                    <label for="asig-ruta" class="text-sm font-medium">Cartera de la ruta</label>
                    <select id="asig-ruta" v-model="asignacion.ruta" class="h-control w-full rounded-md border border-input bg-card px-2 text-sm">
                        <option :value="null" disabled>Elige la ruta</option>
                        <option v-for="r in campo.rutas.value" :key="r.uuid" :value="r.uuid">{{ r.clave }} · {{ r.nombre }}</option>
                    </select>
                </div>
                <div class="space-y-1.5">
                    <label for="asig-hasta" class="text-sm font-medium">Puede cobrarlas hasta</label>
                    <input id="asig-hasta" v-model="asignacion.hasta" type="date" :min="hoyIso()" class="h-control w-full rounded-md border border-input bg-card px-2 text-sm" :aria-invalid="Boolean(erroresAsig.hasta)" />
                    <p v-if="erroresAsig.hasta" class="text-xs text-negativo">{{ erroresAsig.hasta }}</p>
                </div>
            </div>
            <SelectorCreditos v-model:seleccion="asignacion.seleccion" v-model:filtro="asignacion.filtro" modo="seleccion" :ruta-uuid="asignacion.ruta" :gestor-uuid="null" />
            <p v-if="erroresAsig.creditos" class="text-xs text-negativo">{{ erroresAsig.creditos }}</p>
            <div class="space-y-1.5">
                <label for="asig-motivo" class="text-sm font-medium">Motivo</label>
                <input id="asig-motivo" v-model="asignacion.motivo" maxlength="500" class="h-control w-full rounded-md border border-input bg-card px-3 text-sm" :aria-invalid="Boolean(erroresAsig.motivo)" />
                <p v-if="erroresAsig.motivo" class="text-xs text-negativo">{{ erroresAsig.motivo }}</p>
            </div>
            <EstadoError v-if="errorAsig" :error="errorAsig" compacto />
            <template #acciones>
                <Button variant="outline" :disabled="guardando" @click="asignando = false">Cancelar</Button>
                <Button :disabled="guardando" class="min-w-32" @click="asignar">
                    <Loader2 v-if="guardando" class="size-4 animate-spin" aria-hidden="true" />
                    {{ guardando ? 'Guardando…' : `Asignar ${asignacion.seleccion.length || ''}` }}
                </Button>
            </template>
        </PanelDetalle>

        <DialogoConfirmar
            :abierto="aFinalizar !== null"
            titulo="Finalizar cobertura"
            texto-confirmar="Finalizar"
            :procesando="trabajando !== null"
            :error="errorFinalizar"
            @update:abierto="(v) => !v && (aFinalizar = null)"
            @confirmar="finalizar"
        >
            <p v-if="aFinalizar" class="text-sm">{{ campo.etiquetaRuta(aFinalizar.ruta_uuid) }} vuelve con {{ campo.gestor(aFinalizar.gestor_titular_uuid) }}.</p>
        </DialogoConfirmar>
        <DialogoConfirmar
            :abierto="aRevocar !== null"
            titulo="Retirar cuenta al volante"
            texto-confirmar="Retirar"
            destructivo
            pedir-motivo
            :motivo-minimo="3"
            :procesando="guardando"
            :error="errorRevocar"
            @update:abierto="(v) => !v && (aRevocar = null)"
            @confirmar="revocar"
        />
    </div>
</template>
