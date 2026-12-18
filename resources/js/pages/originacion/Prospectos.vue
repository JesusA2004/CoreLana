<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import { Loader2, Phone, Mail, UserPlus, UserRoundCheck } from '@lucide/vue';
import { toast } from 'vue-sonner';
import {
    CLASE_AREA,
    CLASE_CAMPO,
    CLASE_ETIQUETA,
} from '@/components/originacion/estilos';
import {
    ORIGENES_PROSPECTO,
    etiquetaCatalogo,
} from '@/components/originacion/flujo';
import CampoMonto from '@/components/nucleo/CampoMonto.vue';
import DialogoConfirmar from '@/components/nucleo/DialogoConfirmar.vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import Monto from '@/components/nucleo/Monto.vue';
import PanelDetalle from '@/components/nucleo/PanelDetalle.vue';
import TablaDatos from '@/components/nucleo/tabla/TablaDatos.vue';
import type {
    Columna,
    DefinicionFiltro,
} from '@/components/nucleo/tabla/tipos';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useAccionUnica } from '@/composables/useAccionUnica';
import { usePermisos } from '@/composables/usePuede';
import { useTablaCursor } from '@/composables/useTablaCursor';
import { api, ErrorApi, mensajeDeError } from '@/lib/api';
import { originacionApi } from '@/lib/api/originacion';
import type { EstadoProspecto, Prospecto } from '@/lib/api/originacion';
import type { RolEstado } from '@/lib/estados';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Originación', href: '/originacion/solicitudes' },
            { title: 'Prospectos', href: '/originacion/prospectos' },
        ],
    },
});

const { puede } = usePermisos();

const ESTADOS: Record<EstadoProspecto, { etiqueta: string; rol: RolEstado }> = {
    nuevo: { etiqueta: 'Nuevo', rol: 'info' },
    contactado: { etiqueta: 'Contactado', rol: 'pendiente' },
    calificado: { etiqueta: 'Calificado', rol: 'positivo' },
    convertido: { etiqueta: 'Convertido', rol: 'positivo' },
    descartado: { etiqueta: 'Descartado', rol: 'revertido' },
};

const tabla = useTablaCursor<Prospecto>(
    ({ cursor, filtros, limite, senal }) =>
        originacionApi.prospectos(
            {
                estado: filtros.estado || undefined,
                origen: filtros.origen || undefined,
                cursor: cursor ?? undefined,
                por_pagina: limite,
            },
            senal,
        ),
    { limite: 25, filtrosIniciales: { estado: '', origen: '' } },
);

const filtros: DefinicionFiltro[] = [
    {
        clave: 'estado',
        etiqueta: 'Estado',
        tipo: 'seleccion',
        opciones: (Object.keys(ESTADOS) as EstadoProspecto[]).map((e) => ({
            valor: e,
            etiqueta: ESTADOS[e].etiqueta,
        })),
    },
    {
        clave: 'origen',
        etiqueta: 'Origen',
        tipo: 'seleccion',
        opciones: ORIGENES_PROSPECTO.map((o) => ({
            valor: o,
            etiqueta: etiquetaCatalogo(o),
        })),
    },
];

const columnas: Columna<Prospecto>[] = [
    { clave: 'nombre_completo', etiqueta: 'Nombre', ocultable: false },
    { clave: 'telefono', etiqueta: 'Teléfono', tipo: 'clave' },
    {
        clave: 'origen',
        etiqueta: 'Origen',
        valor: (p) => etiquetaCatalogo(p.origen),
    },
    { clave: 'estado', etiqueta: 'Estado' },
    { clave: 'monto_interes', etiqueta: 'Monto de interés', tipo: 'monto' },
    { clave: 'creado_en', etiqueta: 'Alta', tipo: 'fecha' },
];

// ── Alta ──────────────────────────────────────────────────────────────────────
const alta = reactive({
    abierto: false,
    nombre: '',
    origen: 'sucursal',
    telefono: '',
    correo: '',
    monto: '',
    notas: '',
});
const crear = useAccionUnica((clave: string) =>
    originacionApi.crearProspecto(
        {
            nombre_completo: alta.nombre.trim(),
            origen: alta.origen,
            telefono: alta.telefono.replace(/[^\d+]/g, '') || null,
            correo: alta.correo.trim() || null,
            monto_interes: alta.monto || null,
            notas: alta.notas.trim() || null,
        },
        clave,
    ),
);
const camposAlta = computed(() =>
    crear.error.value instanceof ErrorApi ? crear.error.value.campos : {},
);

function abrirAlta(): void {
    Object.assign(alta, {
        abierto: true,
        nombre: '',
        origen: 'sucursal',
        telefono: '',
        correo: '',
        monto: '',
        notas: '',
    });
    crear.reiniciar();
}

async function guardarAlta(): Promise<void> {
    if (alta.nombre.trim().length < 3) {
        return;
    }

    if (await crear.ejecutar()) {
        alta.abierto = false;
        toast.success('Prospecto registrado.');
        await tabla.recargar();
    }
}

// ── Detalle ───────────────────────────────────────────────────────────────────
const elegido = ref<Prospecto | null>(null);
const panel = ref(false);
watch(panel, (v) => !v && (conversion.abierta = false));

function abrir(p: Prospecto): void {
    elegido.value = p;
    panel.value = true;
}

const avanzando = ref(false);
async function avanzar(estado: 'contactado' | 'calificado'): Promise<void> {
    if (!elegido.value) {
        return;
    }

    avanzando.value = true;

    try {
        elegido.value = (
            await originacionApi.actualizarProspecto(elegido.value.uuid, {
                estado,
            })
        ).data;
        await tabla.recargar();
    } catch (e) {
        toast.error(mensajeDeError(e));
    } finally {
        avanzando.value = false;
    }
}

const descarte = reactive({
    abierto: false,
    procesando: false,
    error: null as unknown,
});
async function descartar(motivo: string): Promise<void> {
    if (!elegido.value) {
        return;
    }

    descarte.procesando = true;
    descarte.error = null;

    try {
        elegido.value = (
            await originacionApi.descartarProspecto(elegido.value.uuid, motivo)
        ).data;
        descarte.abierto = false;
        await tabla.recargar();
    } catch (e) {
        descarte.error = e;
    } finally {
        descarte.procesando = false;
    }
}

const conversion = reactive({
    abierta: false,
    nombres: '',
    primer: '',
    segundo: '',
    curp: '',
    procesando: false,
    error: null as unknown,
});
const camposConversion = computed(() =>
    conversion.error instanceof ErrorApi ? conversion.error.campos : {},
);

function abrirConversion(): void {
    const partes = (elegido.value?.nombre_completo ?? '').trim().split(/\s+/);
    Object.assign(conversion, {
        abierta: true,
        nombres: partes.slice(0, Math.max(1, partes.length - 2)).join(' '),
        primer: partes.length > 1 ? (partes[partes.length - 2] ?? '') : '',
        segundo: partes.length > 2 ? (partes[partes.length - 1] ?? '') : '',
        curp: '',
        error: null,
    });
}

async function convertir(): Promise<void> {
    if (!elegido.value || conversion.procesando) {
        return;
    }

    conversion.procesando = true;
    conversion.error = null;

    try {
        const r = await api.post<{ data: Prospecto }>(
            `originacion/prospectos/${elegido.value.uuid}/convertir`,
            {
                datos_persona: {
                    tipo: 'fisica',
                    nombres: conversion.nombres.trim(),
                    primer_apellido: conversion.primer.trim(),
                    segundo_apellido: conversion.segundo.trim() || null,
                    curp: conversion.curp.trim().toUpperCase() || null,
                },
            },
        );
        elegido.value = r.data;
        conversion.abierta = false;
        toast.success('Ya es cliente. Puedes capturar su solicitud.');
        await tabla.recargar();
    } catch (e) {
        conversion.error = e;
    } finally {
        conversion.procesando = false;
    }
}

const activo = computed(
    () =>
        elegido.value &&
        !['convertido', 'descartado'].includes(elegido.value.estado),
);
</script>

<template>
    <Head title="Prospectos" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <EncabezadoPagina titulo="Prospectos">
            <template #acciones>
                <Button
                    v-if="puede('originacion.prospecto.crear')"
                    @click="abrirAlta"
                    ><UserPlus class="size-4" aria-hidden="true" />Nuevo
                    prospecto</Button
                >
            </template>
        </EncabezadoPagina>

        <TablaDatos
            id-tabla="originacion-prospectos"
            etiqueta="Prospectos"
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
            titulo-vacio="Aún no hay prospectos"
            @filtrar="(c, v) => (tabla.filtros[c] = v)"
            @limpiar-filtros="tabla.limpiarFiltros"
            @siguiente="tabla.siguiente"
            @anterior="tabla.anterior"
            @reintentar="tabla.recargar"
            @seleccionar="abrir"
        >
            <template #celda-estado="{ fila }">
                <InsigniaEstado
                    :estado="fila.estado"
                    :etiqueta="ESTADOS[fila.estado]?.etiqueta"
                    :rol="ESTADOS[fila.estado]?.rol"
                />
            </template>
        </TablaDatos>
    </div>

    <PanelDetalle
        v-if="elegido"
        v-model:abierto="panel"
        :titulo="elegido.nombre_completo"
        ancho="md"
    >
        <template #antes>
            <InsigniaEstado
                class="mb-1 self-start"
                :estado="elegido.estado"
                :etiqueta="ESTADOS[elegido.estado]?.etiqueta"
                :rol="ESTADOS[elegido.estado]?.rol"
            />
        </template>

        <dl class="grid grid-cols-2 gap-y-2.5 text-sm">
            <dt class="flex items-center gap-1.5 text-muted-foreground">
                <Phone class="size-3.5" aria-hidden="true" />Teléfono
            </dt>
            <dd class="text-right clave">{{ elegido.telefono ?? '—' }}</dd>
            <dt class="flex items-center gap-1.5 text-muted-foreground">
                <Mail class="size-3.5" aria-hidden="true" />Correo
            </dt>
            <dd class="truncate text-right">{{ elegido.correo ?? '—' }}</dd>
            <dt class="text-muted-foreground">Origen</dt>
            <dd class="text-right">{{ etiquetaCatalogo(elegido.origen) }}</dd>
            <dt class="text-muted-foreground">Monto de interés</dt>
            <dd class="text-right"><Monto :valor="elegido.monto_interes" /></dd>
            <dt class="text-muted-foreground">Alta</dt>
            <dd class="text-right">
                <Fecha :valor="elegido.creado_en" modo="fecha_hora" />
            </dd>
            <template v-if="elegido.convertido_en">
                <dt class="text-muted-foreground">Convertido</dt>
                <dd class="text-right">
                    <Fecha :valor="elegido.convertido_en" modo="fecha_hora" />
                </dd>
            </template>
        </dl>
        <p
            v-if="elegido.notas"
            class="rounded-md bg-muted/50 p-3 text-sm whitespace-pre-line"
        >
            {{ elegido.notas }}
        </p>
        <p
            v-if="elegido.motivo_descarte"
            class="rounded-md bg-revertido-tenue p-3 text-sm text-revertido"
        >
            {{ elegido.motivo_descarte }}
        </p>

        <form
            v-if="conversion.abierta"
            class="animate-entrar space-y-3 rounded-lg border bg-card p-4"
            @submit.prevent="convertir"
        >
            <h3 class="text-sm font-semibold">Datos del cliente</h3>
            <div class="space-y-1.5">
                <label for="cv-nombres" :class="CLASE_ETIQUETA"
                    >Nombre(s)</label
                >
                <input
                    id="cv-nombres"
                    v-model="conversion.nombres"
                    :class="CLASE_CAMPO"
                    :aria-invalid="
                        Boolean(camposConversion['datos_persona.nombres']) ||
                        undefined
                    "
                />
                <p
                    v-if="camposConversion['datos_persona.nombres']"
                    class="text-xs text-negativo"
                >
                    {{ camposConversion['datos_persona.nombres'] }}
                </p>
            </div>
            <div class="grid grid-cols-2 gap-3">
                <div class="space-y-1.5">
                    <label for="cv-primer" :class="CLASE_ETIQUETA"
                        >Primer apellido</label
                    >
                    <input
                        id="cv-primer"
                        v-model="conversion.primer"
                        :class="CLASE_CAMPO"
                        :aria-invalid="
                            Boolean(
                                camposConversion[
                                    'datos_persona.primer_apellido'
                                ],
                            ) || undefined
                        "
                    />
                </div>
                <div class="space-y-1.5">
                    <label for="cv-segundo" :class="CLASE_ETIQUETA"
                        >Segundo apellido</label
                    >
                    <input
                        id="cv-segundo"
                        v-model="conversion.segundo"
                        :class="CLASE_CAMPO"
                    />
                </div>
            </div>
            <div class="space-y-1.5">
                <label for="cv-curp" :class="CLASE_ETIQUETA"
                    >CURP (opcional)</label
                >
                <input
                    id="cv-curp"
                    v-model="conversion.curp"
                    maxlength="18"
                    :class="['clave uppercase', CLASE_CAMPO]"
                    :aria-invalid="
                        Boolean(camposConversion['datos_persona.curp']) ||
                        undefined
                    "
                />
                <p
                    v-if="camposConversion['datos_persona.curp']"
                    class="text-xs text-negativo"
                >
                    {{ camposConversion['datos_persona.curp'] }}
                </p>
            </div>
            <EstadoError
                v-if="conversion.error && !Object.keys(camposConversion).length"
                :error="conversion.error"
                compacto
            />
            <div class="flex justify-end gap-2">
                <Button
                    type="button"
                    variant="ghost"
                    @click="conversion.abierta = false"
                    >Cancelar</Button
                >
                <Button
                    type="submit"
                    :disabled="
                        conversion.procesando ||
                        !conversion.nombres.trim() ||
                        !conversion.primer.trim()
                    "
                >
                    <Loader2
                        v-if="conversion.procesando"
                        class="size-4 animate-spin"
                        aria-hidden="true"
                    />Convertir en cliente
                </Button>
            </div>
        </form>

        <template #acciones>
            <template v-if="activo">
                <Button
                    v-if="puede('originacion.prospecto.descartar')"
                    variant="ghost"
                    class="mr-auto text-negativo"
                    @click="descarte.abierto = true"
                    >Descartar</Button
                >
                <Button
                    v-if="
                        puede('originacion.prospecto.editar') &&
                        elegido.estado === 'nuevo'
                    "
                    variant="outline"
                    :disabled="avanzando"
                    @click="avanzar('contactado')"
                >
                    Marcar contactado
                </Button>
                <Button
                    v-if="
                        puede('originacion.prospecto.editar') &&
                        elegido.estado === 'contactado'
                    "
                    variant="outline"
                    :disabled="avanzando"
                    @click="avanzar('calificado')"
                >
                    Marcar calificado
                </Button>
                <Button
                    v-if="
                        puede('originacion.prospecto.convertir') &&
                        !conversion.abierta
                    "
                    @click="abrirConversion"
                >
                    <UserRoundCheck
                        class="size-4"
                        aria-hidden="true"
                    />Convertir en cliente
                </Button>
            </template>
        </template>
    </PanelDetalle>

    <Dialog
        :open="alta.abierto"
        @update:open="
            (v: boolean) => !crear.procesando.value && (alta.abierto = v)
        "
    >
        <DialogContent class="max-w-lg shadow-e2">
            <DialogHeader>
                <DialogTitle>Nuevo prospecto</DialogTitle>
                <DialogDescription class="sr-only"
                    >Registro de un prospecto</DialogDescription
                >
            </DialogHeader>
            <form
                class="grid gap-4 sm:grid-cols-2"
                @submit.prevent="guardarAlta"
            >
                <div class="space-y-1.5 sm:col-span-2">
                    <label for="np-nombre" :class="CLASE_ETIQUETA"
                        >Nombre completo</label
                    >
                    <input
                        id="np-nombre"
                        v-model="alta.nombre"
                        :class="CLASE_CAMPO"
                        autocomplete="off"
                        :aria-invalid="
                            Boolean(camposAlta.nombre_completo) || undefined
                        "
                    />
                    <p
                        v-if="camposAlta.nombre_completo"
                        class="text-xs text-negativo"
                    >
                        {{ camposAlta.nombre_completo }}
                    </p>
                </div>
                <div class="space-y-1.5">
                    <label for="np-tel" :class="CLASE_ETIQUETA">Teléfono</label>
                    <input
                        id="np-tel"
                        v-model="alta.telefono"
                        type="tel"
                        inputmode="tel"
                        :class="['clave', CLASE_CAMPO]"
                        :aria-invalid="
                            Boolean(camposAlta.telefono) || undefined
                        "
                    />
                    <p v-if="camposAlta.telefono" class="text-xs text-negativo">
                        {{ camposAlta.telefono }}
                    </p>
                </div>
                <div class="space-y-1.5">
                    <label for="np-correo" :class="CLASE_ETIQUETA"
                        >Correo</label
                    >
                    <input
                        id="np-correo"
                        v-model="alta.correo"
                        type="email"
                        :class="CLASE_CAMPO"
                        :aria-invalid="Boolean(camposAlta.correo) || undefined"
                    />
                    <p v-if="camposAlta.correo" class="text-xs text-negativo">
                        {{ camposAlta.correo }}
                    </p>
                </div>
                <div class="space-y-1.5">
                    <label for="np-origen" :class="CLASE_ETIQUETA"
                        >Origen</label
                    >
                    <select
                        id="np-origen"
                        v-model="alta.origen"
                        :class="CLASE_CAMPO"
                    >
                        <option
                            v-for="o in ORIGENES_PROSPECTO"
                            :key="o"
                            :value="o"
                        >
                            {{ etiquetaCatalogo(o) }}
                        </option>
                    </select>
                </div>
                <div class="space-y-1.5">
                    <label for="np-monto" :class="CLASE_ETIQUETA"
                        >Monto de interés</label
                    >
                    <CampoMonto
                        id="np-monto"
                        v-model="alta.monto"
                        :invalido="Boolean(camposAlta.monto_interes)"
                    />
                </div>
                <div class="space-y-1.5 sm:col-span-2">
                    <label for="np-notas" :class="CLASE_ETIQUETA">Notas</label>
                    <textarea
                        id="np-notas"
                        v-model="alta.notas"
                        rows="3"
                        maxlength="2000"
                        :class="CLASE_AREA"
                    />
                </div>
                <EstadoError
                    v-if="crear.error.value && !Object.keys(camposAlta).length"
                    :error="crear.error.value"
                    compacto
                    class="sm:col-span-2"
                />
                <button type="submit" class="hidden" />
            </form>
            <DialogFooter class="items-center gap-2">
                <p
                    v-if="alta.nombre.trim().length < 3"
                    class="mr-auto text-xs text-muted-foreground"
                >
                    Falta el nombre completo.
                </p>
                <Button
                    variant="outline"
                    :disabled="crear.procesando.value"
                    @click="alta.abierto = false"
                    >Cancelar</Button
                >
                <Button
                    :disabled="
                        crear.procesando.value || alta.nombre.trim().length < 3
                    "
                    @click="guardarAlta"
                >
                    <Loader2
                        v-if="crear.mostrarEspera.value"
                        class="size-4 animate-spin"
                        aria-hidden="true"
                    />{{ crear.procesando.value ? 'Procesando…' : 'Registrar' }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>

    <DialogoConfirmar
        v-model:abierto="descarte.abierto"
        titulo="Descartar prospecto"
        texto-confirmar="Descartar"
        destructivo
        pedir-motivo
        :motivo-minimo="3"
        :procesando="descarte.procesando"
        :error="descarte.error"
        @confirmar="descartar"
    />
</template>
