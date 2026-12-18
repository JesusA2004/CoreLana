<script setup lang="ts">
import { useDocumentVisibility, useIntervalFn } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import { Bell, CheckCheck } from '@lucide/vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import { Button } from '@/components/ui/button';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle, SheetTrigger } from '@/components/ui/sheet';
import { usePuede } from '@/composables/usePuede';
import { comunicacionesApi } from '@/lib/api/servicios';
import type { Notificacion } from '@/lib/api/tipos';

/**
 * Centro de notificaciones (Comunicaciones). Consulta el contador cada 60 s solo con la pestaña
 * visible; la lista se carga al abrir el panel.
 */
const puedeVer = usePuede('comunicaciones.notificacion.ver_propio');
const noLeidas = ref(0);
const abierto = ref(false);
const lista = ref<Notificacion[]>([]);
const cargando = ref(false);
const error = ref<unknown>(null);
const soloNoLeidas = ref(false);
const visibilidad = useDocumentVisibility();

async function actualizarContador(): Promise<void> {
    if (!puedeVer.value || visibilidad.value !== 'visible') {
        return;
    }

    try {
        noLeidas.value = (await comunicacionesApi.noLeidas()).data.no_leidas;
    } catch {
        // El contador es informativo: un fallo no interrumpe al usuario.
    }
}

async function cargar(): Promise<void> {
    cargando.value = true;
    error.value = null;

    try {
        lista.value = (await comunicacionesApi.notificaciones({ por_pagina: 30, solo_no_leidas: soloNoLeidas.value || undefined })).data;
    } catch (e) {
        error.value = e;
    } finally {
        cargando.value = false;
    }
}

async function marcar(n: Notificacion): Promise<void> {
    if (n.leida) {
        return;
    }

    const r = await comunicacionesApi.marcarLeida(n.uuid);
    lista.value = lista.value.map((x) => (x.uuid === n.uuid ? r.data : x));
    noLeidas.value = Math.max(0, noLeidas.value - 1);
}

async function marcarTodas(): Promise<void> {
    await comunicacionesApi.marcarTodas();
    lista.value = lista.value.map((x) => ({ ...x, leida: true }));
    noLeidas.value = 0;
}

useIntervalFn(() => void actualizarContador(), 60_000, { immediateCallback: true });
watch(abierto, (v) => v && void cargar());
watch(soloNoLeidas, () => void cargar());

const etiqueta = computed(() =>
    noLeidas.value > 0 ? `Notificaciones, ${noLeidas.value} sin leer` : 'Notificaciones',
);
const insignia = computed(() => (noLeidas.value > 99 ? '99+' : String(noLeidas.value)));
</script>

<template>
    <Sheet v-if="puedeVer" v-model:open="abierto">
        <SheetTrigger as-child>
            <Button variant="ghost" size="icon" class="relative size-8" :aria-label="etiqueta">
                <Bell class="size-[18px]" :stroke-width="1.75" aria-hidden="true" />
                <Transition name="desvanecer">
                    <span
                        v-if="noLeidas > 0"
                        class="cifra absolute -top-0.5 -right-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-negativo px-1 text-[10px] font-semibold text-white"
                        aria-hidden="true"
                        >{{ insignia }}</span
                    >
                </Transition>
            </Button>
        </SheetTrigger>
        <SheetContent class="flex w-full flex-col gap-0 p-0 sm:max-w-md">
            <SheetHeader class="border-b px-4 py-3">
                <SheetTitle>Notificaciones</SheetTitle>
                <SheetDescription class="flex items-center justify-between gap-2">
                    <label class="flex items-center gap-2 text-xs">
                        <input v-model="soloNoLeidas" type="checkbox" class="accent-(--primary)" />
                        Solo sin leer
                    </label>
                    <Button v-if="noLeidas > 0" variant="ghost" size="sm" @click="marcarTodas">
                        <CheckCheck class="size-4" aria-hidden="true" />
                        Marcar todas
                    </Button>
                </SheetDescription>
            </SheetHeader>
            <div class="flex-1 overflow-y-auto">
                <EstadoError v-if="error" :error="error" class="m-4" compacto @reintentar="cargar" />
                <div v-else-if="cargando && lista.length === 0" class="space-y-3 p-4">
                    <div v-for="n in 4" :key="n" class="h-14 animate-pulso rounded-md bg-muted" />
                </div>
                <EstadoVacio
                    v-else-if="lista.length === 0"
                    titulo="Sin notificaciones"
                    descripcion="Aquí verás alertas operativas, recordatorios y avisos de tu cuenta."
                    :icono="Bell"
                />
                <TransitionGroup v-else tag="ul" name="lista" class="relative divide-y">
                    <li v-for="n in lista" :key="n.uuid">
                        <button
                            type="button"
                            class="flex w-full gap-3 px-4 py-3 text-left transition-colors duration-(--dur-instant) hover:bg-muted/60"
                            @click="marcar(n)"
                        >
                            <span
                                :class="['mt-1.5 size-2 shrink-0 rounded-full', n.leida ? 'bg-transparent' : 'bg-primary']"
                                aria-hidden="true"
                            />
                            <span class="min-w-0 flex-1">
                                <span class="flex items-baseline justify-between gap-2">
                                    <span :class="['truncate', n.leida ? '' : 'font-semibold']">{{ n.titulo }}</span>
                                    <Fecha :valor="n.creada_en" modo="relativo" class="shrink-0 text-xs text-muted-foreground" />
                                </span>
                                <span class="line-clamp-2 text-muted-foreground">{{ n.cuerpo }}</span>
                                <span class="sr-only">{{ n.leida ? 'Leída' : 'Sin leer' }}</span>
                            </span>
                        </button>
                    </li>
                </TransitionGroup>
            </div>
        </SheetContent>
    </Sheet>
</template>
