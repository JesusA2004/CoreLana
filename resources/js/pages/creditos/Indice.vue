<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import TablaDatos from '@/components/nucleo/tabla/TablaDatos.vue';
import type { Columna, DefinicionFiltro } from '@/components/nucleo/tabla/tipos';
import { useTablaCursor } from '@/composables/useTablaCursor';
import { creditosApi } from '@/lib/api/servicios';
import type { Credito } from '@/lib/api/tipos';
import { humanizar, rolPorDiasAtraso } from '@/lib/estados';

defineOptions({ layout: { breadcrumbs: [{ title: 'Cartera', href: '/creditos' }, { title: 'Créditos', href: '/creditos' }] } });

const tabla = useTablaCursor<Credito>(
    ({ cursor, filtros, limite, senal }) => {
        const contrato = (filtros.numero_contrato ?? '').replace(/[^A-Za-z0-9]/g, '');

        return creditosApi.listar(
            {
                numero_contrato: contrato ? `${contrato}*` : undefined,
                nombre: filtros.nombre && filtros.nombre.length >= 3 ? filtros.nombre : undefined,
                estado: filtros.estado ? [filtros.estado] : undefined,
                tramo: filtros.tramo || undefined,
                cursor: cursor ?? undefined,
                por_pagina: limite,
            },
            senal,
        );
    },
    { limite: 50, filtrosIniciales: { numero_contrato: '', nombre: '', estado: '', tramo: '' } },
);

const filtros: DefinicionFiltro[] = [
    { clave: 'nombre', etiqueta: 'Cliente', tipo: 'texto', marcador: 'Nombre del cliente' },
    {
        clave: 'estado',
        etiqueta: 'Estado',
        tipo: 'seleccion',
        opciones: ['vigente', 'vencido', 'pendiente_desembolso', 'liquidado', 'reestructurado', 'castigado', 'cancelado'].map((v) => ({
            valor: v,
            etiqueta: humanizar(v),
        })),
    },
    {
        clave: 'tramo',
        etiqueta: 'Atraso',
        tipo: 'seleccion',
        opciones: [
            { valor: '0', etiqueta: 'Al corriente' },
            { valor: '1-30', etiqueta: '1 a 30 días' },
            { valor: '31-60', etiqueta: '31 a 60 días' },
            { valor: '61-90', etiqueta: '61 a 90 días' },
            { valor: '91-120', etiqueta: '91 a 120 días' },
            { valor: '>120', etiqueta: 'Más de 120 días' },
        ],
    },
];

const columnas: Columna<Credito>[] = [
    { clave: 'numero_contrato', etiqueta: 'Contrato', tipo: 'clave', ocultable: false },
    { clave: 'cliente.nombre', etiqueta: 'Cliente' },
    { clave: 'sucursal.nombre', etiqueta: 'Sucursal' },
    { clave: 'producto.nombre', etiqueta: 'Producto', visible: false },
    { clave: 'estado', etiqueta: 'Estado', tipo: 'estado' },
    { clave: 'monto', etiqueta: 'Monto otorgado', tipo: 'monto' },
    { clave: 'saldo.saldo_total', etiqueta: 'Saldo', tipo: 'monto' },
    { clave: 'saldo.saldo_atrasado', etiqueta: 'Atrasado', tipo: 'monto' },
    { clave: 'saldo.dias_atraso', etiqueta: 'Días atraso', tipo: 'entero' },
    { clave: 'saldo.fecha_siguiente_pago', etiqueta: 'Siguiente pago', tipo: 'fecha' },
    { clave: 'fecha_desembolso', etiqueta: 'Desembolso', tipo: 'fecha', visible: false },
    { clave: 'frecuencia', etiqueta: 'Frecuencia', valor: (c) => humanizar(c.frecuencia), visible: false },
];

function filtrar(clave: string, valor: string): void {
    tabla.filtros[clave] = valor;
}
</script>

<template>
    <Head title="Créditos" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <EncabezadoPagina titulo="Créditos" descripcion="Cartera de la empresa según tu ámbito. Busca por número de contrato o por cliente." />

        <TablaDatos
            id-tabla="creditos-indice"
            etiqueta="Créditos"
            :columnas="columnas"
            :filas="tabla.filas.value"
            :cargando="tabla.cargando.value"
            :error="tabla.error.value"
            :filtros="tabla.filtros"
            :definiciones-filtro="filtros"
            :pagina="tabla.pagina.value"
            :hay-siguiente="tabla.haySiguiente.value"
            :hay-anterior="tabla.hayAnterior.value"
            titulo-vacio="Aún no hay créditos"
            descripcion-vacio="Los créditos aparecen aquí cuando se desembolsan."
            @filtrar="filtrar"
            @limpiar-filtros="tabla.limpiarFiltros"
            @siguiente="tabla.siguiente"
            @anterior="tabla.anterior"
            @reintentar="tabla.recargar"
            @seleccionar="(c) => router.visit(`/creditos/${c.uuid}`)"
        >
            <template #celda-saldo.dias_atraso="{ fila }">
                <InsigniaEstado
                    v-if="fila.saldo"
                    :estado="String(fila.saldo.dias_atraso)"
                    :rol="rolPorDiasAtraso(fila.saldo.dias_atraso)"
                    :etiqueta="fila.saldo.dias_atraso > 0 ? `${fila.saldo.dias_atraso} d` : 'Al día'"
                />
            </template>
        </TablaDatos>
    </div>
</template>
