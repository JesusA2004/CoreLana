<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { useIntervalFn } from '@vueuse/core';
import { computed, onMounted, ref } from 'vue';
import { BellRing, Check, Loader2, MapPinned, RefreshCw, Satellite, X } from '@lucide/vue';
import { toast } from 'vue-sonner';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import MapaCampo from '@/components/rutas/MapaCampo.vue';
import type { MarcadorCampo } from '@/components/rutas/MapaCampo.vue';
import Segmentos from '@/components/rutas/Segmentos.vue';
import { useDatosCampo } from '@/components/rutas/useDatosCampo';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { mensajeDeError } from '@/lib/api';
import { ETIQUETAS_ALERTA, rutasApi } from '@/lib/api/rutas';
import type { AlertaCampo, PosicionEnVivo } from '@/lib/api/rutas';

defineOptions({ layout: { breadcrumbs: [{ title: 'Cobranza y campo', href: '/cobranza/cola' }, { title: 'Mapa de campo', href: '/rutas/mapa' }] } });

const { puede } = usePermisos();
const verAlertas = puede('rutas.alerta.ver');
const gestionarAlertas = puede('rutas.alerta.gestionar');
const campo = useDatosCampo();
onMounted(() => void campo.cargar());

const posiciones = useConsulta<PosicionEnVivo[]>((senal) => rutasApi.enVivo({}, senal).then((r) => r.data));
const alertas = useConsulta<AlertaCampo[]>((senal) => rutasApi.alertas({ estado: 'abierta', por_pagina: 100 }, senal).then((r) => r.data), {
    inmediata: verAlertas,
});

const { pause, resume } = useIntervalFn(() => {
    void posiciones.recargar();

    if (verAlertas) {
        void alertas.recargar();
    }
}, 30000);

const panel = ref<'gestores' | 'alertas'>('gestores');
const seleccionado = ref<string | null>(null);

const TONO_FRESCURA: Record<string, MarcadorCampo['tono']> = { reciente: 'positivo', antigua: 'pendiente', sin_posicion_reciente: 'neutro' };
const ETIQUETA_FRESCURA: Record<string, string> = { reciente: 'Señal reciente', antigua: 'Señal antigua', sin_posicion_reciente: 'Sin señal reciente' };

const marcadores = computed<MarcadorCampo[]>(() => [
    ...(posiciones.datos.value ?? []).map((p) => ({
        id: p.jornada_uuid,
        latitud: p.latitud,
        longitud: p.longitud,
        tipo: 'gestor' as const,
        etiqueta: p.gestor.nombre,
        detalle: p.ruta.clave ?? undefined,
        tono: p.estado_geocerca === 'fuera' ? ('negativo' as const) : (TONO_FRESCURA[p.frescura] ?? 'neutro'),
    })),
    ...(alertas.datos.value ?? [])
        .filter((a) => a.latitud !== null && a.longitud !== null)
        .map((a) => ({
            id: a.uuid,
            latitud: a.latitud!,
            longitud: a.longitud!,
            tipo: 'alerta' as const,
            etiqueta: ETIQUETAS_ALERTA[a.tipo] ?? a.tipo,
            detalle: campo.gestor(a.gestor_uuid),
            tono: 'negativo' as const,
        })),
]);

const segmentos = computed(() => [
    { valor: 'gestores' as const, etiqueta: 'En jornada', cuenta: posiciones.datos.value?.length ?? null },
    ...(verAlertas ? [{ valor: 'alertas' as const, etiqueta: 'Alertas', cuenta: alertas.datos.value?.length ?? null }] : []),
]);

function seleccionar(id: string): void {
    seleccionado.value = id;

    if ((alertas.datos.value ?? []).some((a) => a.uuid === id)) {
        panel.value = 'alertas';
    } else {
        panel.value = 'gestores';
    }

    document.getElementById(`campo-${id}`)?.scrollIntoView({ block: 'nearest' });
}

const atendiendo = ref<string | null>(null);

async function atender(a: AlertaCampo, accion: 'atender' | 'descartar'): Promise<void> {
    atendiendo.value = a.uuid;

    try {
        await rutasApi.atenderAlerta(a.uuid, accion);
        toast.success(accion === 'atender' ? 'Alerta atendida.' : 'Alerta descartada.');
        await alertas.recargar();
    } catch (e) {
        toast.error(mensajeDeError(e));
    } finally {
        atendiendo.value = null;
    }
}

function actualizar(): void {
    pause();
    void posiciones.recargar();

    if (verAlertas) {
        void alertas.recargar();
    }

    resume();
}
</script>

<template>
    <Head title="Mapa de campo" />

    <div class="flex flex-1 flex-col gap-4 p-4 md:p-6">
        <EncabezadoPagina titulo="Mapa de campo">
            <template #acciones>
                <span class="flex items-center gap-1.5 text-xs text-muted-foreground" role="status">
                    <span class="inline-flex size-2 rounded-full bg-positivo" aria-hidden="true" />
                    Se actualiza cada 30 s
                </span>
                <button
                    type="button"
                    class="flex size-8 items-center justify-center rounded-md border bg-card hover:bg-muted"
                    aria-label="Actualizar ahora"
                    @click="actualizar"
                >
                    <RefreshCw class="size-4" :class="posiciones.cargando.value ? 'animate-spin' : ''" aria-hidden="true" />
                </button>
            </template>
        </EncabezadoPagina>

        <div class="grid min-h-0 flex-1 gap-4 lg:grid-cols-[minmax(0,1fr)_22rem]">
            <MapaCampo :marcadores="marcadores" :seleccionado="seleccionado" class="min-h-[28rem]" @seleccionar="seleccionar" />

            <aside class="flex min-h-0 flex-col gap-3 rounded-lg border bg-card p-3">
                <Segmentos v-if="segmentos.length > 1" v-model="panel" :opciones="segmentos" etiqueta="Panel" />

                <div class="min-h-0 flex-1 overflow-y-auto">
                    <template v-if="panel === 'gestores'">
                        <EstadoError v-if="posiciones.error.value" :error="posiciones.error.value" compacto @reintentar="posiciones.recargar" />
                        <div v-else-if="posiciones.cargando.value && !posiciones.datos.value" class="space-y-2">
                            <div v-for="n in 5" :key="n" class="h-14 animate-pulso rounded-md bg-muted" />
                        </div>
                        <p v-else-if="(posiciones.datos.value ?? []).length === 0" class="flex flex-col items-center gap-2 py-10 text-center text-sm text-muted-foreground">
                            <Satellite class="size-5" aria-hidden="true" /> Nadie en jornada ahora
                        </p>
                        <TransitionGroup v-else tag="ul" name="lista" class="space-y-1">
                            <li v-for="p in posiciones.datos.value ?? []" :id="`campo-${p.jornada_uuid}`" :key="p.jornada_uuid">
                                <button
                                    type="button"
                                    class="flex w-full items-center gap-3 rounded-md p-2 text-left transition-colors duration-(--dur-instant) hover:bg-muted"
                                    :class="seleccionado === p.jornada_uuid ? 'bg-muted' : ''"
                                    @click="seleccionado = p.jornada_uuid"
                                >
                                    <span
                                        class="size-2.5 shrink-0 rounded-full"
                                        :class="p.estado_geocerca === 'fuera' ? 'bg-negativo' : p.frescura === 'reciente' ? 'bg-positivo' : p.frescura === 'antigua' ? 'bg-pendiente' : 'bg-muted-foreground/50'"
                                        aria-hidden="true"
                                    />
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate text-sm font-medium">{{ p.gestor.nombre }}</span>
                                        <span class="block truncate text-xs text-muted-foreground">
                                            {{ p.ruta.clave ?? 'Sin ruta' }} · {{ ETIQUETA_FRESCURA[p.frescura] ?? p.frescura }} · <Fecha :valor="p.capturado_en" modo="relativo" />
                                        </span>
                                    </span>
                                    <InsigniaEstado v-if="p.estado_geocerca === 'fuera'" estado="fuera" rol="negativo" etiqueta="Fuera" />
                                </button>
                            </li>
                        </TransitionGroup>
                    </template>

                    <template v-else>
                        <EstadoError v-if="alertas.error.value" :error="alertas.error.value" compacto @reintentar="alertas.recargar" />
                        <p v-else-if="(alertas.datos.value ?? []).length === 0" class="flex flex-col items-center gap-2 py-10 text-center text-sm text-muted-foreground">
                            <BellRing class="size-5" aria-hidden="true" /> Sin alertas abiertas
                        </p>
                        <TransitionGroup v-else tag="ul" name="lista" class="space-y-2">
                            <li
                                v-for="a in alertas.datos.value ?? []"
                                :id="`campo-${a.uuid}`"
                                :key="a.uuid"
                                class="space-y-2 rounded-md border p-2.5 transition-colors duration-(--dur-instant)"
                                :class="seleccionado === a.uuid ? 'border-negativo/50 bg-negativo-tenue/40' : ''"
                            >
                                <button type="button" class="block w-full text-left" @click="seleccionado = a.uuid">
                                    <span class="flex items-center gap-2 text-sm font-medium">
                                        <MapPinned class="size-4 text-negativo" aria-hidden="true" />{{ ETIQUETAS_ALERTA[a.tipo] ?? a.tipo }}
                                    </span>
                                    <span class="block text-xs text-muted-foreground">
                                        {{ campo.gestor(a.gestor_uuid) }} · {{ campo.etiquetaRuta(a.ruta_uuid) }} · <Fecha :valor="a.abierta_en" modo="relativo" />
                                        <template v-if="a.ocurrencias > 1"> · {{ a.ocurrencias }} veces</template>
                                    </span>
                                </button>
                                <div v-if="gestionarAlertas" class="flex justify-end gap-1">
                                    <button
                                        type="button"
                                        class="inline-flex h-7 items-center gap-1 rounded-md px-2 text-xs hover:bg-muted"
                                        :disabled="atendiendo === a.uuid"
                                        @click="atender(a, 'descartar')"
                                    >
                                        <X class="size-3.5" aria-hidden="true" /> Descartar
                                    </button>
                                    <button
                                        type="button"
                                        class="inline-flex h-7 items-center gap-1 rounded-md bg-primary px-2 text-xs text-primary-foreground"
                                        :disabled="atendiendo === a.uuid"
                                        @click="atender(a, 'atender')"
                                    >
                                        <Loader2 v-if="atendiendo === a.uuid" class="size-3.5 animate-spin" aria-hidden="true" />
                                        <Check v-else class="size-3.5" aria-hidden="true" /> Atendida
                                    </button>
                                </div>
                            </li>
                        </TransitionGroup>
                    </template>
                </div>
            </aside>
        </div>
    </div>
</template>
