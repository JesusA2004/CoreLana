<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import {
    Loader2,
    Network,
    Plus,
    RotateCcw,
    Search,
    UserMinus,
    UsersRound,
    X,
} from '@lucide/vue';
import DialogoConfirmar from '@/components/nucleo/DialogoConfirmar.vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import PanelDetalle from '@/components/nucleo/PanelDetalle.vue';
import PermisoGate from '@/components/nucleo/PermisoGate.vue';
import { PESTANAS_SEGURIDAD } from '@/components/seguridad/pestanas';
import PestanasModulo from '@/components/seguridad/PestanasModulo.vue';
import SesionesUsuario from '@/components/seguridad/SesionesUsuario.vue';
import { useUsuariosConocidos } from '@/components/seguridad/usuariosConocidos';
import type { UsuarioConocido } from '@/components/seguridad/usuariosConocidos';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { ErrorApi, mensajeDeError } from '@/lib/api';
import {
    etiquetaRol,
    NIVELES,
    normalizar,
    seguridadApi,
} from '@/lib/api/seguridad';
import { formatearEntero, iniciales } from '@/lib/formato';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Administración', href: '/seguridad/usuarios' },
            { title: 'Usuarios', href: '/seguridad/usuarios' },
        ],
    },
});

const { puede } = usePermisos();
const conocidos = useUsuariosConocidos();
const busqueda = ref('');
const lista = computed(() => {
    const q = normalizar(busqueda.value);

    return conocidos.usuarios.value.filter(
        (u) => !q || normalizar(u.nombre).includes(q),
    );
});

const elegido = ref<UsuarioConocido | null>(null);
const abierto = computed({
    get: () => elegido.value !== null,
    set: (v) => !v && (elegido.value = null),
});

const asignacionesDe = computed(() =>
    conocidos.asignaciones.value.filter(
        (a) => a.usuario.uuid === elegido.value?.uuid,
    ),
);

// Roles del usuario
const rolesEmpresa = useConsulta(
    (s) => seguridadApi.roles(s).then((r) => r.data),
    { inmediata: puede('seguridad.rol.ver') },
);
const rolesUsuario = useConsulta(
    (s) =>
        seguridadApi.rolesUsuario(elegido.value!.uuid, s).then((r) => r.data),
    { inmediata: false },
);
const rolNuevo = ref('');
const operandoRol = ref(false);

watch(elegido, (u) => {
    if (u && puede('seguridad.rol.ver')) {
        rolNuevo.value = '';
        void rolesUsuario.recargar();
    }
});

const rolesDisponibles = computed(() =>
    (rolesEmpresa.datos.value ?? []).filter(
        (r) => !(rolesUsuario.datos.value ?? []).includes(r.nombre),
    ),
);

async function asignarRol(): Promise<void> {
    if (!elegido.value || !rolNuevo.value || operandoRol.value) {
        return;
    }

    operandoRol.value = true;

    try {
        await seguridadApi.asignarRol(elegido.value.uuid, rolNuevo.value);
        toast.success(`Rol ${etiquetaRol(rolNuevo.value)} asignado`);
        rolNuevo.value = '';
        await rolesUsuario.recargar();
    } catch (e) {
        toast.error(mensajeDeError(e));
    } finally {
        operandoRol.value = false;
    }
}

async function retirarRol(rol: string): Promise<void> {
    if (!elegido.value || operandoRol.value) {
        return;
    }

    operandoRol.value = true;

    try {
        await seguridadApi.retirarRol(elegido.value.uuid, rol);
        toast.success(`Rol ${etiquetaRol(rol)} retirado`);
        await rolesUsuario.recargar();
    } catch (e) {
        toast.error(mensajeDeError(e));
    } finally {
        operandoRol.value = false;
    }
}

// Baja / reactivación
const accion = ref<'baja' | 'reactivar' | null>(null);
const dejarCartera = ref(false);
const avisoCartera = ref<string | null>(null);
const procesando = ref(false);
const errorAccion = ref<unknown>(null);

function abrirAccion(tipo: 'baja' | 'reactivar'): void {
    accion.value = tipo;
    dejarCartera.value = false;
    avisoCartera.value = null;
    errorAccion.value = null;
}

async function confirmarAccion(motivo: string): Promise<void> {
    if (!elegido.value || !accion.value) {
        return;
    }

    procesando.value = true;
    errorAccion.value = null;

    try {
        if (accion.value === 'baja') {
            await seguridadApi.bajaUsuario(elegido.value.uuid, {
                motivo,
                dejar_cartera_pendiente: dejarCartera.value || undefined,
            });
            toast.success(
                'Usuario dado de baja. Sus sesiones y accesos quedaron cerrados.',
            );
        } else {
            await seguridadApi.reactivarUsuario(elegido.value.uuid, motivo);
            toast.success('Usuario reactivado');
        }

        accion.value = null;
        await conocidos.recargar();
    } catch (e) {
        if (
            e instanceof ErrorApi &&
            e.codigo === 'seguridad.cartera_pendiente_de_traspaso'
        ) {
            avisoCartera.value = e.message;
        } else {
            errorAccion.value = e;
        }
    } finally {
        procesando.value = false;
    }
}

function unidad(a: (typeof asignacionesDe.value)[number]): string {
    return NIVELES[a.nivel] ?? a.nivel;
}
</script>

<template>
    <Head title="Usuarios" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <PestanasModulo
            id="seguridad"
            etiqueta="Administración"
            :pestanas="PESTANAS_SEGURIDAD"
        />

        <EncabezadoPagina titulo="Usuarios">
            <template #acciones>
                <div class="relative w-64">
                    <Search
                        class="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
                        aria-hidden="true"
                    />
                    <Input
                        v-model="busqueda"
                        type="search"
                        placeholder="Buscar por nombre"
                        class="pl-8"
                        aria-label="Buscar usuario"
                    />
                </div>
            </template>
        </EncabezadoPagina>

        <EstadoError
            v-if="conocidos.error.value"
            :error="conocidos.error.value"
            @reintentar="conocidos.recargar"
        />
        <div
            v-else-if="
                conocidos.cargando.value && !conocidos.usuarios.value.length
            "
            class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3"
        >
            <div
                v-for="n in 6"
                :key="n"
                class="h-20 animate-pulso rounded-xl bg-muted"
            />
        </div>
        <EstadoVacio
            v-else-if="!lista.length"
            :titulo="
                busqueda
                    ? 'Nadie coincide con la búsqueda'
                    : 'Aún no hay usuarios con ámbito asignado'
            "
            :icono="UsersRound"
        />
        <TransitionGroup
            v-else
            tag="ul"
            name="lista"
            class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3"
        >
            <li
                v-for="(u, i) in lista"
                :key="u.uuid"
                class="animate-entrar"
                :style="{ animationDelay: `${Math.min(i, 12) * 25}ms` }"
            >
                <button
                    type="button"
                    class="group flex w-full items-center gap-3 rounded-xl border bg-card p-4 text-left transition-[border-color,transform,box-shadow] duration-(--dur-rapida) hover:-translate-y-0.5 hover:border-primary/40 hover:shadow-e1"
                    @click="elegido = u"
                >
                    <span
                        class="flex size-10 shrink-0 items-center justify-center rounded-full bg-primary/10 text-sm font-semibold text-primary transition-colors group-hover:bg-primary group-hover:text-primary-foreground"
                    >
                        {{ iniciales(u.nombre) }}
                    </span>
                    <span class="min-w-0 flex-1">
                        <span class="block truncate font-medium">{{
                            u.nombre
                        }}</span>
                        <span class="block text-xs text-muted-foreground">
                            {{ formatearEntero(u.asignaciones) }}
                            {{ u.asignaciones === 1 ? 'ámbito' : 'ámbitos' }}
                        </span>
                    </span>
                </button>
            </li>
        </TransitionGroup>

        <PanelDetalle
            v-model:abierto="abierto"
            :titulo="elegido?.nombre ?? ''"
            ancho="lg"
        >
            <template v-if="elegido">
                <!-- Roles -->
                <PermisoGate permiso="seguridad.rol.ver">
                    <section class="space-y-3" aria-labelledby="t-roles">
                        <h3 id="t-roles" class="text-subtitulo">Roles</h3>
                        <EstadoError
                            v-if="rolesUsuario.error.value"
                            :error="rolesUsuario.error.value"
                            compacto
                            @reintentar="rolesUsuario.recargar"
                        />
                        <div
                            v-else-if="
                                rolesUsuario.cargando.value &&
                                !rolesUsuario.datos.value
                            "
                            class="h-8 animate-pulso rounded bg-muted"
                        />
                        <TransitionGroup
                            v-else
                            tag="ul"
                            name="lista"
                            class="flex flex-wrap gap-1.5"
                        >
                            <li
                                v-for="r in rolesUsuario.datos.value ?? []"
                                :key="r"
                                class="inline-flex items-center gap-1 rounded-full border bg-muted/50 py-1 pr-1 pl-3 text-sm"
                            >
                                {{ etiquetaRol(r) }}
                                <PermisoGate permiso="seguridad.rol.retirar">
                                    <button
                                        type="button"
                                        class="rounded-full p-0.5 text-muted-foreground hover:bg-negativo-tenue hover:text-negativo"
                                        :aria-label="`Retirar rol ${etiquetaRol(r)}`"
                                        :disabled="operandoRol"
                                        @click="retirarRol(r)"
                                    >
                                        <X
                                            class="size-3.5"
                                            aria-hidden="true"
                                        />
                                    </button>
                                </PermisoGate>
                            </li>
                            <li
                                v-if="!(rolesUsuario.datos.value ?? []).length"
                                key="sin"
                                class="text-sm text-muted-foreground"
                            >
                                Sin roles.
                            </li>
                        </TransitionGroup>
                        <PermisoGate permiso="seguridad.rol.asignar">
                            <div class="flex gap-2">
                                <select
                                    v-model="rolNuevo"
                                    class="h-9 flex-1 rounded-md border border-input bg-card px-2 text-sm"
                                    aria-label="Rol a asignar"
                                >
                                    <option value="">Agregar rol…</option>
                                    <option
                                        v-for="r in rolesDisponibles"
                                        :key="r.nombre"
                                        :value="r.nombre"
                                    >
                                        {{ etiquetaRol(r.nombre) }}
                                    </option>
                                </select>
                                <Button
                                    variant="outline"
                                    :disabled="!rolNuevo || operandoRol"
                                    @click="asignarRol"
                                >
                                    <Loader2
                                        v-if="operandoRol"
                                        class="size-4 animate-spin"
                                        aria-hidden="true"
                                    />
                                    <Plus
                                        v-else
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                    Asignar
                                </Button>
                            </div>
                        </PermisoGate>
                    </section>
                </PermisoGate>

                <!-- Ámbitos -->
                <section class="space-y-2" aria-labelledby="t-ambitos">
                    <h3
                        id="t-ambitos"
                        class="flex items-center gap-2 text-subtitulo"
                    >
                        <Network
                            class="size-4 text-muted-foreground"
                            aria-hidden="true"
                        />Ámbitos
                    </h3>
                    <ul class="divide-y rounded-md border">
                        <li
                            v-for="a in asignacionesDe"
                            :key="a.uuid"
                            class="flex items-center gap-3 px-3 py-2 text-sm"
                        >
                            <span class="min-w-0 flex-1">
                                <span class="font-medium">{{ unidad(a) }}</span>
                                <span
                                    v-if="a.rol"
                                    class="text-muted-foreground"
                                >
                                    · {{ etiquetaRol(a.rol) }}</span
                                >
                                <span
                                    class="block text-xs text-muted-foreground"
                                >
                                    Desde
                                    <Fecha :valor="a.vigente_desde" /><template
                                        v-if="a.vigente_hasta"
                                    >
                                        hasta <Fecha :valor="a.vigente_hasta"
                                    /></template>
                                </span>
                            </span>
                            <InsigniaEstado
                                :estado="a.activa ? 'activa' : 'revocada'"
                                :rol="a.activa ? 'positivo' : 'neutro'"
                                :etiqueta="a.activa ? 'Vigente' : 'Revocada'"
                            />
                        </li>
                    </ul>
                </section>

                <!-- Sesiones -->
                <PermisoGate permiso="seguridad.sesion.ver_todas">
                    <SesionesUsuario :usuario="elegido.uuid" />
                </PermisoGate>
            </template>

            <template #acciones>
                <PermisoGate permiso="seguridad.usuario.reactivar">
                    <Button variant="outline" @click="abrirAccion('reactivar')">
                        <RotateCcw class="size-4" aria-hidden="true" />Reactivar
                    </Button>
                </PermisoGate>
                <PermisoGate permiso="seguridad.usuario.dar_de_baja">
                    <Button variant="destructive" @click="abrirAccion('baja')">
                        <UserMinus class="size-4" aria-hidden="true" />Dar de
                        baja
                    </Button>
                </PermisoGate>
            </template>
        </PanelDetalle>

        <DialogoConfirmar
            :abierto="accion !== null"
            :titulo="
                accion === 'baja'
                    ? 'Dar de baja al usuario'
                    : 'Reactivar usuario'
            "
            :texto-confirmar="accion === 'baja' ? 'Dar de baja' : 'Reactivar'"
            :destructivo="accion === 'baja'"
            pedir-motivo
            :motivo-minimo="3"
            :procesando="procesando"
            :error="errorAccion"
            @update:abierto="(v) => !v && (accion = null)"
            @confirmar="confirmarAccion"
        >
            <div class="space-y-3 text-sm">
                <p class="font-medium">{{ elegido?.nombre }}</p>
                <p v-if="accion === 'baja'" class="text-muted-foreground">
                    Se cerrarán sus sesiones y perderá el acceso.
                </p>
                <Transition name="deslizar">
                    <div
                        v-if="avisoCartera"
                        class="space-y-2 rounded-md border border-pendiente/40 bg-pendiente-tenue p-3"
                        role="alert"
                    >
                        <p>{{ avisoCartera }}</p>
                        <label class="flex items-center gap-2 font-medium">
                            <Checkbox
                                :model-value="dejarCartera"
                                @update:model-value="
                                    (v) => (dejarCartera = v === true)
                                "
                            />
                            Dejar su cartera pendiente de traspaso
                        </label>
                    </div>
                </Transition>
            </div>
        </DialogoConfirmar>
    </div>
</template>
