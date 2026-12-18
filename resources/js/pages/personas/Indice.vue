<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { Building2, Plus, UserRound } from '@lucide/vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import PermisoGate from '@/components/nucleo/PermisoGate.vue';
import TablaDatos from '@/components/nucleo/tabla/TablaDatos.vue';
import type {
    Columna,
    DefinicionFiltro,
} from '@/components/nucleo/tabla/tipos';
import FormularioPersona from '@/components/personas/FormularioPersona.vue';
import { PESTANAS_PERSONAS } from '@/components/personas/pestanas';
import PestanasModulo from '@/components/seguridad/PestanasModulo.vue';
import { Button } from '@/components/ui/button';
import { useTablaCursor } from '@/composables/useTablaCursor';
import { personasApi } from '@/lib/api/personas';
import type { Persona } from '@/lib/api/personas';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Personas', href: '/personas' }] },
});

const tabla = useTablaCursor<Persona>(
    ({ cursor, filtros, limite, senal }) => {
        const curp = filtros.curp?.trim() ?? '';
        const rfc = filtros.rfc?.trim() ?? '';

        return personasApi.buscar(
            {
                q:
                    filtros.q && filtros.q.trim().length >= 3
                        ? filtros.q.trim()
                        : undefined,
                tipo: filtros.tipo || undefined,
                curp: curp.length === 18 ? curp.toUpperCase() : undefined,
                rfc: rfc.length >= 12 ? rfc.toUpperCase() : undefined,
                cursor: cursor ?? undefined,
                por_pagina: limite,
            },
            senal,
        );
    },
    { limite: 25, filtrosIniciales: { q: '', tipo: '', curp: '', rfc: '' } },
);

const filtros: DefinicionFiltro[] = [
    {
        clave: 'q',
        etiqueta: 'Nombre',
        tipo: 'texto',
        marcador: 'Nombre o razón social',
    },
    {
        clave: 'curp',
        etiqueta: 'CURP',
        tipo: 'texto',
        marcador: 'CURP completa',
    },
    { clave: 'rfc', etiqueta: 'RFC', tipo: 'texto', marcador: 'RFC completo' },
    {
        clave: 'tipo',
        etiqueta: 'Tipo',
        tipo: 'seleccion',
        opciones: [
            { valor: 'fisica', etiqueta: 'Persona física' },
            { valor: 'moral', etiqueta: 'Persona moral' },
        ],
    },
];

const columnas: Columna<Persona>[] = [
    { clave: 'nombre_completo', etiqueta: 'Nombre', ocultable: false },
    { clave: 'tipo', etiqueta: 'Tipo' },
    {
        clave: 'identificacion',
        etiqueta: 'CURP / RFC',
        valor: (p) => p.fisica?.curp ?? p.fisica?.rfc ?? p.moral?.rfc ?? '—',
    },
    { clave: 'roles', etiqueta: 'Roles' },
    { clave: 'estado', etiqueta: 'Estado', tipo: 'estado' },
    { clave: 'creado_en', etiqueta: 'Registro', tipo: 'fecha', visible: false },
];

const alta = ref(false);

function filtrar(clave: string, valor: string): void {
    tabla.filtros[clave] = valor;
}

function registrada(p: Persona): void {
    router.visit(`/personas/${p.uuid}`);
}
</script>

<template>
    <Head title="Personas" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <PestanasModulo
            id="personas"
            etiqueta="Módulo de personas"
            :pestanas="PESTANAS_PERSONAS"
        />

        <EncabezadoPagina titulo="Personas">
            <template #acciones>
                <PermisoGate permiso="personas.persona.crear">
                    <Button @click="alta = true">
                        <Plus class="size-4" aria-hidden="true" />
                        Nueva persona
                    </Button>
                </PermisoGate>
            </template>
        </EncabezadoPagina>

        <TablaDatos
            id-tabla="personas-indice"
            etiqueta="Personas"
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
            :clave-fila="(p) => p.uuid"
            titulo-vacio="Aún no hay personas"
            @filtrar="filtrar"
            @limpiar-filtros="tabla.limpiarFiltros"
            @siguiente="tabla.siguiente"
            @anterior="tabla.anterior"
            @reintentar="tabla.recargar"
            @seleccionar="(p) => router.visit(`/personas/${p.uuid}`)"
        >
            <template #celda-nombre_completo="{ fila }">
                <span class="flex items-center gap-2.5">
                    <span
                        class="flex size-7 shrink-0 items-center justify-center rounded-full bg-muted text-muted-foreground"
                    >
                        <component
                            :is="fila.tipo === 'moral' ? Building2 : UserRound"
                            class="size-3.5"
                            aria-hidden="true"
                        />
                    </span>
                    <span class="truncate font-medium">{{
                        fila.nombre_completo
                    }}</span>
                </span>
            </template>
            <template #celda-tipo="{ fila }">{{
                fila.tipo === 'moral' ? 'Moral' : 'Física'
            }}</template>
            <template #celda-identificacion="{ fila }">
                <span class="clave text-muted-foreground">{{
                    fila.fisica?.curp ??
                    fila.fisica?.rfc ??
                    fila.moral?.rfc ??
                    '—'
                }}</span>
            </template>
            <template #celda-roles="{ fila }">
                <span class="flex flex-wrap gap-1">
                    <InsigniaEstado
                        v-if="fila.roles.cliente"
                        estado="cliente"
                        rol="info"
                        :etiqueta="`Cliente ${fila.roles.cliente.numero_cliente}`"
                    />
                    <InsigniaEstado
                        v-if="fila.roles.colaborador"
                        estado="colaborador"
                        :rol="
                            fila.roles.colaborador.estado === 'activo'
                                ? 'positivo'
                                : 'neutro'
                        "
                        :etiqueta="`Colaborador ${fila.roles.colaborador.numero_empleado}`"
                    />
                    <span
                        v-if="!fila.roles.cliente && !fila.roles.colaborador"
                        class="text-muted-foreground"
                        >—</span
                    >
                </span>
            </template>
        </TablaDatos>

        <FormularioPersona v-model:abierto="alta" @guardada="registrada" />
    </div>
</template>
