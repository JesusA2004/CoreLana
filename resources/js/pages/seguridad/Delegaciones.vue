<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import { ArrowRight, CalendarClock, Loader2, Plus, XCircle } from '@lucide/vue';
import DialogoConfirmar from '@/components/nucleo/DialogoConfirmar.vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import PanelDetalle from '@/components/nucleo/PanelDetalle.vue';
import PermisoGate from '@/components/nucleo/PermisoGate.vue';
import Campo from '@/components/seguridad/Campo.vue';
import { PESTANAS_SEGURIDAD } from '@/components/seguridad/pestanas';
import PestanasModulo from '@/components/seguridad/PestanasModulo.vue';
import SelectorPermisos from '@/components/seguridad/SelectorPermisos.vue';
import SelectorUsuario from '@/components/seguridad/SelectorUsuario.vue';
import { useUsuariosConocidos } from '@/components/seguridad/usuariosConocidos';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { ErrorApi } from '@/lib/api';
import { seguridadApi } from '@/lib/api/seguridad';
import type { Delegacion } from '@/lib/api/seguridad';
import { hoyIso, iniciales } from '@/lib/formato';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Administración', href: '/seguridad/usuarios' },
            { title: 'Delegaciones', href: '/seguridad/delegaciones' },
        ],
    },
});

const { puede } = usePermisos();
const conocidos = useUsuariosConocidos();
const soloVigentes = ref(true);
const lista = useConsulta((s) =>
    seguridadApi.delegaciones(soloVigentes.value, s).then((r) => r.data),
);
watch(soloVigentes, () => void lista.recargar());

const catalogo = useConsulta(
    (s) => seguridadApi.permisos(s).then((r) => r.data),
    { inmediata: puede('seguridad.permiso.ver') },
);

function vigente(d: Delegacion): boolean {
    return !d.revocada_en && new Date(d.vigente_hasta).getTime() > Date.now();
}

// ── Nueva ─────────────────────────────────────────────────────────────────
const nueva = ref(false);
const f = ref({
    delegado: '',
    permisos: [] as string[],
    desde: '',
    hasta: '',
    motivo: '',
});
const errores = ref<Record<string, string>>({});
const errorNueva = ref<unknown>(null);
const guardando = ref(false);

function abrirNueva(): void {
    f.value = { delegado: '', permisos: [], desde: '', hasta: '', motivo: '' };
    errores.value = {};
    errorNueva.value = null;
    nueva.value = true;
}

async function crear(): Promise<void> {
    errores.value = {};

    if (!f.value.delegado) {
        errores.value.delegado = 'Elige a quién delegas.';
    }

    if (!f.value.permisos.length) {
        errores.value.permisos = 'Elige al menos un permiso.';
    }

    if (!f.value.hasta) {
        errores.value.vigente_hasta = 'Falta la fecha de término.';
    } else if (f.value.hasta < hoyIso()) {
        errores.value.vigente_hasta =
            'La fecha de término no puede ser pasada.';
    }

    if (f.value.motivo.trim().length < 3) {
        errores.value.motivo = 'Escribe el motivo (mínimo 3 caracteres).';
    }

    if (Object.keys(errores.value).length || guardando.value) {
        return;
    }

    guardando.value = true;
    errorNueva.value = null;

    try {
        await seguridadApi.crearDelegacion({
            delegado: f.value.delegado,
            permisos: f.value.permisos,
            vigente_desde: f.value.desde || null,
            vigente_hasta: `${f.value.hasta}T23:59:59`,
            motivo: f.value.motivo.trim(),
        });
        toast.success('Delegación creada');
        nueva.value = false;
        await lista.recargar();
    } catch (e) {
        if (e instanceof ErrorApi && Object.keys(e.campos).length) {
            errores.value = e.campos;
        } else {
            errorNueva.value = e;
        }
    } finally {
        guardando.value = false;
    }
}

// ── Revocar ───────────────────────────────────────────────────────────────
const revocar = ref<Delegacion | null>(null);
const procesando = ref(false);
const errorRevocar = ref<unknown>(null);

async function confirmarRevocar(): Promise<void> {
    if (!revocar.value) {
        return;
    }

    procesando.value = true;
    errorRevocar.value = null;

    try {
        await seguridadApi.revocarDelegacion(revocar.value.uuid);
        toast.success('Delegación revocada');
        revocar.value = null;
        await lista.recargar();
    } catch (e) {
        errorRevocar.value = e;
    } finally {
        procesando.value = false;
    }
}
</script>

<template>
    <Head title="Delegaciones" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <PestanasModulo
            id="seguridad"
            etiqueta="Administración"
            :pestanas="PESTANAS_SEGURIDAD"
        />

        <EncabezadoPagina titulo="Delegaciones">
            <template #acciones>
                <label class="flex h-9 items-center gap-2 text-sm">
                    <input
                        v-model="soloVigentes"
                        type="checkbox"
                        class="size-4 accent-(--primary)"
                    />
                    Solo vigentes
                </label>
                <PermisoGate permiso="seguridad.delegacion.crear">
                    <Button @click="abrirNueva">
                        <Plus class="size-4" aria-hidden="true" />
                        Delegar permisos
                    </Button>
                </PermisoGate>
            </template>
        </EncabezadoPagina>

        <EstadoError
            v-if="lista.error.value"
            :error="lista.error.value"
            @reintentar="lista.recargar"
        />
        <div
            v-else-if="lista.cargando.value && !lista.datos.value"
            class="space-y-3"
        >
            <div
                v-for="n in 3"
                :key="n"
                class="h-24 animate-pulso rounded-xl bg-muted"
            />
        </div>
        <EstadoVacio
            v-else-if="!lista.datos.value?.length"
            titulo="Sin delegaciones"
            :icono="CalendarClock"
        />
        <TransitionGroup v-else tag="ul" name="lista" class="space-y-3">
            <li
                v-for="d in lista.datos.value"
                :key="d.uuid"
                :class="[
                    'rounded-xl border bg-card p-4 transition-opacity',
                    !vigente(d) && 'opacity-70',
                ]"
            >
                <div class="flex flex-wrap items-center gap-3">
                    <span class="flex items-center gap-2">
                        <span
                            class="flex size-8 items-center justify-center rounded-full bg-muted text-xs font-semibold"
                            >{{
                                iniciales(conocidos.nombre(d.delegante_uuid))
                            }}</span
                        >
                        <span class="text-sm font-medium">{{
                            conocidos.nombre(d.delegante_uuid)
                        }}</span>
                    </span>
                    <ArrowRight
                        class="size-4 text-primary"
                        aria-hidden="true"
                    />
                    <span class="flex items-center gap-2">
                        <span
                            class="flex size-8 items-center justify-center rounded-full bg-primary text-xs font-semibold text-primary-foreground"
                        >
                            {{ iniciales(conocidos.nombre(d.delegado_uuid)) }}
                        </span>
                        <span class="text-sm font-medium">{{
                            conocidos.nombre(d.delegado_uuid)
                        }}</span>
                    </span>
                    <span class="ml-auto flex items-center gap-2">
                        <InsigniaEstado
                            :estado="vigente(d) ? 'vigente' : 'revocada'"
                            :rol="vigente(d) ? 'positivo' : 'neutro'"
                            :etiqueta="
                                vigente(d)
                                    ? 'Vigente'
                                    : d.revocada_en
                                      ? 'Revocada'
                                      : 'Vencida'
                            "
                        />
                        <PermisoGate
                            v-if="vigente(d)"
                            permiso="seguridad.delegacion.revocar"
                        >
                            <Button
                                variant="ghost"
                                size="icon-sm"
                                class="text-negativo hover:text-negativo"
                                aria-label="Revocar delegación"
                                @click="((errorRevocar = null), (revocar = d))"
                            >
                                <XCircle class="size-4" aria-hidden="true" />
                            </Button>
                        </PermisoGate>
                    </span>
                </div>
                <p class="mt-2 text-sm">{{ d.motivo }}</p>
                <p class="mt-1 text-xs text-muted-foreground">
                    <Fecha :valor="d.vigente_desde" /> →
                    <Fecha :valor="d.vigente_hasta" />
                </p>
                <ul class="mt-2 flex flex-wrap gap-1">
                    <li
                        v-for="p in d.permisos"
                        :key="p"
                        class="rounded bg-muted px-1.5 py-0.5 clave text-[11px] text-muted-foreground"
                    >
                        {{ p }}
                    </li>
                </ul>
            </li>
        </TransitionGroup>

        <PanelDetalle
            v-model:abierto="nueva"
            titulo="Delegar permisos"
            ancho="md"
        >
            <form
                id="form-delegacion"
                class="space-y-4"
                novalidate
                @submit.prevent="crear"
            >
                <Campo
                    id="d-delegado"
                    etiqueta="Delegar a"
                    :error="errores.delegado"
                >
                    <SelectorUsuario
                        id="d-delegado"
                        v-model="f.delegado"
                        :invalido="!!errores.delegado"
                    />
                </Campo>
                <Campo
                    id="d-permisos"
                    etiqueta="Permisos"
                    :error="errores.permisos"
                >
                    <SelectorPermisos
                        id="d-permisos"
                        v-model="f.permisos"
                        :permisos="catalogo.datos.value ?? []"
                        :invalido="!!errores.permisos"
                    />
                </Campo>
                <div class="grid grid-cols-2 gap-3">
                    <Campo
                        id="d-desde"
                        etiqueta="Desde"
                        opcional
                        :error="errores.vigente_desde"
                    >
                        <Input
                            id="d-desde"
                            v-model="f.desde"
                            type="date"
                            :min="hoyIso()"
                        />
                    </Campo>
                    <Campo
                        id="d-hasta"
                        etiqueta="Hasta"
                        :error="errores.vigente_hasta"
                    >
                        <Input
                            id="d-hasta"
                            v-model="f.hasta"
                            type="date"
                            :min="hoyIso()"
                            :aria-invalid="!!errores.vigente_hasta"
                        />
                    </Campo>
                </div>
                <Campo id="d-motivo" etiqueta="Motivo" :error="errores.motivo">
                    <Input
                        id="d-motivo"
                        v-model="f.motivo"
                        maxlength="300"
                        :aria-invalid="!!errores.motivo"
                    />
                </Campo>
                <EstadoError v-if="errorNueva" :error="errorNueva" compacto />
            </form>
            <template #acciones>
                <Button
                    variant="outline"
                    :disabled="guardando"
                    @click="nueva = false"
                    >Cancelar</Button
                >
                <Button
                    type="submit"
                    form="form-delegacion"
                    class="min-w-28"
                    :disabled="guardando"
                >
                    <Loader2
                        v-if="guardando"
                        class="size-4 animate-spin"
                        aria-hidden="true"
                    />
                    {{ guardando ? 'Guardando…' : 'Delegar' }}
                </Button>
            </template>
        </PanelDetalle>

        <DialogoConfirmar
            :abierto="revocar !== null"
            titulo="Revocar delegación"
            texto-confirmar="Revocar"
            destructivo
            :procesando="procesando"
            :error="errorRevocar"
            @update:abierto="(v) => !v && (revocar = null)"
            @confirmar="confirmarRevocar"
        >
            <p v-if="revocar" class="text-sm">
                {{ conocidos.nombre(revocar.delegante_uuid) }} →
                {{ conocidos.nombre(revocar.delegado_uuid) }}
            </p>
        </DialogoConfirmar>
    </div>
</template>
