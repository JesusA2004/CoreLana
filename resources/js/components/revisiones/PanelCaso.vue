<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import { ArrowUpRight, Hand, Loader2, Trash2 } from '@lucide/vue';
import { toast } from 'vue-sonner';
import {
    CLASE_AREA,
    CLASE_CAMPO,
    CLASE_ETIQUETA,
} from '@/components/originacion/estilos';
import CampoMonto from '@/components/nucleo/CampoMonto.vue';
import DialogoConfirmar from '@/components/nucleo/DialogoConfirmar.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import Monto from '@/components/nucleo/Monto.vue';
import PanelDetalle from '@/components/nucleo/PanelDetalle.vue';
import { Button } from '@/components/ui/button';
import { useAccionUnica } from '@/composables/useAccionUnica';
import { usePermisos } from '@/composables/usePuede';
import { ErrorApi, mensajeDeError } from '@/lib/api';
import { revisionesApi } from '@/lib/api/revisiones';
import type {
    AccionCaso,
    CasoRevision,
    DetalleCaso,
} from '@/lib/api/revisiones';
import { humanizar } from '@/lib/estados';
import TemporizadorSla from './TemporizadorSla.vue';
import { enlaceFuente, etiquetaTipo } from './sla';

/**
 * Panel lateral del caso: datos de la fuente, acciones vigentes que declara el dominio dueño
 * (con sus campos), tomar, descartar con motivo e historial.
 */
const props = defineProps<{ abierto: boolean; caso: CasoRevision | null }>();
const emit = defineEmits<{ 'update:abierto': [v: boolean]; cambio: [] }>();

const { puede } = usePermisos();
const yo = computed(() => String(usePage().props.auth?.usuario?.uuid ?? ''));

const detalle = ref<DetalleCaso | null>(null);
const cargando = ref(false);
const error = ref<unknown>(null);

async function cargar(): Promise<void> {
    if (!props.caso) {
        return;
    }

    cargando.value = true;
    error.value = null;

    try {
        detalle.value = (await revisionesApi.caso(props.caso.uuid)).data;
    } catch (e) {
        error.value = e;
    } finally {
        cargando.value = false;
    }
}

watch(
    () => [props.abierto, props.caso?.uuid],
    () => {
        if (props.abierto) {
            detalle.value = null;
            accionElegida.value = null;
            void cargar();
        }
    },
    { immediate: true },
);

const c = computed<CasoRevision | DetalleCaso | null>(
    () => detalle.value ?? props.caso,
);
const vigente = computed(
    () => c.value && ['abierto', 'asignado'].includes(c.value.estado),
);
const fuente = computed(() =>
    detalle.value
        ? enlaceFuente(detalle.value.detalle, detalle.value.referencias)
        : null,
);
const datosFuente = computed(() =>
    Object.entries(detalle.value?.detalle ?? {}).filter(
        ([k, v]) =>
            !k.endsWith('_uuid') &&
            k !== 'uuid' &&
            v !== null &&
            v !== '' &&
            (typeof v !== 'object' || Array.isArray(v)),
    ),
);

function valorLegible(v: unknown): string {
    if (typeof v === 'boolean') {
        return v ? 'Sí' : 'No';
    }

    if (Array.isArray(v)) {
        return v
            .map((x) => (typeof x === 'object' ? JSON.stringify(x) : String(x)))
            .join(', ');
    }

    return typeof v === 'string' && /^[a-z_]+$/.test(v)
        ? humanizar(v)
        : String(v);
}

const esMonto = (k: string): boolean =>
    /monto|importe|saldo|diferencia|efectivo|total/.test(k);
const esFecha = (k: string, v: unknown): boolean =>
    typeof v === 'string' &&
    /(_en|fecha)/.test(k) &&
    !Number.isNaN(Date.parse(v));

// Tomar
const tomando = ref(false);
async function tomar(): Promise<void> {
    if (!c.value) {
        return;
    }

    tomando.value = true;

    try {
        await revisionesApi.tomar(c.value.uuid);
        toast.success('El caso quedó a tu cargo.');
        emit('cambio');
        await cargar();
    } catch (e) {
        toast.error(mensajeDeError(e));
    } finally {
        tomando.value = false;
    }
}

// Resolver
const accionElegida = ref<AccionCaso | null>(null);
const datos = reactive<Record<string, string>>({});
const resolver = useAccionUnica((clave: string) => {
    const limpio: Record<string, string> = {};

    for (const campo of accionElegida.value?.campos ?? []) {
        if ((datos[campo] ?? '').trim() !== '') {
            limpio[campo] = datos[campo]!.trim();
        }
    }

    return revisionesApi.resolver(
        c.value!.uuid,
        accionElegida.value!.clave,
        limpio,
        clave,
    );
});
const camposError = computed(() =>
    resolver.error.value instanceof ErrorApi ? resolver.error.value.campos : {},
);

function elegirAccion(a: AccionCaso): void {
    accionElegida.value = a;
    resolver.reiniciar();

    for (const k of Object.keys(datos)) {
        delete datos[k];
    }

    for (const campo of a.campos) {
        datos[campo] = '';
    }
}

const esTextoLargo = (campo: string): boolean =>
    /motivo|observacion|comentario|justificacion|nota/.test(campo);
const esCampoMonto = (campo: string): boolean => /monto|importe/.test(campo);

async function confirmarAccion(): Promise<void> {
    const r = await resolver.ejecutar();

    if (r) {
        toast.success(
            r.data.resuelto ? 'Caso resuelto.' : 'Acción registrada.',
        );
        accionElegida.value = null;
        emit('cambio');

        if (r.data.resuelto) {
            emit('update:abierto', false);
        } else {
            await cargar();
        }
    }
}

// Descartar
const descarte = reactive({ abierto: false });
const descartar = useAccionUnica((clave: string, motivo: string) =>
    revisionesApi.descartar(c.value!.uuid, motivo, clave),
);
async function confirmarDescarte(motivo: string): Promise<void> {
    if (await descartar.ejecutar(motivo)) {
        descarte.abierto = false;
        toast.success('Caso descartado.');
        emit('cambio');
        emit('update:abierto', false);
    }
}

const EVENTOS: Record<string, string> = {
    creado: 'Llegó a la bandeja',
    asignado: 'Asignado',
    tomado: 'Tomado',
    resuelto: 'Resuelto',
    descartado: 'Descartado',
    escalado: 'Escalado',
    actualizado: 'Actualizado',
    reabierto: 'Reabierto',
};
</script>

<template>
    <PanelDetalle
        v-if="c"
        :abierto="abierto"
        :titulo="c.resumen || etiquetaTipo(c.tipo)"
        ancho="lg"
        @update:abierto="(v) => emit('update:abierto', v)"
    >
        <template #antes>
            <div class="mb-1 flex flex-wrap items-center gap-2">
                <InsigniaEstado
                    :estado="c.estado"
                    :etiqueta="humanizar(c.estado)"
                    :rol="
                        c.estado === 'abierto'
                            ? 'pendiente'
                            : c.estado === 'asignado'
                              ? 'info'
                              : c.estado === 'resuelto'
                                ? 'positivo'
                                : 'revertido'
                    "
                />
                <span class="text-xs text-muted-foreground">{{
                    etiquetaTipo(c.tipo)
                }}</span>
                <span
                    v-if="c.nivel_escalamiento > 0"
                    class="rounded-sm bg-vencido-tenue px-1.5 text-[11px] font-medium text-vencido"
                    >Escalado · nivel {{ c.nivel_escalamiento }}</span
                >
            </div>
        </template>

        <div
            class="grid grid-cols-2 gap-3 rounded-lg border bg-muted/30 p-3 text-sm"
        >
            <div>
                <p class="text-meta text-muted-foreground">Monto</p>
                <Monto :valor="c.monto" />
            </div>
            <div>
                <p class="text-meta text-muted-foreground">
                    Tiempo de atención
                </p>
                <TemporizadorSla
                    v-if="vigente"
                    :ocurrido-en="c.ocurrido_en"
                    :vence-en="c.vence_en"
                />
                <span v-else class="text-muted-foreground"
                    ><Fecha :valor="c.resuelto_en" modo="fecha_hora"
                /></span>
            </div>
            <div>
                <p class="text-meta text-muted-foreground">Sucursal</p>
                <p>{{ c.sucursal ?? '—' }}</p>
            </div>
            <div>
                <p class="text-meta text-muted-foreground">Responsable</p>
                <p>
                    {{
                        c.asignado_a_uuid
                            ? c.asignado_a_uuid === yo
                                ? 'Tú'
                                : 'Otra persona'
                            : 'Sin asignar'
                    }}
                </p>
            </div>
        </div>

        <p v-if="c.motivo" class="text-sm">{{ c.motivo }}</p>

        <EstadoError
            v-if="error"
            :error="error"
            compacto
            @reintentar="cargar"
        />
        <div v-else-if="cargando && !detalle" class="space-y-2">
            <div
                v-for="n in 4"
                :key="n"
                class="h-6 animate-pulso rounded bg-muted"
            />
        </div>

        <template v-if="detalle">
            <section
                v-if="datosFuente.length || fuente"
                class="space-y-2"
                aria-labelledby="t-fuente"
            >
                <div class="flex items-center">
                    <h3 id="t-fuente" class="text-sm font-semibold">
                        Datos del origen
                    </h3>
                    <Link
                        v-if="fuente"
                        :href="fuente.href"
                        class="ml-auto inline-flex items-center gap-1 text-sm text-primary hover:underline"
                    >
                        {{ fuente.etiqueta
                        }}<ArrowUpRight class="size-3.5" aria-hidden="true" />
                    </Link>
                </div>
                <dl class="grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
                    <template v-for="[k, v] in datosFuente" :key="k">
                        <dt class="text-muted-foreground">
                            {{ humanizar(k) }}
                        </dt>
                        <dd class="text-right">
                            <Monto
                                v-if="
                                    esMonto(k) &&
                                    typeof v === 'string' &&
                                    /^-?\d+(\.\d+)?$/.test(v)
                                "
                                :valor="v"
                            />
                            <Fecha
                                v-else-if="esFecha(k, v)"
                                :valor="String(v)"
                                modo="fecha_hora"
                            />
                            <span v-else>{{ valorLegible(v) }}</span>
                        </dd>
                    </template>
                </dl>
            </section>

            <section
                v-if="
                    vigente &&
                    detalle.acciones.length &&
                    puede('revisiones.caso.resolver')
                "
                class="space-y-2"
                aria-labelledby="t-acciones"
            >
                <h3 id="t-acciones" class="text-sm font-semibold">Resolver</h3>
                <div class="flex flex-wrap gap-2">
                    <Button
                        v-for="a in detalle.acciones"
                        :key="a.clave"
                        size="sm"
                        :variant="
                            accionElegida?.clave === a.clave
                                ? 'default'
                                : 'outline'
                        "
                        @click="elegirAccion(a)"
                    >
                        {{ a.etiqueta }}
                    </Button>
                </div>
                <form
                    v-if="accionElegida"
                    class="animate-entrar space-y-3 rounded-lg border bg-card p-3"
                    @submit.prevent="confirmarAccion"
                >
                    <div
                        v-for="campo in accionElegida.campos"
                        :key="campo"
                        class="space-y-1.5"
                    >
                        <label :for="`ac-${campo}`" :class="CLASE_ETIQUETA">{{
                            humanizar(campo)
                        }}</label>
                        <textarea
                            v-if="esTextoLargo(campo)"
                            :id="`ac-${campo}`"
                            v-model="datos[campo]"
                            rows="3"
                            maxlength="1000"
                            :class="CLASE_AREA"
                            :aria-invalid="
                                Boolean(
                                    camposError[campo] ||
                                    camposError[`datos.${campo}`],
                                ) || undefined
                            "
                        />
                        <CampoMonto
                            v-else-if="esCampoMonto(campo)"
                            :id="`ac-${campo}`"
                            v-model="datos[campo]"
                            :invalido="
                                Boolean(
                                    camposError[campo] ||
                                    camposError[`datos.${campo}`],
                                )
                            "
                        />
                        <input
                            v-else
                            :id="`ac-${campo}`"
                            v-model="datos[campo]"
                            :class="CLASE_CAMPO"
                            :aria-invalid="
                                Boolean(
                                    camposError[campo] ||
                                    camposError[`datos.${campo}`],
                                ) || undefined
                            "
                        />
                        <p
                            v-if="
                                camposError[campo] ||
                                camposError[`datos.${campo}`]
                            "
                            class="text-xs text-negativo"
                        >
                            {{
                                camposError[campo] ||
                                camposError[`datos.${campo}`]
                            }}
                        </p>
                    </div>
                    <EstadoError
                        v-if="
                            resolver.error.value &&
                            !Object.keys(camposError).length
                        "
                        :error="resolver.error.value"
                        compacto
                    />
                    <div class="flex justify-end gap-2">
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            @click="accionElegida = null"
                            >Cancelar</Button
                        >
                        <Button
                            type="submit"
                            size="sm"
                            :disabled="resolver.procesando.value"
                        >
                            <Loader2
                                v-if="resolver.mostrarEspera.value"
                                class="size-4 animate-spin"
                                aria-hidden="true"
                            />
                            {{
                                resolver.procesando.value
                                    ? 'Procesando…'
                                    : accionElegida.etiqueta
                            }}
                        </Button>
                    </div>
                </form>
            </section>

            <section class="space-y-2" aria-labelledby="t-hist-caso">
                <h3 id="t-hist-caso" class="text-sm font-semibold">
                    Historial
                </h3>
                <ol class="relative space-y-3 border-l pl-4">
                    <li
                        v-for="(h, i) in [...detalle.historial].reverse()"
                        :key="i"
                        class="relative text-sm"
                    >
                        <span
                            class="absolute top-1.5 -left-[21px] size-2 rounded-full bg-primary/70 ring-2 ring-background"
                            aria-hidden="true"
                        />
                        <span class="font-medium">{{
                            EVENTOS[h.evento] ?? humanizar(h.evento)
                        }}</span>
                        <span class="ml-2 text-xs text-muted-foreground"
                            ><Fecha :valor="h.ocurrido_en" modo="fecha_hora"
                        /></span>
                        <p
                            v-if="typeof h.datos.motivo === 'string'"
                            class="text-muted-foreground"
                        >
                            {{ h.datos.motivo }}
                        </p>
                    </li>
                </ol>
            </section>
        </template>

        <template v-if="vigente" #acciones>
            <Button
                v-if="puede('revisiones.caso.descartar')"
                variant="ghost"
                class="mr-auto text-negativo"
                @click="descarte.abierto = true"
            >
                <Trash2 class="size-4" aria-hidden="true" />Descartar
            </Button>
            <Button
                v-if="
                    puede('revisiones.caso.tomar') && c.asignado_a_uuid !== yo
                "
                :disabled="tomando"
                @click="tomar"
            >
                <Loader2
                    v-if="tomando"
                    class="size-4 animate-spin"
                    aria-hidden="true"
                /><Hand v-else class="size-4" aria-hidden="true" />Tomar caso
            </Button>
        </template>
    </PanelDetalle>

    <DialogoConfirmar
        v-model:abierto="descarte.abierto"
        titulo="Descartar caso"
        texto-confirmar="Descartar"
        destructivo
        pedir-motivo
        :motivo-minimo="10"
        :procesando="descartar.procesando.value"
        :mostrar-espera="descartar.mostrarEspera.value"
        :error="descartar.error.value"
        @confirmar="confirmarDescarte"
    />
</template>
