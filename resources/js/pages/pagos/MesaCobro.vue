<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { onKeyStroke, useDebounceFn } from '@vueuse/core';
import { computed, nextTick, ref, watch } from 'vue';
import { CircleCheck, FileText, HandCoins, Landmark, Loader2, Search, TriangleAlert } from '@lucide/vue';
import CampoMonto from '@/components/nucleo/CampoMonto.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import Monto from '@/components/nucleo/Monto.vue';
import { Button } from '@/components/ui/button';
import { useAccionUnica } from '@/composables/useAccionUnica';
import { useConsulta } from '@/composables/useConsulta';
import { cajaApi, creditosApi, pagosApi } from '@/lib/api/servicios';
import type { Credito, CreditoDetalle, EstrategiaExcedente, PagoRegistrado, SimulacionPago } from '@/lib/api/tipos';
import { esMontoValido } from '@/lib/decimalVista';
import { humanizar } from '@/lib/estados';

defineOptions({ layout: { breadcrumbs: [{ title: 'Caja y valores', href: '/caja' }, { title: 'Mesa de cobro', href: '/pagos/mesa-cobro' }] } });

/**
 * Mesa de cobro: F2 buscar → Enter elegir → monto → F9 cobrar → comprobante en pantalla.
 * La prelación, el saldo y el recibo los calcula el backend; la vista previa usa POST /pagos/simular.
 * Nunca se bloquea un cobro por el estado de la caja (ADR 0006): el backend lo registra en
 * continuidad si hace falta.
 */
const busqueda = ref('');
const entradaBusqueda = ref<HTMLInputElement | null>(null);
const campoMonto = ref<InstanceType<typeof CampoMonto> | null>(null);
const resultados = ref<Credito[]>([]);
const buscando = ref(false);
const errorBusqueda = ref<unknown>(null);
const indice = ref(0);

const credito = ref<CreditoDetalle | null>(null);
const cargandoCredito = ref(false);
const monto = ref('');
const medio = ref('efectivo');
const referencia = ref('');
const estrategia = ref<EstrategiaExcedente>('pago_adelantado');
const simulacion = ref<SimulacionPago | null>(null);
const simulando = ref(false);
const comprobante = ref<PagoRegistrado | null>(null);

const medios = useConsulta((s) => pagosApi.medios(s).then((r) => r.data.filter((m) => m.activo)));
const miCaja = useConsulta(async (s) => {
    const c = (await cajaApi.miCaja(s)).data;

    return c?.sesion_vigente_uuid ? { caja: c, sesion: (await cajaApi.sesion(c.sesion_vigente_uuid, s)).data } : { caja: c, sesion: null };
});

const medioActual = computed(() => medios.datos.value?.find((m) => m.codigo === medio.value) ?? null);
const moneda = 'MXN';

let control: AbortController | null = null;
const buscar = useDebounceFn(async (q: string) => {
    control?.abort();
    errorBusqueda.value = null;

    if (q.length < 3) {
        resultados.value = [];
        buscando.value = false;

        return;
    }

    const actual = new AbortController();
    control = actual;
    buscando.value = true;
    const esContrato = /^[A-Za-z0-9]+$/.test(q) && /\d/.test(q);

    try {
        resultados.value = (
            await creditosApi.listar(
                esContrato ? { numero_contrato: `${q.toUpperCase()}*`, por_pagina: 10 } : { nombre: q, por_pagina: 10 },
                actual.signal,
            )
        ).data;
        indice.value = 0;
    } catch (e) {
        if (!(e instanceof DOMException)) {
            errorBusqueda.value = e;
        }
    } finally {
        if (control === actual) {
            buscando.value = false;
        }
    }
}, 200);

watch(busqueda, (v) => void buscar(v.trim()));

async function elegir(c: Credito): Promise<void> {
    cargandoCredito.value = true;
    comprobante.value = null;
    simulacion.value = null;
    resultados.value = [];
    busqueda.value = c.numero_contrato;

    try {
        credito.value = (await creditosApi.mostrar(c.uuid)).data;
        const atrasado = credito.value.saldo?.saldo_atrasado;
        monto.value = atrasado && esMontoValido(atrasado) ? atrasado : '';
        cobro.reiniciar();
        await nextTick();
        campoMonto.value?.enfocar();
        campoMonto.value?.seleccionar();
    } catch (e) {
        errorBusqueda.value = e;
    } finally {
        cargandoCredito.value = false;
    }
}

const simular = useDebounceFn(async () => {
    if (!credito.value || !esMontoValido(monto.value)) {
        simulacion.value = null;

        return;
    }

    simulando.value = true;

    try {
        simulacion.value = (
            await pagosApi.simular({ credito_uuid: credito.value.uuid, monto: monto.value, estrategia_excedente: estrategia.value })
        ).data;
    } catch {
        simulacion.value = null;
    } finally {
        simulando.value = false;
    }
}, 300);

watch([monto, estrategia], () => {
    simulacion.value = null;
    void simular();
});

const cobro = useAccionUnica((clave) =>
    pagosApi.registrarCaja(
        {
            credito_uuid: credito.value!.uuid,
            monto: monto.value,
            medio: medio.value,
            caja_uuid: miCaja.datos.value?.caja?.uuid,
            referencia_externa: referencia.value || undefined,
            estrategia_excedente: estrategia.value,
        },
        clave,
    ),
);

const puedeCobrar = computed(
    () =>
        credito.value !== null &&
        esMontoValido(monto.value) &&
        !cobro.procesando.value &&
        (!medioActual.value?.requiere_referencia || referencia.value.trim() !== ''),
);

async function cobrar(): Promise<void> {
    if (!puedeCobrar.value) {
        return;
    }

    const r = await cobro.ejecutar();

    if (r) {
        comprobante.value = r.data;
        void miCaja.recargar();
    }
}

function nuevoCobro(): void {
    credito.value = null;
    comprobante.value = null;
    simulacion.value = null;
    monto.value = '';
    referencia.value = '';
    busqueda.value = '';
    cobro.reiniciar();
    void nextTick(() => entradaBusqueda.value?.focus());
}

function tecladoBusqueda(e: KeyboardEvent): void {
    if (e.key === 'ArrowDown') {
        indice.value = Math.min(indice.value + 1, resultados.value.length - 1);
        e.preventDefault();
    } else if (e.key === 'ArrowUp') {
        indice.value = Math.max(indice.value - 1, 0);
        e.preventDefault();
    } else if (e.key === 'Enter' && resultados.value[indice.value]) {
        void elegir(resultados.value[indice.value]);
        e.preventDefault();
    }
}

onKeyStroke('F2', (e) => {
    e.preventDefault();
    entradaBusqueda.value?.focus();
    entradaBusqueda.value?.select();
});
onKeyStroke('F9', (e) => {
    e.preventDefault();
    void cobrar();
});

const ESTRATEGIAS: { valor: EstrategiaExcedente; etiqueta: string }[] = [
    { valor: 'pago_adelantado', etiqueta: 'Adelantar pagos' },
    { valor: 'abono_capital_reduce_plazo', etiqueta: 'Abonar a capital (menos plazo)' },
    { valor: 'abono_capital_reduce_cuota', etiqueta: 'Abonar a capital (menor cuota)' },
    { valor: 'saldo_a_favor', etiqueta: 'Dejar saldo a favor' },
];
</script>

<template>
    <Head title="Mesa de cobro" />

    <div class="grid min-h-0 flex-1 gap-0 lg:grid-cols-[minmax(0,3fr)_minmax(360px,2fr)]">
        <!-- Izquierda: búsqueda y adeudo -->
        <section class="flex flex-col gap-5 border-b p-4 md:p-6 lg:border-r lg:border-b-0" aria-label="Crédito">
            <div class="flex items-center justify-between gap-3">
                <h1 class="text-titulo">Mesa de cobro</h1>
                <div class="flex items-center gap-2 text-xs text-muted-foreground">
                    <template v-if="miCaja.datos.value?.sesion">
                        Caja <span class="clave">{{ miCaja.datos.value.caja?.codigo }}</span>
                        <InsigniaEstado :estado="miCaja.datos.value.sesion.estado" />
                    </template>
                    <span v-else-if="miCaja.datos.value" class="flex items-center gap-1 text-pendiente">
                        <TriangleAlert class="size-3.5" aria-hidden="true" />
                        Caja sin sesión abierta: el cobro entra en continuidad
                    </span>
                </div>
            </div>

            <div class="relative">
                <Search class="pointer-events-none absolute top-1/2 left-3.5 size-5 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
                <input
                    ref="entradaBusqueda"
                    v-model="busqueda"
                    v-focus
                    type="search"
                    class="h-14 w-full rounded-lg border border-input bg-card pr-16 pl-11 text-base shadow-e1 transition-shadow focus-visible:ring-2 focus-visible:ring-ring/40"
                    placeholder="Número de contrato o nombre del cliente"
                    aria-label="Buscar crédito por número de contrato o nombre"
                    aria-keyshortcuts="F2"
                    role="combobox"
                    :aria-expanded="resultados.length > 0"
                    aria-controls="mesa-resultados"
                    @keydown="tecladoBusqueda"
                />
                <Loader2 v-if="buscando" class="absolute top-1/2 right-12 size-4 -translate-y-1/2 animate-spin text-muted-foreground" aria-label="Buscando" />
                <kbd class="clave absolute top-1/2 right-3 -translate-y-1/2 rounded-sm border px-1.5 text-[10px] text-muted-foreground">F2</kbd>
                <Transition name="deslizar">
                    <ul
                        v-if="resultados.length > 0"
                        id="mesa-resultados"
                        role="listbox"
                        class="absolute inset-x-0 top-full z-20 mt-1 max-h-80 overflow-y-auto rounded-lg border bg-popover p-1 shadow-e1"
                    >
                        <li
                            v-for="(c, i) in resultados"
                            :key="c.uuid"
                            role="option"
                            :aria-selected="i === indice"
                            :class="['flex cursor-pointer items-center gap-3 rounded-md px-3 py-2', i === indice && 'bg-accent']"
                            @mouseenter="indice = i"
                            @click="elegir(c)"
                        >
                            <span class="clave w-32 font-medium">{{ c.numero_contrato }}</span>
                            <span class="min-w-0 flex-1 truncate">{{ c.cliente?.nombre }}</span>
                            <InsigniaEstado :estado="c.estado" />
                            <Monto v-if="c.saldo" :valor="c.saldo.saldo_atrasado" />
                        </li>
                    </ul>
                </Transition>
            </div>

            <EstadoError v-if="errorBusqueda" :error="errorBusqueda" compacto @reintentar="buscar(busqueda.trim())" />

            <div v-if="cargandoCredito" class="space-y-3">
                <div class="h-20 animate-pulso rounded-lg bg-muted" />
                <div class="h-40 animate-pulso rounded-lg bg-muted" />
            </div>

            <EstadoVacio
                v-else-if="!credito"
                titulo="Busca el crédito a cobrar"
                descripcion="Escribe el número de contrato (por ejemplo ORI26S0001) o al menos tres letras del nombre del cliente."
                :icono="Landmark"
            />

            <template v-else>
                <header class="flex animate-entrar flex-wrap items-start justify-between gap-3 rounded-lg border bg-card p-4">
                    <div class="min-w-0">
                        <p class="clave text-lg font-semibold">{{ credito.numero_contrato }}</p>
                        <p class="truncate text-muted-foreground">{{ credito.cliente?.nombre }} · {{ credito.producto?.nombre }}</p>
                    </div>
                    <div class="flex items-center gap-2">
                        <InsigniaEstado :estado="credito.estado" />
                        <span v-if="credito.saldo?.dias_atraso" class="cifra text-sm text-vencido">{{ credito.saldo.dias_atraso }} días de atraso</span>
                    </div>
                </header>

                <dl class="grid animate-entrar grid-cols-2 gap-px overflow-hidden rounded-lg border bg-border sm:grid-cols-4">
                    <div class="bg-card p-3">
                        <dt class="text-xs text-muted-foreground">Vencido a pagar hoy</dt>
                        <dd class="mt-1"><Monto :valor="credito.saldo?.saldo_atrasado ?? '0'" tamano="lg" /></dd>
                    </div>
                    <div class="bg-card p-3">
                        <dt class="text-xs text-muted-foreground">Siguiente pago</dt>
                        <dd class="mt-1 text-sm"><Fecha :valor="credito.saldo?.fecha_siguiente_pago" /></dd>
                    </div>
                    <div class="bg-card p-3">
                        <dt class="text-xs text-muted-foreground">Saldo total</dt>
                        <dd class="mt-1"><Monto :valor="credito.saldo?.saldo_total ?? '0'" /></dd>
                    </div>
                    <div class="bg-card p-3">
                        <dt class="text-xs text-muted-foreground">Para liquidar</dt>
                        <dd class="mt-1"><Monto :valor="credito.saldo?.saldo_liquidar ?? '0'" /></dd>
                    </div>
                </dl>

                <div class="rounded-lg border bg-card">
                    <h2 class="border-b px-4 py-2.5 text-sm font-semibold">Saldo por concepto</h2>
                    <table class="w-full text-tabla">
                        <thead>
                            <tr class="border-b">
                                <th scope="col" class="text-meta h-8 px-4 text-left text-muted-foreground">Concepto</th>
                                <th scope="col" class="text-meta h-8 px-4 text-right text-muted-foreground">Atrasado</th>
                                <th scope="col" class="text-meta h-8 px-4 text-right text-muted-foreground">Saldo</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="c in credito.saldos_por_concepto" :key="c.categoria" class="h-9 border-b last:border-0">
                                <td class="px-4">{{ humanizar(c.categoria) }}</td>
                                <td class="px-4 text-right"><Monto :valor="c.atrasado" /></td>
                                <td class="px-4 text-right"><Monto :valor="c.saldo" /></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <a :href="`/creditos/${credito.uuid}`" class="self-start text-sm font-medium text-primary hover:underline">Abrir ficha del crédito</a>
            </template>
        </section>

        <!-- Derecha: cobro -->
        <section class="flex flex-col gap-4 bg-card/40 p-4 md:p-6" aria-label="Cobro">
            <template v-if="comprobante">
                <div class="flex animate-entrar flex-col items-center gap-3 rounded-lg border border-positivo/30 bg-positivo-tenue/60 p-6 text-center" role="status" aria-live="polite">
                    <CircleCheck class="size-10 text-positivo" aria-hidden="true" />
                    <p class="text-subtitulo">
                        {{ comprobante.repetido ? 'Este cobro ya estaba registrado' : 'Pago registrado' }}
                    </p>
                    <p class="text-muted-foreground">
                        Folio <span class="clave font-medium text-foreground">{{ comprobante.folio }}</span> ·
                        <InsigniaEstado :estado="comprobante.estado" />
                    </p>
                    <Monto :valor="comprobante.monto" :moneda="comprobante.moneda" tamano="xl" />
                    <dl class="grid w-full grid-cols-2 gap-2 text-sm">
                        <dt class="text-left text-muted-foreground">Saldo anterior</dt>
                        <dd class="text-right"><Monto :valor="comprobante.saldo_anterior" /></dd>
                        <dt class="text-left text-muted-foreground">Saldo posterior</dt>
                        <dd class="text-right"><Monto :valor="comprobante.saldo_posterior" /></dd>
                        <template v-if="comprobante.excedente && comprobante.excedente !== '0.00'">
                            <dt class="text-left text-muted-foreground">Excedente</dt>
                            <dd class="text-right"><Monto :valor="comprobante.excedente" /></dd>
                        </template>
                    </dl>
                    <div class="flex w-full flex-wrap gap-2">
                        <Button v-if="comprobante.recibo" as-child variant="outline" class="flex-1">
                            <a :href="pagosApi.urlPdfRecibo(comprobante.recibo.uuid)" target="_blank" rel="noopener">
                                <FileText class="size-4" aria-hidden="true" />Recibo {{ comprobante.recibo.folio }}
                            </a>
                        </Button>
                        <Button class="flex-1" @click="nuevoCobro">Nuevo cobro (F2)</Button>
                    </div>
                </div>
            </template>

            <template v-else>
                <div class="space-y-1.5">
                    <label for="monto" class="text-sm font-medium">Monto recibido</label>
                    <CampoMonto id="monto" ref="campoMonto" v-model="monto" grande :disabled="!credito" @keydown.enter="cobrar" />
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div class="space-y-1.5">
                        <label for="medio" class="text-sm font-medium">Forma de pago</label>
                        <select id="medio" v-model="medio" class="h-control w-full rounded-md border border-input bg-card px-2 text-sm" aria-keyshortcuts="F4">
                            <option v-for="m in medios.datos.value ?? []" :key="m.uuid" :value="m.codigo">{{ m.nombre }}</option>
                        </select>
                    </div>
                    <div class="space-y-1.5">
                        <label for="excedente" class="text-sm font-medium">Si sobra</label>
                        <select id="excedente" v-model="estrategia" class="h-control w-full rounded-md border border-input bg-card px-2 text-sm">
                            <option v-for="e in ESTRATEGIAS" :key="e.valor" :value="e.valor">{{ e.etiqueta }}</option>
                        </select>
                    </div>
                </div>

                <div v-if="medioActual?.requiere_referencia" class="space-y-1.5">
                    <label for="referencia" class="text-sm font-medium">Referencia</label>
                    <input id="referencia" v-model.trim="referencia" maxlength="100" class="clave h-control w-full rounded-md border border-input bg-card px-3 text-sm" />
                </div>

                <div class="rounded-lg border bg-card p-4" aria-live="polite">
                    <div class="mb-2 flex items-center justify-between">
                        <h2 class="text-sm font-semibold">Cómo se aplicará</h2>
                        <Loader2 v-if="simulando" class="size-4 animate-spin text-muted-foreground" aria-label="Calculando" />
                    </div>
                    <p v-if="!simulacion" class="text-sm text-muted-foreground">
                        {{ credito ? 'Escribe el monto para ver la aplicación calculada por el servidor.' : 'Elige un crédito.' }}
                    </p>
                    <template v-else>
                        <ul class="divide-y text-sm">
                            <li v-for="(a, i) in simulacion.aplicaciones" :key="i" class="flex justify-between gap-2 py-1.5">
                                <span>
                                    {{ humanizar(a.categoria) }}
                                    <span v-if="a.numero_cuota" class="text-muted-foreground">· cuota {{ a.numero_cuota }}</span>
                                    <span v-if="a.es_pago_adelantado" class="text-info"> · adelantado</span>
                                </span>
                                <Monto :valor="a.monto" />
                            </li>
                        </ul>
                        <div class="mt-3 flex justify-between border-t pt-3 text-sm">
                            <span class="text-muted-foreground">Saldo después del pago</span>
                            <Monto :valor="simulacion.saldo.despues" class="font-semibold" />
                        </div>
                    </template>
                </div>

                <EstadoError v-if="cobro.error.value" :error="cobro.error.value" compacto />

                <Button size="lg" class="mt-auto h-14 text-base" :disabled="!puedeCobrar" :aria-busy="cobro.procesando.value" @click="cobrar">
                    <Loader2 v-if="cobro.mostrarEspera.value" class="size-5 animate-spin" aria-hidden="true" />
                    <HandCoins v-else class="size-5" aria-hidden="true" />
                    {{ cobro.procesando.value ? 'Procesando…' : 'Cobrar' }}
                    <kbd class="clave ml-auto rounded-sm border border-primary-foreground/30 px-1.5 text-[10px]">F9</kbd>
                </Button>
            </template>
        </section>
    </div>
</template>
