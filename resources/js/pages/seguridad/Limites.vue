<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import {
    Gauge,
    KeyRound,
    Loader2,
    Pencil,
    Plus,
    Trash2,
    UserRound,
} from '@lucide/vue';
import CampoMonto from '@/components/nucleo/CampoMonto.vue';
import DialogoConfirmar from '@/components/nucleo/DialogoConfirmar.vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Monto from '@/components/nucleo/Monto.vue';
import PanelDetalle from '@/components/nucleo/PanelDetalle.vue';
import PermisoGate from '@/components/nucleo/PermisoGate.vue';
import Campo from '@/components/seguridad/Campo.vue';
import { PESTANAS_SEGURIDAD } from '@/components/seguridad/pestanas';
import PestanasModulo from '@/components/seguridad/PestanasModulo.vue';
import SelectorUsuario from '@/components/seguridad/SelectorUsuario.vue';
import { useUsuariosConocidos } from '@/components/seguridad/usuariosConocidos';
import { Button } from '@/components/ui/button';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { ErrorApi } from '@/lib/api';
import {
    etiquetaDominio,
    etiquetaRol,
    seguridadApi,
} from '@/lib/api/seguridad';
import type { Limite } from '@/lib/api/seguridad';
import { aCentavos } from '@/lib/decimalVista';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Administración', href: '/seguridad/usuarios' },
            { title: 'Límites por monto', href: '/seguridad/limites' },
        ],
    },
});

const { puede } = usePermisos();
const conocidos = useUsuariosConocidos();
const limites = useConsulta((s) => seguridadApi.limites(s).then((r) => r.data));
const catalogo = useConsulta(
    (s) => seguridadApi.permisos(s).then((r) => r.data),
    { inmediata: puede('seguridad.permiso.ver') },
);
const roles = useConsulta((s) => seguridadApi.roles(s).then((r) => r.data), {
    inmediata: puede('seguridad.rol.ver'),
});

const porMonto = computed(() =>
    (catalogo.datos.value ?? []).filter((p) => p.por_monto),
);

function descripcion(permiso: string): string {
    return (
        (catalogo.datos.value ?? []).find((p) => p.nombre === permiso)
            ?.descripcion ?? permiso
    );
}

/** Agrupa por permiso; dentro, de mayor a menor monto (comparación exacta en centavos). */
const grupos = computed(() => {
    const mapa = new Map<string, Limite[]>();

    for (const l of limites.datos.value ?? []) {
        mapa.set(l.permiso, [...(mapa.get(l.permiso) ?? []), l]);
    }

    return [...mapa.entries()].map(([permiso, lista]) => ({
        permiso,
        lista: lista.sort((a, b) =>
            aCentavos(b.monto_maximo) > aCentavos(a.monto_maximo) ? 1 : -1,
        ),
    }));
});

// ── Alta ──────────────────────────────────────────────────────────────────
const nuevo = ref(false);
const f = ref({
    permiso: '',
    destino: 'rol' as 'rol' | 'usuario',
    rol: '',
    usuario: '',
    monto: '',
});
const errores = ref<Record<string, string>>({});
const errorNuevo = ref<unknown>(null);
const guardando = ref(false);

function abrirNuevo(): void {
    f.value = { permiso: '', destino: 'rol', rol: '', usuario: '', monto: '' };
    errores.value = {};
    errorNuevo.value = null;
    nuevo.value = true;
}

async function crear(): Promise<void> {
    errores.value = {};

    if (!f.value.permiso) {
        errores.value.permiso = 'Elige la operación que tendrá tope.';
    }

    if (f.value.destino === 'rol' && !f.value.rol) {
        errores.value.rol = 'Elige el rol.';
    }

    if (f.value.destino === 'usuario' && !f.value.usuario) {
        errores.value.usuario = 'Elige al usuario.';
    }

    if (!f.value.monto) {
        errores.value.monto_maximo = 'Escribe el monto máximo.';
    }

    if (Object.keys(errores.value).length || guardando.value) {
        return;
    }

    guardando.value = true;
    errorNuevo.value = null;

    try {
        await seguridadApi.crearLimite({
            permiso: f.value.permiso,
            monto_maximo: f.value.monto,
            rol: f.value.destino === 'rol' ? f.value.rol : null,
            usuario: f.value.destino === 'usuario' ? f.value.usuario : null,
        });
        toast.success('Límite guardado');
        nuevo.value = false;
        await limites.recargar();
    } catch (e) {
        if (e instanceof ErrorApi && Object.keys(e.campos).length) {
            errores.value = e.campos;
        } else {
            errorNuevo.value = e;
        }
    } finally {
        guardando.value = false;
    }
}

// ── Editar / eliminar ─────────────────────────────────────────────────────
const editando = ref<Limite | null>(null);
const montoEditado = ref('');
const eliminando = ref<Limite | null>(null);
const procesando = ref(false);
const errorAccion = ref<unknown>(null);

function abrirEdicion(l: Limite): void {
    editando.value = l;
    montoEditado.value = l.monto_maximo;
    errorAccion.value = null;
}

async function guardarEdicion(): Promise<void> {
    if (!editando.value) {
        return;
    }

    if (!montoEditado.value) {
        errorAccion.value = new ErrorApi({
            estado: 422,
            codigo: 'validacion',
            mensaje: 'Escribe el monto máximo.',
        });

        return;
    }

    procesando.value = true;
    errorAccion.value = null;

    try {
        await seguridadApi.editarLimite(
            editando.value.uuid,
            montoEditado.value,
        );
        toast.success('Límite actualizado');
        editando.value = null;
        await limites.recargar();
    } catch (e) {
        errorAccion.value = e;
    } finally {
        procesando.value = false;
    }
}

async function confirmarEliminar(): Promise<void> {
    if (!eliminando.value) {
        return;
    }

    procesando.value = true;
    errorAccion.value = null;

    try {
        await seguridadApi.eliminarLimite(eliminando.value.uuid);
        toast.success('Límite eliminado');
        eliminando.value = null;
        await limites.recargar();
    } catch (e) {
        errorAccion.value = e;
    } finally {
        procesando.value = false;
    }
}

function destino(l: Limite): string {
    return l.rol ? etiquetaRol(l.rol) : conocidos.nombre(l.usuario_uuid);
}
</script>

<template>
    <Head title="Límites por monto" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <PestanasModulo
            id="seguridad"
            etiqueta="Administración"
            :pestanas="PESTANAS_SEGURIDAD"
        />

        <EncabezadoPagina titulo="Límites por monto">
            <template #acciones>
                <PermisoGate permiso="seguridad.limite.crear">
                    <Button @click="abrirNuevo">
                        <Plus class="size-4" aria-hidden="true" />
                        Nuevo límite
                    </Button>
                </PermisoGate>
            </template>
        </EncabezadoPagina>

        <EstadoError
            v-if="limites.error.value"
            :error="limites.error.value"
            @reintentar="limites.recargar"
        />
        <div
            v-else-if="limites.cargando.value && !limites.datos.value"
            class="grid gap-4 lg:grid-cols-2"
        >
            <div
                v-for="n in 4"
                :key="n"
                class="h-36 animate-pulso rounded-xl bg-muted"
            />
        </div>
        <EstadoVacio
            v-else-if="!grupos.length"
            titulo="Sin límites configurados"
            :icono="Gauge"
        />
        <TransitionGroup
            v-else
            tag="div"
            name="lista"
            class="grid gap-4 lg:grid-cols-2"
        >
            <section
                v-for="(g, i) in grupos"
                :key="g.permiso"
                class="animate-entrar rounded-xl border bg-card"
                :style="{ animationDelay: `${i * 40}ms` }"
            >
                <header class="border-b px-4 py-3">
                    <p class="text-meta text-muted-foreground">
                        {{ etiquetaDominio(g.permiso.split('.')[0] ?? '') }}
                    </p>
                    <h2 class="font-medium">{{ descripcion(g.permiso) }}</h2>
                    <p class="clave text-[11px] text-muted-foreground">
                        {{ g.permiso }}
                    </p>
                </header>
                <ul class="divide-y">
                    <li
                        v-for="l in g.lista"
                        :key="l.uuid"
                        class="flex items-center gap-3 px-4 py-2.5"
                    >
                        <component
                            :is="l.rol ? KeyRound : UserRound"
                            class="size-4 shrink-0 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <span class="min-w-0 flex-1 truncate text-sm">{{
                            destino(l)
                        }}</span>
                        <Monto
                            :valor="l.monto_maximo"
                            :moneda="l.moneda"
                            class="font-semibold"
                        />
                        <PermisoGate permiso="seguridad.limite.editar">
                            <Button
                                variant="ghost"
                                size="icon-sm"
                                aria-label="Cambiar monto"
                                @click="abrirEdicion(l)"
                            >
                                <Pencil class="size-4" aria-hidden="true" />
                            </Button>
                        </PermisoGate>
                        <PermisoGate permiso="seguridad.limite.eliminar">
                            <Button
                                variant="ghost"
                                size="icon-sm"
                                class="text-negativo hover:text-negativo"
                                aria-label="Eliminar límite"
                                @click="
                                    ((errorAccion = null), (eliminando = l))
                                "
                            >
                                <Trash2 class="size-4" aria-hidden="true" />
                            </Button>
                        </PermisoGate>
                    </li>
                </ul>
            </section>
        </TransitionGroup>

        <PanelDetalle v-model:abierto="nuevo" titulo="Nuevo límite" ancho="md">
            <form
                id="form-limite"
                class="space-y-4"
                novalidate
                @submit.prevent="crear"
            >
                <Campo
                    id="l-permiso"
                    etiqueta="Operación"
                    :error="errores.permiso"
                >
                    <select
                        id="l-permiso"
                        v-model="f.permiso"
                        class="h-9 w-full rounded-md border border-input bg-card px-2 text-sm"
                        :aria-invalid="!!errores.permiso"
                    >
                        <option value="" disabled>Elige una operación</option>
                        <option
                            v-for="p in porMonto"
                            :key="p.nombre"
                            :value="p.nombre"
                        >
                            {{ etiquetaDominio(p.dominio) }} ·
                            {{ p.descripcion ?? p.nombre }}
                        </option>
                    </select>
                </Campo>
                <div
                    class="grid grid-cols-2 gap-1.5"
                    role="radiogroup"
                    aria-label="Aplica a"
                >
                    <button
                        v-for="d in [
                            {
                                valor: 'rol',
                                etiqueta: 'Un rol',
                                icono: KeyRound,
                            },
                            {
                                valor: 'usuario',
                                etiqueta: 'Un usuario',
                                icono: UserRound,
                            },
                        ] as const"
                        :key="d.valor"
                        type="button"
                        role="radio"
                        :aria-checked="f.destino === d.valor"
                        :class="[
                            'flex items-center justify-center gap-2 rounded-md border px-3 py-2 text-sm transition-colors duration-(--dur-instant)',
                            f.destino === d.valor
                                ? 'border-primary bg-primary/10 font-medium'
                                : 'text-muted-foreground hover:bg-muted',
                        ]"
                        @click="f.destino = d.valor"
                    >
                        <component
                            :is="d.icono"
                            class="size-4"
                            aria-hidden="true"
                        />{{ d.etiqueta }}
                    </button>
                </div>
                <Transition name="desvanecer" mode="out-in">
                    <Campo
                        v-if="f.destino === 'rol'"
                        key="rol"
                        id="l-rol"
                        etiqueta="Rol"
                        :error="errores.rol"
                    >
                        <select
                            id="l-rol"
                            v-model="f.rol"
                            class="h-9 w-full rounded-md border border-input bg-card px-2 text-sm"
                            :aria-invalid="!!errores.rol"
                        >
                            <option value="" disabled>Elige un rol</option>
                            <option
                                v-for="r in roles.datos.value ?? []"
                                :key="r.nombre"
                                :value="r.nombre"
                            >
                                {{ etiquetaRol(r.nombre) }}
                            </option>
                        </select>
                    </Campo>
                    <Campo
                        v-else
                        key="usuario"
                        id="l-usuario"
                        etiqueta="Usuario"
                        :error="errores.usuario"
                    >
                        <SelectorUsuario
                            id="l-usuario"
                            v-model="f.usuario"
                            :invalido="!!errores.usuario"
                        />
                    </Campo>
                </Transition>
                <Campo
                    id="l-monto"
                    etiqueta="Monto máximo"
                    :error="errores.monto_maximo"
                >
                    <CampoMonto
                        id="l-monto"
                        v-model="f.monto"
                        grande
                        :invalido="!!errores.monto_maximo"
                    />
                </Campo>
                <EstadoError v-if="errorNuevo" :error="errorNuevo" compacto />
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
                    form="form-limite"
                    class="min-w-28"
                    :disabled="guardando"
                >
                    <Loader2
                        v-if="guardando"
                        class="size-4 animate-spin"
                        aria-hidden="true"
                    />
                    {{ guardando ? 'Guardando…' : 'Guardar' }}
                </Button>
            </template>
        </PanelDetalle>

        <DialogoConfirmar
            :abierto="editando !== null"
            titulo="Cambiar monto máximo"
            texto-confirmar="Guardar"
            :procesando="procesando"
            :error="errorAccion"
            @update:abierto="(v) => !v && (editando = null)"
            @confirmar="guardarEdicion"
        >
            <div v-if="editando" class="space-y-3">
                <p class="text-sm">
                    {{ descripcion(editando.permiso) }} ·
                    {{ destino(editando) }}
                </p>
                <Campo id="l-monto-ed" etiqueta="Monto máximo">
                    <CampoMonto id="l-monto-ed" v-model="montoEditado" grande />
                </Campo>
            </div>
        </DialogoConfirmar>

        <DialogoConfirmar
            :abierto="eliminando !== null"
            titulo="Eliminar límite"
            texto-confirmar="Eliminar"
            destructivo
            :procesando="procesando"
            :error="errorAccion"
            @update:abierto="(v) => !v && (eliminando = null)"
            @confirmar="confirmarEliminar"
        >
            <p v-if="eliminando" class="text-sm">
                {{ descripcion(eliminando.permiso) }} ·
                {{ destino(eliminando) }}
            </p>
        </DialogoConfirmar>
    </div>
</template>
