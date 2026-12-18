<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { FileDown, GitBranch, HandCoins } from '@lucide/vue';
import { TabsContent, TabsIndicator, TabsList, TabsRoot, TabsTrigger } from 'reka-ui';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import Monto from '@/components/nucleo/Monto.vue';
import PermisoGate from '@/components/nucleo/PermisoGate.vue';
import TablaDatos from '@/components/nucleo/tabla/TablaDatos.vue';
import type { Columna } from '@/components/nucleo/tabla/tipos';
import { Button } from '@/components/ui/button';
import { useConsulta } from '@/composables/useConsulta';
import { consultaDeTabla, useTablaCursor } from '@/composables/useTablaCursor';
import { creditosApi, pagosApi } from '@/lib/api/servicios';
import type { Cuota, MovimientoCredito } from '@/lib/api/tipos';
import { humanizar, rolPorDiasAtraso } from '@/lib/estados';
import { formatearTasa } from '@/lib/formato';

const props = defineProps<{ credito: string }>();

defineOptions({ layout: { breadcrumbs: [{ title: 'Cartera', href: '/creditos' }, { title: 'Ficha del crédito', href: '/creditos' }] } });

const detalle = useConsulta((s) => creditosApi.mostrar(props.credito, s).then((r) => r.data));
const c = computed(() => detalle.datos.value);
const pestana = ref('resumen');

const calendario = useConsulta((s) => creditosApi.calendario(props.credito, true, s).then((r) => r.data), { inmediata: false });
const movimientos = useTablaCursor<MovimientoCredito>(
    ({ cursor, filtros, limite, senal }) => creditosApi.movimientos(props.credito, consultaDeTabla({ cursor, filtros, limite }), senal),
    { limite: 50, inmediata: false },
);

const cargadas = new Set<string>();
watch(pestana, (p) => {
    if (cargadas.has(p)) {
        return;
    }

    cargadas.add(p);

    if (p === 'calendario') {
        void calendario.recargar();
    } else if (p === 'movimientos') {
        void movimientos.recargar();
    }
});

const columnasCuotas: Columna<Cuota>[] = [
    { clave: 'numero', etiqueta: 'No.', tipo: 'entero', ocultable: false },
    { clave: 'fecha_vencimiento', etiqueta: 'Vence', tipo: 'fecha' },
    { clave: 'monto_programado', etiqueta: 'Programado', tipo: 'monto' },
    { clave: 'capital', etiqueta: 'Capital', tipo: 'monto', valor: (q) => concepto(q, 'capital') },
    { clave: 'interes', etiqueta: 'Interés', tipo: 'monto', valor: (q) => concepto(q, 'interes') },
    { clave: 'saldo', etiqueta: 'Por pagar', tipo: 'monto' },
    { clave: 'saldo_capital_final', etiqueta: 'Capital insoluto', tipo: 'monto', visible: false },
    { clave: 'estado', etiqueta: 'Estado', tipo: 'estado' },
    { clave: 'pagada_en', etiqueta: 'Pagada', tipo: 'fecha' },
];

function concepto(q: Cuota, categoria: string): string | null {
    return q.conceptos.find((x) => x.categoria === categoria)?.programado ?? null;
}

const columnasMovimientos: Columna<MovimientoCredito>[] = [
    { clave: 'fecha_valor', etiqueta: 'Fecha valor', tipo: 'fecha' },
    { clave: 'registrado_en', etiqueta: 'Registrado', tipo: 'fecha_hora', visible: false },
    { clave: 'tipo', etiqueta: 'Movimiento', valor: (m) => humanizar(m.tipo) },
    { clave: 'clase_transaccion', etiqueta: 'Clase', valor: (m) => (m.clase_transaccion ? humanizar(m.clase_transaccion) : '—') },
    { clave: 'monto', etiqueta: 'Monto', tipo: 'monto' },
    { clave: 'monto_aplicado', etiqueta: 'Aplicado', tipo: 'monto' },
    { clave: 'excedente', etiqueta: 'Excedente', tipo: 'monto', visible: false },
    { clave: 'motivo', etiqueta: 'Motivo', visible: false },
];

const PESTANAS = [
    { valor: 'resumen', etiqueta: 'Resumen' },
    { valor: 'calendario', etiqueta: 'Calendario' },
    { valor: 'movimientos', etiqueta: 'Movimientos' },
    { valor: 'relaciones', etiqueta: 'Relaciones' },
];
</script>

<template>
    <Head :title="c ? `Crédito ${c.numero_contrato}` : 'Crédito'" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <EstadoError v-if="detalle.error.value" :error="detalle.error.value" @reintentar="detalle.recargar" />

        <div v-else-if="!c" class="space-y-4">
            <div class="h-24 animate-pulso rounded-lg bg-muted" />
            <div class="h-64 animate-pulso rounded-lg bg-muted" />
        </div>

        <template v-else>
            <header class="sticky top-(--altura-topbar) z-20 -mx-4 flex flex-wrap items-end justify-between gap-4 border-b bg-background/95 px-4 pt-1 pb-4 md:-mx-6 md:px-6">
                <div class="min-w-0 space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <h1 class="clave text-titulo">{{ c.numero_contrato }}</h1>
                        <InsigniaEstado :estado="c.estado" />
                        <InsigniaEstado
                            v-if="c.saldo"
                            :estado="String(c.saldo.dias_atraso)"
                            :rol="rolPorDiasAtraso(c.saldo.dias_atraso)"
                            :etiqueta="c.saldo.dias_atraso > 0 ? `${c.saldo.dias_atraso} días de atraso` : 'Al corriente'"
                        />
                    </div>
                    <p class="text-muted-foreground">
                        {{ c.cliente?.nombre }} · {{ c.producto?.nombre }} · {{ c.sucursal?.nombre }}
                    </p>
                </div>
                <div class="flex items-end gap-6">
                    <div class="text-right">
                        <p class="text-xs text-muted-foreground">Saldo total</p>
                        <Monto :valor="c.saldo?.saldo_total ?? '0'" tamano="lg" />
                    </div>
                    <div class="flex gap-2">
                        <PermisoGate permiso="pagos.estado_cuenta.descargar">
                            <Button as-child variant="outline" size="sm">
                                <a :href="pagosApi.urlEstadoCuentaPdf(c.uuid)" target="_blank" rel="noopener">
                                    <FileDown class="size-4" aria-hidden="true" />Estado de cuenta
                                </a>
                            </Button>
                        </PermisoGate>
                        <PermisoGate permiso="pagos.pago.registrar_caja">
                            <Button as-child size="sm">
                                <a href="/pagos/mesa-cobro"><HandCoins class="size-4" aria-hidden="true" />Cobrar</a>
                            </Button>
                        </PermisoGate>
                    </div>
                </div>
            </header>

            <TabsRoot v-model="pestana" class="flex flex-col gap-5">
                <TabsList class="relative flex gap-1 border-b" aria-label="Secciones del crédito">
                    <TabsTrigger
                        v-for="p in PESTANAS"
                        :key="p.valor"
                        :value="p.valor"
                        class="px-3 pb-2.5 text-sm text-muted-foreground transition-colors hover:text-foreground data-[state=active]:font-medium data-[state=active]:text-foreground"
                    >
                        {{ p.etiqueta }}
                    </TabsTrigger>
                    <TabsIndicator
                        class="absolute bottom-0 left-0 h-0.5 w-(--reka-tabs-indicator-size) translate-x-(--reka-tabs-indicator-position) rounded-full bg-primary transition-[translate,width] duration-(--dur-media) ease-(--ease-estandar)"
                    />
                </TabsList>

                <TabsContent value="resumen" class="grid animate-aparecer gap-4 xl:grid-cols-3">
                    <section class="rounded-lg border bg-card p-4 xl:col-span-2" aria-labelledby="t-saldos">
                        <h2 id="t-saldos" class="mb-3 text-subtitulo">Saldos por concepto</h2>
                        <table class="w-full text-tabla">
                            <thead>
                                <tr class="border-b">
                                    <th scope="col" class="text-meta h-8 text-left text-muted-foreground">Concepto</th>
                                    <th scope="col" class="text-meta h-8 text-right text-muted-foreground">Total</th>
                                    <th scope="col" class="text-meta h-8 text-right text-muted-foreground">Pagado</th>
                                    <th scope="col" class="text-meta h-8 text-right text-muted-foreground">Condonado</th>
                                    <th scope="col" class="text-meta h-8 text-right text-muted-foreground">Atrasado</th>
                                    <th scope="col" class="text-meta h-8 text-right text-muted-foreground">Saldo</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="s in c.saldos_por_concepto" :key="s.categoria" class="h-9 border-b last:border-0">
                                    <th scope="row" class="text-left font-normal">{{ humanizar(s.categoria) }}</th>
                                    <td class="text-right"><Monto :valor="s.total" /></td>
                                    <td class="text-right"><Monto :valor="s.pagado" /></td>
                                    <td class="text-right"><Monto :valor="s.condonado" /></td>
                                    <td class="text-right"><Monto :valor="s.atrasado" /></td>
                                    <td class="text-right font-medium"><Monto :valor="s.saldo" /></td>
                                </tr>
                            </tbody>
                        </table>
                    </section>

                    <section class="rounded-lg border bg-card p-4" aria-labelledby="t-condiciones">
                        <h2 id="t-condiciones" class="mb-3 text-subtitulo">Condiciones</h2>
                        <dl class="grid grid-cols-2 gap-x-4 gap-y-2.5 text-sm">
                            <dt class="text-muted-foreground">Monto otorgado</dt>
                            <dd class="text-right"><Monto :valor="c.monto" /></dd>
                            <dt class="text-muted-foreground">Desembolso neto</dt>
                            <dd class="text-right"><Monto :valor="c.desembolso_neto" /></dd>
                            <dt class="text-muted-foreground">Tasa anual</dt>
                            <dd class="cifra text-right">{{ formatearTasa(c.tasa_anual) }}</dd>
                            <dt class="text-muted-foreground">Tasa moratoria</dt>
                            <dd class="cifra text-right">{{ formatearTasa(c.tasa_moratoria_anual) }}</dd>
                            <dt class="text-muted-foreground">Plazo</dt>
                            <dd class="cifra text-right">{{ c.plazo }} · {{ humanizar(c.frecuencia) }}</dd>
                            <dt class="text-muted-foreground">Amortización</dt>
                            <dd class="text-right">{{ c.metodo_amortizacion ? humanizar(c.metodo_amortizacion) : '—' }}</dd>
                            <dt class="text-muted-foreground">Ciclo</dt>
                            <dd class="cifra text-right">{{ c.ciclo ?? '—' }}</dd>
                            <dt class="text-muted-foreground">Desembolso</dt>
                            <dd class="text-right"><Fecha :valor="c.fecha_desembolso" /></dd>
                            <dt class="text-muted-foreground">Primer pago</dt>
                            <dd class="text-right"><Fecha :valor="c.fecha_primer_pago" /></dd>
                            <dt class="text-muted-foreground">Vencimiento</dt>
                            <dd class="text-right"><Fecha :valor="c.fecha_vencimiento" /></dd>
                            <dt class="text-muted-foreground">Cuotas pagadas</dt>
                            <dd class="cifra text-right">{{ c.saldo?.cuotas_pagadas ?? 0 }} de {{ c.saldo?.cuotas_totales ?? 0 }}</dd>
                            <dt class="text-muted-foreground">Último pago</dt>
                            <dd class="text-right">
                                <Fecha :valor="c.saldo?.fecha_ultimo_pago" />
                            </dd>
                            <dt class="text-muted-foreground">Saldo a favor</dt>
                            <dd class="text-right"><Monto :valor="c.saldo?.saldo_a_favor ?? '0'" /></dd>
                            <dt class="text-muted-foreground">Para liquidar hoy</dt>
                            <dd class="text-right font-semibold"><Monto :valor="c.saldo?.saldo_liquidar ?? '0'" /></dd>
                        </dl>
                    </section>
                </TabsContent>

                <TabsContent value="calendario" class="flex animate-aparecer flex-col gap-4">
                    <EstadoError v-if="calendario.error.value" :error="calendario.error.value" @reintentar="calendario.recargar" />
                    <template v-else>
                        <section v-if="calendario.datos.value?.versiones?.length" class="rounded-lg border bg-card p-4" aria-labelledby="t-versiones">
                            <h2 id="t-versiones" class="mb-3 text-subtitulo">Versiones de condiciones</h2>
                            <ol class="relative space-y-3 border-l pl-5">
                                <li v-for="v in calendario.datos.value.versiones" :key="v.uuid" class="relative">
                                    <span
                                        :class="[
                                            'absolute top-1.5 -left-[25px] size-2.5 rounded-full ring-4 ring-card',
                                            v.uuid === calendario.datos.value.version_vigente?.uuid ? 'bg-primary' : 'bg-muted-foreground/40',
                                        ]"
                                        aria-hidden="true"
                                    />
                                    <p class="font-medium">
                                        Versión {{ v.numero }}
                                        <span v-if="v.uuid === calendario.datos.value.version_vigente?.uuid" class="text-xs text-primary">(vigente)</span>
                                    </p>
                                    <p class="text-sm text-muted-foreground">
                                        Desde <Fecha :valor="v.fecha_inicio" />, {{ v.numero_cuotas }} cuotas de <Monto :valor="v.cuota_total" />,
                                        tasa {{ formatearTasa(v.tasa_anual) }}<template v-if="v.motivo">. {{ humanizar(v.motivo) }}</template>
                                        <template v-if="v.regla_tasa?.descripcion">. Regla: {{ v.regla_tasa.descripcion }}</template>
                                    </p>
                                </li>
                            </ol>
                        </section>
                        <TablaDatos
                            id-tabla="credito-cuotas"
                            :columnas="columnasCuotas"
                            :filas="calendario.datos.value?.cuotas ?? []"
                            :cargando="calendario.cargando.value"
                            :filtro-contrato="null"
                            :seleccionable="false"
                            titulo-vacio="Sin calendario"
                        />
                    </template>
                </TabsContent>

                <TabsContent value="movimientos" class="animate-aparecer">
                    <TablaDatos
                        id-tabla="credito-movimientos"
                        :columnas="columnasMovimientos"
                        :filas="movimientos.filas.value"
                        :cargando="movimientos.cargando.value"
                        :error="movimientos.error.value"
                        :filtro-contrato="null"
                        :pagina="movimientos.pagina.value"
                        :hay-siguiente="movimientos.haySiguiente.value"
                        :hay-anterior="movimientos.hayAnterior.value"
                        :seleccionable="false"
                        titulo-vacio="Sin movimientos"
                        @siguiente="movimientos.siguiente"
                        @anterior="movimientos.anterior"
                        @reintentar="movimientos.recargar"
                    >
                        <template #celda-monto="{ fila }">
                            <Monto :valor="fila.monto" :revertido="fila.reversado" />
                        </template>
                    </TablaDatos>
                </TabsContent>

                <TabsContent value="relaciones" class="animate-aparecer">
                    <EstadoVacio
                        titulo="Relaciones del crédito"
                        descripcion="Renovaciones, reestructuras y créditos de origen o destino."
                        pendiente-backend="GET /api/v1/creditos/{credito}/relaciones"
                        :icono="GitBranch"
                    />
                </TabsContent>
            </TabsRoot>
        </template>
    </div>
</template>
