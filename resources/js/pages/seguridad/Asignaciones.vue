<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import { CalendarClock, Loader2, Network, Plus, XCircle } from '@lucide/vue';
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
import SelectorUsuario from '@/components/seguridad/SelectorUsuario.vue';
import {
    cargandoUnidades,
    cargarUnidades,
    nombreUnidad,
    unidadesDe,
} from '@/components/seguridad/unidades';
import { useUsuariosConocidos } from '@/components/seguridad/usuariosConocidos';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { useTablaCursor } from '@/composables/useTablaCursor';
import { ErrorApi } from '@/lib/api';
import { etiquetaRol, NIVELES, seguridadApi } from '@/lib/api/seguridad';
import type { Asignacion, NivelAmbito } from '@/lib/api/seguridad';
import { hoyIso } from '@/lib/formato';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Administración', href: '/seguridad/usuarios' },
            { title: 'Ámbitos', href: '/seguridad/asignaciones' },
        ],
    },
});

const { puede } = usePermisos();
const conocidos = useUsuariosConocidos();
const usuario = ref('');
const soloVigentes = ref(true);

const lista = useTablaCursor<Asignacion>(
    ({ cursor, limite, senal }) =>
        seguridadApi.asignaciones(
            {
                usuario: usuario.value || undefined,
                solo_vigentes: soloVigentes.value,
                cursor: cursor ?? undefined,
                por_pagina: limite,
            },
            senal,
        ),
    { limite: 25 },
);

watch([usuario, soloVigentes], () => void lista.recargar());

const roles = useConsulta((s) => seguridadApi.roles(s).then((r) => r.data), {
    inmediata: puede('seguridad.rol.ver'),
});

function vigente(a: Asignacion): boolean {
    return (
        a.activa &&
        (!a.vigente_hasta || new Date(a.vigente_hasta).getTime() > Date.now())
    );
}

// ── Nueva asignación ──────────────────────────────────────────────────────
const nueva = ref(false);
const f = ref({
    usuario: '',
    nivel: 'sucursal' as NivelAmbito,
    unidad: '',
    rol: '',
    desde: '',
    hasta: '',
});
const errores = ref<Record<string, string>>({});
const errorNueva = ref<unknown>(null);
const guardando = ref(false);

function abrirNueva(): void {
    f.value = {
        usuario: usuario.value,
        nivel: 'sucursal',
        unidad: '',
        rol: '',
        desde: '',
        hasta: '',
    };
    errores.value = {};
    errorNueva.value = null;
    nueva.value = true;
    void cargarUnidades('sucursal');
}

watch(
    () => f.value.nivel,
    (n) => {
        f.value.unidad = '';

        if (n !== 'empresa') {
            void cargarUnidades(n);
        }
    },
);

const unidades = computed(() =>
    f.value.nivel === 'empresa' ? [] : unidadesDe(f.value.nivel),
);

async function crear(): Promise<void> {
    errores.value = {};

    if (!f.value.usuario) {
        errores.value.usuario = 'Elige al usuario.';
    }

    if (f.value.nivel !== 'empresa' && !f.value.unidad) {
        errores.value.unidad = `Elige la ${NIVELES[f.value.nivel].toLowerCase()}.`;
    }

    if (f.value.hasta && f.value.hasta <= hoyIso()) {
        errores.value.vigente_hasta =
            'La fecha de término debe ser posterior a hoy.';
    }

    if (f.value.desde && f.value.hasta && f.value.hasta <= f.value.desde) {
        errores.value.vigente_hasta =
            'La fecha de término debe ser posterior a la de inicio.';
    }

    if (Object.keys(errores.value).length || guardando.value) {
        return;
    }

    guardando.value = true;
    errorNueva.value = null;

    try {
        await seguridadApi.crearAsignacion({
            usuario: f.value.usuario,
            nivel: f.value.nivel,
            unidad: f.value.nivel === 'empresa' ? null : f.value.unidad,
            rol: f.value.rol || null,
            vigente_desde: f.value.desde || null,
            vigente_hasta: f.value.hasta ? `${f.value.hasta}T23:59:59` : null,
        });
        toast.success('Ámbito asignado');
        nueva.value = false;
        await Promise.all([lista.recargar(), conocidos.recargar()]);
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

// ── Vigencia / revocación ─────────────────────────────────────────────────
const vigencia = ref<Asignacion | null>(null);
const nuevaFecha = ref('');
const revocar = ref<Asignacion | null>(null);
const procesando = ref(false);
const errorAccion = ref<unknown>(null);

function abrirVigencia(a: Asignacion): void {
    vigencia.value = a;
    nuevaFecha.value = a.vigente_hasta ? a.vigente_hasta.slice(0, 10) : '';
    errorAccion.value = null;
}

async function guardarVigencia(): Promise<void> {
    if (!vigencia.value) {
        return;
    }

    if (nuevaFecha.value && nuevaFecha.value <= hoyIso()) {
        errorAccion.value = new ErrorApi({
            estado: 422,
            codigo: 'validacion',
            mensaje: 'La fecha de término debe ser posterior a hoy.',
        });

        return;
    }

    procesando.value = true;
    errorAccion.value = null;

    try {
        await seguridadApi.editarAsignacion(
            vigencia.value.uuid,
            nuevaFecha.value ? `${nuevaFecha.value}T23:59:59` : null,
        );
        toast.success('Vigencia actualizada');
        vigencia.value = null;
        await lista.recargar();
    } catch (e) {
        errorAccion.value = e;
    } finally {
        procesando.value = false;
    }
}

async function confirmarRevocar(): Promise<void> {
    if (!revocar.value) {
        return;
    }

    procesando.value = true;
    errorAccion.value = null;

    try {
        await seguridadApi.revocarAsignacion(revocar.value.uuid);
        toast.success('Ámbito revocado');
        revocar.value = null;
        await Promise.all([lista.recargar(), conocidos.recargar()]);
    } catch (e) {
        errorAccion.value = e;
    } finally {
        procesando.value = false;
    }
}

const NIVELES_LISTA = Object.entries(NIVELES) as [NivelAmbito, string][];
</script>

<template>
    <Head title="Ámbitos" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <PestanasModulo
            id="seguridad"
            etiqueta="Administración"
            :pestanas="PESTANAS_SEGURIDAD"
        />

        <EncabezadoPagina titulo="Ámbitos">
            <template #acciones>
                <PermisoGate permiso="seguridad.asignacion.crear">
                    <Button @click="abrirNueva">
                        <Plus class="size-4" aria-hidden="true" />
                        Asignar ámbito
                    </Button>
                </PermisoGate>
            </template>
        </EncabezadoPagina>

        <div
            class="flex flex-wrap items-end gap-3 rounded-xl border bg-card p-3"
        >
            <div class="w-full max-w-xs space-y-1">
                <label for="f-usuario" class="text-meta text-muted-foreground"
                    >Usuario</label
                >
                <SelectorUsuario id="f-usuario" v-model="usuario" />
            </div>
            <label class="flex h-9 items-center gap-2 text-sm">
                <input
                    v-model="soloVigentes"
                    type="checkbox"
                    class="size-4 accent-(--primary)"
                />
                Solo vigentes
            </label>
        </div>

        <EstadoError
            v-if="lista.error.value"
            :error="lista.error.value"
            @reintentar="lista.recargar"
        />
        <div
            v-else-if="lista.cargando.value && !lista.filas.value.length"
            class="space-y-2"
        >
            <div
                v-for="n in 5"
                :key="n"
                class="h-16 animate-pulso rounded-lg bg-muted"
            />
        </div>
        <EstadoVacio
            v-else-if="!lista.filas.value.length"
            titulo="Sin ámbitos"
            :icono="Network"
        />
        <TransitionGroup v-else tag="ul" name="lista" class="space-y-2">
            <li
                v-for="a in lista.filas.value"
                :key="a.uuid"
                :class="[
                    'flex flex-wrap items-center gap-3 rounded-lg border bg-card p-3 transition-opacity',
                    !vigente(a) && 'opacity-70',
                ]"
            >
                <span
                    class="flex size-9 shrink-0 items-center justify-center rounded-md bg-primary/10 text-primary"
                >
                    <Network class="size-4" aria-hidden="true" />
                </span>
                <div class="min-w-0 flex-1">
                    <p class="truncate font-medium">{{ a.usuario.nombre }}</p>
                    <p class="truncate text-sm text-muted-foreground">
                        {{ NIVELES[a.nivel]
                        }}<template v-if="a.nivel !== 'empresa'"
                            >: {{ nombreUnidad(a) }}</template
                        >
                        <template v-if="a.rol">
                            · {{ etiquetaRol(a.rol) }}</template
                        >
                    </p>
                </div>
                <p class="text-xs text-muted-foreground">
                    Desde <Fecha :valor="a.vigente_desde" />
                    <template v-if="a.vigente_hasta">
                        · hasta <Fecha :valor="a.vigente_hasta"
                    /></template>
                </p>
                <InsigniaEstado
                    :estado="vigente(a) ? 'vigente' : 'revocada'"
                    :rol="vigente(a) ? 'positivo' : 'neutro'"
                    :etiqueta="
                        vigente(a)
                            ? 'Vigente'
                            : a.revocada_en
                              ? 'Revocada'
                              : 'Vencida'
                    "
                />
                <span v-if="a.activa" class="flex gap-1">
                    <PermisoGate permiso="seguridad.asignacion.editar">
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            aria-label="Cambiar vigencia"
                            @click="abrirVigencia(a)"
                        >
                            <CalendarClock class="size-4" aria-hidden="true" />
                        </Button>
                    </PermisoGate>
                    <PermisoGate permiso="seguridad.asignacion.revocar">
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            class="text-negativo hover:text-negativo"
                            aria-label="Revocar ámbito"
                            @click="((errorAccion = null), (revocar = a))"
                        >
                            <XCircle class="size-4" aria-hidden="true" />
                        </Button>
                    </PermisoGate>
                </span>
            </li>
        </TransitionGroup>
        <div
            v-if="lista.hayAnterior.value || lista.haySiguiente.value"
            class="flex justify-end gap-2"
        >
            <Button
                variant="outline"
                size="sm"
                :disabled="!lista.hayAnterior.value"
                @click="lista.anterior"
                >Anterior</Button
            >
            <Button
                variant="outline"
                size="sm"
                :disabled="!lista.haySiguiente.value"
                @click="lista.siguiente"
                >Siguiente</Button
            >
        </div>

        <PanelDetalle
            v-model:abierto="nueva"
            titulo="Asignar ámbito"
            ancho="md"
        >
            <form
                id="form-asignacion"
                class="space-y-4"
                novalidate
                @submit.prevent="crear"
            >
                <Campo
                    id="a-usuario"
                    etiqueta="Usuario"
                    :error="errores.usuario"
                >
                    <SelectorUsuario
                        id="a-usuario"
                        v-model="f.usuario"
                        :invalido="!!errores.usuario"
                    />
                </Campo>
                <Campo id="a-nivel" etiqueta="Nivel" :error="errores.nivel">
                    <div
                        class="grid grid-cols-3 gap-1.5"
                        role="radiogroup"
                        aria-label="Nivel del ámbito"
                    >
                        <button
                            v-for="[clave, etiqueta] in NIVELES_LISTA"
                            :key="clave"
                            type="button"
                            role="radio"
                            :aria-checked="f.nivel === clave"
                            :class="[
                                'rounded-md border px-2 py-1.5 text-xs transition-colors duration-(--dur-instant)',
                                f.nivel === clave
                                    ? 'border-primary bg-primary/10 font-medium'
                                    : 'text-muted-foreground hover:bg-muted',
                            ]"
                            @click="f.nivel = clave"
                        >
                            {{ etiqueta }}
                        </button>
                    </div>
                </Campo>
                <Transition name="desvanecer">
                    <Campo
                        v-if="f.nivel !== 'empresa'"
                        id="a-unidad"
                        :etiqueta="NIVELES[f.nivel]"
                        :error="errores.unidad"
                    >
                        <select
                            id="a-unidad"
                            v-model="f.unidad"
                            class="h-9 w-full rounded-md border border-input bg-card px-2 text-sm"
                            :aria-invalid="!!errores.unidad"
                        >
                            <option value="" disabled>
                                {{
                                    cargandoUnidades(f.nivel)
                                        ? 'Cargando…'
                                        : 'Elige una opción'
                                }}
                            </option>
                            <option
                                v-for="u in unidades"
                                :key="u.uuid"
                                :value="u.uuid"
                            >
                                {{ u.nombre }}
                            </option>
                        </select>
                    </Campo>
                </Transition>
                <Campo
                    id="a-rol"
                    etiqueta="Rol en este ámbito"
                    opcional
                    :error="errores.rol"
                >
                    <select
                        id="a-rol"
                        v-model="f.rol"
                        class="h-9 w-full rounded-md border border-input bg-card px-2 text-sm"
                    >
                        <option value="">Sin rol específico</option>
                        <option
                            v-for="r in roles.datos.value ?? []"
                            :key="r.nombre"
                            :value="r.nombre"
                        >
                            {{ etiquetaRol(r.nombre) }}
                        </option>
                    </select>
                </Campo>
                <div class="grid grid-cols-2 gap-3">
                    <Campo
                        id="a-desde"
                        etiqueta="Desde"
                        opcional
                        :error="errores.vigente_desde"
                    >
                        <Input id="a-desde" v-model="f.desde" type="date" />
                    </Campo>
                    <Campo
                        id="a-hasta"
                        etiqueta="Hasta"
                        opcional
                        :error="errores.vigente_hasta"
                    >
                        <Input
                            id="a-hasta"
                            v-model="f.hasta"
                            type="date"
                            :min="hoyIso()"
                        />
                    </Campo>
                </div>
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
                    form="form-asignacion"
                    class="min-w-28"
                    :disabled="guardando"
                >
                    <Loader2
                        v-if="guardando"
                        class="size-4 animate-spin"
                        aria-hidden="true"
                    />
                    {{ guardando ? 'Guardando…' : 'Asignar' }}
                </Button>
            </template>
        </PanelDetalle>

        <DialogoConfirmar
            :abierto="vigencia !== null"
            titulo="Cambiar vigencia"
            texto-confirmar="Guardar"
            :procesando="procesando"
            :error="errorAccion"
            @update:abierto="(v) => !v && (vigencia = null)"
            @confirmar="guardarVigencia"
        >
            <Campo
                v-if="vigencia"
                id="v-hasta"
                etiqueta="Vigente hasta"
                opcional
            >
                <Input
                    id="v-hasta"
                    v-model="nuevaFecha"
                    type="date"
                    :min="hoyIso()"
                />
            </Campo>
        </DialogoConfirmar>

        <DialogoConfirmar
            :abierto="revocar !== null"
            titulo="Revocar ámbito"
            texto-confirmar="Revocar"
            destructivo
            :procesando="procesando"
            :error="errorAccion"
            @update:abierto="(v) => !v && (revocar = null)"
            @confirmar="confirmarRevocar"
        >
            <p v-if="revocar" class="text-sm">
                {{ revocar.usuario.nombre }} · {{ NIVELES[revocar.nivel]
                }}<template v-if="revocar.nivel !== 'empresa'"
                    >: {{ nombreUnidad(revocar) }}</template
                >
            </p>
        </DialogoConfirmar>
    </div>
</template>
