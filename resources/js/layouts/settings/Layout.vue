<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { KeyRound, Palette, UserRound } from '@lucide/vue';
import { motion, MotionConfig } from 'motion-v';
import { computed } from 'vue';
import type { Component } from 'vue';
import AdornoTemporada from '@/components/temporadas/AdornoTemporada.vue';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { iniciales } from '@/lib/formato';

/**
 * Ajustes de la cuenta: tarjeta de identidad + pestañas con indicador que se desliza
 * (motion-v layoutId, resorte suave; con movimiento reducido aparece sin desplazamiento).
 */
const pagina = usePage();
const usuario = computed(() => pagina.props.auth?.usuario ?? null);
const empresa = computed(() => pagina.props.auth?.empresa ?? null);
const { isCurrentUrl } = useCurrentUrl();

type Pestana = { titulo: string; href: string; icono: Component };

const pestanas: Pestana[] = [
    { titulo: 'Perfil', href: '/settings/profile', icono: UserRound },
    { titulo: 'Contraseña', href: '/settings/security', icono: KeyRound },
    { titulo: 'Apariencia', href: '/settings/appearance', icono: Palette },
];

const resorte = { type: 'spring', stiffness: 380, damping: 32 } as const;
</script>

<template>
    <MotionConfig reduced-motion="user">
        <div class="mx-auto w-full max-w-5xl space-y-6 p-4 md:p-6">
            <section
                class="identidad relative isolate overflow-hidden rounded-xl border bg-marca-fondo p-5 text-white shadow-e1 md:p-6"
                aria-label="Tu cuenta"
            >
                <div class="identidad-trama" aria-hidden="true" />
                <div class="relative flex flex-wrap items-center gap-4">
                    <div class="relative isolate">
                        <span
                            class="flex size-14 items-center justify-center rounded-2xl bg-marca text-lg font-semibold text-marca-fondo ring-4 ring-white/10"
                        >
                            {{ iniciales(usuario?.name) }}
                        </span>
                        <AdornoTemporada posicion="marca" />
                    </div>
                    <div class="min-w-0 flex-1">
                        <h1 class="truncate text-xl font-semibold tracking-tight">{{ usuario?.name }}</h1>
                        <p class="truncate text-sm text-white/70">{{ usuario?.email }}</p>
                    </div>
                    <span v-if="empresa" class="rounded-full border border-white/15 bg-white/5 px-3 py-1 text-xs text-white/80">
                        {{ empresa.nombre }}
                    </span>
                </div>
            </section>

            <div class="grid gap-6 lg:grid-cols-[13rem_1fr]">
                <nav aria-label="Ajustes de la cuenta" class="flex gap-1 overflow-x-auto lg:flex-col">
                    <Link
                        v-for="p in pestanas"
                        :key="p.href"
                        :href="p.href"
                        :aria-current="isCurrentUrl(p.href) ? 'page' : undefined"
                        :class="[
                            'relative flex h-9 shrink-0 items-center gap-2 rounded-md px-3 text-sm transition-colors duration-(--dur-instant)',
                            isCurrentUrl(p.href) ? 'font-medium text-foreground' : 'text-muted-foreground hover:bg-muted/60 hover:text-foreground',
                        ]"
                    >
                        <motion.span
                            v-if="isCurrentUrl(p.href)"
                            layout-id="ajustes-activo"
                            class="absolute inset-0 -z-0 rounded-md bg-muted ring-1 ring-border"
                            :transition="resorte"
                        />
                        <component :is="p.icono" class="relative size-4" :stroke-width="1.75" aria-hidden="true" />
                        <span class="relative">{{ p.titulo }}</span>
                    </Link>
                </nav>

                <section class="min-w-0 animate-entrar rounded-xl border bg-card p-5 shadow-e1 md:p-6">
                    <slot />
                </section>
            </div>
        </div>
    </MotionConfig>
</template>

<style scoped>
.identidad-trama {
    position: absolute;
    inset: 0;
    z-index: -1;
    background:
        radial-gradient(60% 120% at 100% 0%, color-mix(in oklch, var(--marca) 28%, transparent), transparent 70%),
        radial-gradient(40% 90% at 0% 100%, color-mix(in oklch, var(--chart-2) 22%, transparent), transparent 70%),
        repeating-linear-gradient(90deg, transparent 0 23px, rgb(255 255 255 / 0.035) 23px 24px);
}
</style>
