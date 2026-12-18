<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { Bell, ChartColumn, HandCoins, Landmark, Store, Target } from '@lucide/vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import Monto from '@/components/nucleo/Monto.vue';
import TarjetaKpi from '@/components/nucleo/TarjetaKpi.vue';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { cajaApi, comunicacionesApi, tableroApi } from '@/lib/api/servicios';
import type { CorteReporte, FilaEfectividad, GrupoAgregado, PeriodoCobranza } from '@/lib/api/tipos';
import { aCentavos } from '@/lib/decimalVista';
import { formatearEntero, formatearPorcentaje } from '@/lib/formato';

defineOptions({ layout: { breadcrumbs: [{ title: 'Inicio', href: '/inicio' }] } });

/**
 * Tablero: solo tarjetas con endpoint real y permiso. Sin datos estáticos.
 * Pendiente de backend: saldo de cartera en vivo, colocación del periodo y KPIs por rol.
 */
const pagina = usePage();
const { puede } = usePermisos();
const nombre = computed(() => String(pagina.props.auth?.usuario?.name ?? '').split(' ')[0]);
const empresa = computed(() => pagina.props.auth?.empresa);
const moneda = computed(() => empresa.value?.moneda_base ?? 'MXN');

const verCaja = puede('caja.caja.ver');
const verPeriodos = puede('cobranza.meta.ver');
const verEquipo = puede('cobranza.efectividad.ver_equipo');
const verPropia = puede('cobranza.efectividad.ver_propia');
const verCortes = puede('reportes.corte.ver') && puede('reportes.snapshot.ver');
const verNotificaciones = puede('comunicaciones.notificacion.ver_propio');

// Mi caja
const miCaja = useConsulta(
    async (senal) => {
        const c = (await cajaApi.miCaja(senal)).data;
        const s = c?.sesion_vigente_uuid ? (await cajaApi.sesion(c.sesion_vigente_uuid, senal)).data : null;

        return { caja: c, sesion: s };
    },
    { inmediata: verCaja },
);

// Cobranza: periodo más reciente + efectividad
const periodo = ref<PeriodoCobranza | null>(null);
const cobranza = useConsulta(
    async (senal) => {
        const periodos = (await tableroApi.periodos(senal)).data;
        const p = [...periodos].sort((a, b) => b.desde.localeCompare(a.desde))[0] ?? null;
        periodo.value = p;

        if (!p) {
            return { equipo: [] as FilaEfectividad[], propia: null as FilaEfectividad | null };
        }

        const [equipo, propia] = await Promise.all([
            verEquipo ? tableroApi.efectividad(p.uuid, 'sucursal', senal).then((r) => r.data) : Promise.resolve([]),
            verPropia ? tableroApi.miEfectividad(p.uuid, senal).then((r) => r.data) : Promise.resolve(null),
        ]);

        return { equipo, propia };
    },
    { inmediata: verPeriodos },
);

// Cartera por tramo (último corte cerrado de cartera)
const corte = ref<CorteReporte | null>(null);
const cartera = useConsulta(
    async (senal) => {
        const cortes = (await tableroApi.cortes({ tipo: 'cartera', estado: 'cerrado', por_pagina: 1 }, senal)).data;
        corte.value = cortes[0] ?? null;

        return corte.value ? (await tableroApi.agregados(corte.value.uuid, 'bucket', senal)).data.grupos : [];
    },
    { inmediata: verCortes },
);

const notificaciones = useConsulta((senal) => comunicacionesApi.noLeidas(senal).then((r) => r.data.no_leidas), {
    inmediata: verNotificaciones,
});

/** Proporción para la barra (presentación): BigInt exacto, nunca float sobre el monto. */
function proporcion(grupos: GrupoAgregado[], g: GrupoAgregado): number {
    const max = grupos.reduce((m, x) => (aCentavos(x.saldo_actual) > m ? aCentavos(x.saldo_actual) : m), 0n);

    return max === 0n ? 0 : Number((aCentavos(g.saldo_actual) * 1000n) / max) / 1000;
}

const ORDEN_TRAMOS = ['0', '1-30', '31-60', '61-90', '91-120', '>120'];
const tramosOrdenados = computed(() =>
    [...(cartera.datos.value ?? [])].sort((a, b) => {
        const ia = ORDEN_TRAMOS.indexOf(a.grupo);
        const ib = ORDEN_TRAMOS.indexOf(b.grupo);

        return (ia === -1 ? 99 : ia) - (ib === -1 ? 99 : ib);
    }),
);

function etiquetaTramo(g: string): string {
    return g === '0' ? 'Al corriente' : `${g} días`;
}

function colorTramo(g: string): string {
    const i = ORDEN_TRAMOS.indexOf(g);

    return i <= 0 ? 'bg-positivo' : i === 1 ? 'bg-pendiente' : 'bg-vencido';
}

const sinTarjetas = !verCaja && !verPeriodos && !verCortes && !verNotificaciones;
</script>

<template>
    <Head title="Inicio" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <EncabezadoPagina
            :titulo="nombre ? `Hola, ${nombre}` : 'Inicio'"
            :descripcion="empresa ? `Resumen operativo de ${empresa.nombre}` : 'Resumen operativo'"
        />

        <EstadoVacio
            v-if="sinTarjetas"
            titulo="Tu tablero está vacío"
            descripcion="Las tarjetas aparecen según tus permisos. Usa Ctrl+K para ir a cualquier módulo."
            :icono="ChartColumn"
        />

        <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="Indicadores">
            <TarjetaKpi
                v-if="verCaja"
                etiqueta="Mi caja"
                :icono="Store"
                href="/caja"
                :cargando="miCaja.cargando.value && !miCaja.datos.value"
            >
                <template v-if="miCaja.datos.value?.sesion?.saldos">
                    <Monto :valor="miCaja.datos.value.sesion.saldos.efectivo_esperado" :moneda="moneda" tamano="xl" />
                </template>
                <span v-else class="text-muted-foreground">{{ miCaja.datos.value?.caja ? 'Cerrada' : 'Sin caja' }}</span>
                <template #ayuda>
                    <InsigniaEstado v-if="miCaja.datos.value?.sesion" :estado="miCaja.datos.value.sesion.estado" />
                    <span v-else-if="miCaja.error.value">No se pudo consultar</span>
                    <span v-else>Efectivo esperado en sesión</span>
                </template>
            </TarjetaKpi>

            <TarjetaKpi
                v-if="verPropia && verPeriodos"
                etiqueta="Mi efectividad"
                :icono="Target"
                :cargando="cobranza.cargando.value && !cobranza.datos.value"
            >
                {{ formatearPorcentaje(cobranza.datos.value?.propia?.porcentaje_efectividad ?? null) }}
                <template #ayuda>
                    <template v-if="cobranza.datos.value?.propia">
                        Cobrado <Monto :valor="cobranza.datos.value.propia.cobrado_total" :moneda="moneda" /> de
                        <Monto :valor="cobranza.datos.value.propia.monto_meta" :moneda="moneda" />
                    </template>
                    <template v-else>{{ periodo ? periodo.nombre : 'Sin periodo de metas' }}</template>
                </template>
            </TarjetaKpi>

            <TarjetaKpi
                v-if="verCortes"
                etiqueta="Contratos en último corte"
                :icono="Landmark"
                href="/creditos"
                :cargando="cartera.cargando.value && !cartera.datos.value"
            >
                {{ formatearEntero(tramosOrdenados.reduce((n, g) => n + g.contratos, 0)) }}
                <template #ayuda>
                    <template v-if="corte">Corte <Fecha :valor="corte.fecha_corte" /></template>
                    <template v-else>Sin cortes de cartera cerrados</template>
                </template>
            </TarjetaKpi>

            <TarjetaKpi
                v-if="verNotificaciones"
                etiqueta="Notificaciones sin leer"
                :icono="Bell"
                :cargando="notificaciones.cargando.value && notificaciones.datos.value === null"
                :valor="formatearEntero(notificaciones.datos.value ?? 0)"
                ayuda="Abre la campana para verlas"
            />
        </section>

        <div class="grid gap-4 xl:grid-cols-12">
            <section v-if="verCortes" class="space-y-3 rounded-lg border bg-card p-4 xl:col-span-7" aria-labelledby="t-cartera">
                <header class="flex items-baseline justify-between gap-2">
                    <h2 id="t-cartera" class="text-subtitulo">Cartera por tramo de atraso</h2>
                    <span v-if="corte" class="text-xs text-muted-foreground">Corte cerrado · <Fecha :valor="corte.fecha_corte" /></span>
                </header>
                <EstadoError v-if="cartera.error.value" :error="cartera.error.value" compacto @reintentar="cartera.recargar" />
                <div v-else-if="cartera.cargando.value && !cartera.datos.value" class="space-y-3">
                    <div v-for="n in 5" :key="n" class="h-7 animate-pulso rounded bg-muted" />
                </div>
                <EstadoVacio
                    v-else-if="tramosOrdenados.length === 0"
                    titulo="Aún no hay cortes de cartera"
                    descripcion="Cuando se cierre el primer corte de cartera verás aquí su distribución por tramo."
                />
                <table v-else class="w-full text-tabla">
                    <thead class="sr-only">
                        <tr><th>Tramo</th><th>Distribución</th><th>Contratos</th><th>Saldo</th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="(g, i) in tramosOrdenados" :key="g.grupo" class="h-10">
                            <th scope="row" class="w-28 pr-3 text-left font-normal whitespace-nowrap">{{ etiquetaTramo(g.grupo) }}</th>
                            <td class="w-full pr-3">
                                <div class="h-2.5 overflow-hidden rounded-full bg-muted">
                                    <div
                                        :class="['h-full origin-left animate-entrar rounded-full', colorTramo(g.grupo)]"
                                        :style="{ transform: `scaleX(${proporcion(tramosOrdenados, g)})`, animationDelay: `${i * 40}ms` }"
                                    />
                                </div>
                            </td>
                            <td class="cifra pr-3 text-right text-muted-foreground">{{ formatearEntero(g.contratos) }}</td>
                            <td class="text-right"><Monto :valor="g.saldo_actual" :moneda="moneda" /></td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <section
                v-if="verEquipo && verPeriodos"
                class="space-y-3 rounded-lg border bg-card p-4 xl:col-span-5"
                aria-labelledby="t-cobranza"
            >
                <header class="flex items-baseline justify-between gap-2">
                    <h2 id="t-cobranza" class="text-subtitulo">Efectividad de cobranza</h2>
                    <span v-if="periodo" class="text-xs text-muted-foreground">{{ periodo.nombre }}</span>
                </header>
                <EstadoError v-if="cobranza.error.value" :error="cobranza.error.value" compacto @reintentar="cobranza.recargar" />
                <div v-else-if="cobranza.cargando.value && !cobranza.datos.value" class="space-y-3">
                    <div v-for="n in 4" :key="n" class="h-8 animate-pulso rounded bg-muted" />
                </div>
                <EstadoVacio
                    v-else-if="!cobranza.datos.value?.equipo.length"
                    titulo="Sin metas de cobranza"
                    descripcion="Genera un periodo de metas para medir la efectividad por sucursal."
                    :icono="HandCoins"
                />
                <ul v-else class="divide-y">
                    <li v-for="f in cobranza.datos.value.equipo" :key="f.alcance_uuid ?? f.alcance_nombre ?? ''" class="flex items-center gap-3 py-2">
                        <span class="min-w-0 flex-1 truncate">{{ f.alcance_nombre ?? '—' }}</span>
                        <span class="text-xs text-muted-foreground">
                            <Monto :valor="f.cobrado_total" :moneda="moneda" compacto /> / <Monto :valor="f.monto_meta" :moneda="moneda" compacto />
                        </span>
                        <span class="cifra w-16 text-right font-semibold">{{ formatearPorcentaje(f.porcentaje_efectividad) }}</span>
                    </li>
                </ul>
            </section>
        </div>
    </div>
</template>
