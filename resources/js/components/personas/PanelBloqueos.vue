<script setup lang="ts">
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import { Ban, Loader2, LockOpen, ShieldBan } from '@lucide/vue';
import DialogoConfirmar from '@/components/nucleo/DialogoConfirmar.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import PanelDetalle from '@/components/nucleo/PanelDetalle.vue';
import PermisoGate from '@/components/nucleo/PermisoGate.vue';
import Campo from '@/components/seguridad/Campo.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { ErrorApi, mensajeDeError } from '@/lib/api';
import {
    bloqueoVigente,
    OPERACIONES_BLOQUEO,
    personasApi,
    TIPOS_BLOQUEO,
} from '@/lib/api/personas';
import type {
    Bloqueo,
    OperacionBloqueo,
    TipoBloqueo,
} from '@/lib/api/personas';
import { hoyIso } from '@/lib/formato';

/**
 * Bloqueos de una persona: vigentes primero, alta con tipo, motivo, operaciones y vigencia,
 * y levantamiento con motivo (auditado en el backend).
 */
const props = defineProps<{
    persona: string;
    bloqueos: Bloqueo[];
    cargando?: boolean;
    error?: unknown;
}>();
const emit = defineEmits<{ cambio: []; reintentar: [] }>();

const ordenados = computed(() =>
    [...props.bloqueos].sort(
        (a, b) =>
            Number(bloqueoVigente(b)) - Number(bloqueoVigente(a)) ||
            b.vigente_desde.localeCompare(a.vigente_desde),
    ),
);

// Alta
const nuevo = ref(false);
const tipo = ref<TipoBloqueo>('impago');
const motivo = ref('');
const hasta = ref('');
const operaciones = ref<OperacionBloqueo[]>([]);
const errores = ref<Record<string, string>>({});
const errorAlta = ref<unknown>(null);
const guardando = ref(false);

function abrirAlta(): void {
    tipo.value = 'impago';
    motivo.value = '';
    hasta.value = '';
    operaciones.value = [];
    errores.value = {};
    errorAlta.value = null;
    nuevo.value = true;
}

function alternarOperacion(o: OperacionBloqueo, marcado: boolean): void {
    operaciones.value = marcado
        ? [...operaciones.value, o]
        : operaciones.value.filter((x) => x !== o);
}

async function bloquear(): Promise<void> {
    errores.value = {};

    if (motivo.value.trim().length < 5) {
        errores.value.motivo =
            'Escribe el motivo del bloqueo (mínimo 5 caracteres).';
    }

    if (hasta.value && hasta.value <= hoyIso()) {
        errores.value.vigente_hasta =
            'La fecha de término debe ser posterior a hoy.';
    }

    if (Object.keys(errores.value).length || guardando.value) {
        return;
    }

    guardando.value = true;
    errorAlta.value = null;

    try {
        await personasApi.bloquear(props.persona, {
            tipo: tipo.value,
            motivo: motivo.value.trim(),
            vigente_hasta: hasta.value ? `${hasta.value}T23:59:59` : null,
            operaciones: operaciones.value.length ? operaciones.value : null,
        });
        toast.success('Persona bloqueada');
        nuevo.value = false;
        emit('cambio');
    } catch (e) {
        if (e instanceof ErrorApi && Object.keys(e.campos).length) {
            errores.value = e.campos;
        } else {
            errorAlta.value = e;
        }
    } finally {
        guardando.value = false;
    }
}

// Levantamiento
const levantando = ref<Bloqueo | null>(null);
const procesandoLevantar = ref(false);
const errorLevantar = ref<unknown>(null);

async function levantar(motivoLevantar: string): Promise<void> {
    if (!levantando.value) {
        return;
    }

    procesandoLevantar.value = true;
    errorLevantar.value = null;

    try {
        await personasApi.levantarBloqueo(
            levantando.value.uuid,
            motivoLevantar,
        );
        toast.success('Bloqueo levantado');
        levantando.value = null;
        emit('cambio');
    } catch (e) {
        errorLevantar.value = e;
        toast.error(mensajeDeError(e));
    } finally {
        procesandoLevantar.value = false;
    }
}

function etiquetaOperaciones(b: Bloqueo): string {
    return b.operaciones?.length
        ? b.operaciones.map((o) => OPERACIONES_BLOQUEO[o] ?? o).join(' · ')
        : 'Todas las operaciones';
}
</script>

<template>
    <section class="space-y-3" aria-labelledby="t-bloqueos">
        <header class="flex items-center justify-between gap-2">
            <h2 id="t-bloqueos" class="text-subtitulo">Bloqueos</h2>
            <PermisoGate permiso="personas.bloqueo.crear">
                <Button size="sm" variant="outline" @click="abrirAlta">
                    <ShieldBan class="size-4" aria-hidden="true" />
                    Bloquear
                </Button>
            </PermisoGate>
        </header>

        <EstadoError
            v-if="error"
            :error="error"
            compacto
            @reintentar="emit('reintentar')"
        />
        <div v-else-if="cargando && !bloqueos.length" class="space-y-2">
            <div
                v-for="n in 2"
                :key="n"
                class="h-20 animate-pulso rounded-lg bg-muted"
            />
        </div>
        <EstadoVacio
            v-else-if="!bloqueos.length"
            titulo="Sin bloqueos"
            :icono="LockOpen"
        />
        <TransitionGroup v-else tag="ul" name="lista" class="space-y-2">
            <li
                v-for="b in ordenados"
                :key="b.uuid"
                :class="[
                    'relative overflow-hidden rounded-lg border p-4',
                    bloqueoVigente(b)
                        ? 'border-negativo/40 bg-negativo-tenue/40'
                        : 'bg-card opacity-80',
                ]"
            >
                <span
                    v-if="bloqueoVigente(b)"
                    class="absolute inset-y-0 left-0 w-1 bg-negativo"
                    aria-hidden="true"
                />
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0 space-y-1">
                        <p
                            class="flex flex-wrap items-center gap-2 font-medium"
                        >
                            <Ban
                                v-if="bloqueoVigente(b)"
                                class="size-4 text-negativo"
                                aria-hidden="true"
                            />
                            {{ TIPOS_BLOQUEO[b.tipo] ?? b.tipo }}
                            <InsigniaEstado
                                :estado="
                                    bloqueoVigente(b) ? 'vigente' : 'levantado'
                                "
                                :rol="bloqueoVigente(b) ? 'negativo' : 'neutro'"
                                :etiqueta="
                                    bloqueoVigente(b)
                                        ? 'Vigente'
                                        : b.levantado_en
                                          ? 'Levantado'
                                          : 'Fuera de vigencia'
                                "
                            />
                        </p>
                        <p class="text-sm">{{ b.motivo }}</p>
                        <p class="text-xs text-muted-foreground">
                            {{ etiquetaOperaciones(b) }} · desde
                            <Fecha :valor="b.vigente_desde" />
                            <template v-if="b.vigente_hasta">
                                hasta <Fecha :valor="b.vigente_hasta"
                            /></template>
                            <template v-else> sin fecha de término</template>
                        </p>
                        <p
                            v-if="b.levantado_en"
                            class="text-xs text-muted-foreground"
                        >
                            Levantado
                            <Fecha :valor="b.levantado_en" modo="fecha_hora" />:
                            {{ b.motivo_levantamiento }}
                        </p>
                    </div>
                    <PermisoGate
                        v-if="bloqueoVigente(b)"
                        permiso="personas.bloqueo.levantar"
                    >
                        <Button
                            size="sm"
                            variant="ghost"
                            @click="levantando = b"
                        >
                            <LockOpen class="size-4" aria-hidden="true" />
                            Levantar
                        </Button>
                    </PermisoGate>
                </div>
            </li>
        </TransitionGroup>

        <PanelDetalle
            v-model:abierto="nuevo"
            titulo="Bloquear persona"
            ancho="md"
        >
            <form
                id="form-bloqueo"
                class="space-y-4"
                novalidate
                @submit.prevent="bloquear"
            >
                <Campo
                    id="b-tipo"
                    etiqueta="Tipo de bloqueo"
                    :error="errores.tipo"
                >
                    <select
                        id="b-tipo"
                        v-model="tipo"
                        class="h-9 w-full rounded-md border border-input bg-card px-2 text-sm"
                    >
                        <option
                            v-for="(etiqueta, clave) in TIPOS_BLOQUEO"
                            :key="clave"
                            :value="clave"
                        >
                            {{ etiqueta }}
                        </option>
                    </select>
                </Campo>
                <Campo id="b-motivo" etiqueta="Motivo" :error="errores.motivo">
                    <textarea
                        id="b-motivo"
                        v-model="motivo"
                        rows="3"
                        maxlength="500"
                        class="w-full rounded-md border border-input bg-card px-3 py-2 text-sm"
                        :aria-invalid="!!errores.motivo"
                    />
                </Campo>
                <fieldset class="space-y-2">
                    <legend class="text-sm font-medium">
                        Operaciones que impide
                    </legend>
                    <label
                        v-for="(etiqueta, clave) in OPERACIONES_BLOQUEO"
                        :key="clave"
                        class="flex items-center gap-2 text-sm"
                    >
                        <Checkbox
                            :model-value="operaciones.includes(clave)"
                            @update:model-value="
                                (v) => alternarOperacion(clave, v === true)
                            "
                        />
                        {{ etiqueta }}
                    </label>
                    <p class="text-xs text-muted-foreground">
                        Sin marcar: impide todas.
                    </p>
                </fieldset>
                <Campo
                    id="b-hasta"
                    etiqueta="Vigente hasta"
                    opcional
                    :error="errores.vigente_hasta"
                >
                    <Input
                        id="b-hasta"
                        v-model="hasta"
                        type="date"
                        :min="hoyIso()"
                    />
                </Campo>
                <EstadoError v-if="errorAlta" :error="errorAlta" compacto />
            </form>
            <template #acciones>
                <Button
                    variant="outline"
                    :disabled="guardando"
                    @click="nuevo = false"
                    >Cancelar</Button
                >
                <Button
                    type="submit"
                    form="form-bloqueo"
                    variant="destructive"
                    class="min-w-32"
                    :disabled="guardando"
                >
                    <Loader2
                        v-if="guardando"
                        class="size-4 animate-spin"
                        aria-hidden="true"
                    />
                    {{ guardando ? 'Guardando…' : 'Bloquear' }}
                </Button>
            </template>
        </PanelDetalle>

        <DialogoConfirmar
            :abierto="levantando !== null"
            titulo="Levantar bloqueo"
            texto-confirmar="Levantar"
            pedir-motivo
            :motivo-minimo="10"
            :procesando="procesandoLevantar"
            :error="errorLevantar"
            @update:abierto="(v) => !v && (levantando = null)"
            @confirmar="levantar"
        >
            <p v-if="levantando" class="text-sm">
                {{ TIPOS_BLOQUEO[levantando.tipo] }} · {{ levantando.motivo }}
            </p>
        </DialogoConfirmar>
    </section>
</template>
