<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { Search } from '@lucide/vue';
import { useMagicKeys, whenever } from '@vueuse/core';
import BarraLateral from '@/components/shell/BarraLateral.vue';
import CampanaNotificaciones from '@/components/shell/CampanaNotificaciones.vue';
import MenuUsuario from '@/components/shell/MenuUsuario.vue';
import PaletaComandos from '@/components/shell/PaletaComandos.vue';
import SelectorEmpresa from '@/components/shell/SelectorEmpresa.vue';
import AdornoTemporada from '@/components/temporadas/AdornoTemporada.vue';
import ControlTemporada from '@/components/temporadas/ControlTemporada.vue';
import { SidebarInset, SidebarProvider, SidebarTrigger } from '@/components/ui/sidebar';
import { Toaster } from '@/components/ui/sonner';
import type { BreadcrumbItem } from '@/types';

/**
 * LayoutApp (docs/diseno-ui.md §5.1): sidebar petróleo + topbar de 52 px con contexto
 * (empresa), búsqueda (Ctrl+K), notificaciones y usuario. Cinta ámbar de 2 px fuera de producción.
 */
const { breadcrumbs = [] } = defineProps<{ breadcrumbs?: BreadcrumbItem[] }>();

const pagina = usePage();
const abierta = pagina.props.sidebarOpen;
const enPruebas = computed(() => pagina.props.ambiente !== 'production');
const paleta = ref<InstanceType<typeof PaletaComandos> | null>(null);
const selector = ref<InstanceType<typeof SelectorEmpresa> | null>(null);
const teclas = useMagicKeys();

whenever(teclas['Ctrl+Shift+E']!, () => selector.value?.abrir());
</script>

<template>
    <SidebarProvider :default-open="abierta">
        <BarraLateral />
        <SidebarInset class="min-w-0 overflow-x-clip bg-background">
            <div
                v-if="enPruebas"
                class="h-0.5 w-full bg-ambiente-pruebas"
                role="note"
                :aria-label="`Ambiente ${String(pagina.props.ambiente)}`"
            />
            <header
                class="sticky top-0 z-30 flex h-(--altura-topbar) shrink-0 items-center gap-2 border-b bg-background/95 px-3 supports-[backdrop-filter]:bg-background/85 md:px-4"
            >
                <AdornoTemporada posicion="encabezado" />
                <SidebarTrigger class="-ml-1 size-8" aria-label="Mostrar u ocultar navegación (Ctrl+B)" />
                <SelectorEmpresa ref="selector" />
                <nav v-if="breadcrumbs.length" aria-label="Migas" class="hidden items-center gap-1 text-sm text-muted-foreground md:flex">
                    <template v-for="(m, i) in breadcrumbs" :key="i">
                        <span aria-hidden="true">/</span>
                        <span :class="i === breadcrumbs.length - 1 ? 'text-foreground' : ''">{{ m.title }}</span>
                    </template>
                </nav>
                <div class="ml-auto flex items-center gap-1.5">
                    <button
                        type="button"
                        class="hidden h-8 w-64 items-center gap-2 rounded-md border bg-card px-2.5 text-sm text-muted-foreground transition-colors duration-(--dur-instant) hover:bg-muted md:flex"
                        aria-keyshortcuts="Control+K"
                        @click="paleta?.abrir()"
                    >
                        <Search class="size-4" aria-hidden="true" />
                        <span class="flex-1 truncate text-left">Buscar contrato o cliente</span>
                        <kbd class="clave rounded-sm border px-1 text-[10px]">Ctrl K</kbd>
                    </button>
                    <button
                        type="button"
                        class="flex size-8 items-center justify-center rounded-md hover:bg-muted md:hidden"
                        aria-label="Buscar"
                        @click="paleta?.abrir()"
                    >
                        <Search class="size-[18px]" aria-hidden="true" />
                    </button>
                    <ControlTemporada />
                    <CampanaNotificaciones />
                    <MenuUsuario />
                </div>
            </header>
            <main id="contenido" class="flex min-w-0 flex-1 flex-col">
                <div :key="pagina.component" class="flex min-w-0 flex-1 animate-entrar flex-col">
                    <slot />
                </div>
            </main>
        </SidebarInset>
        <PaletaComandos ref="paleta" />
        <Toaster rich-colors position="top-right" />
    </SidebarProvider>
</template>
