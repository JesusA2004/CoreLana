<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import {
    CloudDownload,
    Loader2,
    Pencil,
    RefreshCw,
    RotateCcw,
    UserMinus,
    UserPlus,
} from '@lucide/vue';
import DialogoConfirmar from '@/components/nucleo/DialogoConfirmar.vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import PanelDetalle from '@/components/nucleo/PanelDetalle.vue';
import PermisoGate from '@/components/nucleo/PermisoGate.vue';
import TablaDatos from '@/components/nucleo/tabla/TablaDatos.vue';
import type {
    Columna,
    DefinicionFiltro,
} from '@/components/nucleo/tabla/tipos';
import BuscadorPersona from '@/components/personas/BuscadorPersona.vue';
import { PESTANAS_PERSONAS } from '@/components/personas/pestanas';
import Campo from '@/components/seguridad/Campo.vue';
import PestanasModulo from '@/components/seguridad/PestanasModulo.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { useTablaCursor } from '@/composables/useTablaCursor';
import { ErrorApi, mensajeDeError } from '@/lib/api';
import { colaboradoresApi } from '@/lib/api/personas';
import type {
    Colaborador,
    Persona,
    ResumenSincronizacionPeople,
} from '@/lib/api/personas';
import { formatearEntero, hoyIso } from '@/lib/formato';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Personas', href: '/personas' },
            { title: 'Colaboradores', href: '/personas/colaboradores' },
        ],
    },
});

const { puede } = usePermisos();

const tabla = useTablaCursor<Colaborador>(
    ({ cursor, filtros, limite, senal }) =>
        colaboradoresApi.listar(
            {
                estado: filtros.estado || undefined,
                numero_empleado: filtros.numero_empleado?.trim() || undefined,
                cursor: cursor ?? undefined,
                por_pagina: limite,
            },
            senal,
        ),
    { limite: 25, filtrosIniciales: { estado: 'activo', numero_empleado: '' } },
);

const filtros: DefinicionFiltro[] = [
    {
        clave: 'numero_empleado',
        etiqueta: 'Número de empleado',
        tipo: 'texto',
        marcador: 'Número exacto',
    },
    {
        clave: 'estado',
        etiqueta: 'Estado',
        tipo: 'seleccion',
        opciones: [
            { valor: 'activo', etiqueta: 'Activos' },
            { valor: 'suspendido', etiqueta: 'Suspendidos' },
            { valor: 'baja', etiqueta: 'Dados de baja' },
        ],
    },
];

const columnas: Columna<Colaborador>[] = [
    { clave: 'nombre_completo', etiqueta: 'Nombre', ocultable: false },
    { clave: 'numero_empleado', etiqueta: 'Empleado', tipo: 'clave' },
    { clave: 'puesto.nombre', etiqueta: 'Puesto' },
    { clave: 'estado', etiqueta: 'Estado' },
    { clave: 'fecha_alta', etiqueta: 'Alta', tipo: 'fecha' },
    { clave: 'fecha_baja', etiqueta: 'Baja', tipo: 'fecha', visible: false },
    { clave: 'origen', etiqueta: 'Origen' },
    { clave: 'tiene_usuario', etiqueta: 'Acceso', visible: false },
    { clave: 'acciones', etiqueta: '', ocultable: false, alinear: 'derecha' },
];

const puestos = useConsulta(
    (s) =>
        colaboradoresApi.puestos(s).then((r) => r.data.filter((p) => p.activo)),
    {
        inmediata: puede('personas.puesto.ver'),
    },
);

// ── Alta / edición ────────────────────────────────────────────────────────
const panel = ref(false);
const editando = ref<Colaborador | null>(null);
const persona = ref<Persona | null>(null);
const numero = ref('');
const puesto = ref('');
const fechaAlta = ref(hoyIso());
const errores = ref<Record<string, string>>({});
const errorPanel = ref<unknown>(null);
const guardando = ref(false);

function abrirAlta(): void {
    editando.value = null;
    persona.value = null;
    numero.value = '';
    puesto.value = '';
    fechaAlta.value = hoyIso();
    errores.value = {};
    errorPanel.value = null;
    panel.value = true;
}

function abrirEdicion(c: Colaborador): void {
    editando.value = c;
    numero.value = c.numero_empleado;
    puesto.value = c.puesto?.uuid ?? '';
    errores.value = {};
    errorPanel.value = null;
    panel.value = true;
}

async function guardar(): Promise<void> {
    errores.value = {};

    if (!editando.value && !persona.value) {
        errores.value.persona_uuid = 'Elige a la persona que será colaborador.';
    }

    if (!numero.value.trim()) {
        errores.value.numero_empleado = 'Falta el número de empleado.';
    }

    if (Object.keys(errores.value).length || guardando.value) {
        return;
    }

    guardando.value = true;
    errorPanel.value = null;

    try {
        if (editando.value) {
            await colaboradoresApi.editar(editando.value.uuid, {
                numero_empleado: numero.value.trim(),
                puesto_uuid: puesto.value || null,
            });
            toast.success('Colaborador actualizado');
        } else {
            await colaboradoresApi.crear({
                persona_uuid: persona.value!.uuid,
                numero_empleado: numero.value.trim(),
                puesto_uuid: puesto.value || null,
                fecha_alta: fechaAlta.value || null,
            });
            toast.success('Colaborador dado de alta');
        }

        panel.value = false;
        await tabla.recargar();
    } catch (e) {
        if (e instanceof ErrorApi && Object.keys(e.campos).length) {
            errores.value = e.campos;
        } else {
            errorPanel.value = e;
        }
    } finally {
        guardando.value = false;
    }
}

// ── Baja / reactivación ───────────────────────────────────────────────────
const baja = ref<Colaborador | null>(null);
const fechaBaja = ref(hoyIso());
const reactivar = ref<Colaborador | null>(null);
const procesando = ref(false);
const errorAccion = ref<unknown>(null);

async function confirmarBaja(motivo: string): Promise<void> {
    if (!baja.value) {
        return;
    }

    procesando.value = true;
    errorAccion.value = null;

    try {
        await colaboradoresApi.baja(baja.value.uuid, {
            fecha_baja: fechaBaja.value,
            motivo,
        });
        toast.success(
            'Colaborador dado de baja. Sus accesos quedaron revocados.',
        );
        baja.value = null;
        await tabla.recargar();
    } catch (e) {
        errorAccion.value = e;
    } finally {
        procesando.value = false;
    }
}

async function confirmarReactivar(): Promise<void> {
    if (!reactivar.value) {
        return;
    }

    procesando.value = true;
    errorAccion.value = null;

    try {
        await colaboradoresApi.reactivar(reactivar.value.uuid);
        toast.success('Colaborador reactivado');
        reactivar.value = null;
        await tabla.recargar();
    } catch (e) {
        errorAccion.value = e;
    } finally {
        procesando.value = false;
    }
}

// ── People ────────────────────────────────────────────────────────────────
const sincronizando = ref(false);
const resumen = ref<ResumenSincronizacionPeople | null>(null);

async function sincronizar(): Promise<void> {
    if (sincronizando.value) {
        return;
    }

    sincronizando.value = true;

    try {
        resumen.value = (await colaboradoresApi.sincronizarPeople()).data;
        toast.success('Colaboradores al día con People');
        await tabla.recargar();
    } catch (e) {
        toast.error(mensajeDeError(e));
    } finally {
        sincronizando.value = false;
    }
}

const cifrasResumen = computed(() =>
    resumen.value
        ? [
              { etiqueta: 'Altas', valor: resumen.value.altas },
              { etiqueta: 'Cambios', valor: resumen.value.cambios },
              { etiqueta: 'Bajas', valor: resumen.value.bajas },
              {
                  etiqueta: 'Reactivaciones',
                  valor: resumen.value.reactivaciones,
              },
              { etiqueta: 'Sin cambios', valor: resumen.value.sin_cambios },
              {
                  etiqueta: 'Por revisar',
                  valor: resumen.value.errores + resumen.value.omitidos,
              },
          ]
        : [],
);

function filtrar(clave: string, valor: string): void {
    tabla.filtros[clave] = valor;
}

const ROL_ESTADO = {
    activo: 'positivo',
    suspendido: 'pendiente',
    baja: 'neutro',
} as const;
const ETIQUETA_ESTADO = {
    activo: 'Activo',
    suspendido: 'Suspendido',
    baja: 'Baja',
} as const;
</script>

<template>
    <Head title="Colaboradores" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <PestanasModulo
            id="personas"
            etiqueta="Módulo de personas"
            :pestanas="PESTANAS_PERSONAS"
        />

        <EncabezadoPagina titulo="Colaboradores">
            <template #acciones>
                <PermisoGate permiso="personas.colaborador.sincronizar_people">
                    <Button
                        variant="outline"
                        :disabled="sincronizando"
                        :aria-busy="sincronizando"
                        @click="sincronizar"
                    >
                        <RefreshCw
                            :class="['size-4', sincronizando && 'animate-spin']"
                            aria-hidden="true"
                        />
                        {{
                            sincronizando
                                ? 'Sincronizando…'
                                : 'Sincronizar con People'
                        }}
                    </Button>
                </PermisoGate>
                <PermisoGate permiso="personas.colaborador.crear">
                    <Button @click="abrirAlta">
                        <UserPlus class="size-4" aria-hidden="true" />
                        Nuevo colaborador
                    </Button>
                </PermisoGate>
            </template>
        </EncabezadoPagina>

        <Transition name="deslizar">
            <section
                v-if="resumen"
                class="rounded-xl border bg-card p-4"
                aria-label="Resultado de la sincronización con People"
            >
                <div class="grid grid-cols-3 gap-3 sm:grid-cols-6">
                    <div
                        v-for="(c, i) in cifrasResumen"
                        :key="c.etiqueta"
                        class="animate-entrar"
                        :style="{ animationDelay: `${i * 40}ms` }"
                    >
                        <p class="text-meta text-muted-foreground">
                            {{ c.etiqueta }}
                        </p>
                        <p class="text-cifra-lg">
                            {{ formatearEntero(c.valor) }}
                        </p>
                    </div>
                </div>
            </section>
        </Transition>

        <TablaDatos
            id-tabla="colaboradores"
            etiqueta="Colaboradores"
            :columnas="columnas"
            :filas="tabla.filas.value"
            :cargando="tabla.cargando.value"
            :error="tabla.error.value"
            :filtros="tabla.filtros"
            :definiciones-filtro="filtros"
            :filtro-contrato="null"
            :pagina="tabla.pagina.value"
            :hay-siguiente="tabla.haySiguiente.value"
            :hay-anterior="tabla.hayAnterior.value"
            :clave-fila="(c) => c.uuid"
            titulo-vacio="Sin colaboradores"
            @filtrar="filtrar"
            @limpiar-filtros="tabla.limpiarFiltros"
            @siguiente="tabla.siguiente"
            @anterior="tabla.anterior"
            @reintentar="tabla.recargar"
            @seleccionar="(c) => router.visit(`/personas/${c.persona_uuid}`)"
        >
            <template #celda-estado="{ fila }">
                <InsigniaEstado
                    :estado="fila.estado"
                    :rol="ROL_ESTADO[fila.estado]"
                    :etiqueta="ETIQUETA_ESTADO[fila.estado]"
                />
            </template>
            <template #celda-origen="{ fila }">
                <span
                    v-if="fila.origen === 'people'"
                    class="inline-flex items-center gap-1.5 text-sm"
                >
                    <CloudDownload
                        class="size-3.5 text-primary"
                        aria-hidden="true"
                    />
                    People
                    <span
                        v-if="fila.sincronizado_en"
                        class="text-xs text-muted-foreground"
                        >· <Fecha :valor="fila.sincronizado_en" modo="relativo"
                    /></span>
                </span>
                <span v-else class="text-sm text-muted-foreground"
                    >Captura manual</span
                >
            </template>
            <template #celda-tiene_usuario="{ fila }">{{
                fila.tiene_usuario ? 'Con acceso' : 'Sin acceso'
            }}</template>
            <template #celda-acciones="{ fila }">
                <span
                    class="flex justify-end gap-1"
                    @click.stop
                    @keydown.enter.stop
                >
                    <PermisoGate permiso="personas.colaborador.editar">
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            :aria-label="`Editar a ${fila.nombre_completo}`"
                            @click="abrirEdicion(fila)"
                        >
                            <Pencil class="size-4" aria-hidden="true" />
                        </Button>
                    </PermisoGate>
                    <PermisoGate
                        v-if="fila.estado !== 'baja'"
                        permiso="personas.colaborador.dar_baja"
                    >
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            class="text-negativo hover:text-negativo"
                            :aria-label="`Dar de baja a ${fila.nombre_completo}`"
                            @click="
                                ((fechaBaja = hoyIso()),
                                (errorAccion = null),
                                (baja = fila))
                            "
                        >
                            <UserMinus class="size-4" aria-hidden="true" />
                        </Button>
                    </PermisoGate>
                    <PermisoGate
                        v-else
                        permiso="personas.colaborador.reactivar"
                    >
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            :aria-label="`Reactivar a ${fila.nombre_completo}`"
                            @click="((errorAccion = null), (reactivar = fila))"
                        >
                            <RotateCcw class="size-4" aria-hidden="true" />
                        </Button>
                    </PermisoGate>
                </span>
            </template>
        </TablaDatos>

        <PanelDetalle
            v-model:abierto="panel"
            :titulo="editando ? 'Editar colaborador' : 'Nuevo colaborador'"
            :descripcion="editando?.nombre_completo"
            ancho="md"
        >
            <form
                id="form-colaborador"
                class="space-y-4"
                novalidate
                @submit.prevent="guardar"
            >
                <Campo
                    v-if="!editando"
                    id="c-persona"
                    etiqueta="Persona"
                    :error="errores.persona_uuid"
                >
                    <BuscadorPersona
                        id="c-persona"
                        v-model="persona"
                        :invalido="!!errores.persona_uuid"
                    />
                </Campo>
                <Campo
                    id="c-numero"
                    etiqueta="Número de empleado"
                    :error="errores.numero_empleado"
                >
                    <Input
                        id="c-numero"
                        v-model="numero"
                        class="clave"
                        maxlength="40"
                        :aria-invalid="!!errores.numero_empleado"
                    />
                </Campo>
                <Campo
                    id="c-puesto"
                    etiqueta="Puesto"
                    opcional
                    :error="errores.puesto_uuid"
                >
                    <select
                        id="c-puesto"
                        v-model="puesto"
                        class="h-9 w-full rounded-md border border-input bg-card px-2 text-sm"
                    >
                        <option value="">Sin puesto</option>
                        <option
                            v-for="p in puestos.datos.value ?? []"
                            :key="p.uuid"
                            :value="p.uuid"
                        >
                            {{ p.nombre }}
                        </option>
                    </select>
                </Campo>
                <Campo
                    v-if="!editando"
                    id="c-alta"
                    etiqueta="Fecha de alta"
                    :error="errores.fecha_alta"
                >
                    <Input id="c-alta" v-model="fechaAlta" type="date" />
                </Campo>
                <EstadoError v-if="errorPanel" :error="errorPanel" compacto />
            </form>
            <template #acciones>
                <Button
                    variant="outline"
                    :disabled="guardando"
                    @click="panel = false"
                    >Cancelar</Button
                >
                <Button
                    type="submit"
                    form="form-colaborador"
                    class="min-w-32"
                    :disabled="guardando"
                >
                    <Loader2
                        v-if="guardando"
                        class="size-4 animate-spin"
                        aria-hidden="true"
                    />
                    {{
                        guardando
                            ? 'Guardando…'
                            : editando
                              ? 'Guardar cambios'
                              : 'Dar de alta'
                    }}
                </Button>
            </template>
        </PanelDetalle>

        <DialogoConfirmar
            :abierto="baja !== null"
            titulo="Dar de baja"
            texto-confirmar="Dar de baja"
            destructivo
            pedir-motivo
            :motivo-minimo="5"
            :procesando="procesando"
            :error="errorAccion"
            @update:abierto="(v) => !v && (baja = null)"
            @confirmar="confirmarBaja"
        >
            <div v-if="baja" class="space-y-3 text-sm">
                <p>
                    <span class="font-medium">{{ baja.nombre_completo }}</span>
                    perderá sus accesos, cajas y dispositivos.
                </p>
                <Campo id="c-fecha-baja" etiqueta="Fecha de baja">
                    <Input id="c-fecha-baja" v-model="fechaBaja" type="date" />
                </Campo>
            </div>
        </DialogoConfirmar>

        <DialogoConfirmar
            :abierto="reactivar !== null"
            titulo="Reactivar colaborador"
            texto-confirmar="Reactivar"
            :procesando="procesando"
            :error="errorAccion"
            @update:abierto="(v) => !v && (reactivar = null)"
            @confirmar="confirmarReactivar"
        >
            <p v-if="reactivar" class="text-sm">
                {{ reactivar.nombre_completo }} ·
                {{ reactivar.numero_empleado }}
            </p>
        </DialogoConfirmar>
    </div>
</template>
