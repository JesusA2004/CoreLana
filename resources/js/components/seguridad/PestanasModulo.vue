<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import type { Component } from 'vue';
import { motion, MotionConfig } from 'motion-v';
import { computed } from 'vue';
import { usePermisos } from '@/composables/usePuede';
import { useCurrentUrl } from '@/composables/useCurrentUrl';

/**
 * Pestañas de un módulo (Personas, Administración). Cada pestaña declara el permiso de su página
 * y se oculta si el usuario no lo tiene. El indicador activo se desliza entre pestañas
 * (layout animation con resorte; Motion lo omite con movimiento reducido).
 */
export type PestanaModulo = {
    titulo: string;
    href: string;
    icono: Component;
    permiso: string;
};

const props = defineProps<{
    pestanas: PestanaModulo[];
    id: string;
    etiqueta: string;
}>();

const { puede } = usePermisos();
const { isCurrentUrl } = useCurrentUrl();
const visibles = computed(() => props.pestanas.filter((p) => puede(p.permiso)));
const resorte = { type: 'spring', stiffness: 380, damping: 32 } as const;
</script>

<template>
    <MotionConfig reduced-motion="user">
        <nav
            :aria-label="etiqueta"
            class="-mx-1 flex gap-1 overflow-x-auto px-1 pb-1"
        >
            <Link
                v-for="p in visibles"
                :key="p.href"
                :href="p.href"
                :aria-current="isCurrentUrl(p.href) ? 'page' : undefined"
                :class="[
                    'relative flex h-9 shrink-0 items-center gap-2 rounded-md px-3 text-sm transition-colors duration-(--dur-instant)',
                    isCurrentUrl(p.href)
                        ? 'font-medium text-foreground'
                        : 'text-muted-foreground hover:bg-muted/60 hover:text-foreground',
                ]"
            >
                <motion.span
                    v-if="isCurrentUrl(p.href)"
                    :layout-id="`pestana-${id}`"
                    class="absolute inset-0 rounded-md bg-card shadow-e1 ring-1 ring-border"
                    :transition="resorte"
                />
                <component
                    :is="p.icono"
                    class="relative size-4"
                    :stroke-width="1.75"
                    aria-hidden="true"
                />
                <span class="relative">{{ p.titulo }}</span>
            </Link>
        </nav>
    </MotionConfig>
</template>
