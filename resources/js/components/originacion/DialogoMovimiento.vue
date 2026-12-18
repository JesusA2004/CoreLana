<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { ArrowRight, Loader2 } from '@lucide/vue';
import CampoMonto from '@/components/nucleo/CampoMonto.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { ErrorApi } from '@/lib/api';
import { originacionApi } from '@/lib/api/originacion';
import type {
    Comite,
    EstadoSolicitud,
    MotivoRechazo,
    Solicitud,
} from '@/lib/api/originacion';
import InsigniaSolicitud from './InsigniaSolicitud.vue';
import { CLASE_AREA, CLASE_CAMPO, CLASE_ETIQUETA } from './estilos';
import type { Movimiento } from './flujo';

/**
 * Ejecuta un movimiento de la solicitud (arrastre en el tablero, menú "Mover a…", ficha o mesa
 * de control). Pide solo los datos que exige el endpoint y marca en el campo lo que el
 * servidor rechace. Nunca decide si la transición procede: eso lo valida el backend.
 */
const props = defineProps<{
    abierto: boolean;
    solicitud: Pick<Solicitud, 'uuid' | 'folio' | 'estado'> & {
        solicitante?: { nombre: string };
    };
    movimiento: (Movimiento & { hacia: EstadoSolicitud }) | null;
}>();

const emit = defineEmits<{
    'update:abierto': [v: boolean];
    hecho: [s: Solicitud | null];
}>();

const f = reactive({
    texto: '',
    motivoRechazo: '',
    recomendacion: 'aprobar' as 'aprobar' | 'rechazar' | 'contraproponer',
    montoPropuesto: '',
    plazoPropuesto: '',
    comite: '',
});
const procesando = ref(false);
const error = ref<unknown>(null);
const motivos = ref<MotivoRechazo[]>([]);
const comites = ref<Comite[]>([]);
const cargandoCatalogo = ref(false);

const formulario = computed(() => props.movimiento?.formulario ?? 'ninguno');
const campos = computed(() =>
    error.value instanceof ErrorApi ? error.value.campos : {},
);

const minimo = computed(() => {
    switch (formulario.value) {
        case 'dictamen':
            return 10;
        case 'motivo':
        case 'rechazo':
        case 'devolucion':
            return 5;
        default:
            return 0;
    }
});

const etiquetaTexto = computed(() => {
    switch (formulario.value) {
        case 'devolucion':
            return 'Qué debe corregir el promotor';
        case 'dictamen':
            return 'Justificación';
        case 'rechazo':
            return 'Comentario';
        case 'motivo':
            return 'Motivo';
        default:
            return props.movimiento?.accion === 'aprobar'
                ? 'Comentario (opcional)'
                : 'Nota (opcional)';
    }
});

const faltante = computed<string | null>(() => {
    if (formulario.value === 'rechazo' && !f.motivoRechazo) {
        return 'Elige el motivo del rechazo.';
    }

    if (formulario.value === 'comite' && !f.comite) {
        return 'Elige el comité.';
    }

    if (minimo.value > 0 && f.texto.trim().length < minimo.value) {
        return `Escribe al menos ${minimo.value} caracteres.`;
    }

    if (
        formulario.value === 'dictamen' &&
        f.recomendacion === 'contraproponer' &&
        !f.montoPropuesto
    ) {
        return 'Indica el monto que propones.';
    }

    return null;
});

watch(
    () => props.abierto,
    async (abierto) => {
        if (!abierto) {
            return;
        }

        Object.assign(f, {
            texto: '',
            motivoRechazo: '',
            recomendacion: 'aprobar',
            montoPropuesto: '',
            plazoPropuesto: '',
            comite: '',
        });
        error.value = null;

        if (formulario.value === 'rechazo' && motivos.value.length === 0) {
            await cargar(
                async () =>
                    (motivos.value = (
                        await originacionApi.motivosRechazo()
                    ).data.filter((m) => m.activo)),
            );
        }

        if (formulario.value === 'comite' && comites.value.length === 0) {
            await cargar(
                async () =>
                    (comites.value = (
                        await originacionApi.comites()
                    ).data.filter((c) => c.activo)),
            );
        }
    },
);

async function cargar(fn: () => Promise<unknown>): Promise<void> {
    cargandoCatalogo.value = true;

    try {
        await fn();
    } catch (e) {
        error.value = e;
    } finally {
        cargandoCatalogo.value = false;
    }
}

async function confirmar(): Promise<void> {
    const m = props.movimiento;

    if (!m || procesando.value || faltante.value) {
        return;
    }

    procesando.value = true;
    error.value = null;
    const uuid = props.solicitud.uuid;
    const texto = f.texto.trim();

    try {
        let r: { data: unknown } | null = null;

        switch (m.formulario) {
            case 'rechazo':
                r = await originacionApi.rechazar(uuid, {
                    motivo_rechazo: f.motivoRechazo,
                    comentario: texto,
                });
                break;
            case 'devolucion':
                r = await originacionApi.devolver(uuid, texto);
                break;
            case 'motivo':
                r = await originacionApi.cancelar(uuid, texto);
                break;
            case 'dictamen':
                r = await originacionApi.dictaminar(uuid, {
                    recomendacion: f.recomendacion,
                    justificacion: texto,
                    monto_propuesto:
                        f.recomendacion === 'contraproponer'
                            ? f.montoPropuesto
                            : null,
                    plazo_propuesto:
                        f.recomendacion === 'contraproponer' && f.plazoPropuesto
                            ? Number(f.plazoPropuesto)
                            : null,
                });
                break;
            case 'comite': {
                const sesion = (await originacionApi.abrirSesion(f.comite))
                    .data;
                r = await originacionApi.enviarAComite(
                    uuid,
                    sesion.uuid,
                    texto || undefined,
                );
                break;
            }
            default:
                if (m.accion === 'aprobar') {
                    r = await originacionApi.aprobar(uuid, texto || undefined);
                } else if (m.accion === 'generar_contrato') {
                    r = await originacionApi.generarContrato(uuid);
                } else {
                    r = await originacionApi.transitar(
                        uuid,
                        m.accion,
                        texto ? { motivo: texto } : {},
                    );
                }
        }

        const dato = r?.data as Solicitud | undefined;
        emit(
            'hecho',
            dato && typeof dato === 'object' && 'estado' in dato ? dato : null,
        );
        emit('update:abierto', false);
    } catch (e) {
        error.value = e;
    } finally {
        procesando.value = false;
    }
}

function cerrar(v: boolean): void {
    if (!procesando.value) {
        emit('update:abierto', v);
    }
}
</script>

<template>
    <Dialog :open="abierto" @update:open="cerrar">
        <DialogContent
            class="max-w-lg shadow-e2"
            @keydown.ctrl.enter="confirmar"
            @keydown.meta.enter="confirmar"
        >
            <DialogHeader>
                <DialogTitle>{{ movimiento?.etiqueta }}</DialogTitle>
                <DialogDescription class="flex flex-wrap items-center gap-2">
                    <span class="clave">{{ solicitud.folio }}</span>
                    <span v-if="solicitud.solicitante"
                        >· {{ solicitud.solicitante.nombre }}</span
                    >
                </DialogDescription>
            </DialogHeader>

            <div v-if="movimiento" class="space-y-4">
                <div
                    class="flex items-center gap-2 rounded-md bg-muted/50 px-3 py-2"
                >
                    <InsigniaSolicitud :estado="solicitud.estado" />
                    <ArrowRight
                        class="size-4 text-muted-foreground"
                        aria-hidden="true"
                    />
                    <InsigniaSolicitud :estado="movimiento.hacia" />
                </div>

                <template v-if="formulario === 'rechazo'">
                    <div class="space-y-1.5">
                        <label for="mov-motivo" :class="CLASE_ETIQUETA"
                            >Motivo del rechazo</label
                        >
                        <select
                            id="mov-motivo"
                            v-model="f.motivoRechazo"
                            :class="CLASE_CAMPO"
                            :disabled="cargandoCatalogo"
                            :aria-invalid="
                                Boolean(campos.motivo_rechazo) || undefined
                            "
                        >
                            <option value="" disabled>
                                {{
                                    cargandoCatalogo
                                        ? 'Cargando…'
                                        : 'Elige un motivo'
                                }}
                            </option>
                            <option
                                v-for="m in motivos"
                                :key="m.uuid"
                                :value="m.uuid"
                            >
                                {{ m.nombre }}
                            </option>
                        </select>
                        <p
                            v-if="campos.motivo_rechazo"
                            class="text-xs text-negativo"
                        >
                            {{ campos.motivo_rechazo }}
                        </p>
                    </div>
                </template>

                <template v-if="formulario === 'dictamen'">
                    <fieldset class="space-y-1.5">
                        <legend :class="CLASE_ETIQUETA">Recomendación</legend>
                        <div class="grid grid-cols-3 gap-2">
                            <label
                                v-for="r in [
                                    { v: 'aprobar', t: 'Aprobar' },
                                    {
                                        v: 'contraproponer',
                                        t: 'Contraproponer',
                                    },
                                    { v: 'rechazar', t: 'Rechazar' },
                                ] as const"
                                :key="r.v"
                                :class="[
                                    'flex h-control cursor-pointer items-center justify-center rounded-md border text-sm transition-colors duration-(--dur-instant) has-focus-visible:ring-2 has-focus-visible:ring-ring/40',
                                    f.recomendacion === r.v
                                        ? 'border-primary bg-primary/10 font-medium text-primary'
                                        : 'hover:bg-muted',
                                ]"
                            >
                                <input
                                    v-model="f.recomendacion"
                                    type="radio"
                                    class="sr-only"
                                    :value="r.v"
                                />{{ r.t }}
                            </label>
                        </div>
                    </fieldset>
                    <div
                        v-if="f.recomendacion === 'contraproponer'"
                        class="grid grid-cols-2 gap-3"
                    >
                        <div class="space-y-1.5">
                            <label for="mov-monto" :class="CLASE_ETIQUETA"
                                >Monto propuesto</label
                            >
                            <CampoMonto
                                id="mov-monto"
                                v-model="f.montoPropuesto"
                                :invalido="Boolean(campos.monto_propuesto)"
                            />
                            <p
                                v-if="campos.monto_propuesto"
                                class="text-xs text-negativo"
                            >
                                {{ campos.monto_propuesto }}
                            </p>
                        </div>
                        <div class="space-y-1.5">
                            <label for="mov-plazo" :class="CLASE_ETIQUETA"
                                >Plazo propuesto</label
                            >
                            <input
                                id="mov-plazo"
                                v-model="f.plazoPropuesto"
                                type="number"
                                min="1"
                                inputmode="numeric"
                                :class="['cifra', CLASE_CAMPO]"
                            />
                        </div>
                    </div>
                </template>

                <template v-if="formulario === 'comite'">
                    <div class="space-y-1.5">
                        <label for="mov-comite" :class="CLASE_ETIQUETA"
                            >Comité</label
                        >
                        <select
                            id="mov-comite"
                            v-model="f.comite"
                            :class="CLASE_CAMPO"
                            :disabled="cargandoCatalogo"
                        >
                            <option value="" disabled>
                                {{
                                    cargandoCatalogo
                                        ? 'Cargando…'
                                        : 'Elige un comité'
                                }}
                            </option>
                            <option
                                v-for="c in comites"
                                :key="c.uuid"
                                :value="c.uuid"
                            >
                                {{ c.nombre }} · quórum {{ c.quorum }}
                            </option>
                        </select>
                        <p class="text-xs text-muted-foreground">
                            Se abre una sesión nueva del comité con esta
                            solicitud en la agenda.
                        </p>
                    </div>
                </template>

                <div
                    v-if="movimiento.accion !== 'generar_contrato'"
                    class="space-y-1.5"
                >
                    <label for="mov-texto" :class="CLASE_ETIQUETA">{{
                        etiquetaTexto
                    }}</label>
                    <textarea
                        id="mov-texto"
                        v-model="f.texto"
                        :rows="formulario === 'dictamen' ? 4 : 3"
                        maxlength="2000"
                        :class="CLASE_AREA"
                        :aria-invalid="
                            Boolean(
                                campos.comentario ||
                                campos.justificacion ||
                                campos.observaciones ||
                                campos.motivo,
                            ) || undefined
                        "
                    />
                    <p
                        v-if="
                            campos.comentario ||
                            campos.justificacion ||
                            campos.observaciones ||
                            campos.motivo
                        "
                        class="text-xs text-negativo"
                    >
                        {{
                            campos.comentario ||
                            campos.justificacion ||
                            campos.observaciones ||
                            campos.motivo
                        }}
                    </p>
                    <p
                        v-else-if="minimo > 0"
                        class="text-xs text-muted-foreground"
                    >
                        Mínimo {{ minimo }} caracteres. Queda en el historial de
                        la solicitud.
                    </p>
                </div>

                <EstadoError
                    v-if="error && !Object.keys(campos).length"
                    :error="error"
                    compacto
                />
            </div>

            <DialogFooter class="items-center gap-2">
                <p
                    v-if="faltante"
                    class="mr-auto text-xs text-muted-foreground"
                    aria-live="polite"
                >
                    {{ faltante }}
                </p>
                <Button
                    variant="outline"
                    :disabled="procesando"
                    @click="cerrar(false)"
                    >Cancelar</Button
                >
                <Button
                    :variant="
                        movimiento &&
                        ['rechazar', 'cancelar'].includes(movimiento.accion)
                            ? 'destructive'
                            : 'default'
                    "
                    :disabled="procesando || Boolean(faltante)"
                    class="min-w-36"
                    @click="confirmar"
                >
                    <Loader2
                        v-if="procesando"
                        class="size-4 animate-spin"
                        aria-hidden="true"
                    />
                    {{ procesando ? 'Procesando…' : movimiento?.etiqueta }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
