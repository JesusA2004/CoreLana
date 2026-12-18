<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';
import { ChartColumn, Plus, Receipt } from '@lucide/vue';
import { toast } from 'vue-sonner';
import CapturaGasto from '@/components/gastos/CapturaGasto.vue';
import DetalleGasto from '@/components/gastos/DetalleGasto.vue';
import { ROL_ESTADO } from '@/components/gastos/estados';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import PanelDetalle from '@/components/nucleo/PanelDetalle.vue';
import TablaDatos from '@/components/nucleo/tabla/TablaDatos.vue';
import type { Columna, DefinicionFiltro } from '@/components/nucleo/tabla/tipos';
import { Button } from '@/components/ui/button';
import { useConsulta } from '@/composables/useConsulta';
import { usePuede } from '@/composables/usePuede';
import { useTablaCursor } from '@/composables/useTablaCursor';
import { gastosApi } from '@/lib/api/gastos';
import type { EstadoGasto, Gasto, MedioPagoGasto } from '@/lib/api/gastos';
import { organizacionApi } from '@/lib/api/reportes';
import { humanizar } from '@/lib/estados';

defineOptions({ layout: { breadcrumbs: [{ title: 'Gastos', href: '/gastos' }] } });

const puedeCrear = usePuede('gastos.gasto.crear');
const puedeResumen = usePuede('gastos.reporte.ver');

const sucursales = useConsulta((s) => organizacionApi.sucursales(s).then((r) => r.data).catch(() => []));

const tabla = useTablaCursor<Gasto>(
    ({ cursor, filtros, limite, senal }) =>
        gastosApi.listar(
            {
                estado: filtros.estado || undefined,
                sucursal: filtros.sucursal || undefined,
                desde: filtros.desde || undefined,
                hasta: filtros.hasta || undefined,
                propios: filtros.propios === '1' || undefined,
                cursor: cursor ?? undefined,
                por_pagina: limite,
            },
            senal,
        ),
    { limite: 25, filtrosIniciales: { estado: '', sucursal: '', desde: '', hasta: '', propios: '' } },
);

const ESTADOS: EstadoGasto[] = ['borrador', 'solicitado', 'autorizado', 'pagado', 'comprobado', 'rechazado', 'cancelado', 'reversado'];

const filtros = computed<DefinicionFiltro[]>(() => [
    { clave: 'estado', etiqueta: 'Estado', tipo: 'seleccion', opciones: ESTADOS.map((e) => ({ valor: e, etiqueta: humanizar(e) })) },
    {
        clave: 'sucursal',
        etiqueta: 'Sucursal',
        tipo: 'seleccion',
        opciones: (sucursales.datos.value ?? []).map((s) => ({ valor: s.uuid, etiqueta: s.nombre })),
    },
    { clave: 'desde', etiqueta: 'Desde', tipo: 'fecha' },
    { clave: 'hasta', etiqueta: 'Hasta', tipo: 'fecha' },
    { clave: 'propios', etiqueta: 'Quién', tipo: 'seleccion', opciones: [{ valor: '1', etiqueta: 'Solo los míos' }] },
]);

const columnas: Columna<Gasto>[] = [
    { clave: 'folio', etiqueta: 'Folio', tipo: 'clave', ocultable: false },
    { clave: 'fecha_gasto', etiqueta: 'Fecha', tipo: 'fecha' },
    { clave: 'concepto', etiqueta: 'Concepto' },
    { clave: 'categoria.nombre', etiqueta: 'Categoría' },
    { clave: 'sucursal.nombre', etiqueta: 'Sucursal' },
    { clave: 'solicitante.nombre', etiqueta: 'Solicitó', visible: false },
    { clave: 'estado', etiqueta: 'Estado', tipo: 'estado' },
    { clave: 'total', etiqueta: 'Total', tipo: 'monto', moneda: (g) => g.moneda },
    { clave: 'monto_empresa', etiqueta: 'A cargo empresa', tipo: 'monto', moneda: (g) => g.moneda, visible: false },
];

function filtrar(clave: string, valor: string): void {
    tabla.filtros[clave] = valor;
}

// Panel: captura o detalle
const capturando = ref(false);
const medioInicial = ref<MedioPagoGasto>('efectivo_caja');
const seleccionado = ref<Gasto | null>(null);
const abiertoDetalle = computed({
    get: () => seleccionado.value !== null,
    set: (v: boolean) => {
        if (!v) {
            seleccionado.value = null;
        }
    },
});

function creado(g: Gasto): void {
    capturando.value = false;
    toast.success(g.estado === 'solicitado' ? `Gasto ${g.folio} enviado a autorización.` : `Gasto ${g.folio} guardado.`);
    void tabla.recargar();
    seleccionado.value = g;
}

function cambiado(): void {
    void tabla.recargar();
}

// /gastos?nuevo=1&desde=caja abre la captura pagando con el efectivo de la caja.
onMounted(() => {
    const p = new URL(window.location.href).searchParams;

    if (p.get('nuevo') === '1' && puedeCrear.value) {
        medioInicial.value = p.get('desde') === 'caja' ? 'efectivo_caja' : 'transferencia';
        capturando.value = true;
    }
});
</script>

<template>
    <Head title="Gastos" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <EncabezadoPagina titulo="Gastos">
            <template #acciones>
                <Button v-if="puedeResumen" variant="outline" as-child>
                    <Link href="/gastos/resumen"><ChartColumn class="size-4" aria-hidden="true" />Resumen y costos</Link>
                </Button>
                <Button v-if="puedeCrear" @click="capturando = true"><Plus class="size-4" aria-hidden="true" />Registrar gasto</Button>
            </template>
        </EncabezadoPagina>

        <TablaDatos
            id-tabla="gastos-indice"
            etiqueta="Gastos"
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
            titulo-vacio="Aún no hay gastos"
            @filtrar="filtrar"
            @limpiar-filtros="tabla.limpiarFiltros"
            @siguiente="tabla.siguiente"
            @anterior="tabla.anterior"
            @reintentar="tabla.recargar"
            @seleccionar="(g) => (seleccionado = g)"
        >
            <template #celda-estado="{ fila }">
                <InsigniaEstado :estado="fila.estado" :rol="ROL_ESTADO[fila.estado]" :etiqueta="humanizar(fila.estado)" />
            </template>
        </TablaDatos>
    </div>

    <PanelDetalle v-model:abierto="capturando" titulo="Registrar gasto" ancho="xl">
        <template #antes><Receipt class="size-5 text-primary" aria-hidden="true" /></template>
        <CapturaGasto v-if="capturando" :medio-inicial="medioInicial" @creado="creado" />
    </PanelDetalle>

    <PanelDetalle v-model:abierto="abiertoDetalle" :titulo="seleccionado?.concepto ?? ''" ancho="lg">
        <DetalleGasto v-if="seleccionado" :key="seleccionado.uuid" :gasto="seleccionado" @cambiado="cambiado" />
    </PanelDetalle>
</template>
