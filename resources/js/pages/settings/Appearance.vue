<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { Monitor, Moon, Palette, Sparkles, Sun, Wind } from '@lucide/vue';
import { motion, MotionConfig } from 'motion-v';
import type { Component } from 'vue';
import EncabezadoAjuste from '@/components/ajustes/EncabezadoAjuste.vue';
import { useAppearance } from '@/composables/useAppearance';
import { useMovimientoReducido } from '@/composables/useMovimientoReducido';
import type { PreferenciaMovimiento } from '@/composables/useMovimientoReducido';
import { useTemporada } from '@/lib/temporadas/estado';
import type { Appearance } from '@/types';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Ajustes', href: '/settings/profile' }, { title: 'Apariencia', href: '/settings/appearance' }] },
});

const { appearance, updateAppearance } = useAppearance();
const { preferencia, cambiar } = useMovimientoReducido();
const { temporada, oculto, ocultar, mostrar } = useTemporada();

const temas: { valor: Appearance; titulo: string; icono: Component; vista: string }[] = [
    { valor: 'light', titulo: 'Claro', icono: Sun, vista: 'vista-claro' },
    { valor: 'dark', titulo: 'Oscuro', icono: Moon, vista: 'vista-oscuro' },
    { valor: 'system', titulo: 'Según el sistema', icono: Monitor, vista: 'vista-sistema' },
];

const movimientos: { valor: PreferenciaMovimiento; titulo: string }[] = [
    { valor: 'sistema', titulo: 'Completo' },
    { valor: 'reducido', titulo: 'Reducido' },
];

const resorte = { type: 'spring', stiffness: 380, damping: 32 } as const;
</script>

<template>
    <Head title="Apariencia" />

    <MotionConfig reduced-motion="user">
        <div class="space-y-8">
            <EncabezadoAjuste titulo="Apariencia" :icono="Palette" />

            <fieldset class="space-y-3">
                <legend class="text-meta mb-3 text-muted-foreground">Tema</legend>
                <div class="grid gap-3 sm:grid-cols-3" role="radiogroup" aria-label="Tema">
                    <button
                        v-for="t in temas"
                        :key="t.valor"
                        type="button"
                        role="radio"
                        :aria-checked="appearance === t.valor"
                        :class="[
                            'group relative overflow-hidden rounded-xl border p-2 text-left transition-[border-color,transform] duration-(--dur-rapida) active:scale-[0.98]',
                            appearance === t.valor ? 'border-primary' : 'hover:border-primary/40',
                        ]"
                        @click="updateAppearance(t.valor)"
                    >
                        <div :class="['vista h-24 rounded-lg', t.vista]" aria-hidden="true">
                            <span class="vista-barra" />
                            <span class="vista-linea w-3/5" />
                            <span class="vista-linea w-2/5" />
                            <span class="vista-cifra" />
                        </div>
                        <div class="flex items-center gap-2 px-1 pt-2.5 pb-1 text-sm">
                            <component :is="t.icono" class="size-4 text-muted-foreground" :stroke-width="1.75" aria-hidden="true" />
                            <span :class="appearance === t.valor ? 'font-medium' : ''">{{ t.titulo }}</span>
                        </div>
                        <motion.span
                            v-if="appearance === t.valor"
                            layout-id="tema-activo"
                            class="pointer-events-none absolute inset-0 rounded-xl ring-2 ring-primary"
                            :transition="resorte"
                        />
                    </button>
                </div>
            </fieldset>

            <fieldset class="flex flex-wrap items-center justify-between gap-4 rounded-xl border p-4">
                <legend class="sr-only">Animaciones</legend>
                <div class="flex items-center gap-3">
                    <span class="flex size-9 items-center justify-center rounded-lg bg-muted text-muted-foreground">
                        <Wind class="size-[18px]" :stroke-width="1.75" aria-hidden="true" />
                    </span>
                    <span class="font-medium">Animaciones</span>
                </div>
                <div class="relative inline-flex rounded-lg bg-muted p-1" role="radiogroup" aria-label="Animaciones">
                    <button
                        v-for="m in movimientos"
                        :key="m.valor"
                        type="button"
                        role="radio"
                        :aria-checked="preferencia === m.valor"
                        :class="[
                            'relative h-8 min-w-24 rounded-md px-3 text-sm transition-colors duration-(--dur-instant)',
                            preferencia === m.valor ? 'font-medium text-foreground' : 'text-muted-foreground hover:text-foreground',
                        ]"
                        @click="cambiar(m.valor)"
                    >
                        <motion.span
                            v-if="preferencia === m.valor"
                            layout-id="movimiento-activo"
                            class="absolute inset-0 rounded-md bg-card shadow-e1"
                            :transition="resorte"
                        />
                        <span class="relative">{{ m.titulo }}</span>
                    </button>
                </div>
            </fieldset>

            <fieldset v-if="temporada" class="flex flex-wrap items-center justify-between gap-4 rounded-xl border p-4">
                <legend class="sr-only">Decoración de temporada</legend>
                <div class="flex items-center gap-3">
                    <span class="flex size-9 items-center justify-center rounded-lg bg-muted text-muted-foreground">
                        <Sparkles class="size-[18px]" :stroke-width="1.75" aria-hidden="true" />
                    </span>
                    <span class="font-medium">Decoración de {{ temporada.nombre }}</span>
                </div>
                <button
                    type="button"
                    role="switch"
                    :aria-checked="!oculto"
                    :aria-label="`Decoración de ${temporada.nombre}`"
                    :class="[
                        'relative h-6 w-11 rounded-full transition-colors duration-(--dur-rapida)',
                        oculto ? 'bg-input/50' : 'bg-primary',
                    ]"
                    @click="oculto ? mostrar() : ocultar()"
                >
                    <span
                        class="absolute top-0.5 left-0.5 size-5 rounded-full bg-white shadow-e1 transition-transform duration-(--dur-rapida) ease-(--ease-salida)"
                        :style="{ transform: oculto ? 'translateX(0)' : 'translateX(1.25rem)' }"
                    />
                </button>
            </fieldset>
        </div>
    </MotionConfig>
</template>

<style scoped>
.vista {
    position: relative;
    display: grid;
    align-content: start;
    gap: 6px;
    padding: 10px 10px 10px 34px;
    overflow: hidden;
}
.vista-barra {
    position: absolute;
    inset: 0 auto 0 0;
    width: 24px;
    background: oklch(0.27 0.04 205);
}
.vista-linea {
    height: 6px;
    border-radius: 3px;
}
.vista-cifra {
    margin-top: 6px;
    width: 44%;
    height: 14px;
    border-radius: 4px;
}
.vista-claro {
    background: oklch(0.985 0.004 195);
}
.vista-claro .vista-linea {
    background: oklch(0.9 0.008 200);
}
.vista-claro .vista-cifra {
    background: oklch(0.46 0.085 190);
}
.vista-oscuro {
    background: oklch(0.175 0.022 205);
}
.vista-oscuro .vista-linea {
    background: oklch(0.32 0.03 205);
}
.vista-oscuro .vista-cifra {
    background: oklch(0.86 0.11 180);
}
.vista-sistema {
    background: linear-gradient(115deg, oklch(0.985 0.004 195) 0 50%, oklch(0.175 0.022 205) 50% 100%);
}
.vista-sistema .vista-linea {
    background: oklch(0.6 0.02 205 / 0.45);
}
.vista-sistema .vista-cifra {
    background: oklch(0.66 0.1 185);
}
</style>
