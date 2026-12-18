<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import {
    BadgeDollarSign,
    ChevronDown,
    KeyRound,
    Loader2,
    Lock,
    Plus,
    Search,
    ShieldAlert,
    Trash2,
    UsersRound,
} from '@lucide/vue';
import DialogoConfirmar from '@/components/nucleo/DialogoConfirmar.vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import PanelDetalle from '@/components/nucleo/PanelDetalle.vue';
import PermisoGate from '@/components/nucleo/PermisoGate.vue';
import Campo from '@/components/seguridad/Campo.vue';
import { PESTANAS_SEGURIDAD } from '@/components/seguridad/pestanas';
import PestanasModulo from '@/components/seguridad/PestanasModulo.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { ErrorApi, mensajeDeError } from '@/lib/api';
import {
    agruparPermisos,
    claveRol,
    etiquetaDominio,
    etiquetaRol,
    seguridadApi,
} from '@/lib/api/seguridad';
import type { RolDetalle } from '@/lib/api/seguridad';
import { formatearEntero } from '@/lib/formato';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Administración', href: '/seguridad/usuarios' },
            { title: 'Roles y permisos', href: '/seguridad/roles' },
        ],
    },
});

const { puede } = usePermisos();
const puedeEditar = computed(() => puede('seguridad.rol.editar'));

const roles = useConsulta((s) => seguridadApi.roles(s).then((r) => r.data));
const catalogo = useConsulta(
    (s) => seguridadApi.permisos(s).then((r) => r.data),
    { inmediata: puede('seguridad.permiso.ver') },
);

const elegido = ref<string | null>(null);
const detalle = ref<RolDetalle | null>(null);
const cargandoDetalle = ref(false);
const errorDetalle = ref<unknown>(null);
const marcados = ref<Set<string>>(new Set());
const busqueda = ref('');
const abiertos = ref<Set<string>>(new Set());

watch(
    () => roles.datos.value,
    (lista) => {
        if (lista?.length && !elegido.value) {
            void elegir(lista[0]!.nombre);
        }
    },
);

async function elegir(nombre: string): Promise<void> {
    elegido.value = nombre;
    cargandoDetalle.value = true;
    errorDetalle.value = null;

    try {
        detalle.value = (await seguridadApi.rol(nombre)).data;
        marcados.value = new Set(detalle.value.permisos);
    } catch (e) {
        errorDetalle.value = e;
    } finally {
        cargandoDetalle.value = false;
    }
}

const grupos = computed(() =>
    agruparPermisos(catalogo.datos.value ?? [], busqueda.value),
);
const cambios = computed(() => {
    const actuales = new Set(detalle.value?.permisos ?? []);
    let n = 0;

    for (const p of marcados.value) {
        n += actuales.has(p) ? 0 : 1;
    }

    for (const p of actuales) {
        n += marcados.value.has(p) ? 0 : 1;
    }

    return n;
});

function alternar(nombre: string, valor: boolean): void {
    const s = new Set(marcados.value);
    if (valor) {
        s.add(nombre);
    } else {
        s.delete(nombre);
    }
    marcados.value = s;
}

function marcadosEn(lista: { nombre: string }[]): number {
    return lista.filter((p) => marcados.value.has(p.nombre)).length;
}

function alternarDominio(lista: { nombre: string }[]): void {
    const todos = marcadosEn(lista) === lista.length;
    const s = new Set(marcados.value);

    for (const p of lista) {
        if (todos) {
            s.delete(p.nombre);
        } else {
            s.add(p.nombre);
        }
    }

    marcados.value = s;
}

function alternarAbierto(d: string): void {
    const s = new Set(abiertos.value);
    if (s.has(d)) {
        s.delete(d);
    } else {
        s.add(d);
    }
    abiertos.value = s;
}

const guardando = ref(false);

async function guardar(): Promise<void> {
    if (!detalle.value || guardando.value) {
        return;
    }

    if (marcados.value.size === 0) {
        toast.error('El rol necesita al menos un permiso.');

        return;
    }

    guardando.value = true;

    try {
        detalle.value = (
            await seguridadApi.editarRol(detalle.value.nombre, {
                permisos: [...marcados.value],
            })
        ).data;
        marcados.value = new Set(detalle.value.permisos);
        toast.success('Permisos del rol guardados');
        await roles.recargar();
    } catch (e) {
        toast.error(mensajeDeError(e));
    } finally {
        guardando.value = false;
    }
}

function descartar(): void {
    marcados.value = new Set(detalle.value?.permisos ?? []);
}

// ── Nuevo rol ─────────────────────────────────────────────────────────────
const nuevo = ref(false);
const nombreNuevo = ref('');
const descripcionNueva = ref('');
const copiarDe = ref('');
const erroresNuevo = ref<Record<string, string>>({});
const errorNuevo = ref<unknown>(null);
const creando = ref(false);

function abrirNuevo(): void {
    nombreNuevo.value = '';
    descripcionNueva.value = '';
    copiarDe.value = elegido.value ?? '';
    erroresNuevo.value = {};
    errorNuevo.value = null;
    nuevo.value = true;
}

async function crear(): Promise<void> {
    erroresNuevo.value = {};
    const clave = claveRol(nombreNuevo.value);

    if (!clave) {
        erroresNuevo.value.nombre = 'Escribe el nombre del rol.';
    }

    if (!copiarDe.value) {
        erroresNuevo.value.permisos =
            'Elige un rol del que partir; después ajustas sus permisos.';
    }

    if (Object.keys(erroresNuevo.value).length || creando.value) {
        return;
    }

    creando.value = true;
    errorNuevo.value = null;

    try {
        const base = (await seguridadApi.rol(copiarDe.value)).data;
        const r = await seguridadApi.crearRol({
            nombre: clave,
            descripcion: descripcionNueva.value.trim() || null,
            permisos: base.permisos,
        });
        toast.success('Rol creado');
        nuevo.value = false;
        await roles.recargar();
        await elegir(r.data.nombre);
    } catch (e) {
        if (e instanceof ErrorApi && Object.keys(e.campos).length) {
            erroresNuevo.value = e.campos;
        } else {
            errorNuevo.value = e;
        }
    } finally {
        creando.value = false;
    }
}

// ── Eliminar ──────────────────────────────────────────────────────────────
const eliminar = ref(false);
const eliminando = ref(false);
const errorEliminar = ref<unknown>(null);

async function confirmarEliminar(): Promise<void> {
    if (!detalle.value) {
        return;
    }

    eliminando.value = true;
    errorEliminar.value = null;

    try {
        await seguridadApi.eliminarRol(detalle.value.nombre);
        toast.success('Rol eliminado');
        eliminar.value = false;
        detalle.value = null;
        elegido.value = null;
        await roles.recargar();
    } catch (e) {
        errorEliminar.value = e;
    } finally {
        eliminando.value = false;
    }
}
</script>

<template>
    <Head title="Roles y permisos" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <PestanasModulo
            id="seguridad"
            etiqueta="Administración"
            :pestanas="PESTANAS_SEGURIDAD"
        />

        <EncabezadoPagina titulo="Roles y permisos">
            <template #acciones>
                <PermisoGate permiso="seguridad.rol.crear">
                    <Button @click="abrirNuevo">
                        <Plus class="size-4" aria-hidden="true" />
                        Nuevo rol
                    </Button>
                </PermisoGate>
            </template>
        </EncabezadoPagina>

        <div class="grid gap-4 lg:grid-cols-[18rem_1fr]">
            <!-- Lista de roles -->
            <aside class="rounded-xl border bg-card p-2" aria-label="Roles">
                <EstadoError
                    v-if="roles.error.value"
                    :error="roles.error.value"
                    compacto
                    @reintentar="roles.recargar"
                />
                <div
                    v-else-if="roles.cargando.value && !roles.datos.value"
                    class="space-y-1 p-1"
                >
                    <div
                        v-for="n in 8"
                        :key="n"
                        class="h-11 animate-pulso rounded-md bg-muted"
                    />
                </div>
                <TransitionGroup
                    v-else
                    tag="ul"
                    name="lista"
                    class="space-y-0.5"
                >
                    <li v-for="r in roles.datos.value" :key="r.nombre">
                        <button
                            type="button"
                            :aria-current="elegido === r.nombre"
                            :class="[
                                'group flex w-full items-center gap-2.5 rounded-md px-2.5 py-2 text-left transition-colors duration-(--dur-instant)',
                                elegido === r.nombre
                                    ? 'bg-primary/10 text-foreground'
                                    : 'hover:bg-muted/70',
                            ]"
                            @click="elegir(r.nombre)"
                        >
                            <span
                                :class="[
                                    'flex size-7 shrink-0 items-center justify-center rounded-md transition-colors',
                                    elegido === r.nombre
                                        ? 'bg-primary text-primary-foreground'
                                        : 'bg-muted text-muted-foreground',
                                ]"
                            >
                                <Lock
                                    v-if="r.es_base"
                                    class="size-3.5"
                                    aria-hidden="true"
                                />
                                <UsersRound
                                    v-else
                                    class="size-3.5"
                                    aria-hidden="true"
                                />
                            </span>
                            <span class="min-w-0 flex-1">
                                <span
                                    class="block truncate text-sm font-medium"
                                    >{{ etiquetaRol(r.nombre) }}</span
                                >
                                <span
                                    class="block text-xs text-muted-foreground"
                                >
                                    {{ formatearEntero(r.total_permisos) }}
                                    permisos{{ r.es_base ? ' · base' : '' }}
                                </span>
                            </span>
                        </button>
                    </li>
                </TransitionGroup>
            </aside>

            <!-- Matriz -->
            <section
                class="min-w-0 rounded-xl border bg-card"
                aria-label="Permisos del rol"
            >
                <EstadoVacio
                    v-if="!elegido"
                    titulo="Elige un rol"
                    :icono="KeyRound"
                />
                <EstadoError
                    v-else-if="errorDetalle"
                    :error="errorDetalle"
                    @reintentar="elegir(elegido)"
                />
                <template v-else>
                    <header
                        class="flex flex-wrap items-center gap-3 border-b p-4"
                    >
                        <div class="min-w-0 flex-1">
                            <h2 class="flex items-center gap-2 text-subtitulo">
                                {{ etiquetaRol(elegido) }}
                                <Loader2
                                    v-if="cargandoDetalle"
                                    class="size-4 animate-spin text-muted-foreground"
                                    aria-hidden="true"
                                />
                            </h2>
                            <p
                                v-if="detalle?.descripcion"
                                class="text-sm text-muted-foreground"
                            >
                                {{ detalle.descripcion }}
                            </p>
                        </div>
                        <div class="relative w-full sm:w-64">
                            <Search
                                class="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <Input
                                v-model="busqueda"
                                type="search"
                                placeholder="Buscar permiso"
                                class="pl-8"
                                aria-label="Buscar permiso"
                            />
                        </div>
                        <PermisoGate
                            v-if="detalle && !detalle.es_base"
                            permiso="seguridad.rol.eliminar"
                        >
                            <Button
                                variant="ghost"
                                size="icon-sm"
                                class="text-negativo hover:text-negativo"
                                aria-label="Eliminar rol"
                                @click="
                                    ((errorEliminar = null), (eliminar = true))
                                "
                            >
                                <Trash2 class="size-4" aria-hidden="true" />
                            </Button>
                        </PermisoGate>
                    </header>

                    <EstadoError
                        v-if="catalogo.error.value"
                        :error="catalogo.error.value"
                        compacto
                        class="m-4"
                        @reintentar="catalogo.recargar"
                    />
                    <div
                        v-else-if="!catalogo.datos.value"
                        class="space-y-2 p-4"
                    >
                        <div
                            v-for="n in 6"
                            :key="n"
                            class="h-10 animate-pulso rounded bg-muted"
                        />
                    </div>
                    <EstadoVacio
                        v-else-if="!grupos.length"
                        titulo="Ningún permiso coincide"
                        :icono="Search"
                    />
                    <ul v-else class="divide-y">
                        <li v-for="g in grupos" :key="g.dominio">
                            <div class="flex items-center gap-3 px-4 py-2.5">
                                <Checkbox
                                    v-if="puedeEditar"
                                    :model-value="
                                        marcadosEn(g.permisos) ===
                                        g.permisos.length
                                            ? true
                                            : marcadosEn(g.permisos) > 0
                                              ? 'indeterminate'
                                              : false
                                    "
                                    :aria-label="`Todos los permisos de ${etiquetaDominio(g.dominio)}`"
                                    @update:model-value="
                                        alternarDominio(g.permisos)
                                    "
                                />
                                <button
                                    type="button"
                                    class="flex flex-1 items-center gap-2 text-left"
                                    :aria-expanded="
                                        busqueda !== '' ||
                                        abiertos.has(g.dominio)
                                    "
                                    @click="alternarAbierto(g.dominio)"
                                >
                                    <span class="font-medium">{{
                                        etiquetaDominio(g.dominio)
                                    }}</span>
                                    <span
                                        class="cifra text-xs text-muted-foreground"
                                        >{{ marcadosEn(g.permisos) }} /
                                        {{ g.permisos.length }}</span
                                    >
                                    <span
                                        class="ml-auto h-1.5 w-24 overflow-hidden rounded-full bg-muted"
                                        aria-hidden="true"
                                    >
                                        <span
                                            class="block h-full origin-left rounded-full bg-primary transition-transform duration-(--dur-media) ease-(--ease-estandar)"
                                            :style="{
                                                transform: `scaleX(${marcadosEn(g.permisos) / g.permisos.length})`,
                                            }"
                                        />
                                    </span>
                                    <ChevronDown
                                        :class="[
                                            'size-4 text-muted-foreground transition-transform duration-(--dur-rapida)',
                                            (busqueda !== '' ||
                                                abiertos.has(g.dominio)) &&
                                                'rotate-180',
                                        ]"
                                        aria-hidden="true"
                                    />
                                </button>
                            </div>
                            <div
                                class="acordeon"
                                :data-abierto="
                                    busqueda !== '' || abiertos.has(g.dominio)
                                "
                            >
                                <div class="overflow-hidden">
                                    <ul class="pb-2">
                                        <li
                                            v-for="p in g.permisos"
                                            :key="p.nombre"
                                        >
                                            <label
                                                :class="[
                                                    'flex items-start gap-3 px-4 py-2 pl-11 transition-colors duration-(--dur-instant)',
                                                    puedeEditar
                                                        ? 'cursor-pointer hover:bg-muted/50'
                                                        : '',
                                                    marcados.has(p.nombre) !==
                                                    (
                                                        detalle?.permisos ?? []
                                                    ).includes(p.nombre)
                                                        ? 'bg-pendiente-tenue/50'
                                                        : '',
                                                ]"
                                            >
                                                <Checkbox
                                                    :model-value="
                                                        marcados.has(p.nombre)
                                                    "
                                                    :disabled="!puedeEditar"
                                                    class="mt-0.5"
                                                    @update:model-value="
                                                        (v) =>
                                                            alternar(
                                                                p.nombre,
                                                                v === true,
                                                            )
                                                    "
                                                />
                                                <span class="min-w-0 flex-1">
                                                    <span
                                                        class="block text-sm"
                                                        >{{
                                                            p.descripcion ??
                                                            p.nombre
                                                        }}</span
                                                    >
                                                    <span
                                                        class="block truncate clave text-[11px] text-muted-foreground"
                                                        >{{ p.nombre }}</span
                                                    >
                                                </span>
                                                <span
                                                    class="flex shrink-0 gap-1"
                                                >
                                                    <span
                                                        v-if="p.sensible"
                                                        class="inline-flex items-center gap-1 rounded bg-negativo-tenue px-1.5 py-0.5 text-[11px] text-negativo"
                                                    >
                                                        <ShieldAlert
                                                            class="size-3"
                                                            aria-hidden="true"
                                                        />Sensible
                                                    </span>
                                                    <span
                                                        v-if="p.por_monto"
                                                        class="inline-flex items-center gap-1 rounded bg-info-tenue px-1.5 py-0.5 text-[11px] text-info"
                                                    >
                                                        <BadgeDollarSign
                                                            class="size-3"
                                                            aria-hidden="true"
                                                        />Por monto
                                                    </span>
                                                    <span
                                                        v-if="p.dual"
                                                        class="rounded bg-revertido-tenue px-1.5 py-0.5 text-[11px] text-revertido"
                                                        >Dos personas</span
                                                    >
                                                </span>
                                            </label>
                                        </li>
                                    </ul>
                                </div>
                            </div>
                        </li>
                    </ul>
                </template>
            </section>
        </div>

        <!-- Barra de cambios pendientes -->
        <Transition name="barra">
            <div
                v-if="cambios > 0 && puedeEditar"
                class="sticky bottom-4 z-20 mx-auto flex w-full max-w-xl items-center gap-3 rounded-xl border bg-popover px-4 py-3 shadow-e2"
                role="status"
            >
                <span class="flex-1 text-sm">
                    <span class="cifra font-semibold">{{ cambios }}</span>
                    {{
                        cambios === 1
                            ? 'cambio sin guardar'
                            : 'cambios sin guardar'
                    }}
                </span>
                <Button variant="ghost" :disabled="guardando" @click="descartar"
                    >Descartar</Button
                >
                <Button class="min-w-28" :disabled="guardando" @click="guardar">
                    <Loader2
                        v-if="guardando"
                        class="size-4 animate-spin"
                        aria-hidden="true"
                    />
                    {{ guardando ? 'Guardando…' : 'Guardar' }}
                </Button>
            </div>
        </Transition>

        <PanelDetalle v-model:abierto="nuevo" titulo="Nuevo rol" ancho="md">
            <form
                id="form-rol"
                class="space-y-4"
                novalidate
                @submit.prevent="crear"
            >
                <Campo
                    id="r-nombre"
                    etiqueta="Nombre"
                    :error="erroresNuevo.nombre"
                >
                    <Input
                        id="r-nombre"
                        v-model="nombreNuevo"
                        maxlength="80"
                        :aria-invalid="!!erroresNuevo.nombre"
                    />
                    <p
                        v-if="claveRol(nombreNuevo)"
                        class="mt-1 clave text-xs text-muted-foreground"
                    >
                        {{ claveRol(nombreNuevo) }}
                    </p>
                </Campo>
                <Campo
                    id="r-desc"
                    etiqueta="Descripción"
                    opcional
                    :error="erroresNuevo.descripcion"
                >
                    <Input
                        id="r-desc"
                        v-model="descripcionNueva"
                        maxlength="300"
                    />
                </Campo>
                <Campo
                    id="r-base"
                    etiqueta="Partir de los permisos de"
                    :error="erroresNuevo.permisos"
                >
                    <select
                        id="r-base"
                        v-model="copiarDe"
                        class="h-9 w-full rounded-md border border-input bg-card px-2 text-sm"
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
                <EstadoError v-if="errorNuevo" :error="errorNuevo" compacto />
            </form>
            <template #acciones>
                <Button
                    variant="outline"
                    :disabled="creando"
                    @click="nuevo = false"
                    >Cancelar</Button
                >
                <Button
                    type="submit"
                    form="form-rol"
                    class="min-w-28"
                    :disabled="creando"
                >
                    <Loader2
                        v-if="creando"
                        class="size-4 animate-spin"
                        aria-hidden="true"
                    />
                    {{ creando ? 'Creando…' : 'Crear rol' }}
                </Button>
            </template>
        </PanelDetalle>

        <DialogoConfirmar
            v-model:abierto="eliminar"
            titulo="Eliminar rol"
            texto-confirmar="Eliminar"
            destructivo
            :procesando="eliminando"
            :error="errorEliminar"
            @confirmar="confirmarEliminar"
        >
            <p class="text-sm">{{ elegido ? etiquetaRol(elegido) : '' }}</p>
        </DialogoConfirmar>
    </div>
</template>

<style scoped>
.acordeon {
    display: grid;
    grid-template-rows: 0fr;
    transition: grid-template-rows var(--dur-media) var(--ease-estandar);
}
.acordeon[data-abierto='true'] {
    grid-template-rows: 1fr;
}
.barra-enter-active,
.barra-leave-active {
    transition:
        opacity var(--dur-media) var(--ease-salida),
        transform var(--dur-media) var(--ease-salida);
}
.barra-enter-from,
.barra-leave-to {
    opacity: 0;
    transform: translateY(12px) scale(0.98);
}
</style>
