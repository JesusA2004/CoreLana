<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { CalendarClock, XCircle } from '@lucide/vue';
import { toast } from 'vue-sonner';
import Paginador from '@/components/cobranza/Paginador.vue';
import { useContratos } from '@/components/cobranza/useContratos';
import DialogoConfirmar from '@/components/nucleo/DialogoConfirmar.vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import Monto from '@/components/nucleo/Monto.vue';
import Segmentos from '@/components/rutas/Segmentos.vue';
import { Button } from '@/components/ui/button';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { cobranzaApi } from '@/lib/api/cobranza';
import type { EstadoPromesa, PaginaNumerada, Promesa } from '@/lib/api/cobranza';

defineOptions({ layout: { breadcrumbs: [{ title: 'Cobranza y campo', href: '/cobranza/cola' }, { title: 'Promesas de pago', href: '/cobranza/promesas' }] } });

const { puede } = usePermisos();
const puedeCancelar = puede('cobranza.promesa.cancelar');
const estado = ref<'todas' | EstadoPromesa>('pendiente');
const pagina = ref(1);
const POR_PAGINA = 25;
const { contratos, resolver } = useContratos();

const consulta = useConsulta<PaginaNumerada<Promesa>>(
    (senal) =>
        cobranzaApi.promesas({ estado: estado.value === 'todas' ? undefined : estado.value, page: pagina.value, por_pagina: POR_PAGINA }, senal),
    { dependencias: [estado, pagina] },
);

watch(estado, () => (pagina.value = 1));
watch(
    () => consulta.datos.value,
    (d) => d && void resolver(d.data.map((p) => p.credito_uuid)),
);

const promesas = computed(() => consulta.datos.value?.data ?? []);
const opciones = [
    { valor: 'pendiente' as const, etiqueta: 'Pendientes' },
    { valor: 'parcial' as const, etiqueta: 'Parciales' },
    { valor: 'incumplida' as const, etiqueta: 'Incumplidas' },
    { valor: 'cumplida' as const, etiqueta: 'Cumplidas' },
    { valor: 'todas' as const, etiqueta: 'Todas' },
];

const ROLES: Record<EstadoPromesa, 'pendiente' | 'positivo' | 'vencido' | 'revertido'> = {
    pendiente: 'pendiente',
    parcial: 'pendiente',
    cumplida: 'positivo',
    incumplida: 'vencido',
    cancelada: 'revertido',
};

const aCancelar = ref<Promesa | null>(null);
const procesando = ref(false);
const errorCancelar = ref<unknown>(null);

async function cancelar(motivo: string): Promise<void> {
    if (!aCancelar.value) {
        return;
    }

    procesando.value = true;
    errorCancelar.value = null;

    try {
        await cobranzaApi.cancelarPromesa(aCancelar.value.uuid, motivo);
        toast.success('Promesa cancelada.');
        aCancelar.value = null;
        await consulta.recargar();
    } catch (e) {
        errorCancelar.value = e;
    } finally {
        procesando.value = false;
    }
}

function avance(p: Promesa): number {
    const total = Number(p.monto);

    return total > 0 ? Math.min(1, Number(p.monto_pagado) / total) : 0;
}
</script>

<template>
    <Head title="Promesas de pago" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <EncabezadoPagina titulo="Promesas de pago">
            <template #acciones>
                <Segmentos v-model="estado" :opciones="opciones" etiqueta="Estado de la promesa" />
            </template>
        </EncabezadoPagina>

        <EstadoError v-if="consulta.error.value" :error="consulta.error.value" @reintentar="consulta.recargar" />
        <div v-else-if="consulta.cargando.value && !consulta.datos.value" class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
            <div v-for="n in 6" :key="n" class="h-36 animate-pulso rounded-lg bg-muted" />
        </div>
        <EstadoVacio v-else-if="promesas.length === 0" titulo="Sin promesas en este estado" :icono="CalendarClock" />

        <TransitionGroup v-else tag="ul" name="lista" class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
            <li
                v-for="(p, i) in promesas"
                :key="p.uuid"
                class="flex animate-entrar flex-col gap-3 rounded-lg border bg-card p-4"
                :style="{ animationDelay: `${Math.min(i, 9) * 30}ms` }"
            >
                <header class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <Link v-if="p.credito_uuid" :href="`/creditos/${p.credito_uuid}`" class="clave text-sm font-medium text-primary hover:underline">
                            {{ contratos[p.credito_uuid]?.numero ?? 'Ver crédito' }}
                        </Link>
                        <p class="truncate text-sm text-muted-foreground">{{ p.credito_uuid ? contratos[p.credito_uuid]?.cliente ?? '' : '' }}</p>
                    </div>
                    <InsigniaEstado :estado="p.estado" :rol="ROLES[p.estado]" />
                </header>
                <div class="flex items-end justify-between gap-3">
                    <div>
                        <p class="text-meta text-muted-foreground">Prometió</p>
                        <Monto :valor="p.monto" tamano="lg" />
                    </div>
                    <div class="text-right text-sm">
                        <p class="text-muted-foreground">Para el <Fecha :valor="p.fecha_compromiso" /></p>
                        <p class="text-xs text-muted-foreground">Límite <Fecha :valor="p.fecha_limite" /></p>
                    </div>
                </div>
                <div>
                    <div class="h-1.5 overflow-hidden rounded-full bg-muted" role="img" :aria-label="`Pagado ${p.monto_pagado} de ${p.monto}`">
                        <div
                            class="h-full origin-left rounded-full transition-transform duration-(--dur-lenta) ease-(--ease-salida)"
                            :class="p.estado === 'incumplida' ? 'bg-vencido' : 'bg-positivo'"
                            :style="{ transform: `scaleX(${avance(p)})` }"
                        />
                    </div>
                    <p class="mt-1 text-xs text-muted-foreground">Pagado <Monto :valor="p.monto_pagado" /></p>
                </div>
                <p v-if="p.comentario" class="line-clamp-2 text-sm text-muted-foreground">{{ p.comentario }}</p>
                <p v-if="p.motivo_cancelacion" class="text-sm text-muted-foreground">Cancelada: {{ p.motivo_cancelacion }}</p>
                <footer v-if="puedeCancelar && p.estado === 'pendiente'" class="mt-auto flex justify-end">
                    <Button variant="ghost" size="sm" class="text-negativo" @click="aCancelar = p">
                        <XCircle class="size-4" aria-hidden="true" /> Cancelar promesa
                    </Button>
                </footer>
            </li>
        </TransitionGroup>

        <Paginador
            v-if="consulta.datos.value"
            :pagina="pagina"
            :por-pagina="POR_PAGINA"
            :total="consulta.datos.value.meta.total"
            @cambiar="(n) => (pagina = n)"
        />

        <DialogoConfirmar
            :abierto="aCancelar !== null"
            titulo="Cancelar promesa de pago"
            texto-confirmar="Cancelar promesa"
            destructivo
            pedir-motivo
            :motivo-minimo="3"
            :procesando="procesando"
            :error="errorCancelar"
            @update:abierto="(v) => !v && (aCancelar = null)"
            @confirmar="cancelar"
        >
            <p v-if="aCancelar" class="text-sm">
                Promesa de <Monto :valor="aCancelar.monto" /> para el <Fecha :valor="aCancelar.fecha_compromiso" />.
            </p>
        </DialogoConfirmar>
    </div>
</template>
