<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import { FileText, Inbox } from '@lucide/vue';
import ConteoDenominaciones from '@/components/caja/ConteoDenominaciones.vue';
import DialogoConfirmar from '@/components/nucleo/DialogoConfirmar.vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import Monto from '@/components/nucleo/Monto.vue';
import PermisoGate from '@/components/nucleo/PermisoGate.vue';
import { Button } from '@/components/ui/button';
import { useAccionUnica } from '@/composables/useAccionUnica';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { useTablaCursor } from '@/composables/useTablaCursor';
import { cajaApi } from '@/lib/api/servicios';
import type { Denominacion, Entrega } from '@/lib/api/tipos';
import { conteoParaApi } from '@/lib/caja';

defineOptions({ layout: { breadcrumbs: [{ title: 'Caja y valores', href: '/caja' }, { title: 'Recepción de efectivo', href: '/caja/recepcion' }] } });

type Estado = 'pendiente_recepcion' | 'recibida' | 'rechazada';
const ESTADOS: { valor: Estado; etiqueta: string }[] = [
    { valor: 'pendiente_recepcion', etiqueta: 'Por recibir' },
    { valor: 'recibida', etiqueta: 'Recibidas' },
    { valor: 'rechazada', etiqueta: 'Rechazadas' },
];

const { puede } = usePermisos();
const estado = ref<Estado>('pendiente_recepcion');
const lista = useTablaCursor<Entrega>(
    ({ cursor, limite, senal }) =>
        cajaApi.entregas({ estado: estado.value, todas: puede('caja.entrega.recibir') ? true : undefined, cursor: cursor ?? undefined, por_pagina: limite }, senal),
    { limite: 25 },
);
watch(estado, () => void lista.recargar());

const bovedas = useConsulta((s) => (puede('caja.boveda.ver') ? cajaApi.bovedas(s).then((r) => r.data) : Promise.resolve([])));
const denominaciones = useConsulta((s) => cajaApi.denominaciones('MXN', undefined, s).then((r) => r.data));

const seleccion = ref<Entrega | null>(null);
const modo = ref<'recibir' | 'rechazar' | null>(null);
const cantidades = ref<Record<string, number>>({});
const boveda = ref('');
const conteo = computed(() => conteoParaApi((denominaciones.datos.value ?? []) as Denominacion[], cantidades.value));

const recibir = useAccionUnica((clave) =>
    cajaApi.recibir(seleccion.value!.uuid, { conteo: conteo.value, caja_resguardo_uuid: boveda.value || undefined }, clave),
);
const rechazar = useAccionUnica((clave, motivo: string) => cajaApi.rechazar(seleccion.value!.uuid, motivo, clave));

function abrir(e: Entrega, m: 'recibir' | 'rechazar'): void {
    seleccion.value = e;
    modo.value = m;
    cantidades.value = {};
    boveda.value = bovedas.datos.value?.[0]?.uuid ?? '';
    recibir.reiniciar();
    rechazar.reiniciar();
}

function cerrar(): void {
    modo.value = null;
}

async function confirmar(motivo?: string): Promise<void> {
    const r = modo.value === 'recibir' ? await recibir.ejecutar() : await rechazar.ejecutar(motivo ?? '');

    if (!r) {
        return;
    }

    const d = r.data.diferencia_recepcion;
    toast.success(
        modo.value === 'recibir'
            ? d && d !== '0.00'
                ? `Entrega ${r.data.folio} recibida. La diferencia quedó registrada a cargo de quien entregó.`
                : `Entrega ${r.data.folio} recibida completa.`
            : `Entrega ${r.data.folio} rechazada.`,
    );
    cerrar();
    await lista.recargar();
}

const accion = computed(() => (modo.value === 'rechazar' ? rechazar : recibir));
</script>

<template>
    <Head title="Recepción de efectivo" />

    <div class="mx-auto flex w-full max-w-5xl flex-col gap-5 p-4 md:p-6">
        <EncabezadoPagina titulo="Recepción de efectivo" />

        <div class="inline-flex self-start rounded-md border bg-card p-0.5" role="tablist" aria-label="Estado de las entregas">
            <button
                v-for="e in ESTADOS"
                :key="e.valor"
                role="tab"
                :aria-selected="estado === e.valor"
                :class="[
                    'rounded-[5px] px-3 py-1 text-sm transition-colors duration-(--dur-instant)',
                    estado === e.valor ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground',
                ]"
                @click="estado = e.valor"
            >
                {{ e.etiqueta }}
            </button>
        </div>

        <EstadoError v-if="lista.error.value" :error="lista.error.value" @reintentar="lista.recargar" />
        <div v-else-if="lista.cargando.value && lista.filas.value.length === 0" class="space-y-2">
            <div v-for="n in 3" :key="n" class="h-24 animate-pulso rounded-lg bg-muted" />
        </div>
        <EstadoVacio
            v-else-if="lista.filas.value.length === 0"
            :titulo="estado === 'pendiente_recepcion' ? 'No hay efectivo por recibir' : 'Sin entregas en esta lista'"
            :icono="Inbox"
        />

        <TransitionGroup v-else tag="ul" name="lista" class="relative flex flex-col gap-2">
            <li v-for="e in lista.filas.value" :key="e.uuid" class="flex flex-wrap items-center gap-4 rounded-lg border bg-card p-4">
                <div class="min-w-0 flex-1">
                    <p class="flex flex-wrap items-center gap-2">
                        <span class="clave font-medium">{{ e.folio }}</span>
                        <InsigniaEstado :estado="e.estado" />
                    </p>
                    <p class="text-sm text-muted-foreground">
                        Entregada <Fecha :valor="e.registrada_en" modo="relativo" />
                        <template v-if="e.recibida_en">, recibida <Fecha :valor="e.recibida_en" modo="relativo" /></template>
                        <template v-if="e.motivo_rechazo">. Motivo: {{ e.motivo_rechazo }}</template>
                    </p>
                </div>
                <div class="text-right">
                    <Monto :valor="e.monto" :moneda="e.moneda" tamano="lg" />
                    <p v-if="e.diferencia_recepcion && e.diferencia_recepcion !== '0.00'" class="text-xs text-vencido">
                        Diferencia <Monto :valor="e.diferencia_recepcion" />
                    </p>
                </div>
                <div class="flex gap-2">
                    <Button as-child variant="ghost" size="icon" aria-label="Ver comprobante">
                        <a :href="cajaApi.urlPdfEntrega(e.uuid)" target="_blank" rel="noopener"><FileText class="size-4" aria-hidden="true" /></a>
                    </Button>
                    <template v-if="e.estado === 'pendiente_recepcion'">
                        <PermisoGate permiso="caja.entrega.rechazar">
                            <Button variant="outline" size="sm" @click="abrir(e, 'rechazar')">Rechazar</Button>
                        </PermisoGate>
                        <PermisoGate permiso="caja.entrega.recibir">
                            <Button size="sm" @click="abrir(e, 'recibir')">Recibir y contar</Button>
                        </PermisoGate>
                    </template>
                </div>
            </li>
        </TransitionGroup>

        <nav v-if="lista.hayAnterior.value || lista.haySiguiente.value" class="flex justify-end gap-2" aria-label="Paginación">
            <Button variant="outline" size="sm" :disabled="!lista.hayAnterior.value" @click="lista.anterior">Anterior</Button>
            <Button variant="outline" size="sm" :disabled="!lista.haySiguiente.value" @click="lista.siguiente">Siguiente</Button>
        </nav>
    </div>

    <DialogoConfirmar
        :abierto="modo !== null"
        :titulo="modo === 'rechazar' ? `Rechazar entrega ${seleccion?.folio ?? ''}` : `Recibir entrega ${seleccion?.folio ?? ''}`"
        :texto-confirmar="modo === 'rechazar' ? 'Rechazar' : 'Recibir'"
        :destructivo="modo === 'rechazar'"
        :pedir-motivo="modo === 'rechazar'"
        :procesando="accion.procesando.value"
        :mostrar-espera="accion.mostrarEspera.value"
        :error="accion.error.value"
        @update:abierto="(v) => !v && cerrar()"
        @confirmar="confirmar"
    >
        <template v-if="modo === 'recibir'">
            <p class="text-sm">
                Declarado por quien entrega: <Monto :valor="seleccion?.monto ?? '0'" class="font-semibold" />
            </p>
            <ConteoDenominaciones v-model="cantidades" :denominaciones="denominaciones.datos.value ?? []" titulo="Tu conteo" />
            <div v-if="(bovedas.datos.value ?? []).length > 0" class="space-y-1.5">
                <label for="boveda" class="text-sm font-medium">Resguardar en</label>
                <select id="boveda" v-model="boveda" class="h-control w-full rounded-md border border-input bg-card px-2 text-sm">
                    <option v-for="b in bovedas.datos.value" :key="b.uuid" :value="b.uuid">{{ b.nombre }} ({{ b.codigo }})</option>
                </select>
            </div>
        </template>
    </DialogoConfirmar>
</template>
