<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { ArrowLeft, CalendarCheck, CircleDot, FileSpreadsheet, Lock, LockOpen } from '@lucide/vue';
import { toast } from 'vue-sonner';
import DialogoConfirmar from '@/components/nucleo/DialogoConfirmar.vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import GraficaBarras from '@/components/nucleo/graficas/GraficaBarras.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import Monto from '@/components/nucleo/Monto.vue';
import PanelDetalle from '@/components/nucleo/PanelDetalle.vue';
import { Button } from '@/components/ui/button';
import { useAccionUnica } from '@/composables/useAccionUnica';
import { useConsulta } from '@/composables/useConsulta';
import { usePuede } from '@/composables/usePuede';
import { useTablaCursor } from '@/composables/useTablaCursor';
import { reportesApi } from '@/lib/api/reportes';
import type { AgrupacionCorte, Corte, TipoCorte } from '@/lib/api/reportes';
import { aCentavos } from '@/lib/decimalVista';
import { formatearEntero, formatearMontoCompacto, hoyIso } from '@/lib/formato';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Reportes', href: '/reportes' },
            { title: 'Cortes', href: '/reportes/cortes' },
        ],
    },
});

const puedeSnapshot = usePuede('reportes.snapshot.ver');
const puedeCerrar = usePuede('reportes.corte.cerrar');
const puedeCartera = usePuede('reportes.cartera_corte.solicitar');
const puedeSaldos = usePuede('reportes.saldos_lendus.solicitar');

const TIPOS: { valor: TipoCorte | ''; etiqueta: string }[] = [
    { valor: '', etiqueta: 'Todos' },
    { valor: 'cartera', etiqueta: 'Cartera' },
    { valor: 'cobranza', etiqueta: 'Cobranza' },
    { valor: 'caja', etiqueta: 'Caja' },
    { valor: 'contable', etiqueta: 'Contable' },
];

const tabla = useTablaCursor<Corte>(
    ({ cursor, filtros, senal }) => reportesApi.cortes({ tipo: filtros.tipo || undefined, estado: filtros.estado || undefined, cursor: cursor ?? undefined }, senal),
    { limite: 50, filtrosIniciales: { tipo: '', estado: '' } },
);

const ETIQUETA_TIPO: Record<string, string> = { cartera: 'Cartera', cobranza: 'Cobranza', caja: 'Caja', contable: 'Contable' };

// Detalle
const seleccionado = ref<Corte | null>(null);
const abierto = computed({
    get: () => seleccionado.value !== null,
    set: (v: boolean) => {
        if (!v) {
            seleccionado.value = null;
        }
    },
});
const detalle = useConsulta((s) => (seleccionado.value ? reportesApi.corte(seleccionado.value.uuid, s).then((r) => r.data) : Promise.resolve(null)), {
    inmediata: false,
});
const por = ref<AgrupacionCorte>('bucket');
const agregados = useConsulta(
    (s) =>
        seleccionado.value && puedeSnapshot.value && seleccionado.value.tipo === 'cartera'
            ? reportesApi.agregados(seleccionado.value.uuid, por.value, s).then((r) => r.data.grupos)
            : Promise.resolve([]),
    { inmediata: false },
);

watch(seleccionado, (c) => {
    if (c) {
        por.value = 'bucket';
        void detalle.recargar();
        void agregados.recargar();
    }
});
watch(por, () => void agregados.recargar());

const AGRUPACIONES: { valor: AgrupacionCorte; etiqueta: string }[] = [
    { valor: 'bucket', etiqueta: 'Tramo de atraso' },
    { valor: 'sucursal', etiqueta: 'Sucursal' },
    { valor: 'gestor', etiqueta: 'Gestor' },
    { valor: 'producto', etiqueta: 'Producto' },
];

const ORDEN_TRAMOS = ['0', '1-30', '31-60', '61-90', '91-120', '>120'];
const gruposOrdenados = computed(() => {
    const g = [...(agregados.datos.value ?? [])];

    return por.value === 'bucket'
        ? g.sort((a, b) => ORDEN_TRAMOS.indexOf(a.grupo ?? '') - ORDEN_TRAMOS.indexOf(b.grupo ?? ''))
        : g.sort((a, b) => (aCentavos(b.saldo_actual) > aCentavos(a.saldo_actual) ? 1 : -1));
});

function nombreGrupo(nombre: string | null, grupo: string | null): string {
    if (por.value === 'bucket') {
        return grupo === '0' ? 'Al corriente' : `${grupo} días`;
    }

    return nombre ?? 'Sin asignar';
}

/** La gráfica solo presenta proporciones (en pesos enteros); el texto exacto va en la tabla. */
const filasGrafica = computed(() =>
    gruposOrdenados.value.slice(0, 12).map((g) => ({
        etiqueta: nombreGrupo(g.nombre, g.grupo),
        valores: [Number(aCentavos(g.saldo_actual) / 100n), Number(aCentavos(g.cartera_vencida) / 100n)],
    })),
);

const totalContratos = computed(() => gruposOrdenados.value.reduce((n, g) => n + g.contratos, 0));

const ETIQUETAS_SUMAS: Record<string, string> = {
    contratos: 'Contratos',
    saldo_capital: 'Saldo capital',
    saldo_actual: 'Saldo actual',
    cartera_vencida: 'Cartera vencida',
    total_atrasado: 'Total atrasado',
    filas: 'Filas',
    monto: 'Monto',
    pagos: 'Pagos',
};

function esMonto(v: unknown): v is string {
    return typeof v === 'string' && /^-?\d+(\.\d+)?$/.test(v) && v.includes('.');
}

function irAReporte(tipo: string): void {
    if (seleccionado.value) {
        router.visit(`/reportes?tipo=${tipo}&corte=${seleccionado.value.uuid}`);
    }
}

// Cierre de corte
const cerrando = ref(false);
const tipoCierre = ref<TipoCorte>('cartera');
const fechaCierre = ref(hoyIso());
const accionCerrar = useAccionUnica((clave: string, observaciones: string) =>
    reportesApi.cerrarCorte({ tipo: tipoCierre.value, fecha_corte: fechaCierre.value, observaciones: observaciones || undefined }, clave),
);

async function confirmarCierre(motivo: string): Promise<void> {
    const r = await accionCerrar.ejecutar(motivo);

    if (r) {
        toast.success(`Corte de ${ETIQUETA_TIPO[r.data.tipo]?.toLowerCase()} al ${r.data.fecha_corte} en proceso de cierre.`);
        cerrando.value = false;
        accionCerrar.reiniciar();
        void tabla.recargar();
    }
}
</script>

<template>
    <Head title="Cortes" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <EncabezadoPagina titulo="Cortes">
            <template #antes>
                <Link href="/reportes" class="inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground">
                    <ArrowLeft class="size-3.5" aria-hidden="true" />Reportes
                </Link>
            </template>
            <template #acciones>
                <Button v-if="puedeCerrar" @click="cerrando = true"><Lock class="size-4" aria-hidden="true" />Cerrar corte</Button>
            </template>
        </EncabezadoPagina>

        <div class="flex flex-wrap items-center gap-3">
            <div class="inline-flex rounded-md border bg-card p-0.5" role="tablist" aria-label="Tipo de corte">
                <button
                    v-for="t in TIPOS"
                    :key="t.valor"
                    type="button"
                    role="tab"
                    :aria-selected="tabla.filtros.tipo === t.valor"
                    :class="[
                        'h-8 rounded px-3 text-sm transition-colors duration-(--dur-rapida)',
                        tabla.filtros.tipo === t.valor ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground',
                    ]"
                    @click="tabla.filtros.tipo = t.valor"
                >
                    {{ t.etiqueta }}
                </button>
            </div>
            <div class="inline-flex rounded-md border bg-card p-0.5" role="tablist" aria-label="Estado del corte">
                <button
                    v-for="e in [
                        { v: '', t: 'Todos' },
                        { v: 'abierto', t: 'Abiertos' },
                        { v: 'cerrado', t: 'Cerrados' },
                    ]"
                    :key="e.v"
                    type="button"
                    role="tab"
                    :aria-selected="tabla.filtros.estado === e.v"
                    :class="[
                        'h-8 rounded px-3 text-sm transition-colors duration-(--dur-rapida)',
                        tabla.filtros.estado === e.v ? 'bg-muted text-foreground' : 'text-muted-foreground hover:text-foreground',
                    ]"
                    @click="tabla.filtros.estado = e.v"
                >
                    {{ e.t }}
                </button>
            </div>
        </div>

        <EstadoError v-if="tabla.error.value" :error="tabla.error.value" @reintentar="tabla.recargar" />
        <div v-else-if="tabla.cargando.value && tabla.filas.value.length === 0" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <div v-for="n in 6" :key="n" class="h-28 animate-pulso rounded-lg bg-muted" />
        </div>
        <EstadoVacio v-else-if="tabla.filas.value.length === 0" titulo="No hay cortes con estos filtros" :icono="CalendarCheck" />

        <ol v-else class="relative grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <li v-for="(c, i) in tabla.filas.value" :key="c.uuid" class="animate-entrar" :style="{ animationDelay: `${Math.min(i * 30, 300)}ms` }">
                <button
                    type="button"
                    :class="[
                        'group relative flex w-full flex-col gap-3 overflow-hidden rounded-lg border bg-card p-4 text-left transition-[border-color,box-shadow,transform] duration-(--dur-rapida) hover:-translate-y-0.5 hover:shadow-e1 focus-visible:ring-2 focus-visible:ring-ring/50 focus-visible:outline-none',
                        seleccionado?.uuid === c.uuid ? 'border-primary' : 'hover:border-primary/40',
                    ]"
                    @click="seleccionado = c"
                >
                    <span
                        :class="['absolute inset-y-0 left-0 w-1 transition-colors', c.estado === 'cerrado' ? 'bg-primary/70' : c.estado === 'cerrando' ? 'bg-pendiente' : 'bg-info']"
                        aria-hidden="true"
                    />
                    <span class="flex items-center gap-2">
                        <component :is="c.estado === 'cerrado' ? Lock : c.estado === 'cerrando' ? CircleDot : LockOpen" class="size-4 text-muted-foreground" aria-hidden="true" />
                        <span class="font-medium">{{ ETIQUETA_TIPO[c.tipo] ?? c.tipo }}</span>
                        <span class="clave text-xs text-muted-foreground">#{{ c.secuencia }}</span>
                        <InsigniaEstado
                            class="ml-auto"
                            :estado="c.estado"
                            :rol="c.estado === 'cerrado' ? 'neutro' : c.estado === 'cerrando' ? 'pendiente' : 'info'"
                            :etiqueta="c.estado === 'cerrado' ? 'Cerrado' : c.estado === 'cerrando' ? 'Cerrando' : 'Abierto'"
                        />
                    </span>
                    <span class="text-cifra-lg"><Fecha :valor="c.fecha_corte" /></span>
                    <span class="text-xs text-muted-foreground">
                        <template v-if="c.desde">Desde <Fecha :valor="c.desde" /> · </template>
                        <template v-if="c.cerrado_en">Cerrado <Fecha :valor="c.cerrado_en" modo="relativo" /></template>
                        <template v-else>Abierto <Fecha :valor="c.abierto_en" modo="relativo" /></template>
                    </span>
                </button>
            </li>
        </ol>

        <nav v-if="tabla.hayAnterior.value || tabla.haySiguiente.value" class="flex justify-end gap-2" aria-label="Paginación">
            <Button variant="outline" size="sm" :disabled="!tabla.hayAnterior.value" @click="tabla.anterior">Anterior</Button>
            <Button variant="outline" size="sm" :disabled="!tabla.haySiguiente.value" @click="tabla.siguiente">Siguiente</Button>
        </nav>
    </div>

    <PanelDetalle
        v-model:abierto="abierto"
        ancho="xl"
        :titulo="seleccionado ? `Corte de ${(ETIQUETA_TIPO[seleccionado.tipo] ?? '').toLowerCase()} #${seleccionado.secuencia}` : ''"
    >
        <template v-if="seleccionado">
            <EstadoError v-if="detalle.error.value" :error="detalle.error.value" compacto @reintentar="detalle.recargar" />

            <section v-if="detalle.datos.value?.snapshots.length" class="space-y-2">
                <h3 class="text-meta text-muted-foreground">Snapshots</h3>
                <div class="grid gap-2 sm:grid-cols-2">
                    <article v-for="s in detalle.datos.value.snapshots" :key="s.proveedor" class="animate-entrar rounded-md border p-3">
                        <p class="flex items-center justify-between gap-2 text-sm">
                            <span class="font-medium">{{ s.proveedor.replace(/_/g, ' ') }}</span>
                            <span class="cifra text-xs text-muted-foreground">{{ formatearEntero(s.filas) }} filas</span>
                        </p>
                        <dl v-if="s.sumas_control" class="mt-2 space-y-1 text-xs">
                            <div v-for="(v, k) in s.sumas_control" :key="k" class="flex justify-between gap-2">
                                <dt class="text-muted-foreground">{{ ETIQUETAS_SUMAS[k] ?? String(k).replace(/_/g, ' ') }}</dt>
                                <dd><Monto v-if="esMonto(v)" :valor="v" /><span v-else class="cifra">{{ typeof v === 'number' ? formatearEntero(v) : v }}</span></dd>
                            </div>
                        </dl>
                    </article>
                </div>
            </section>

            <section v-if="seleccionado.tipo === 'cartera' && puedeSnapshot" class="space-y-3">
                <header class="flex flex-wrap items-center justify-between gap-2">
                    <h3 class="text-meta text-muted-foreground">Cartera del corte</h3>
                    <div class="inline-flex rounded-md border bg-muted/50 p-0.5" role="tablist" aria-label="Agrupar por">
                        <button
                            v-for="a in AGRUPACIONES"
                            :key="a.valor"
                            type="button"
                            role="tab"
                            :aria-selected="por === a.valor"
                            :class="['h-7 rounded px-2.5 text-xs transition-colors', por === a.valor ? 'bg-card shadow-sm' : 'text-muted-foreground hover:text-foreground']"
                            @click="por = a.valor"
                        >
                            {{ a.etiqueta }}
                        </button>
                    </div>
                </header>

                <EstadoError v-if="agregados.error.value" :error="agregados.error.value" compacto @reintentar="agregados.recargar" />
                <div v-else-if="agregados.cargando.value && !agregados.datos.value" class="h-64 animate-pulso rounded-md bg-muted" />
                <EstadoVacio v-else-if="gruposOrdenados.length === 0" titulo="Este corte no tiene cartera" />
                <template v-else>
                    <GraficaBarras
                        :key="por"
                        titulo="Saldo actual y cartera vencida por grupo"
                        :filas="filasGrafica"
                        :series="['Saldo actual', 'Cartera vencida']"
                        :formato="(v: number) => formatearMontoCompacto(String(v))"
                        :alto="220"
                    />
                    <div class="overflow-x-auto rounded-md border">
                        <table class="w-full text-tabla">
                            <thead class="bg-muted/50 text-left text-xs text-muted-foreground">
                                <tr>
                                    <th scope="col" class="px-3 py-2 font-medium">{{ AGRUPACIONES.find((a) => a.valor === por)?.etiqueta }}</th>
                                    <th scope="col" class="px-3 py-2 text-right font-medium">Contratos</th>
                                    <th scope="col" class="px-3 py-2 text-right font-medium">Saldo actual</th>
                                    <th scope="col" class="px-3 py-2 text-right font-medium">Atrasado</th>
                                    <th scope="col" class="px-3 py-2 text-right font-medium">Vencida</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-for="g in gruposOrdenados" :key="`${g.grupo}-${g.nombre}`" class="h-fila">
                                    <th scope="row" class="px-3 text-left font-normal">{{ nombreGrupo(g.nombre, g.grupo) }}</th>
                                    <td class="cifra px-3 text-right">{{ formatearEntero(g.contratos) }}</td>
                                    <td class="px-3 text-right"><Monto :valor="g.saldo_actual" /></td>
                                    <td class="px-3 text-right"><Monto :valor="g.total_atrasado" /></td>
                                    <td class="px-3 text-right"><Monto :valor="g.cartera_vencida" /></td>
                                </tr>
                            </tbody>
                            <tfoot class="border-t bg-muted/30 font-medium">
                                <tr class="h-fila">
                                    <th scope="row" class="px-3 text-left">Total</th>
                                    <td class="cifra px-3 text-right">{{ formatearEntero(totalContratos) }}</td>
                                    <td colspan="3" />
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </template>
            </section>

            <section v-if="detalle.datos.value?.historial.length" class="space-y-2">
                <h3 class="text-meta text-muted-foreground">Historial</h3>
                <ol class="relative space-y-3 border-l pl-4">
                    <li v-for="(h, i) in detalle.datos.value.historial" :key="i" class="relative animate-entrar text-sm" :style="{ animationDelay: `${i * 40}ms` }">
                        <span class="absolute top-1.5 -left-[21px] size-2.5 rounded-full border-2 border-card bg-primary" aria-hidden="true" />
                        <p>
                            <span class="font-medium capitalize">{{ h.estado_nuevo }}</span>
                            <span v-if="h.estado_anterior" class="text-muted-foreground"> (antes {{ h.estado_anterior }})</span>
                        </p>
                        <p class="text-xs text-muted-foreground"><Fecha :valor="h.en" modo="fecha_hora" /></p>
                    </li>
                </ol>
            </section>

            <p v-if="detalle.datos.value?.observaciones" class="rounded-md bg-muted/50 p-3 text-sm">{{ detalle.datos.value.observaciones }}</p>
        </template>

        <template v-if="seleccionado?.tipo === 'cartera' && seleccionado.estado === 'cerrado' && (puedeCartera || puedeSaldos)" #acciones>
            <Button v-if="puedeSaldos" variant="outline" @click="irAReporte('saldos_lendus')">
                <FileSpreadsheet class="size-4" aria-hidden="true" />Analítico de saldos (Lendus)
            </Button>
            <Button v-if="puedeCartera" @click="irAReporte('cartera_corte')"><FileSpreadsheet class="size-4" aria-hidden="true" />Cartera del corte</Button>
        </template>
    </PanelDetalle>

    <DialogoConfirmar
        v-model:abierto="cerrando"
        titulo="Cerrar corte"
        texto-confirmar="Cerrar corte"
        :procesando="accionCerrar.procesando.value"
        :mostrar-espera="accionCerrar.mostrarEspera.value"
        :error="accionCerrar.error.value"
        @confirmar="confirmarCierre"
    >
        <div class="grid gap-3 sm:grid-cols-2">
            <div class="space-y-1.5">
                <label for="cierre-tipo" class="text-sm font-medium">Tipo</label>
                <select id="cierre-tipo" v-model="tipoCierre" class="h-control w-full rounded-md border border-input bg-card px-2 text-sm">
                    <option v-for="t in TIPOS.filter((x) => x.valor)" :key="t.valor" :value="t.valor">{{ t.etiqueta }}</option>
                </select>
            </div>
            <div class="space-y-1.5">
                <label for="cierre-fecha" class="text-sm font-medium">Fecha de corte</label>
                <input id="cierre-fecha" v-model="fechaCierre" type="date" :max="hoyIso()" class="h-control w-full rounded-md border border-input bg-card px-3 text-sm" />
            </div>
        </div>
        <p class="text-sm text-muted-foreground">Un corte cerrado no se puede reabrir.</p>
    </DialogoConfirmar>
</template>
